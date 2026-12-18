<?php

namespace App\Documents;

use App\Enums\DocumentStatus;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\User;
use App\Reports\TimeBuckets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The one place of the criteria of the Dokumenty list (milestone 23, part A1, P-27): reads and checks the parameters
 * of the list (from the API, the address of the page, later a saved filter and a bulk selection), narrows a query that
 * already went through DocumentAccess::listedFor() for the same user and gives the filters back in their canonical
 * form, which is the format of the API and of the address. The order of the checks: the shape of the parameters
 * (422) → everything that answers 404 (a group without an allowed type, a hidden anchor, a hidden business partner) →
 * 422 by the type. Unknown parameters are ignored and never given back. The days of the periods are local days of the
 * time zone of the browser (tz, UTC without it, part A2).
 */
final class DocumentListCriteria
{
    /**
     * The keys of the canonical form, in this order (toParams()).
     */
    public const KEYS = ['document_type_id', 'group_id', 'department_id', 'status', 'created_by', 'linked', 'related_to', 'counterparty_id', 'created_after', 'created_period', 'created_from', 'created_to', 'q', 'literal', 'only_type', 'context_document', 'fields'];

    /**
     * The keys a personal filter never keeps (milestone 26, T1): the anchor of one document, the document of the search
     * field of the header and the moment of the dashboard; left out silently before any check.
     */
    public const NOT_STORED = ['related_to', 'context_document', 'created_after'];

    public const LINKED = ['with', 'without', 'review', 'unresolved'];

    public const DEFAULT_ZONE = 'UTC';

    /**
     * counterparty_id=none: the documents without a business partner (part A3).
     */
    public const NO_COUNTERPARTY = 'none';

    private const INTEGERS = ['document_type_id', 'group_id', 'department_id', 'created_by', 'related_to', 'only_type', 'context_document'];

    /**
     * The options of the searched text (milestone 24): Hledat doslovně, Hledat jen (an offered type) and the document
     * the search field of the header was used on; without a text they mean nothing and are left out.
     */
    private const TEXT_OPTIONS = ['literal', 'only_type', 'context_document'];

    /**
     * The operators of a field in a proposal of the filter assistant, in the order they are taken: the currency of an
     * amount before its range, which needs it.
     */
    private const PROPOSAL_OPERATORS = ['period', 'from', 'to', 'currency', 'min', 'max', 'value', 'contains', 'equals'];

    /**
     * The ends of the date of creation in a proposal of the filter assistant => the parameter of the list.
     */
    private const PROPOSAL_CREATED = ['period' => 'created_period', 'from' => 'created_from', 'to' => 'created_to'];

    /**
     * @param  array<string, string>  $params  the canonical form
     * @param  list<int>|null  $groupTypes  the allowed types of the group, null without a group
     * @param  list<ListFieldFilter>  $fields  the filters of the fields of the type (part A4)
     */
    private function __construct(
        private readonly User $user,
        private readonly array $params,
        private readonly string $zone,
        private readonly ?array $groupTypes,
        private readonly ?Counterparty $counterparty,
        private readonly array $fields,
    ) {}

