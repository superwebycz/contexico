<?php

namespace App\Documents;

use App\Enums\DocumentStatus;
use App\Enums\FieldType;
use App\Models\Currency;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use App\Webhooks\ModuleClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Validation\ValidationException;

/**
 * The filter assistant of the Dokumenty list (milestone 23, part C2): a module that offers the capability with the
 * switch on gets the question of the user and the catalog of the list — the active types the user sees (of the group of
 * the menu by the rule of the list, or only the chosen type) with the fields of their current version and the options of
 * choice fields, the active departments, the statuses, the periods, the active currencies, today in the time zone of the
 * browser and the language. Never a document, a value of its metadata, a name from the register of business partners,
 * a user or the audit. The catalog is cut to the limits of the module, and an empty one asks nothing. The answer is not
 * trusted: the core looks up the name of a business partner with the visibility of the user (U12) and the filters go
 * through DocumentListCriteria::fromProposal() under the rules of a filter set by hand. Nothing is saved: the question is
 * never stored, logged or audited (P-18), and the message of a module never leaves this class (it may quote the question).
 */
class FilterAssistant
{
    /**
     * The limits of the catalog the module accepts (part C1); a larger catalog is never sent.
     */
    public const MAX_TYPES = 100;

    public const MAX_FIELDS = 100;

    public const MAX_OPTIONS = 50;

    public const MAX_DEPARTMENTS = 200;

    /**
     * At most this many business partners to choose from when the name fits several (U12).
     */
    public const MAX_CANDIDATES = 5;

    /**
     * A name of a business partner longer than a search of the register allows is cut (CounterpartyController::index).
     */
    public const PARTNER_LENGTH = 100;

    /**
     * Answers of the module mapped to the codes the list explains; anything else is module_error.
     */
    private const MODULE_ERRORS = ['disabled' => 'unsupported', 'invalid_question' => 'invalid_question', 'limit_reached' => 'limit_reached', 'not_configured' => 'not_configured', 'timeout' => 'timeout', 'provider_error' => 'provider_error'];

    public function __construct(private readonly ModuleClient $client, private readonly ModuleSettings $settings, private readonly DocumentAccess $access, private readonly Counterparties $counterparties) {}