    /**
     * The rules of the shape of the parameters; created_by only for the administrator.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $admin): array
    {
        return [
            'document_type_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(DocumentStatus::class)],
            'created_by' => $admin ? ['nullable', 'integer'] : ['prohibited'],
            'created_after' => ['nullable', 'date'],
            'related_to' => ['nullable', 'integer', 'min:1'],
            'counterparty_id' => ['nullable', 'regex:/^(?:'.self::NO_COUNTERPARTY.'|[1-9][0-9]{0,17})$/'],
            'linked' => ['nullable', Rule::in(self::LINKED)],
            'created_period' => ['nullable', Rule::in(ListPeriod::PERIODS)],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:'.config('contexico.search.max_query_length')],
            'literal' => ['nullable', 'boolean'],
            'only_type' => ['nullable', 'integer', 'min:1'],
            'context_document' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $params
     *
     * @throws ValidationException
     * @throws HttpException
     */
    public static function fromParams(array $params, User $user, ?string $tz = null): self
    {
        $zone = $tz ?? self::DEFAULT_ZONE;
        [$canonical, $fields] = self::shaped($params, $user, $zone);

        $groupTypes = isset($canonical['group_id']) ? self::groupTypes($user, (int) $canonical['group_id']) : null;
        abort_if(isset($canonical['related_to']) && app(DocumentLinks::class)->openable($user, (int) $canonical['related_to']) === null, 404);
        $without = ($canonical['counterparty_id'] ?? null) === self::NO_COUNTERPARTY;
        $counterparty = isset($canonical['counterparty_id']) && ! $without ? app(Counterparties::class)->visibleFor($user, (int) $canonical['counterparty_id']) : null;
        abort_if(isset($canonical['counterparty_id']) && ! $without && $counterparty === null, 404);

        $type = isset($canonical['document_type_id']) ? self::listedType($user, (int) $canonical['document_type_id']) : null;
        if (isset($canonical['counterparty_id']) && $type !== null && ! $type->counterparties) {
            throw ValidationException::withMessages(['counterparty_id' => __('dms.documents.filters.errors.counterparty_untracked', ['type' => $type->name])]);
        }
        if ($without && ! app(Counterparties::class)->available()) {
            throw ValidationException::withMessages(['counterparty_id' => __('dms.documents.filters.errors.counterparties_off')]);
        }
        if ($fields !== [] && $type === null && $user->isAdmin()) {
            throw ValidationException::withMessages(['document_type_id' => __('validation.exists', ['attribute' => __('validation.attributes.document_type_id')])]);
        }
        $filters = $fields !== [] && $type !== null ? ListFieldFilter::forType($type, $fields, $zone) : [];

        return new self($user, $canonical, $zone, $groupTypes, $counterparty, $filters);
    }

    /**
     * The filters a module proposed for a question of the user (the filter assistant, part C2) as criteria: the type, the
     * department, the status, the date of creation (created.period|from|to), the fields of the type (fields[].key with
     * period|from|to|min|max|currency|value|contains|equals), the business partner the core found by its name (U12, only
     * when found) and without_partner. Every part is checked on its own by the rules of fromParams(), a type besides
     * them must be one of the types offered (active, of the role, of the catalog) and a department active; a part that
     * fails is left out and counted in dropped. Other keys are ignored, so a proposal never sets the author, the group,
     * Propojení or a related document. The model is not trusted: what is left is exactly what a filter set by hand allows.
     *
     * @param  array<array-key, mixed>  $filters  the filters of the answer of the module
     * @param  list<int>|null  $types  the types the proposal may name (the catalog of the question), null for every active type of the role
     * @return array{criteria: self, dropped: int}
     */
    public static function fromProposal(array $filters, User $user, ?string $tz, ?int $counterpartyId, ?array $types = null): array
    {
        $dropped = 0;
        $params = [];
        $given = fn (mixed $value): bool => $value !== null && $value !== '';
        $passes = function (array $candidate) use ($user, $tz): bool {
            try {
                self::fromParams($candidate, $user, $tz);

                return true;
            } catch (ValidationException|HttpException) {
                return false;
            }
        };
        $take = function (string $key, ?string $value) use (&$params, &$dropped, $passes): void {
            if ($value !== null && $passes([...$params, $key => $value])) {
                $params[$key] = $value;
            } else {
                $dropped++;
            }
        };

        if ($given($filters['document_type_id'] ?? null)) {
            $type = self::proposedId($filters['document_type_id']);
            $take('document_type_id', $type !== null && in_array($type, $types ?? self::offeredTypes($user), true) ? (string) $type : null);
        }
        if ($given($filters['department_id'] ?? null)) {
            $department = self::proposedId($filters['department_id']);
            $take('department_id', $department !== null && Department::query()->whereKey($department)->where('active', true)->exists() ? (string) $department : null);
        }
        if ($given($filters['status'] ?? null)) {
            $take('status', is_string($filters['status']) ? $filters['status'] : null);
        }
        if ($counterpartyId !== null) {
            $take('counterparty_id', (string) $counterpartyId);
        }
        $without = $filters['without_partner'] ?? null;
        if ($without !== null && $without !== false) {
            $take('counterparty_id', $without === true && $counterpartyId === null ? self::NO_COUNTERPARTY : null);
        }
        $created = $filters['created'] ?? null;
        foreach (self::PROPOSAL_CREATED as $end => $key) {
            if (is_array($created) && $given($created[$end] ?? null)) {
                $take($key, is_string($created[$end]) ? $created[$end] : null);
            }
        }

        $fields = [];
        $entries = $filters['fields'] ?? null;
        foreach (is_array($entries) ? array_values($entries) : [] as $index => $entry) {
            $key = is_array($entry) ? ($entry['key'] ?? null) : null;
            if ($index >= ListFieldFilter::MAX_FIELDS || ! is_array($entry) || ! is_string($key) || $key === '' || ! isset($params['document_type_id'])) {
                $dropped++;

                continue;
            }
            $values = [];
            foreach (self::PROPOSAL_OPERATORS as $operator) {
                $value = $given($entry[$operator] ?? null) ? self::proposedValue($entry[$operator]) : '';
                if ($value === null) {
                    $dropped++;
                } elseif ($value !== '') {
                    $values[$operator] = $value;
                }
            }
            $fits = function (array $operators) use (&$fields, $params, $key, $passes): bool {
                return $passes(['document_type_id' => $params['document_type_id'], 'fields' => [$key => [...($fields[$key] ?? []), ...$operators]]]);
            };
            if ($values !== [] && $fits($values)) {
                $fields[$key] = [...($fields[$key] ?? []), ...$values];

                continue;
            }
            foreach ($values as $operator => $value) {
                if ($fits([$operator => $value])) {
                    $fields[$key][$operator] = $value;
                } else {
                    $dropped++;
                }
            }
        }
        foreach ([$created, $entries] as $part) {
            if ($given($part) && ! is_array($part)) {
                $dropped++;
            }
        }

        return ['criteria' => self::fromParams($fields === [] ? $params : [...$params, 'fields' => $fields], $user, $tz), 'dropped' => $dropped];
    }