    /**
     * The types of the catalog, by name: active and of the role of the user like GET /api/document-types, of the group by
     * the rule of the list (a group without an allowed type answers 404), only the chosen type when there is one (422
     * when the user may not ask about it), and at most MAX_TYPES of them.
     *
     * @return list<DocumentType>
     *
     * @throws ValidationException
     */
    public function types(User $user, ?int $groupId, ?int $typeId): array
    {
        $group = $groupId === null ? null : DocumentListCriteria::groupTypes($user, $groupId);
        $types = array_values(DocumentType::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'version', 'counterparties'])
            ->filter(fn (DocumentType $type) => $this->access->allowsType($user, $type->id) && ($group === null || in_array($type->id, $group, true)))->all());
        if ($typeId === null) {
            return array_slice($types, 0, self::MAX_TYPES);
        }
        $chosen = array_values(array_filter($types, fn (DocumentType $type) => $type->id === $typeId));
        if ($chosen === []) {
            throw ValidationException::withMessages(['document_type_id' => __('validation.exists', ['attribute' => __('validation.attributes.document_type_id')])]);
        }

        return $chosen;
    }

    /**
     * Asks the module and checks its answer. Without a type in the catalog the module is not asked and nothing is proposed.
     *
     * @param  list<DocumentType>  $types  from types()
     * @return array{ok: true, data: array{params: array<string, mixed>, partner: array{query: string, state: string, more: bool, candidates: list<array{id: int, name: string|null, identifier: array{kind: string, value: string}|null}>}|null, dropped: int}}|array{ok: false, error: string}
     */
    public function propose(Module $module, User $user, string $question, array $types, string $zone): array
    {
        if ($types === []) {
            return ['ok' => true, 'data' => ['params' => [], 'partner' => null, 'dropped' => 0]];
        }
        $partners = $this->counterparties->available();
        $settings = $this->settings->draft($module, []);
        $answer = $this->client->filterAssistant($module, ['question' => $question, 'today' => CarbonImmutable::now($zone)->toDateString(), 'catalog' => $this->catalog($types, $partners)], $settings, ModuleSettings::carriesSecret($module, $settings));
        if (! $answer['ok']) {
            return ['ok' => false, 'error' => $answer['error'] === 'module_not_active' ? 'unsupported' : $answer['error']];
        }
        $data = $answer['data'];
        if (($data['status'] ?? null) === 'error') {
            $code = is_string($data['error'] ?? null) ? $data['error'] : '';

            return ['ok' => false, 'error' => self::MODULE_ERRORS[$code] ?? 'module_error'];
        }
        if (($data['status'] ?? null) !== 'ok' || ! is_array($data['filters'] ?? null)) {
            return ['ok' => false, 'error' => 'invalid_answer'];
        }
        $filters = $data['filters'];
        $dropped = is_int($data['dropped'] ?? null) ? max(0, min(1000, $data['dropped'])) : 0;

        $partner = null;
        $found = null;
        $name = $filters['partner'] ?? null;
        if (is_string($name) && trim($name) !== '') {
            $partner = $this->partner($user, mb_substr(trim($name), 0, self::PARTNER_LENGTH), $partners);
            $found = $partner['state'] === 'found' ? $partner['candidates'][0]['id'] : null;
        } elseif ($name !== null && $name !== '') {
            $dropped++;
        }
        if (count($types) === 1 && ($filters['document_type_id'] ?? null) === null && is_array($filters['fields'] ?? null) && $filters['fields'] !== []) {
            $filters['document_type_id'] = $types[0]->id;
        }
        $proposal = DocumentListCriteria::fromProposal($filters, $user, $zone, $found, array_map(fn (DocumentType $type) => $type->id, $types));
        $params = $proposal['criteria']->toParams();
        if ($partner !== null && $partner['state'] === 'found' && ! isset($params['counterparty_id'])) {
            $partner = ['query' => $partner['query'], 'state' => 'unavailable', 'more' => false, 'candidates' => []];
        }

        return ['ok' => true, 'data' => ['params' => $params, 'partner' => $partner, 'dropped' => $dropped + $proposal['dropped']]];
    }

    /**
     * The catalog of the question, cut to the limits of the module: types with id, name, whether they track business
     * partners and the fields of their current version (no references to departments and users, which cannot be
     * filtered), active departments, statuses with labels in the language of the user, periods and active currencies.
     *
     * @param  list<DocumentType>  $types
     * @param  bool  $partners  whether business partners are in use (Counterparties::available())
     * @return array{document_types: list<array<string, mixed>>, departments: list<array{id: int, name: string}>, statuses: list<array{key: string, label: string}>, periods: list<string>, currencies: list<string>}
     */
    private function catalog(array $types, bool $partners): array
    {
        $fields = DocumentTypeField::query()->select('document_type_fields.*')
            ->join('document_types as t', fn (JoinClause $join) => $join->on('t.id', '=', 'document_type_fields.document_type_id')->on('t.version', '=', 'document_type_fields.version'))
            ->whereIn('document_type_fields.document_type_id', array_map(fn (DocumentType $type) => $type->id, $types))
            ->whereNotIn('document_type_fields.data_type', [FieldType::DepartmentRef->value, FieldType::UserRef->value])
            ->orderBy('document_type_fields.position')->orderBy('document_type_fields.id')->get()->groupBy('document_type_id');

        return [
            'document_types' => array_map(fn (DocumentType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'partners' => $partners && $type->counterparties,
                'fields' => array_values(array_map(fn (DocumentTypeField $field) => [
                    'key' => $field->key,
                    'name' => $field->name,
                    'data_type' => $field->data_type->value,
                    ...($field->data_type === FieldType::Select ? ['options' => array_slice(array_values(array_map('strval', $field->options ?? [])), 0, self::MAX_OPTIONS)] : []),
                ], array_slice($fields->get($type->id)?->all() ?? [], 0, self::MAX_FIELDS))),
            ], $types),
            'departments' => array_values(array_map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name],
                Department::query()->where('active', true)->orderBy('name')->orderBy('id')->limit(self::MAX_DEPARTMENTS)->get(['id', 'name'])->all())),
            'statuses' => array_map(fn (DocumentStatus $status) => ['key' => $status->value, 'label' => __('dms.documents.statuses.'.$status->value)], DocumentStatus::cases()),
            'periods' => ListPeriod::PERIODS,
            'currencies' => array_values(array_map('strval', Currency::query()->where('active', true)->orderBy('position')->orderBy('code')->pluck('code')->all())),
        ];
    }

    /**
     * The business partner of a name from the answer, looked up by the core with the visibility of the user (U12):
     * unavailable without Naše firma or a type with the switch, none for a name the register refuses (too short, a
     * stopword) or does not know — a hidden partner answers the same — found for one, several for more (the first
     * MAX_CANDIDATES, more when there are more). A candidate has only its id, name and first identifier.
     *
     * @param  bool  $available  whether business partners are in use (Counterparties::available())
     * @return array{query: string, state: string, more: bool, candidates: list<array{id: int, name: string|null, identifier: array{kind: string, value: string}|null}>}
     */
    private function partner(User $user, string $name, bool $available): array
    {
        if (! $available) {
            return ['query' => $name, 'state' => 'unavailable', 'more' => false, 'candidates' => []];
        }
        try {
            $page = $this->counterparties->listFor($user, $name, perPage: self::MAX_CANDIDATES, page: 1);
        } catch (CounterpartyException) {
            $page = null;
        }
        $total = $page?->total() ?? 0;
        $candidates = array_values(array_map(fn (array $item) => ['id' => $item['id'], 'name' => $item['name'], 'identifier' => $item['identifiers'][0] ?? null], array_slice($page?->items() ?? [], 0, self::MAX_CANDIDATES)));

        return ['query' => $name, 'state' => match (true) {
            $candidates === [] => 'none',
            $total === 1 => 'found',
            default => 'several',
        }, 'more' => $total > self::MAX_CANDIDATES, 'candidates' => $candidates];
    }
}