    /**
     * The criteria of "Vybrat všech N podle filtru" of a bulk change of documents (milestone 31, T4, refinements 2 and
     * 3, P0-T1): exactly the list the user sees, so the whole fromParams() runs (422 of the shape, 404 for a group, an
     * anchor or a business partner the user does not reach, 422 by the type) and no key is left out, related_to and
     * created_after included. Stricter than the list in the order of the checks: before fromParams() every value
     * outside fields must be a string or a whole number (a JSON true, false, a fraction or a list is refused under its
     * key, where the address would read true as 1); after it a key outside KEYS answers 422 criteria_unknown (never
     * dropped silently, a typo would choose more), a searched text 422 text_not_allowed (the search chooses by
     * relevance, not by a filter) and criteria without a condition 422 criteria_empty (every key of KEYS except the
     * text and its options counts, the anchor and the date of the dashboard too). The days of a period are counted in
     * the zone tz like the list (UTC without it).
     *
     * @param  array<array-key, mixed>  $params  in the shape of the query string of the list
     *
     * @throws ValidationException
     * @throws HttpException
     * @throws DocumentBatchException
     */
    public static function forBatch(array $params, User $user, ?string $tz): self
    {
        $errors = [];
        foreach ($params as $key => $value) {
            if ($key !== 'fields' && $value !== null && ! is_string($value) && ! is_int($value)) {
                $errors[(string) $key] = __('dms.document_batches.errors.filter_value');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $criteria = self::fromParams($params, $user, $tz);
        if (array_diff(array_map('strval', array_keys($params)), self::KEYS) !== []) {
            throw new DocumentBatchException('criteria_unknown', field: 'selection');
        }
        if ($criteria->text() !== null) {
            throw new DocumentBatchException('text_not_allowed', field: 'selection');
        }
        if (array_diff_key($criteria->toParams(), array_flip(['q', ...self::TEXT_OPTIONS])) === []) {
            throw new DocumentBatchException('criteria_empty', field: 'selection');
        }

        return $criteria;
    }

    /**
     * The criteria of a personal filter to store (milestone 26, T1): the keys of NOT_STORED are left out before any
     * check, the shape is checked as in fromParams() (422 under the keys of the list), criteria without a condition
     * left give 422 criteria and every problem of problems() gives 422 under its key with its text, never a 404. What
     * is stored is toParams() of the result; it carries no zone, the days of a period are counted when it is opened.
     *
     * @param  array<array-key, mixed>  $params  in the shape of the query string of the list
     *
     * @throws ValidationException
     */
    public static function forStoring(array $params, User $user): self
    {
        [$canonical, $fields] = self::shaped(array_diff_key($params, array_flip(self::NOT_STORED)), $user, self::DEFAULT_ZONE);
        if (isset($canonical['q']) && ! mb_check_encoding($canonical['q'], 'UTF-8')) {
            throw ValidationException::withMessages(['q' => __('validation.string', ['attribute' => __('validation.attributes.q')])]);
        }
        $kept = $fields === [] ? $canonical : [...$canonical, 'fields' => $fields];
        if ($kept === []) {
            throw ValidationException::withMessages(['criteria' => __('dms.document_filters.errors.criteria_empty')]);
        }
        ['problems' => $problems, 'criteria' => $criteria] = self::assess($kept, $user);
        if ($criteria === null) {
            $messages = [];
            foreach ($problems as $problem) {
                $messages[$problem['key']][] = $problem['message'];
            }

            throw ValidationException::withMessages($messages);
        }

        return $criteria;
    }

    /**
     * Why the stored criteria of a personal filter cannot run for the user now (milestone 26, T2), in this order:
     * author (created_by of a user who is no administrator), type (document_type_id of a missing type or of one the
     * role does not allow, whether active or not), only_type (the same for Hledat jen), group (a group answering 404),
     * counterparty (a business partner the user does not see, deleted and hidden alike), counterparty_untracked (a
     * business partner or none with a type without the switch), counterparties_off (none while business partners are
     * off) and field (every field the current version of the type does not accept); with a problem of the type its
     * fields and counterparty_untracked are not tried. Without any of them, a failure of fromParams() is one problem
     * other under the key of its error. The texts name no type, field, group or business partner. Only for stored
     * filters: the list itself keeps its rules.
     *
     * @param  array<array-key, mixed>  $criteria
     * @return list<array{key: string, code: string, message: string}>
     */
    public static function problems(array $criteria, User $user): array
    {
        return self::assess($criteria, $user)['problems'];
    }

    /**
     * The problems of the stored criteria (problems()) and, when there is none, the criteria themselves.
     *
     * @param  array<array-key, mixed>  $criteria
     * @return array{problems: list<array{key: string, code: string, message: string}>, criteria: self|null}
     */
    private static function assess(array $criteria, User $user): array
    {
        $problems = [];
        $problem = function (string $key, string $code) use (&$problems): void {
            $problems[] = ['key' => $key, 'code' => $code, 'message' => __('dms.document_filters.problems.'.$code)];
        };
        $kept = array_diff_key($criteria, array_flip(self::NOT_STORED));
        $author = $kept['created_by'] ?? null;
        if (! $user->isAdmin() && $author !== null && $author !== '') {
            $problem('created_by', 'author');
            unset($kept['created_by']);
        }
        $refused = [];
        while (true) {
            try {
                [$canonical, $fields] = self::shaped($kept, $user, self::DEFAULT_ZONE);
                break;
            } catch (ValidationException $e) {
                $before = $kept;
                foreach (array_keys($e->errors()) as $error) {
                    $parts = explode('.', (string) $error);
                    if ($parts[0] === 'fields' && isset($parts[1]) && is_array($kept['fields'] ?? null)) {
                        $refused['fields.'.$parts[1]] = true;
                        unset($kept['fields'][$parts[1]]);
                    } else {
                        $refused[$parts[0]] = true;
                        unset($kept[$parts[0]]);
                    }
                }
                if ($kept === $before) {
                    foreach (array_keys($refused) as $key) {
                        $problem((string) $key, 'other');
                    }

                    return ['problems' => $problems, 'criteria' => null];
                }
            }
        }

        $type = isset($canonical['document_type_id']) ? self::listedType($user, (int) $canonical['document_type_id']) : null;
        if (isset($canonical['document_type_id']) && $type === null) {
            $problem('document_type_id', 'type');
        }
        if (isset($canonical['only_type']) && self::listedType($user, (int) $canonical['only_type']) === null) {
            $problem('only_type', 'only_type');
        }
        if (isset($canonical['group_id'])) {
            try {
                self::groupTypes($user, (int) $canonical['group_id']);
            } catch (HttpException) {
                $problem('group_id', 'group');
            }
        }
        $counterparty = $canonical['counterparty_id'] ?? null;
        if ($counterparty !== null && $counterparty !== self::NO_COUNTERPARTY && app(Counterparties::class)->visibleFor($user, (int) $counterparty) === null) {
            $problem('counterparty_id', 'counterparty');
        } elseif ($counterparty !== null && $type !== null && ! $type->counterparties) {
            $problem('counterparty_id', 'counterparty_untracked');
        } elseif ($counterparty === self::NO_COUNTERPARTY && ! app(Counterparties::class)->available()) {
            $problem('counterparty_id', 'counterparties_off');
        }
        if ($fields !== [] && $type !== null) {
            try {
                ListFieldFilter::forType($type, $fields, self::DEFAULT_ZONE);
            } catch (ValidationException $e) {
                $failed = array_keys($e->errors());
                foreach (array_keys($fields) as $key) {
                    if (array_filter($failed, fn (string $error) => $error === "fields.$key" || str_starts_with($error, "fields.$key.")) !== []) {
                        $problem("fields.$key", 'field');
                    }
                }
            }
        }
        foreach (array_keys($refused) as $key) {
            $problem((string) $key, 'other');
        }
        if ($problems !== []) {
            return ['problems' => $problems, 'criteria' => null];
        }

        try {
            return ['problems' => [], 'criteria' => self::fromParams($kept, $user)];
        } catch (ValidationException $e) {
            $problem((string) array_key_first($e->errors()), 'other');
        } catch (HttpException) {
            $problem('criteria', 'other');
        }

        return ['problems' => $problems, 'criteria' => null];
    }

    /**
     * The filters in their canonical form (the keys of KEYS in their order, empty ones left out; fields[key][operator]
     * in the order of the definition of the type and of ListFieldFilter::OPERATORS).
     *
     * @return array<string, string|array<string, array<string, string>>>
     */
    public function toParams(): array
    {
        $fields = [];
        foreach ($this->fields as $filter) {
            $fields[$filter->key] = $filter->values;
        }

        return $fields === [] ? $this->params : [...$this->params, 'fields' => $fields];
    }

    /**
     * The searched text (milestone 24): trimmed, null without one; the full text itself is the job of the search, not
     * of narrow().
     */
    public function text(): ?string
    {
        return $this->params['q'] ?? null;
    }

    /**
     * Hledat doslovně: the words of the text are not read as types.
     */
    public function literal(): bool
    {
        return isset($this->params['literal']);
    }

    /**
     * Hledat jen: the offered type the user chose for a word of the text.
     */
    public function onlyType(): ?int
    {
        return isset($this->params['only_type']) ? (int) $this->params['only_type'] : null;
    }

    /**
     * The document the search field of the header was used on (a soft context, used only for a sentence about links).
     */
    public function contextDocument(): ?int
    {
        return isset($this->params['context_document']) ? (int) $this->params['context_document'] : null;
    }

    /**
     * The types of the group of the menu the list is limited to, null without a group: type words of the text are read
     * only among them (milestone 24).
     *
     * @return list<int>|null
     */
    public function typesOfGroup(): ?array
    {
        return $this->groupTypes;
    }

    /**
     * Whether the criteria filter by the value of a field (the statement cap of part A5 and the limit of U9).
     */
    public function hasFieldFilters(): bool
    {
        return $this->fields !== [];
    }

    /**
     * Adds the conditions of the filters to a query that went through DocumentAccess::listedFor() for the same user.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function narrow(Builder $query): Builder
    {
        $p = $this->params;
        ['from' => $from, 'to' => $to] = $this->createdDays();

        return $query
            ->when($this->groupTypes !== null, fn (Builder $q) => $q->whereIn('documents.document_type_id', $this->groupTypes ?? []))
            ->when(isset($p['document_type_id']), fn (Builder $q) => $q->where('documents.document_type_id', (int) $p['document_type_id']))
            ->when(isset($p['department_id']), fn (Builder $q) => $q->where('documents.department_id', (int) $p['department_id']))
            ->when(isset($p['status']), fn (Builder $q) => $q->where('documents.status', $p['status']))
            ->when(isset($p['created_by']), fn (Builder $q) => $q->where('documents.created_by', (int) $p['created_by']))
            ->when(isset($p['created_after']), fn (Builder $q) => $q->where('documents.created_at', '>=', Carbon::parse($p['created_after'])->setTimezone((string) config('app.timezone'))))
            ->when($from !== null, fn (Builder $q) => $q->where('documents.created_at', '>=', TimeBuckets::startOf((string) $from, $this->zone)))
            ->when($to !== null, fn (Builder $q) => $q->where('documents.created_at', '<', TimeBuckets::startOf(ListPeriod::dayAfter((string) $to), $this->zone)))
            ->when(isset($p['related_to']), fn (Builder $q) => app(DocumentLinks::class)->relatedTo($q, (int) $p['related_to']))
            ->when(isset($p['linked']), fn (Builder $q) => app(DocumentLinks::class)->filter($q, $this->user, $p['linked']))
            ->when($this->counterparty, fn (Builder $q, Counterparty $counterparty) => app(Counterparties::class)->filter($q, $this->user, $counterparty))
            ->when(($p['counterparty_id'] ?? null) === self::NO_COUNTERPARTY, fn (Builder $q) => app(Counterparties::class)->withoutCounterparty($q, $this->user))
            ->when($this->fields !== [], function (Builder $q) {
                foreach ($this->fields as $filter) {
                    $filter->apply($q, $this->zone);
                }

                return $q;
            });
    }

    /**
     * The documents of the list of the user: DocumentAccess::listedFor() narrowed by the filters.
     *
     * @return Builder<Document>
     */
    public function query(): Builder
    {
        return $this->narrow(app(DocumentAccess::class)->listedFor(Document::query(), $this->user));
    }

    /**
     * The local days of creation, both included: of the period, or of the from–to range (one end may be missing).
     *
     * @return array{from: string|null, to: string|null}
     */
    private function createdDays(): array
    {
        if (isset($this->params['created_period'])) {
            return ListPeriod::dates($this->params['created_period'], $this->zone);
        }

        return ['from' => $this->params['created_from'] ?? null, 'to' => $this->params['created_to'] ?? null];
    }

    /**
     * The first check of fromParams(), the shape: the known keys by the rules, the canonical scalars (the options of the
     * text only with a text), the dates and the zone, the shape of the fields and the type they need.
     *
     * @param  array<array-key, mixed>  $params
     * @return array{0: array<string, string>, 1: array<string, array<string, string>>}
     *
     * @throws ValidationException
     */
    private static function shaped(array $params, User $user, string $zone): array
    {
        $known = array_intersect_key($params, array_flip(self::KEYS));
        Validator::make($known, self::rules($user->isAdmin()))->validate();
        $canonical = [];
        foreach (self::KEYS as $key) {
            $value = isset($known[$key]) && is_scalar($known[$key]) ? ($key === 'q' ? trim((string) $known[$key]) : (string) $known[$key]) : '';
            if ($value !== '' && ($key !== 'literal' || $value === '1')) {
                $canonical[$key] = in_array($key, self::INTEGERS, true) ? (string) (int) $value : ($key === 'literal' ? '1' : $value);
            }
        }
        if (! isset($canonical['q'])) {
            $canonical = array_diff_key($canonical, array_flip(self::TEXT_OPTIONS));
        }
        self::checkDates($canonical, $zone);
        $fields = ListFieldFilter::shape($known['fields'] ?? null);
        if ($fields !== [] && ! isset($canonical['document_type_id'])) {
            throw ValidationException::withMessages(['fields' => __('dms.documents.filters.errors.fields_need_type')]);
        }

        return [$canonical, $fields];
    }

    /**
     * A period is not mixed with a from–to range, the range does not run backwards and the zone exists (part A2).
     *
     * @param  array<string, string>  $params
     *
     * @throws ValidationException
     */
    private static function checkDates(array $params, string $zone): void
    {
        $errors = [];
        if (! TimeBuckets::validZone($zone)) {
            $errors['tz'] = __('dms.documents.filters.errors.invalid_zone');
        }
        if (isset($params['created_period']) && (isset($params['created_from']) || isset($params['created_to']))) {
            $errors['created_period'] = __('dms.documents.filters.errors.period_with_range');
        }
        foreach (['created_from', 'created_to'] as $end) {
            if (isset($params[$end]) && (! TimeBuckets::validDate($params[$end]) || $params[$end] > ListPeriod::LAST_DAY)) {
                $errors[$end] = __('dms.documents.filters.errors.invalid_date');
            }
        }
        if (! isset($errors['created_from']) && ! isset($errors['created_to']) && isset($params['created_from'], $params['created_to']) && $params['created_from'] > $params['created_to']) {
            $errors['created_to'] = __('dms.documents.filters.errors.from_after_to');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The types of a group of the menu the user may see; a group without such a type answers like a missing one.
     *
     * @return list<int>
     */
    public static function groupTypes(User $user, int $groupId): array
    {
        $access = app(DocumentAccess::class);
        $types = array_values(array_filter(
            array_map('intval', DocumentGroup::query()->whereKey($groupId)->first()?->types()->pluck('id')->all() ?? []),
            fn (int $type) => $access->allowsType($user, $type),
        ));
        abort_if($types === [], 404);

        return $types;
    }

    private static function listedType(User $user, int $id): ?DocumentType
    {
        return app(DocumentAccess::class)->allowsType($user, $id) ? DocumentType::query()->find($id) : null;
    }

    /**
     * The active types of the role of the user: those a proposal may name without a catalog.
     *
     * @return list<int>
     */
    private static function offeredTypes(User $user): array
    {
        $access = app(DocumentAccess::class);

        return array_values(array_filter(
            array_map('intval', DocumentType::query()->where('active', true)->pluck('id')->all()),
            fn (int $type) => $access->allowsType($user, $type),
        ));
    }

    /**
     * A positive whole number of a proposal (a JSON number or its digits), or null.
     */
    private static function proposedId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * The value of an operator of a proposal as a parameter of the list: a text as it is, a JSON number as a decimal
     * number with a dot and at most four decimal places; anything else (a list, an object, a boolean) is no value.
     */
    private static function proposedValue(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => rtrim(rtrim(sprintf('%.4F', $value), '0'), '.'),
            default => null,
        };
    }
}
