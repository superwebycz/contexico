<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Classification\ExternalSuggestionProvider;
use App\Enums\AuditEventType;
use App\Enums\FieldType;
use App\Enums\ModuleStatus;
use App\Jobs\RecomputeRememberedName;
use App\Jobs\RefreshDocumentLinks;
use App\Jobs\SyncCounterpartyDocuments;
use App\Models\ApiClient;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentFile;
use App\Models\DocumentIdentifier;
use App\Models\DocumentLink;
use App\Models\DocumentReference;
use App\Models\DocumentRelationHint;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\DocumentTypeLinking;
use App\Models\DocumentTypeLinkTarget;
use App\Models\InboxItem;
use App\Models\RememberedName;
use App\Models\User;
use App\Policies\DocumentPolicy;
use App\Search\DocumentSearch;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use App\Settings\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one service for links between documents (milestone 18, P-26): the register of numbers, the deterministic
 * matching (exactly one document of the cited type with that own number = a link; none = an unresolved reference
 * that is tried again when documents arrive; two or more = an ambiguous reference, no link), links added and removed
 * by people, and what a user sees of them. The matching runs as the system over every document; what a person sees
 * is always limited by DocumentAccess, and a document the person does not see never shows, not even as a count.
 * A link a person removed never comes back automatically; a link a person added is never removed automatically.
 * Milestone 19 (part A3): the company and tax identifiers of the documents of types that take part in linking, and the
 * counterparty a document gives (its identifiers without our company, computed on read). Part A5: a link a person adds
 * at a cited number keeps the number as its basis (the origin stays manual). Part A4: every active link keeps fixed
 * checks of the counterparty and the currency, recomputed with either document and after Naše firma changed; an
 * automatic link with another counterparty waits for review until a person keeps it (Ponechat, its own columns).
 * Part B2: the hints of modules that a filed document mentions another document without a number, their candidates
 * computed on read for the viewer only from documents the viewer may see, and the candidates people rejected; a hint
 * never creates a link — Propojit adds a link of the person with the quote as its basis. Part B3: the remembered names of
 * counterparties — offered to who has just linked a document without a counterparty to one with it, proposed by an
 * author, applied by the reader once an administrator approved them, used by the counterparty only for a document
 * without an identifier of its own.
 */
class DocumentLinks
{
    /**
     * At most this many candidates of one hint are kept, best first, after the linked and rejected ones were left out
     * (RelationHints::SHOWN of them are shown).
     */
    private const HINT_CANDIDATES = 500;

    /**
     * The key of the audit events of remembered names (settings events, administrators only).
     */
    public const REMEMBERED_NAMES = 'remembered_names';

    /**
     * An action on counterparties (milestone 22, part A3) recomputes at most this many documents at once; more go to
     * the queue (SyncCounterpartyDocuments).
     */
    public const AT_ONCE = 500;

    /**
     * @var array<int, DocumentTypeLinking|null>
     */
    private array $settings = [];

    /**
     * @var array<int, bool>
     */
    private array $participating = [];

    /**
     * @var array<int, array{key: string, identifiers: list<array{kind: string, value: string}>}>|null
     */
    private ?array $approved = null;

    public function __construct(private readonly DocumentAccess $access, private readonly AuditLog $audit, private readonly ReferenceExtractor $extractor, private readonly AppSettings $appSettings,
        private readonly DocumentSearch $search, private readonly RelationHints $hints, private readonly Counterparties $register) {}

    public function settingsFor(int $typeId): ?DocumentTypeLinking
    {
        if (! array_key_exists($typeId, $this->settings)) {
            $this->settings[$typeId] = DocumentTypeLinking::query()->with('targets')->find($typeId);
        }

        return $this->settings[$typeId];
    }

    public function forgetSettings(): void
    {
        $this->settings = [];
        $this->participating = [];
        $this->approved = null;
    }

    /**
     * Recomputes the numbers of the document from its fields, attachment texts and name (the rows a module sent
     * stay) and its identifiers, then the links of the document and of every document citing its old or new own
     * numbers or holding an automatic link that cites it (so a retry converges whatever the register already holds),
     * and the checks of the document's links. A system action: the document's state, metadata, updated_at and version
     * do not change; it is marked recomputed only after its links.
     */
    public function refresh(Document $document): void
    {
        $numbers = $this->recomputeNumbers($document);
        $this->recomputeIdentifiers($document);
        $this->syncParties([$document->id]);
        if ($numbers !== null) {
            $this->resolve($document);
            foreach ($this->citing($document, $numbers) as $other) {
                $this->resolve($other);
            }
        }
        $this->checkLinksOf([$document->id]);
        $this->stamp([$document->id]);
    }

    public function refreshId(int $documentId): void
    {
        $document = Document::query()->find($documentId);
        if ($document instanceof Document) {
            $this->refresh($document);
        }
    }

    /**
     * Recomputes many documents (contexico:link-documents, Přepočítat existující doklady): of the given types, or the
     * given documents, only those never recomputed or whose identifiers or counterparties never were ($missing), at most
     * $limit. Two passes — first the numbers and identifiers of all of them (then their automatic counterparties, in
     * batches), then the links and their checks — so documents recomputed together never link to the first of two
     * documents with the same number. At the end an approved remembered name without a counterparty gets one.
     *
     * @param  list<int>  $typeIds
     * @param  list<int>  $documentIds
     * @param  (callable(Document): void)|null  $progress
     */
    public function refreshMany(array $typeIds = [], array $documentIds = [], bool $missing = false, int $limit = 0, ?callable $progress = null): int
    {
        $query = Document::query()
            ->when($typeIds !== [], fn (Builder $q) => $q->whereIn('document_type_id', $typeIds))
            ->when($documentIds !== [], fn (Builder $q) => $q->whereIn('id', $documentIds))
            ->when($missing, fn (Builder $q) => $q->where(fn (Builder $x) => $x->whereNull('links_refreshed_at')->orWhereNull('identifiers_refreshed_at')->orWhereNull('counterparties_refreshed_at')));

        $numbers = [];
        foreach ($query->lazyById(100) as $document) {
            if ($limit > 0 && count($numbers) >= $limit) {
                break;
            }
            $numbers[$document->id] = $this->recomputeNumbers($document);
            $this->recomputeIdentifiers($document);
        }
        foreach (array_chunk(array_keys($numbers), 200) as $chunk) {
            $this->syncParties($chunk);
        }

        $resolved = [];
        foreach (array_chunk(array_keys($numbers), 100) as $chunk) {
            foreach (Document::query()->whereIn('id', $chunk)->orderBy('id')->get() as $document) {
                if ($numbers[$document->id] !== null) {
                    foreach ([$document, ...$this->citing($document, $numbers[$document->id])] as $candidate) {
                        if (! isset($resolved[$candidate->id])) {
                            $this->resolve($candidate);
                            $resolved[$candidate->id] = true;
                        }
                    }
                }
                if ($progress !== null) {
                    $progress($document);
                }
            }
            $this->checkLinksOf($chunk);
            $this->stamp($chunk);
            $this->forgetSettings();
        }
        $this->counterpartiesOfNames();

        return count($numbers);
    }

    /**
     * Přepočítat existující doklady of a type: every document of the type, then the documents of its target types not
     * recomputed yet (a type that has just become a target gets its identifiers).
     */
    public function refreshType(int $typeId): int
    {
        $targets = array_values(array_diff(array_map(fn (DocumentTypeLinkTarget $target) => $target->target_type_id, $this->settingsFor($typeId)?->targets->all() ?? []), [$typeId]));
        $done = $this->refreshMany(typeIds: [$typeId]);

        return $done + ($targets === [] ? 0 : $this->refreshMany(typeIds: $targets, missing: true));
    }

    /**
     * The number of documents of a type (Přepočítat existující doklady), administrator only.
     */
    public function countOfType(int $typeId): int
    {
        return Document::query()->where('document_type_id', $typeId)->count();
    }

    /**
     * Queues a recomputation after a change of the document, only where linking applies: its type has Propojení
     * settings or the document already has numbers in the register, or its type takes part in linking (identifiers),
     * or it has an active link (the checks of the link read its metadata).
     */
    public function queue(Document $document): void
    {
        if ($this->applies($document) || $this->participates($document->document_type_id) || $this->hasLinks($document->id)) {
            RefreshDocumentLinks::dispatch($document->id);
        }
    }

    /**
     * After the Propojení settings of a type changed: its documents count as never recomputed (--missing), and so do
     * those of every type that started or stopped taking part in linking with the change (a target added or removed):
     * their identifiers are unknown until the next recomputation, and a type no longer taking part loses them at once,
     * with the checks of the links of its documents (part A4, from the stored data only). Milestone 22 (parts A3 and
     * A4): after the switch Protistrany of the type changed too ($counterpartiesBefore, its value before), in one
     * transaction — switched on, the counterparties of its documents count as never computed (they are not recomputed
     * by themselves); switched off, their automatic counterparties go through Counterparties (orphans with them, manual
     * ones stay stored); either way the checks of the links of its documents again, since the switch decides which
     * manual counterparties count. More than AT_ONCE documents go to the queue (queued).
     *
     * @param  list<int>  $participatingBefore  the types that took part in linking before the change
     * @return array{queued: bool}
     */
    public function forgetRefreshed(int $typeId, array $participatingBefore, ?bool $counterpartiesBefore = null): array
    {
        return DB::transaction(function () use ($typeId, $participatingBefore, $counterpartiesBefore) {
            $this->forgetSettings();
            $participating = $this->participatingTypes();
            $left = array_values(array_diff($participatingBefore, $participating));
            $changed = [...$left, ...array_diff($participating, $participatingBefore)];
            DB::table('documents')->whereIn('document_type_id', array_values(array_unique([$typeId, ...$changed])))->update(['links_refreshed_at' => null]);
            if ($changed !== []) {
                DB::table('documents')->whereIn('document_type_id', $changed)->update(['identifiers_refreshed_at' => null]);
            }
            $switchedOn = (bool) DocumentType::query()->whereKey($typeId)->value('counterparties');
            $switched = $counterpartiesBefore !== null && $counterpartiesBefore !== $switchedOn;
            if ($left !== []) {
                $documents = DB::table('documents')->select('id')->whereIn('document_type_id', $left);
                DB::table('document_identifiers')->whereIn('document_id', $documents)->delete();
                $checked = $switched ? array_values(array_diff($left, [$typeId])) : $left;
                if ($checked !== []) {
                    $this->checkLinksOf(DB::table('documents')->select('id')->whereIn('document_type_id', $checked));
                }
            }
            if ($switched && $switchedOn) {
                DB::table('documents')->where('document_type_id', $typeId)->update(['counterparties_refreshed_at' => null]);
            }
            $queued = $switched && $this->countOfType($typeId) > self::AT_ONCE;
            if ($queued) {
                SyncCounterpartyDocuments::dispatch(SyncCounterpartyDocuments::TYPE, $typeId);
            } elseif ($switched) {
                $this->resyncType($typeId);
            }

            return ['queued' => $queued];
        }, 3);
    }

    /**
     * The documents of a type after its switch Protistrany changed (milestone 22, part A3; at once or queued in
     * SyncCounterpartyDocuments): with the switch off now, their automatic counterparties go through Counterparties
     * (orphans with them, manual ones stay stored); either way the checks of their links again. The switch is read now,
     * so a run queued before another change follows the latest one. In batches of 200, from the stored data only.
     */
    public function resyncType(int $typeId): void
    {
        $off = ! (bool) DocumentType::query()->whereKey($typeId)->value('counterparties');
        $ids = array_values(array_map('intval', DB::table('documents')->where('document_type_id', $typeId)->orderBy('id')->pluck('id')->all()));
        foreach (array_chunk($ids, 200) as $chunk) {
            if ($off) {
                $this->register->sync(array_fill_keys($chunk, []), $this->keptByNames());
            }
            $this->checkLinksOf($chunk);
        }
    }

    /**
     * The documents of a counterparty after an action on it (milestone 22, part A3; queued in SyncCounterpartyDocuments
     * when there are more than AT_ONCE): every document with a row of the counterparty now — of its target when it was
     * merged since, its rows went there — its automatic counterparties synchronized again from its stored identifiers
     * (a manual choice stays) and the checks of its links. In batches of 200, from the stored data only.
     */
    public function resyncCounterparty(int $counterpartyId): void
    {
        foreach (array_chunk($this->register->documentsOf($this->register->currentId($counterpartyId)), 200) as $chunk) {
            $this->syncParties($chunk);
            $this->checkLinksOf($chunk);
        }
    }

    /**
     * Ruční protistrana dokladu (milestone 22, parts A3 and A5), in one transaction: every counterparty of the document
     * replaced by those the person chose (Counterparties::choose(), its refusals a CounterpartyException), then the
     * checks of its links, which compare the identifiers of the chosen counterparties. The chosen counterparties.
     *
     * @param  list<int>  $counterpartyIds
     * @return list<int>
     */
    public function chooseCounterparties(Request $request, User $user, Document $document, array $counterpartyIds): array
    {
        return $this->chooseCounterpartiesWithResult($request, $user, $document, $counterpartyIds)->ids;
    }

    /**
     * chooseCounterparties() for the bulk change of documents (milestone 31, T3), in the same one transaction: the
     * extra audit context (batch_id, batch_undo_of) goes to Counterparties::chooseWithResult(), whose result (whether
     * the rows changed, the state before read under the lock, the event) comes back; the checks of the links run as
     * there.
     *
     * @param  list<int>  $counterpartyIds
     * @param  array<string, mixed>  $context  extra audit context
     */
    public function chooseCounterpartiesWithResult(Request $request, User $user, Document $document, array $counterpartyIds, array $context = []): CounterpartyChange
    {
        return DB::transaction(function () use ($request, $user, $document, $counterpartyIds, $context) {
            $change = $this->register->chooseWithResult($request, $user, $document, $counterpartyIds, $context);
            $this->checkLinksOf([$document->id]);

            return $change;
        }, 3);
    }

    /**
     * Vrátit automatiku (milestone 22, parts A3 and A5), in one transaction with the document locked: the manual choice
     * ends and Counterparties::restore() synchronizes the automatic counterparties of the document at once from the
     * counterparty it gives itself (its stored identifiers) with the counterparties of remembered names and the names
     * its fields propose (part A3b) — a synchronization of its own after it would change nothing — then the checks of its
     * links. The number of its automatic counterparties.
     */
    public function restoreCounterparties(Request $request, Document $document): int
    {
        return count($this->restoreCounterpartiesWithResult($request, $document)->ids);
    }

    /**
     * restoreCounterparties() for the bulk change of documents (milestone 31, T3), in the same one transaction with the
     * document locked: the extra audit context (batch_id, batch_undo_of) goes to Counterparties::restoreWithResult(),
     * whose result (whether a manual choice ended, the state before read under the lock, the automatic counterparties
     * after, the event) comes back; the checks of the links run as there.
     *
     * @param  array<string, mixed>  $context  extra audit context
     */
    public function restoreCounterpartiesWithResult(Request $request, Document $document, array $context = []): CounterpartyChange
    {
        return DB::transaction(function () use ($request, $document, $context) {
            DB::table('documents')->where('id', $document->id)->lockForUpdate()->value('id');
            $party = $this->counterparties([$document->id], $this->appSettings->ourIdentifiers())[$document->id] ?? null;
            $change = $this->register->restoreWithResult($request, $document, $party, $this->keptByNames(), $party === null ? [] : ($this->proposedNames([$document->id])[$document->id] ?? []), $context);
            $this->checkLinksOf([$document->id]);

            return $change;
        }, 3);
    }

    /**
     * Sloučení protistran (milestone 22, parts A3 and A6), in one transaction: Counterparties::merge(), then the
     * remembered names of the source point to the target (written here, P-26), then the checks of the links of the
     * documents with manual rows of the target, whose chosen identifiers changed; more than AT_ONCE go to the queue.
     *
     * @return array{queued: bool}
     */
    public function mergeCounterparties(Request $request, User $user, Counterparty $source, Counterparty $target): array
    {
        return DB::transaction(function () use ($request, $user, $source, $target) {
            $manual = $this->register->merge($request, $user, $source, $target);
            RememberedName::query()->where('counterparty_id', $source->id)->update(['counterparty_id' => $target->id]);

            return ['queued' => $this->recheck($target->id, $manual, [])];
        }, 3);
    }

    /**
     * Přidání identifikátoru protistraně (milestone 22, parts A3 and A6), in one transaction: Counterparties::addIdentifier(),
     * then the checks of the links of the documents with manual rows of the counterparty, whose chosen identifiers
     * changed; more than AT_ONCE go to the queue.
     *
     * @return array{queued: bool}
     */
    public function addCounterpartyIdentifier(Request $request, User $user, Counterparty $counterparty, string $kind, string $value): array
    {
        return DB::transaction(fn () => ['queued' => $this->recheck($counterparty->id, $this->register->addIdentifier($request, $user, $counterparty, $kind, $value), [])], 3);
    }

    /**
     * Odebrání identifikátoru protistrany (milestone 22, parts A3 and A6), in one transaction:
     * Counterparties::removeIdentifier(), then the automatic counterparties of its documents with automatic rows again
     * (the number removed gets a counterparty of its own) and the checks of the links of those documents and of the
     * documents with manual rows of the counterparty; more than AT_ONCE go to the queue.
     *
     * @return array{queued: bool}
     */
    public function removeCounterpartyIdentifier(Request $request, User $user, Counterparty $counterparty, int $identifierId): array
    {
        return DB::transaction(function () use ($request, $user, $counterparty, $identifierId) {
            $documents = $this->register->removeIdentifier($request, $user, $counterparty, $identifierId);

            return ['queued' => $this->recheck($counterparty->id, $documents['manual'], $documents['auto'])];
        }, 3);
    }

    /**
     * The documents an action on a counterparty changed (milestone 22, part A3): at most AT_ONCE of them at once — the
     * automatic counterparties of those in $sync again from their stored identifiers, then the checks of the links of
     * all of them — more in the queue (SyncCounterpartyDocuments for the counterparty, which takes every document with a
     * row of it then). Whether they were queued.
     *
     * @param  list<int>  $check
     * @param  list<int>  $sync
     */
    private function recheck(int $counterpartyId, array $check, array $sync): bool
    {
        $documents = array_values(array_unique([...$check, ...$sync]));
        if (count($documents) > self::AT_ONCE) {
            SyncCounterpartyDocuments::dispatch(SyncCounterpartyDocuments::COUNTERPARTY, $counterpartyId);

            return true;
        }
        foreach (array_chunk($sync, 200) as $chunk) {
            $this->syncParties($chunk);
        }
        if ($documents !== []) {
            $this->checkLinksOf($documents);
        }

        return false;
    }

    /**
     * The types that take part in linking: with Propojení settings, cited by another type (a link target) or with the
     * switch Protistrany on (milestone 22, part A3).
     *
     * @return list<int>
     */
    public function participatingTypes(): array
    {
        $ids = [...DocumentTypeLinking::query()->pluck('document_type_id')->all(), ...DocumentTypeLinkTarget::query()->pluck('target_type_id')->all(),
            ...DocumentType::query()->where('counterparties', true)->pluck('id')->all()];

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Linking applies to a document whose type has settings, that has numbers in the register, or that takes part in
     * an automatic link (which may have to go).
     */
    private function applies(Document $document): bool
    {
        return $this->settingsFor($document->document_type_id) !== null
            || DB::table('document_references')->where('document_id', $document->id)->exists()
            || DB::table('document_links')->whereNull('removed_at')->where('origin', '!=', DocumentLink::ORIGIN_MANUAL)
                ->where(fn (QueryBuilder $q) => $q->where('document_a_id', $document->id)->orWhere('document_b_id', $document->id))->exists();
    }

    private function hasLinks(int $documentId): bool
    {
        return DB::table('document_links')->whereNull('removed_at')->where(fn (QueryBuilder $q) => $q->where('document_a_id', $documentId)->orWhere('document_b_id', $documentId))->exists();
    }

    /**
     * A type takes part in linking when it has Propojení settings, another type cites it (a link target) or it has the
     * switch Protistrany on (milestone 22, part A3).
     */
    private function participates(int $typeId): bool
    {
        return $this->participating[$typeId] ??= $this->settingsFor($typeId) !== null || DocumentTypeLinkTarget::query()->where('target_type_id', $typeId)->exists()
            || DocumentType::query()->whereKey($typeId)->where('counterparties', true)->exists();
    }

    /**
     * @param  list<int>  $documentIds
     */
    private function stamp(array $documentIds): void
    {
        $now = Carbon::now();
        DB::table('documents')->whereIn('id', $documentIds)->update(['links_refreshed_at' => $now, 'identifiers_refreshed_at' => $now, 'counterparties_refreshed_at' => $now]);
    }

    /**
     * The automatic counterparties of the documents from their stored identifiers (milestone 22, part A3, never a text):
     * the counterparty each document gives itself (counterparties() without a manual choice; null while it is unknown —
     * Naše firma empty, a type taking part in no linking, identifiers not computed yet — keeps everything) handed to
     * Counterparties::sync() with the counterparties that have a remembered name and the names the documents propose
     * (proposedNames(), part A3b). The number of documents whose rows changed.
     *
     * @param  list<int>  $documentIds
     */
    private function syncParties(array $documentIds): int
    {
        $parties = $documentIds === [] ? [] : array_filter($this->counterparties($documentIds, $this->appSettings->ourIdentifiers()), fn (?array $party) => $party !== null);

        return $parties === [] ? 0 : $this->register->sync($parties, $this->keptByNames(), $this->proposedNames(array_keys($parties)));
    }

    /**
     * The names the documents propose for the counterparties of their own identifiers (milestone 22, part A3b, the
     * decision of the user of 2026-11-13): an identifier stored from a text field whose key is a name field key and an
     * identifier part (nameFieldOf(): supplier_ico, supplier_dic, supplier_vat_id → supplier; counterparty_ico →
     * counterparty) gets the value of that name field of the same document, when the field is a text field of the
     * document's type version and the identifier field still gives the stored identifier (stillGives()) — cleaned like
     * a name (cleanName()), at least two characters with a letter or a digit, otherwise none. In the order the
     * identifiers were stored. From the metadata only: never a text of an attachment, a name in a text or a remembered
     * name. Whether a counterparty takes the name decides Counterparties::sync().
     *
     * @param  list<int>  $documentIds
     * @return array<int, list<array{kind: string, value: string, name: string}>>
     */
    private function proposedNames(array $documentIds): array
    {
        $paired = [];
        $rows = $documentIds === [] ? collect() : DB::table('document_identifiers')->whereIn('document_id', $documentIds)->where('source', DocumentIdentifier::FROM_FIELD)
            ->whereNotNull('source_key')->orderBy('id')->get(['document_id', 'kind', 'value', 'source_key']);
        foreach ($rows as $row) {
            $key = self::nameFieldOf((string) $row->source_key);
            if ($key !== null) {
                $paired[] = ['document_id' => (int) $row->document_id, 'kind' => (string) $row->kind, 'value' => (string) $row->value, 'source_key' => (string) $row->source_key, 'key' => $key];
            }
        }
        if ($paired === []) {
            return [];
        }
        $documents = Document::query()->whereIn('id', array_values(array_unique(array_column($paired, 'document_id'))))->get(['id', 'document_type_id', 'type_version', 'metadata'])->keyBy('id');
        $fields = DocumentTypeField::query()->whereIn('document_type_id', $documents->pluck('document_type_id')->unique()->values()->all())->where('data_type', FieldType::Text->value)
            ->whereIn('key', array_values(array_unique([...array_column($paired, 'key'), ...array_column($paired, 'source_key')])))->get(['document_type_id', 'version', 'key', 'name'])
            ->mapWithKeys(fn (DocumentTypeField $field) => [$field->getAttribute('document_type_id').'|'.$field->version.'|'.$field->key => (string) $field->name])->all();

        $proposed = [];
        foreach ($paired as $pair) {
            $document = $documents->get($pair['document_id']);
            if (! $document instanceof Document || ! isset($fields[$document->document_type_id.'|'.$document->type_version.'|'.$pair['key']])
                || ! self::stillGives($document, $fields[$document->document_type_id.'|'.$document->type_version.'|'.$pair['source_key']] ?? null, $pair)) {
                continue;
            }
            $value = $document->metadata[$pair['key']] ?? null;
            $name = is_string($value) ? self::cleanName($value) : '';
            if (mb_strlen($name) >= 2 && preg_match('/[\p{L}\p{N}]/u', $name) === 1) {
                $proposed[$pair['document_id']][] = ['kind' => $pair['kind'], 'value' => $pair['value'], 'name' => $name];
            }
        }

        return $proposed;
    }

    /**
     * Whether the identifier field of the document (a text field of its type version, $name its name) still gives the
     * stored identifier (part A3b): an edit only queues the recomputation of the identifiers, so until it runs the
     * stored identifier may be older than the metadata, and the name of a new value never goes to the counterparty of
     * the old one.
     *
     * @param  array{kind: string, value: string, source_key: string}  $pair
     */
    private static function stillGives(Document $document, ?string $name, array $pair): bool
    {
        $value = $document->metadata[$pair['source_key']] ?? null;
        $found = $name !== null && is_string($value) ? CompanyIdentifiers::inField($pair['source_key'], $name, $value) : null;

        return $found !== null && $found['kind'] === $pair['kind'] && $found['value'] === $pair['value'];
    }

    /**
     * The key of the name field an identifier field belongs to (part A3b): the key without its identifier part — a
     * segment ico, ic, dic, vat, ein or abn, alone or followed by id, no or number (supplier_vat_id), or tax or company
     * followed by id, no or number (supplier_tax_id) — when something is left before it; otherwise null (ico, vat_id).
     */
    private static function nameFieldOf(string $key): ?string
    {
        return preg_match('/^([a-z0-9_]+?)_(?:(?:ico|ic|dic|vat|ein|abn)(?:_(?:id|no|number))?|(?:tax|company)_(?:id|no|number))$/', $key, $match) === 1 ? $match[1] : null;
    }

    /**
     * The counterparties with a remembered name (milestone 22, part A3): a synchronization never deletes them as orphans.
     *
     * @return list<int>
     */
    private function keptByNames(): array
    {
        return array_values(array_map('intval', RememberedName::query()->whereNotNull('counterparty_id')->distinct()->orderBy('counterparty_id')->pluck('counterparty_id')->all()));
    }

    /**
     * Rewrites the derived numbers of the document (the rows a module sent stay); the old and new own numbers, or null
     * when linking does not apply to it at all.
     *
     * @return list<string>|null
     */
    private function recomputeNumbers(Document $document): ?array
    {
        if (! $this->applies($document)) {
            return null;
        }
        $settings = $this->settingsFor($document->document_type_id);
        $before = $this->ownNumbers($document->id);
        $targets = $settings === null ? [] : array_values(array_map(fn (DocumentTypeLinkTarget $target) => $target->target_type_id, $settings->targets->all()));

        DB::transaction(function () use ($document, $settings, $targets) {
            $fresh = Document::query()->lockForUpdate()->find($document->id);
            if (! $fresh instanceof Document) {
                return;
            }
            $rows = $this->extractor->rows($fresh, $settings);
            $identifiers = $this->extractor->identifiers($fresh);
            DB::table('document_references')->where('document_id', $fresh->id)->where('source', '!=', DocumentReference::FROM_MODULE)->delete();
            $now = Carbon::now();
            DB::table('document_references')->insert(array_map(fn (array $row) => ['document_id' => $fresh->id, 'client_id' => null, 'created_at' => $now, ...$row], $rows));
            $own = array_column(array_filter($rows, fn (array $row) => $row['kind'] === DocumentReference::OWN), 'canonical');
            foreach (DB::table('document_references')->where('document_id', $fresh->id)->where('kind', DocumentReference::REFERENCE)->where('source', DocumentReference::FROM_MODULE)
                ->get(['id', 'type_id', 'number', 'canonical', 'suppressed']) as $row) {
                $suppressed = ! in_array((int) $row->type_id, $targets, true) || in_array($row->canonical, $own, true) || ReferenceExtractor::isIdentifier((string) $row->number, $identifiers);
                if ($suppressed !== (bool) $row->suppressed) {
                    DB::table('document_references')->where('id', $row->id)->update(['suppressed' => $suppressed]);
                }
            }
        }, 3);

        return array_values(array_unique([...$before, ...$this->ownNumbers($document->id)]));
    }

    /**
     * Rewrites the identifiers of a document whose type takes part in linking (milestone 19, part A3) — a branch of its
     * own, whether or not linking applies to the document's numbers — and removes those of a document whose type no
     * longer does. Rows that would come out the same stay untouched, so a recomputation without a change writes
     * nothing. Never the metadata (P-20). The identifiers count as computed at once, so the checks of the links in the
     * same recomputation (part A4) compare them. The approved remembered names (part B3) give theirs whenever the text
     * contains them, whatever Naše firma is.
     */
    private function recomputeIdentifiers(Document $document): void
    {
        $participates = $this->participates($document->document_type_id);
        if (! $participates && ! DB::table('document_identifiers')->where('document_id', $document->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($document, $participates) {
            $fresh = Document::query()->lockForUpdate()->find($document->id);
            if (! $fresh instanceof Document) {
                return;
            }
            $rows = $participates ? $this->extractor->identifierRows($fresh, $this->approvedNames()) : [];
            $stored = DB::table('document_identifiers')->where('document_id', $fresh->id)->orderBy('id')->get(['kind', 'value', 'source', 'source_key', 'document_file_id', 'remembered_name_id'])
                ->map(fn ($row) => ['kind' => (string) $row->kind, 'value' => (string) $row->value, 'source' => (string) $row->source, 'source_key' => $row->source_key === null ? null : (string) $row->source_key,
                    'document_file_id' => $row->document_file_id === null ? null : (int) $row->document_file_id, 'remembered_name_id' => $row->remembered_name_id === null ? null : (int) $row->remembered_name_id])->all();
            $now = Carbon::now();
            if ($stored !== $rows) {
                DB::table('document_identifiers')->where('document_id', $fresh->id)->delete();
                DB::table('document_identifiers')->insert(array_map(fn (array $row) => ['document_id' => $fresh->id, 'created_at' => $now, ...$row], $rows));
            }
            if ($participates) {
                DB::table('documents')->where('id', $fresh->id)->update(['identifiers_refreshed_at' => $now]);
            }
        }, 3);
    }

    /**
     * The other documents citing any of the numbers as numbers of the document's type, and those holding an active
     * automatic link that cites the document.
     *
     * @param  list<string>  $numbers
     * @return Collection<int, Document>
     */
    private function citing(Document $document, array $numbers): Collection
    {
        $ids = $numbers === [] ? [] : DB::table('document_references')->where('kind', DocumentReference::REFERENCE)->where('suppressed', false)->where('type_id', $document->document_type_id)
            ->whereIn('canonical', $numbers)->where('document_id', '!=', $document->id)->distinct()->pluck('document_id')->all();
        foreach (DB::table('document_links')->whereNull('removed_at')->where('origin', '!=', DocumentLink::ORIGIN_MANUAL)
            ->where(fn (QueryBuilder $q) => $q->where(fn (QueryBuilder $x) => $x->where('document_a_id', $document->id)->whereIn('direction', [DocumentLink::B_TO_A, DocumentLink::BOTH]))
                ->orWhere(fn (QueryBuilder $x) => $x->where('document_b_id', $document->id)->whereIn('direction', [DocumentLink::A_TO_B, DocumentLink::BOTH])))
            ->get(['document_a_id', 'document_b_id']) as $link) {
            $ids[] = (int) $link->document_a_id === $document->id ? $link->document_b_id : $link->document_a_id;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids === [] ? collect() : Document::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * Removes the numbers and identifiers read from the text of an attachment that was removed, and the hints that came
     * with it (in the same transaction as the removal, like the text itself, P-18); the links follow in the queued
     * refresh.
     */
    public function forgetFile(int $fileId): void
    {
        DB::table('document_references')->where('document_file_id', $fileId)->delete();
        DB::table('document_identifiers')->where('document_file_id', $fileId)->delete();
        DB::table('document_relation_hints')->where('document_file_id', $fileId)->delete();
    }

    /**
     * The counterparty of the document as the document itself gives it (milestone 19, part A3): its identifiers without
     * those of our company, each once, company identifiers first. Null while Naše firma is empty (the check is not done:
     * our own IČO would match everywhere), when its type takes part in no linking, or while its identifiers have not
     * been computed yet (unknown, never "none"). Nothing of another document.
     *
     * @return list<array{kind: string, value: string}>|null
     */
    public function counterparty(Document $document): ?array
    {
        return $this->counterparties([$document->id], $this->appSettings->ourIdentifiers())[$document->id] ?? null;
    }

    /**
     * The counterparties of documents, the one place they are built (the detail, the checks of links and Příchozí):
     * the stored identifiers of each document that counterpartyRows() keeps, each once, company identifiers first. Null
     * for a document while Naše firma is empty, when its type takes part in no linking or while its identifiers have
     * not been computed yet (unknown, never "none"). With $manual (the checks of links, milestone 22, part A3) a
     * document with counterparties chosen by hand (of a type with the switch Protistrany on) has their identifiers
     * instead of its own, those of our company left out the same way.
     *
     * @param  list<int>  $documentIds
     * @param  list<array{kind: string, value: string}>  $ours
     * @return array<int, list<array{kind: string, value: string}>|null>
     */
    private function counterparties(array $documentIds, array $ours, bool $manual = false): array
    {
        $parties = array_fill_keys($documentIds, null);
        if ($ours === [] || $documentIds === []) {
            return $parties;
        }
        $chosen = $manual ? $this->register->manualIdentifiers($documentIds) : [];
        foreach ($chosen as $id => $identifiers) {
            $parties[$id] = CompanyIdentifiers::without($identifiers, $ours);
        }
        $own = array_values(array_diff($documentIds, array_keys($chosen)));
        $computed = $own === [] ? [] : array_values(array_map(fn ($row) => (int) $row->id, DB::table('documents')->whereIn('id', $own)->whereNotNull('identifiers_refreshed_at')
            ->get(['id', 'document_type_id'])->filter(fn ($row) => $this->participates((int) $row->document_type_id))->all()));
        if ($computed === []) {
            return $parties;
        }

        $found = array_fill_keys($computed, []);
        foreach ($this->counterpartyRows($ours)->whereIn('i.document_id', $computed)->orderByRaw("FIELD(i.kind, 'company', 'vat')")->orderBy('i.id')->get(['i.document_id', 'i.kind', 'i.value']) as $row) {
            $found[(int) $row->document_id][$row->kind.'|'.$row->value] ??= ['kind' => (string) $row->kind, 'value' => (string) $row->value];
        }
        foreach ($found as $id => $identifiers) {
            $parties[$id] = array_values($identifiers);
        }

        return $parties;
    }

    /**
     * The stored identifiers that make up the counterparty of their document (document_identifiers as i), the rule of
     * counterparties() and of the candidates of hints: none of our company (CompanyIdentifiers::same), and those of a
     * remembered name (part B3) only for a document without another identifier that is not ours — a remembered name
     * never overrides an IČO or DIČ from a label, a field or the name of the document.
     *
     * @param  list<array{kind: string, value: string}>  $ours
     */
    private function counterpartyRows(array $ours): QueryBuilder
    {
        $notOurs = fn (QueryBuilder $query, string $table) => $query->whereNot(fn (QueryBuilder $q) => self::sharing($q, $ours, $table));

        return DB::table('document_identifiers as i')
            ->when($ours !== [], fn (QueryBuilder $q) => $notOurs($q, 'i'))
            ->where(fn (QueryBuilder $q) => $q->where('i.source', '!=', DocumentIdentifier::FROM_REMEMBERED)
                ->orWhereNotExists(fn (QueryBuilder $other) => $other->selectRaw('1')->from('document_identifiers as p')->whereColumn('p.document_id', 'i.document_id')
                    ->where('p.source', '!=', DocumentIdentifier::FROM_REMEMBERED)->when($ours !== [], fn (QueryBuilder $x) => $notOurs($x, 'p'))));
    }

    /**
     * The counterparty an incoming item gives in its text (Příchozí, nothing stored): the identifiers the reader finds
     * without our company or, when there is none, those of the approved remembered names the text contains — the rule
     * of counterpartyRows() for a text.
     *
     * @param  list<array{kind: string, value: string}>  $ours
     * @return list<array{kind: string, value: string}>
     */
    private function partyInText(string $text, array $ours): array
    {
        $party = CompanyIdentifiers::without(CompanyIdentifiers::inText($text), $ours);
        if ($party !== []) {
            return $party;
        }
        $names = $this->approvedNames();
        $found = [];
        foreach (CompanyIdentifiers::namesIn($text, array_map(fn (array $name) => $name['key'], $names)) as $id) {
            foreach ($names[$id]['identifiers'] as $identifier) {
                $found[$identifier['kind'].'|'.$identifier['value']] ??= $identifier;
            }
        }

        return CompanyIdentifiers::without(array_values($found), $ours);
    }

    /**
     * The approved remembered names for the reader (part B3), by id: the key they are found by and the identifiers they
     * give.
     *
     * @return array<int, array{key: string, identifiers: list<array{kind: string, value: string}>}>
     */
    private function approvedNames(): array
    {
        if ($this->approved === null) {
            $this->approved = [];
            foreach (RememberedName::query()->whereNotNull('approved_at')->orderBy('id')->get() as $name) {
                $this->approved[$name->id] = ['key' => $name->folded, 'identifiers' => $name->givenIdentifiers()];
            }
        }

        return $this->approved;
    }

    /**
     * The currencies of the filled amount fields of each document at its type version (milestone 19, part A4), from
     * the metadata only.
     *
     * @param  list<int>  $documentIds
     * @return array<int, list<string>>
     */
    private function currencies(array $documentIds): array
    {
        $documents = $documentIds === [] ? collect() : Document::query()->whereIn('id', $documentIds)->get(['id', 'document_type_id', 'type_version', 'metadata']);
        $amounts = $documents->isEmpty() ? collect() : DocumentTypeField::query()->whereIn('document_type_id', $documents->pluck('document_type_id')->unique()->values()->all())
            ->where('data_type', FieldType::Amount->value)->get(['document_type_id', 'version', 'key'])->groupBy(fn (DocumentTypeField $field) => $field->getAttribute('document_type_id').'|'.$field->version);

        $currencies = [];
        foreach ($documents as $document) {
            $found = [];
            foreach ($amounts->get($document->document_type_id.'|'.$document->type_version) ?? [] as $field) {
                $value = $document->metadata[$field->key] ?? null;
                if (is_array($value) && is_string($value['currency'] ?? null) && $value['currency'] !== '' && ($value['value'] ?? null) !== null) {
                    $found[] = mb_strtoupper($value['currency']);
                }
            }
            $currencies[$document->id] = array_values(array_unique($found));
        }

        return $currencies;
    }

    /**
     * The check of the counterparty (milestone 19, part A4): same when a comparable pair matches (CompanyIdentifiers),
     * different when both sides have a counterparty and a comparable pair exists but none matches, otherwise unknown;
     * with the counterparties of both sides, each sorted, when they differ.
     *
     * @param  list<array{kind: string, value: string}>|null  $a
     * @param  list<array{kind: string, value: string}>|null  $b
     * @return array{0: string, 1: array{a: list<array{kind: string, value: string}>, b: list<array{kind: string, value: string}>}|null}
     */
    private static function compareCounterparties(?array $a, ?array $b): array
    {
        $comparable = false;
        foreach ($a ?? [] as $mine) {
            foreach ($b ?? [] as $theirs) {
                if (CompanyIdentifiers::same($mine, $theirs)) {
                    return [DocumentLink::SAME, null];
                }
                $comparable = $comparable || CompanyIdentifiers::comparable($mine, $theirs);
            }
        }

        return $comparable ? [DocumentLink::DIFFERENT, ['a' => self::sortedIdentifiers($a ?? []), 'b' => self::sortedIdentifiers($b ?? [])]] : [DocumentLink::UNKNOWN, null];
    }

    /**
     * The comparable pairs (an identifier of side A and one of side B) of compared counterparties, none of them a match:
     * a kept link is marked again only for a pair the person did not keep, not when an identifier that compares with
     * nothing comes or goes, nor when Naše firma takes one away.
     *
     * @param  array{a: list<array{kind: string, value: string}>, b: list<array{kind: string, value: string}>}|null  $compared
     * @return list<string>
     */
    private static function conflicts(?array $compared): array
    {
        $pairs = [];
        foreach ($compared['a'] ?? [] as $mine) {
            foreach ($compared['b'] ?? [] as $theirs) {
                if (CompanyIdentifiers::comparable($mine, $theirs)) {
                    $pairs[] = $mine['kind'].'|'.$mine['value'].'|'.$theirs['kind'].'|'.$theirs['value'];
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<array{kind: string, value: string}>
     */
    private static function sortedIdentifiers(array $identifiers): array
    {
        usort($identifiers, fn (array $x, array $y) => [$x['kind'], $x['value']] <=> [$y['kind'], $y['value']]);

        return array_values(array_map(fn (array $identifier) => ['kind' => $identifier['kind'], 'value' => $identifier['value']], $identifiers));
    }

    /**
     * The check of the currency: unknown when either side has no amount with a currency, same when they share one,
     * otherwise different (information only).
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function compareCurrencies(array $a, array $b): string
    {
        return match (true) {
            $a === [] || $b === [] => DocumentLink::UNKNOWN,
            array_intersect($a, $b) !== [] => DocumentLink::SAME,
            default => DocumentLink::DIFFERENT,
        };
    }

    /**
     * Recomputes the checks of the links (milestone 19, part A4) from the stored identifiers and the metadata, never a
     * text: the counterparty only while Naše firma is filled in, the currency always. An automatic link whose
     * counterparty differs is marked for review unless a person kept every conflicting pair of identifiers (a new pair
     * marks it again); a manual link only gets the check. Rows that would come out the same stay untouched.
     *
     * @param  list<int>  $linkIds
     * @return array{checked: int, changed: int, review: int}
     */
    private function checkLinks(array $linkIds): array
    {
        $counts = ['checked' => 0, 'changed' => 0, 'review' => 0];
        $pairs = $linkIds === [] ? collect() : DB::table('document_links')->whereIn('id', $linkIds)->whereNull('removed_at')->get(['document_a_id', 'document_b_id']);
        if ($pairs->isEmpty()) {
            return $counts;
        }
        $documentIds = array_values(array_unique(array_map('intval', [...$pairs->pluck('document_a_id')->all(), ...$pairs->pluck('document_b_id')->all()])));
        $ours = $this->appSettings->ourIdentifiers();
        $parties = $this->counterparties($documentIds, $ours, true);
        $currencies = $this->currencies($documentIds);

        return DB::transaction(function () use ($linkIds, $ours, $parties, $currencies, $counts) {
            foreach (DocumentLink::query()->whereIn('id', $linkIds)->whereNull('removed_at')->orderBy('id')->lockForUpdate()->get() as $link) {
                [$check, $compared] = $ours === [] ? [null, null] : self::compareCounterparties($parties[$link->document_a_id] ?? null, $parties[$link->document_b_id] ?? null);
                $review = $check === DocumentLink::DIFFERENT && $link->isAutomatic() && array_diff(self::conflicts($compared), self::conflicts($link->counterparty_kept)) !== [];
                $link->forceFill([
                    'counterparty_check' => $check,
                    'counterparty_compared' => $compared,
                    'currency_check' => self::compareCurrencies($currencies[$link->document_a_id] ?? [], $currencies[$link->document_b_id] ?? []),
                    'counterparty_review_at' => $review ? ($link->counterparty_review_at ?? Carbon::now()) : null,
                ]);
                $counts['checked']++;
                $counts['review'] += $review ? 1 : 0;
                if ($link->isDirty()) {
                    $link->save();
                    $counts['changed']++;
                }
            }

            return $counts;
        }, 3);
    }

    /**
     * The checks of every active link of the documents (their ids, or a query of them).
     *
     * @param  list<int>|QueryBuilder  $documentIds
     */
    private function checkLinksOf(array|QueryBuilder $documentIds): void
    {
        $ids = DB::table('document_links')->whereNull('removed_at')->where(fn (QueryBuilder $q) => $q->whereIn('document_a_id', $documentIds)->orWhereIn('document_b_id', $documentIds))
            ->orderBy('id')->pluck('id')->all();
        foreach (array_chunk(array_map('intval', $ids), 200) as $chunk) {
            $this->checkLinks($chunk);
        }
    }

    /**
     * After Naše firma changed (milestone 19, part A4, a queued job): the checks of every active link again, from the
     * stored identifiers and the metadata only — the identifiers do not depend on Naše firma, so no text is read. One
     * audit event for the whole run, with counts only.
     */
    public function recomputeChecks(): int
    {
        $synced = 0;
        if ($this->appSettings->ourIdentifiers() !== []) {
            DB::table('documents')->select('id')->chunkById(200, function (Collection $rows) use (&$synced) {
                $synced += $this->syncParties(array_values(array_map(fn ($row) => (int) $row->id, $rows->all())));
            });
        }
        $counts = ['count' => 0, 'changed' => 0, 'review' => 0];
        DB::table('document_links')->whereNull('removed_at')->select('id')->chunkById(200, function (Collection $rows) use (&$counts) {
            $done = $this->checkLinks(array_values(array_map(fn ($row) => (int) $row->id, $rows->all())));
            $counts = ['count' => $counts['count'] + $done['checked'], 'changed' => $counts['changed'] + $done['changed'], 'review' => $counts['review'] + $done['review']];
        });
        $this->audit->recordSettings(null, AuditEventType::SettingsLinkChecksRecomputed, ['key' => AppSettings::OUR_COMPANY, ...$counts, 'counterparties' => $synced]);

        return $counts['count'];
    }

    /**
     * Whether the detail asks the administrator to fill in Naše firma: it is empty and the document's type takes part
     * in linking, so the counterparty check is not done.
     */
    public function ourCompanyMissing(User $user, Document $document): bool
    {
        return $user->isAdmin() && $this->participates($document->document_type_id) && $this->appSettings->ourIdentifiers() === [];
    }

    /**
     * Matches the numbers the document cites and keeps its automatic links in step with them.
     */
    public function resolve(Document $document): void
    {
        $groups = DocumentReference::query()->where('document_id', $document->id)->where('kind', DocumentReference::REFERENCE)->where('suppressed', false)
            ->orderByRaw("FIELD(source, 'field', 'text', 'name', 'module')")->orderBy('id')->get()
            ->groupBy(fn (DocumentReference $row) => $row->type_id.'|'.$row->canonical);

        $wanted = [];
        $ambiguous = [];
        foreach ($groups as $rows) {
            $first = $rows->first();
            if (! $first instanceof DocumentReference) {
                continue;
            }
            $candidates = $this->candidates($first->type_id, $first->canonical, $document->id);
            if (count($candidates) === 1) {
                $wanted[$candidates[0]] ??= $rows->first(fn (DocumentReference $row) => $row->source !== DocumentReference::FROM_MODULE) ?? $first;
            } else {
                foreach ($candidates as $candidate) {
                    $ambiguous[$candidate] = array_values(array_unique([...($ambiguous[$candidate] ?? []), ...$candidates]));
                }
            }
        }

        DB::transaction(function () use ($document, $wanted, $ambiguous) {
            $links = DocumentLink::query()->where(fn (Builder $q) => $q->where('document_a_id', $document->id)->orWhere('document_b_id', $document->id))
                ->lockForUpdate()->get()->keyBy(fn (DocumentLink $link) => $link->other($document->id));

            foreach ($wanted as $other => $reference) {
                $link = $links->get($other);
                if ($link === null) {
                    $this->createAutomatic($document, (int) $other, $reference);
                } elseif ($link->removed_at === null) {
                    if (! $link->cites($document->id)) {
                        $link->direction = $link->direction === null ? null : DocumentLink::BOTH;
                    }
                    if ($link->needs_review_at !== null && ! isset($ambiguous[$other]) && in_array($link->review_document_id, [null, $document->id], true)) {
                        $link->forceFill(['needs_review_at' => null, 'review_document_id' => null]);
                    }
                    $link->save();
                }
            }

            foreach ($links as $other => $link) {
                if ($link->removed_at !== null || ! $link->isAutomatic() || ! $link->cites($document->id) || isset($wanted[$other])) {
                    continue;
                }
                if (isset($ambiguous[$other])) {
                    $kept = $link->kept_candidates;
                    if ($link->needs_review_at === null && ($kept === null || array_diff($ambiguous[$other], $kept) !== [])) {
                        $link->forceFill(['needs_review_at' => Carbon::now(), 'review_document_id' => $document->id])->save();
                    }
                } elseif ($link->direction === DocumentLink::BOTH) {
                    $link->forceFill(['direction' => DocumentLink::directionFrom((int) $other, $document->id)])->save();
                } elseif ($link->confirmed_at === null) {
                    $this->deleteAutomatic($link);
                }
            }
        }, 3);
    }

    /**
     * A link added by a person; a link the person (or anybody) removed before is restored as theirs, with the new basis
     * (the previous one stays in the audit). The basis (milestone 19, part A5) is a cited number referenceBasis()
     * checked, or a suggestion with its quote taken from the stored suggestion, never from the request (cut to
     * DocumentLink::QUOTE_MAX characters); the origin stays manual either way. The checks of the link follow at once.
     *
     * @param  array{kind: string, number?: string, source?: string, source_key?: string|null, document_id?: int, quote?: string}|null  $basis
     */
    public function link(Request $request, User $user, Document $document, Document $other, ?array $basis = null): DocumentLink
    {
        [$a, $b] = DocumentLink::pair($document->id, $other->id);

        return DB::transaction(function () use ($request, $user, $document, $other, $a, $b, $basis) {
            $link = DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->lockForUpdate()->first();
            if ($link !== null && $link->removed_at === null) {
                return $link;
            }

            $values = ['origin' => DocumentLink::ORIGIN_MANUAL, 'direction' => null, 'number' => null, 'source' => null, 'source_key' => null, 'source_document_id' => null,
                'created_by' => $user->id, 'client_id' => null, 'removed_at' => null, 'removed_by' => null, 'needs_review_at' => null, 'review_document_id' => null,
                'kept_candidates' => null, 'confirmed_at' => null, 'confirmed_by' => null,
                'basis' => $basis['kind'] ?? null, 'basis_number' => $basis['number'] ?? null, 'basis_source' => $basis['source'] ?? null, 'basis_source_key' => $basis['source_key'] ?? null,
                'basis_document_id' => $basis['document_id'] ?? null, 'basis_quote' => isset($basis['quote']) ? mb_substr($basis['quote'], 0, DocumentLink::QUOTE_MAX) : null,
                'counterparty_check' => null, 'counterparty_compared' => null, 'counterparty_review_at' => null, 'counterparty_kept_by' => null, 'counterparty_kept_at' => null,
                'counterparty_kept' => null, 'currency_check' => null];
            $link = $link === null
                ? DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, ...$values])
                : tap($link->forceFill([...$values, 'created_at' => Carbon::now()]))->save();
            $this->checkLinks([$link->id]);

            $context = ['origin' => DocumentLink::ORIGIN_MANUAL, ...($basis === null ? [] : ['basis' => $basis['kind']]), ...(isset($basis['source']) ? ['source' => $basis['source']] : [])];
            $this->recordBothSides(AuditEventType::DocumentLinked, $document, $other, $context, $request);

            return $link->refresh();
        }, 3);
    }

    /**
     * The basis of a link a person adds at a cited number (milestone 19, part A5): a number one of the two documents
     * cites as a number of the other's type (not set aside) whose canonical form is an own number of the other; the
     * number as cited, where it was found and the citing document. Null when there is no such reference.
     *
     * @return array{kind: string, number: string, source: string, source_key: string|null, document_id: int}|null
     */
    public function referenceBasis(Document $document, Document $other, string $number): ?array
    {
        $canonical = ReferenceNumbers::canonical($number);
        foreach ([[$document, $other], [$other, $document]] as [$citing, $cited]) {
            $reference = DocumentReference::query()->where('document_id', $citing->id)->where('kind', DocumentReference::REFERENCE)->where('suppressed', false)
                ->where('type_id', $cited->document_type_id)->where('canonical', $canonical)->orderByRaw("FIELD(source, 'field', 'text', 'name', 'module')")->orderBy('id')->first();
            if ($reference instanceof DocumentReference && in_array($canonical, $this->ownNumbers($cited->id), true)) {
                return ['kind' => DocumentLink::BASIS_NUMBER, 'number' => $reference->number, 'source' => $reference->source, 'source_key' => $reference->source_key, 'document_id' => $citing->id];
            }
        }

        return null;
    }

    public function remove(Request $request, User $user, Document $document, Document $other): void
    {
        [$a, $b] = DocumentLink::pair($document->id, $other->id);

        DB::transaction(function () use ($request, $user, $document, $other, $a, $b) {
            $link = DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->whereNull('removed_at')->lockForUpdate()->firstOrFail();
            $link->forceFill(['removed_at' => Carbon::now(), 'removed_by' => $user->id, 'needs_review_at' => null, 'review_document_id' => null, 'counterparty_review_at' => null])->save();
            $this->recordBothSides(AuditEventType::DocumentUnlinked, $document, $other, ['origin' => $link->origin], $request);
        }, 3);
    }

    /**
     * Keeps a link marked for review (Ponechat) with the candidates it had; it is marked again only when another
     * candidate appears.
     */
    public function confirm(Request $request, User $user, Document $document, Document $other): void
    {
        [$a, $b] = DocumentLink::pair($document->id, $other->id);

        DB::transaction(function () use ($request, $user, $document, $other, $a, $b) {
            $link = DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->whereNull('removed_at')->whereNotNull('needs_review_at')->lockForUpdate()->firstOrFail();
            [$citing, $cited] = $this->reviewSides($link, $document, $other);
            $kept = [];
            foreach ($this->reviewNumbers($citing, $cited) as $canonical) {
                $candidates = $this->candidates($cited->document_type_id, $canonical, $citing->id);
                if (in_array($cited->id, $candidates, true)) {
                    $kept = [...$kept, ...$candidates];
                }
            }
            $link->forceFill(['needs_review_at' => null, 'review_document_id' => null, 'kept_candidates' => array_values(array_unique([...($link->kept_candidates ?? []), ...$kept])), 'confirmed_by' => $user->id, 'confirmed_at' => Carbon::now()])->save();
            $this->recordBothSides(AuditEventType::DocumentLinkKept, $document, $other, ['origin' => $link->origin], $request);
        }, 3);
    }

    /**
     * Keeps an automatic link despite another counterparty (Ponechat at k ověření (jiná protistrana), milestone 19,
     * part A4): who, when and the identifiers it compared, in columns of their own — never confirmed_at,
     * kept_candidates or needs_review_at, so the link still goes when its number does. A new conflict (a conflicting
     * pair of identifiers it did not keep) marks it again.
     */
    public function keepCounterparty(Request $request, User $user, Document $document, Document $other): void
    {
        [$a, $b] = DocumentLink::pair($document->id, $other->id);

        DB::transaction(function () use ($request, $user, $document, $other, $a, $b) {
            $link = DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->whereNull('removed_at')->whereNotNull('counterparty_review_at')->lockForUpdate()->firstOrFail();
            $link->forceFill(['counterparty_review_at' => null, 'counterparty_kept_by' => $user->id, 'counterparty_kept_at' => Carbon::now(), 'counterparty_kept' => $link->counterparty_compared])->save();
            $this->recordBothSides(AuditEventType::DocumentLinkConflictKept, $document, $other, ['origin' => $link->origin, 'check' => 'counterparty'], $request);
        }, 3);
    }

    /**
     * Whether the link waits for review because of another counterparty (k ověření (jiná protistrana)): its stored mark,
     * only while Naše firma is filled in — emptying it hides the stored checks at once, before the queued run.
     */
    public function counterpartyReview(DocumentLink $link): bool
    {
        return $link->counterpartyInConflict() && $this->appSettings->ourIdentifiers() !== [];
    }

    /**
     * Whether the user sees the link as marked for review: only who sees at least two documents with the number,
     * and after a Ponechat only when one of them is new (a hidden document never shows, not even through the mark).
     */
    public function needsReviewFor(User $user, DocumentLink $link, Document $document, Document $other): bool
    {
        if ($link->needs_review_at === null) {
            return false;
        }
        [$citing, $cited] = $this->reviewSides($link, $document, $other);
        foreach ($this->reviewNumbers($citing, $cited) as $canonical) {
            $visible = $this->visibleCandidates($user, $cited->document_type_id, $canonical, $citing->id);
            if (count($visible) >= 2 && in_array($cited->id, $visible, true) && ($link->kept_candidates === null || array_diff($visible, $link->kept_candidates) !== [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The citing and the cited document of the mark: the side that raised it, else the side the link came from.
     *
     * @return array{0: Document, 1: Document}
     */
    private function reviewSides(DocumentLink $link, Document $document, Document $other): array
    {
        $citing = $link->review_document_id ?? $link->source_document_id ?? ($link->cites($document->id) ? $document->id : $other->id);

        return $citing === $document->id ? [$document, $other] : [$other, $document];
    }

    /**
     * The numbers the citing document cites as numbers of the cited document's type.
     *
     * @return list<string>
     */
    private function reviewNumbers(Document $citing, Document $cited): array
    {
        return array_values(array_unique(array_map('strval', DB::table('document_references')->where('document_id', $citing->id)
            ->where('kind', DocumentReference::REFERENCE)->where('suppressed', false)->where('type_id', $cited->document_type_id)->pluck('canonical')->all())));
    }

    public function activeLink(Document $document, Document $other): ?DocumentLink
    {
        [$a, $b] = DocumentLink::pair($document->id, $other->id);

        return DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->whereNull('removed_at')->first();
    }

    /**
     * What the user sees of the document's links in its detail: the links whose other document the user may open,
     * and the cited numbers without a visible link (only of types the user's role allows; the candidates only among
     * documents the user may open, so a hidden document reads exactly like a missing one). The stored check of the
     * counterparty and its mark only while Naše firma is filled in.
     *
     * @return array{links: list<array<string, mixed>>, references: list<array<string, mixed>>}
     */
    public function relatedFor(User $user, Document $document): array
    {
        $links = $this->visibleLinks($user, $document)->get();
        $others = $this->documents($user, array_values($links->map(fn (DocumentLink $link) => $link->other($document->id))->all()));
        $own = $this->firstOwnNumbers(array_values($others->keys()->all()));
        $checked = $this->appSettings->ourIdentifiers() !== [];
        $chosen = $checked && $links->isNotEmpty() && array_key_exists($document->id, $this->register->manualIdentifiers([$document->id]));

        $rows = [];
        foreach ($links as $link) {
            $other = $others->get($link->other($document->id));
            if (! $other instanceof Document) {
                continue;
            }
            $citing = $link->cites($document->id);
            $source = $link->source_document_id === $other->id || ($link->source_document_id === null && ! $citing) ? $other : $document;
            $rows[] = [
                'document' => self::summary($other, $own[$other->id] ?? null),
                'direction' => $link->direction === null ? null : ($link->direction === DocumentLink::BOTH ? 'both' : ($citing ? 'cites' : 'cited_by')),
                'origin' => $link->origin,
                'number' => $link->number,
                'source' => $link->source,
                'source_label' => $this->sourceLabel($link->source, $link->source_key, $source),
                'module' => $link->client === null ? null : ($link->client->module?->displayName() ?? $link->client->name),
                'created_by' => $link->author === null ? null : ['id' => $link->author->id, 'name' => $link->author->name],
                'created_at' => $link->created_at?->toJSON(),
                'needs_review' => $this->needsReviewFor($user, $link, $document, $other),
                'basis' => $this->basis($link, $document, $other),
                'checks' => self::checks($checked ? $link->counterparty_check : null, $link->currency_check, $checked ? $link->counterparty_compared : null, $link->document_a_id === $document->id, $chosen),
                'counterparty_review' => $checked && $link->counterpartyInConflict(),
                'can_unlink' => $this->mayLink($user, $document, $other),
            ];
        }

        return ['links' => $rows, 'references' => $this->openReferences($user, $document)];
    }

    /**
     * How a link a person added came about (milestone 19, part A5): the number and where it was found, or the quote of
     * the suggestion; null for a link without a basis.
     *
     * @return array<string, mixed>|null
     */
    private function basis(DocumentLink $link, Document $document, Document $other): ?array
    {
        return match ($link->basis) {
            DocumentLink::BASIS_NUMBER => ['kind' => DocumentLink::BASIS_NUMBER, 'number' => $link->basis_number, 'source' => $link->basis_source,
                'source_label' => $this->sourceLabel($link->basis_source, $link->basis_source_key, $link->basis_document_id === $other->id ? $other : $document)],
            DocumentLink::BASIS_HINT => ['kind' => DocumentLink::BASIS_HINT, 'quote' => $link->basis_quote],
            default => null,
        };
    }

    /**
     * The checks seen from one side (milestone 19, part A4): the counterparty and the currency, and when the
     * counterparty differs the identifiers of this side and of the other one (who sees the link sees both documents).
     * When this side compared the counterparties chosen for it by hand (milestone 22, part A3), counterparty_source
     * manual: its identifiers are those of the chosen counterparties, not those the document gives.
     *
     * @param  array{a: list<array{kind: string, value: string}>, b: list<array{kind: string, value: string}>}|null  $compared
     * @return array{counterparty: string|null, currency: string|null, identifiers: array{document: list<array{kind: string, value: string}>, other: list<array{kind: string, value: string}>}|null, counterparty_source?: string}
     */
    private static function checks(?string $counterparty, ?string $currency, ?array $compared, bool $isA, bool $chosen = false): array
    {
        return [
            'counterparty' => $counterparty,
            'currency' => $currency,
            'identifiers' => $compared === null ? null : ['document' => $isA ? $compared['a'] : $compared['b'], 'other' => $isA ? $compared['b'] : $compared['a']],
            ...($chosen ? ['counterparty_source' => DocumentCounterparty::MANUAL] : []),
        ];
    }

    /**
     * What filing an incoming item as the type would link (Příchozí, informative): the numbers its text cites by the
     * type's settings and their documents among those the filing user finds in lists. link = exactly one document in
     * the whole archive and the user sees it; single = one the user sees, not linked automatically; ambiguous = two
     * or more the user sees; not_found = none the user sees. The numbers active modules found (checked, for the
     * target types of the type) count too, after those of the rules. Each candidate carries the check of the
     * counterparty (milestone 19, part A4) between the identifiers the reader finds in the item's text and the
     * candidate's counterparty; the currency of the item is unknown before filing. Nothing is stored.
     *
     * @param  list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>  $moduleRows
     * @return list<array<string, mixed>>
     */
    public function preview(User $user, ?string $text, DocumentType $type, array $moduleRows = []): array
    {
        $settings = $this->settingsFor($type->id);
        if ($settings === null || $text === null || $text === '') {
            return [];
        }

        $allowed = $user->isAdmin() ? null : $user->role->typeIds();
        $ours = $this->appSettings->ourIdentifiers();
        $party = $ours === [] ? null : $this->partyInText($text, $ours);
        $own = $this->extractor->ownInText($text, $settings);
        $fromModules = array_values(array_filter($moduleRows, fn (array $row) => ! in_array($row['canonical'], $own, true)));
        $groups = collect([...$this->extractor->cited($text, $settings), ...$fromModules])
            ->filter(fn (array $row) => $allowed === null || in_array($row['type_id'], $allowed, true))
            ->groupBy(fn (array $row) => $row['type_id'].'|'.$row['canonical']);
        $types = DocumentType::query()->whereIn('id', $groups->map(fn ($rows) => $rows->first()['type_id'] ?? 0)->unique()->values()->all())->get(['id', 'name', 'color', 'icon'])->keyBy('id');

        $preview = [];
        foreach ($groups as $rows) {
            $first = $rows->first();
            $target = $first === null ? null : $types->get($first['type_id']);
            if ($first === null || ! $target instanceof DocumentType) {
                continue;
            }
            $all = $this->candidates($first['type_id'], $first['canonical'], 0);
            $visible = $this->listedCandidates($user, $first['type_id'], $first['canonical']);
            $shown = $visible === [] ? collect() : $this->access->listedFor(Document::query(), $user)->whereIn('id', $visible)->with('type:id,name,code,color,icon')->get(['id', 'name', 'status', 'document_type_id', 'created_by']);
            $own = $this->firstOwnNumbers(array_values($shown->pluck('id')->map(fn ($id) => (int) $id)->all()));
            $parties = $this->counterparties(array_values($shown->pluck('id')->map(fn ($id) => (int) $id)->all()), $ours);
            $preview[] = [
                'document_type' => ['id' => $target->id, 'name' => $target->name, 'color' => $target->color, 'icon' => $target->icon],
                'number' => $first['number'],
                'source' => $first['source'],
                'source_label' => $first['source_key'],
                'state' => match (true) {
                    $visible === [] => 'not_found',
                    count($all) === 1 && count($visible) === 1 => 'link',
                    count($visible) === 1 => 'single',
                    default => 'ambiguous',
                },
                'candidates' => $shown->values()->map(function (Document $candidate) use ($own, $ours, $party, $parties) {
                    [$check, $compared] = $ours === [] ? [null, null] : self::compareCounterparties($party, $parties[$candidate->id] ?? null);

                    return [...self::summary($candidate, $own[$candidate->id] ?? null), 'checks' => self::checks($check, DocumentLink::UNKNOWN, $compared, true)];
                })->all(),
            ];
        }

        return $preview;
    }

    /**
     * Copies the checked mentions of other documents without a number (milestone 19, part B2) of active modules (in the
     * order of their activation, each mention once) for the target types of the chosen type to the document, in the
     * transaction of the filing and before the suggestions are deleted; the rest is dropped. A hint never links.
     *
     * @return array{relation_hints: int, relation_hints_dropped: int}
     */
    public function copyHints(InboxItem $item, DocumentFile $file, int $typeId): array
    {
        $targets = array_values(array_map('intval', DocumentTypeLinkTarget::query()->where('document_type_id', $typeId)->pluck('target_type_id')->all()));
        $rows = [];
        $all = 0;
        $now = Carbon::now();

        foreach (ExternalSuggestionProvider::stored($item) as $suggestion) {
            foreach ($suggestion->relations ?? [] as $relation) {
                $all++;
                $key = $relation['type_id'].'|'.mb_strtolower($relation['quote']);
                if (! in_array($relation['type_id'], $targets, true) || isset($rows[$key])) {
                    continue;
                }
                $rows[$key] = ['document_id' => $file->document_id, 'type_id' => $relation['type_id'], 'quote' => $relation['quote'], 'dates' => (string) json_encode(array_values($relation['dates'])),
                    'document_file_id' => $file->id, 'client_id' => $suggestion->api_client_id, 'created_at' => $now];
            }
        }
        if ($rows !== []) {
            DB::table('document_relation_hints')->insert(array_values($rows));
        }

        return ['relation_hints' => count($rows), 'relation_hints_dropped' => $all - count($rows)];
    }

    /**
     * After a module was deactivated: its hints go; the links people accepted from them stay.
     */
    public function forgetHintsOfModule(int $moduleId): void
    {
        DB::table('document_relation_hints')->whereIn('client_id', DB::table('api_clients')->select('id')->where('module_id', $moduleId))->delete();
    }

    /**
     * The hints of the document the user sees in its detail (milestone 19, part B2): of a client that is not revoked, of
     * a module whose suggestions count (as ExternalSuggestionProvider::stored), of a type the user's role allows. Each
     * with the candidates the user may open, computed now, best first; not_found (one neutral sentence) when there is
     * none — a hidden document reads exactly like a missing one. A hint is left out when the document has an active link
     * with one of its candidates or every candidate was rejected (Není to ono); counterparty_unknown when the candidates
     * were looked for without a counterparty of the document. At most RelationHints::SHOWN candidates (more: others).
     *
     * @return list<array<string, mixed>>
     */
    public function hintsFor(User $user, Document $document): array
    {
        $hints = $this->shownHints($user, $document);
        if ($hints->isEmpty()) {
            return [];
        }
        $party = $this->counterparty($document);
        $types = DocumentType::query()->whereIn('id', $hints->pluck('type_id')->unique()->values()->all())->get(['id', 'name', 'color', 'icon'])->keyBy('id');

        $rows = [];
        foreach ($hints as $hint) {
            $type = $types->get($hint->type_id);
            $open = $this->hintCandidates($user, $hint->type_id, $hint->dates, $hint->quote, $party, $document);
            if (! $type instanceof DocumentType || $open === null) {
                continue;
            }
            $shown = array_slice($open, 0, RelationHints::SHOWN, true);
            $documents = $this->documents($user, array_keys($shown));
            $own = $this->firstOwnNumbers(array_keys($shown));
            $rows[] = [
                'id' => $hint->id,
                'document_type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon],
                'quote' => $hint->quote,
                'module' => $hint->client->module?->displayName() ?? $hint->client->name,
                'counterparty_unknown' => $party === null || $party === [],
                'state' => $open === [] ? 'not_found' : 'candidates',
                'candidates' => array_values(array_filter(array_map(fn (int $id) => ($candidate = $documents->get($id)) instanceof Document
                    ? [...self::summary($candidate, $own[$id] ?? null), 'date' => $shown[$id]['date'], 'can_link' => $this->mayLink($user, $document, $candidate)] : null, array_keys($shown)))),
                'more' => count($open) > RelationHints::SHOWN,
            ];
        }

        return $rows;
    }

    /**
     * A hint of the document the detail shows the user (hintsFor), or null — a hint of another document, of a revoked
     * client or of a type the role does not allow answers like a missing one.
     */
    public function shownHint(User $user, Document $document, int $hintId): ?DocumentRelationHint
    {
        return $this->shownHints($user, $document, $hintId)->first();
    }

    /**
     * Whether the document is a candidate the detail offers the user at the hint now (recomputed, never taken from a
     * request): one of its candidates, not rejected, while the hint is not settled.
     */
    public function isHintCandidate(User $user, Document $document, DocumentRelationHint $hint, Document $candidate): bool
    {
        return array_key_exists($candidate->id, $this->hintCandidates($user, $hint->type_id, $hint->dates, $hint->quote, $this->counterparty($document), $document) ?? []);
    }

    /**
     * Propojit at a hint (milestone 19, part B2): a link the person adds, with the basis hint and the quote of the stored
     * hint (never of the request).
     */
    public function linkFromHint(Request $request, User $user, Document $document, Document $candidate, DocumentRelationHint $hint): DocumentLink
    {
        return $this->link($request, $user, $document, $candidate, ['kind' => DocumentLink::BASIS_HINT, 'quote' => $hint->quote]);
    }

    /**
     * Není to ono at a hint (milestone 19, part B2): the candidate is never offered for the document again, whatever hint
     * would offer it. Audited with ids only, never the quote.
     */
    public function rejectHintCandidate(Request $request, User $user, Document $document, Document $candidate, DocumentRelationHint $hint): void
    {
        DB::transaction(function () use ($request, $user, $document, $candidate, $hint) {
            DB::table('document_hint_rejections')->insertOrIgnore(['document_id' => $document->id, 'candidate_id' => $candidate->id, 'rejected_by' => $user->id, 'created_at' => Carbon::now()]);
            $this->audit->record($request, AuditEventType::DocumentHintRejected, $document, ['related_document_id' => $candidate->id, 'hint_id' => $hint->id]);
        }, 3);
    }

    /**
     * Zapamatovat jméno protistrany (milestone 19, part B3), offered in the answer of Propojit only and only to the person
     * who added the active link of the two documents: while Naše firma is filled in, the document has no counterparty
     * (its identifiers computed, none but ours) and the other one has the counterparty of one company (at most one IČO
     * and one DIČ, the same company when they compare). The other document and the identifiers to remember with the
     * name, never ours; null otherwise. Nothing is stored for the offer.
     *
     * @return array{document_id: int, identifiers: list<array{kind: string, value: string}>}|null
     */
    public function rememberOffer(User $user, Document $document, Document $other): ?array
    {
        $ours = $this->appSettings->ourIdentifiers();
        if (! $this->linkAddedBy($user, $document, $other) || $ours === []) {
            return null;
        }
        $parties = $this->counterparties([$document->id, $other->id], $ours);
        $given = $parties[$other->id] ?? null;

        return $parties[$document->id] === [] && $given !== null && self::oneCompany($given) ? ['document_id' => $other->id, 'identifiers' => $given] : null;
    }

    /**
     * Whether the two documents have an active link the user added by hand (the offer of part B3 is only theirs).
     */
    public function linkAddedBy(User $user, Document $document, Document $other): bool
    {
        $link = $this->activeLink($document, $other);

        return $link !== null && $link->origin === DocumentLink::ORIGIN_MANUAL && $link->created_by === $user->id;
    }

    /**
     * Identifiers of one company: one or two, at most one of each kind, matching when they can be compared.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     */
    private static function oneCompany(array $identifiers): bool
    {
        $kinds = array_column($identifiers, 'kind');
        if ($identifiers === [] || count($kinds) !== count(array_unique($kinds))) {
            return false;
        }

        return ! isset($identifiers[1]) || ! CompanyIdentifiers::comparable($identifiers[0], $identifiers[1]) || CompanyIdentifiers::same($identifiers[0], $identifiers[1]);
    }

    /**
     * A name as it is remembered: tags, control, zero-width and bidi characters out, whitespace collapsed, cut to
     * RememberedName::MAX characters.
     */
    public static function cleanName(string $name): string
    {
        return trim(mb_substr(RelationHints::clean($name), 0, RememberedName::MAX));
    }

    /**
     * What keeps a name from being remembered (part B3), or null: short (fewer than two words and MIN_NAME characters,
     * or no word the full text indexes, so the documents with it could not be found), not in the text of the document it
     * is proposed at (whole words, folded), or remembered or proposed already.
     */
    public function nameProblem(string $name, ?Document $document): ?string
    {
        $clean = self::cleanName($name);

        return match (true) {
            ! CompanyIdentifiers::nameLongEnough($clean) || SearchQuery::parse(str_replace('"', ' ', $clean), DocumentSearch::minTokenSize())->isEmpty() => 'short',
            $document !== null && ! $this->extractor->nameInText($document, $clean) => 'not_in_text',
            RememberedName::query()->where('folded', CompanyIdentifiers::nameKey($clean))->exists() => 'taken',
            default => null,
        };
    }

    /**
     * Whether the name gives an identifier of Naše firma as it is now (an approval is refused then).
     */
    public function nameIsOurs(RememberedName $name): bool
    {
        return CompanyIdentifiers::without($name->givenIdentifiers(), $this->appSettings->ourIdentifiers()) !== $name->givenIdentifiers();
    }

    /**
     * Proposes a remembered name at the offer of rememberOffer() (the caller checked the name with nameProblem()): it
     * waits for an administrator and gives nothing until then. Null when the same name was remembered meanwhile. A
     * settings event with the id only, never the name or the identifiers.
     *
     * @param  array{document_id: int, identifiers: list<array{kind: string, value: string}>}  $offer
     */
    public function proposeName(Request $request, User $user, Document $document, array $offer, string $name): ?RememberedName
    {
        return DB::transaction(function () use ($request, $user, $document, $offer, $name) {
            $remembered = $this->storeName($name, $offer['identifiers'], ['document_id' => $document->id, 'source_document_id' => $offer['document_id'], 'proposed_by' => $user->id]);
            if ($remembered !== null) {
                $this->audit->recordSettings($request, AuditEventType::SettingsRememberedNameProposed, ['key' => self::REMEMBERED_NAMES, 'remembered_name_id' => $remembered->id]);
            }

            return $remembered;
        }, 3);
    }

    /**
     * A remembered name an administrator creates (approved at once), with the IČO and DIČ normalized by the request;
     * the documents whose text contains it are recomputed in the queue. Null when the name is remembered already.
     */
    public function createName(Request $request, User $admin, string $name, ?string $ico, ?string $dic): ?RememberedName
    {
        $identifiers = array_values(array_filter([$ico === null ? null : ['kind' => CompanyIdentifiers::COMPANY, 'value' => $ico], $dic === null ? null : ['kind' => CompanyIdentifiers::VAT, 'value' => $dic]]));

        return DB::transaction(function () use ($request, $admin, $name, $identifiers) {
            $remembered = $this->storeName($name, $identifiers, ['proposed_by' => $admin->id, 'approved_by' => $admin->id, 'approved_at' => Carbon::now()]);
            if ($remembered !== null) {
                $this->counterpartyOfName($remembered);
                $count = $this->recomputeNaming($remembered->name);
                $this->audit->recordSettings($request, AuditEventType::SettingsRememberedNameCreated, ['key' => self::REMEMBERED_NAMES, 'remembered_name_id' => $remembered->id, 'count' => $count]);
                $this->approved = null;
            }

            return $remembered;
        }, 3);
    }

    /**
     * Approves a proposed name: from now on the reader gives every document whose text contains it its identifiers;
     * only the documents whose text contains the name (a phrase in the full text) are recomputed, in the queue through
     * refreshMany. The count of them in the audit, never the name.
     */
    public function approveName(Request $request, User $admin, RememberedName $name): void
    {
        DB::transaction(function () use ($request, $admin, $name) {
            $locked = RememberedName::query()->lockForUpdate()->findOrFail($name->id);
            if ($locked->approved_at !== null) {
                return;
            }
            $locked->forceFill(['approved_by' => $admin->id, 'approved_at' => Carbon::now()])->save();
            $this->counterpartyOfName($locked);
            $count = $this->recomputeNaming($locked->name);
            $this->audit->recordSettings($request, AuditEventType::SettingsRememberedNameApproved, ['key' => self::REMEMBERED_NAMES, 'remembered_name_id' => $locked->id, 'count' => $count]);
        }, 3);
        $this->approved = null;
    }

    /**
     * Deletes a remembered name, proposed or approved: the identifiers it gave go with it at once, and the documents
     * whose text contains it (or that had them) are recomputed in the queue (the checks of their links).
     */
    public function deleteName(Request $request, User $admin, RememberedName $name): void
    {
        DB::transaction(function () use ($request, $name) {
            $locked = RememberedName::query()->lockForUpdate()->findOrFail($name->id);
            $had = array_values(array_map('intval', DB::table('document_identifiers')->where('remembered_name_id', $locked->id)->distinct()->pluck('document_id')->all()));
            $count = $locked->approved_at === null ? 0 : $this->recomputeNaming($locked->name, $had);
            $locked->delete();
            $this->audit->recordSettings($request, AuditEventType::SettingsRememberedNameDeleted, ['key' => self::REMEMBERED_NAMES, 'remembered_name_id' => $locked->id, 'count' => $count]);
        }, 3);
        $this->approved = null;
    }

    /**
     * A remembered name by its id (administration), or null.
     */
    public function rememberedName(int $id): ?RememberedName
    {
        return RememberedName::query()->find($id);
    }

    /**
     * The remembered names for the administrator, the proposed ones first: who proposed them at which document, the
     * identifiers, who approved them, and the documents they concern — for an approved name those that take their
     * counterparty from it (counterpartyRows(): never a document with an identifier of its own), for a proposed one
     * those whose text contains it (what an approval would recompute).
     *
     * @return list<array<string, mixed>>
     */
    public function rememberedNames(): array
    {
        $names = RememberedName::query()->with(['proposer:id,name', 'approver:id,name'])->orderByRaw('approved_at IS NOT NULL')->orderByDesc('id')->get();
        $documents = Document::query()->whereIn('id', $names->flatMap(fn (RememberedName $name) => [$name->document_id, $name->source_document_id])->filter()->unique()->values()->all())->pluck('name', 'id');
        $applied = $this->counterpartyRows($this->appSettings->ourIdentifiers())->where('i.source', DocumentIdentifier::FROM_REMEMBERED)->whereIn('i.remembered_name_id', $names->pluck('id')->all())
            ->groupBy('i.remembered_name_id')->selectRaw('i.remembered_name_id, COUNT(DISTINCT i.document_id) AS documents')->pluck('documents', 'remembered_name_id');
        $person = fn (?User $user) => $user === null ? null : ['id' => $user->id, 'name' => $user->name];
        $document = fn (?int $id) => $id === null || ! $documents->has($id) ? null : ['id' => $id, 'name' => (string) $documents[$id]];

        return array_values($names->map(fn (RememberedName $name) => [
            'id' => $name->id,
            'name' => $name->name,
            'identifiers' => $name->givenIdentifiers(),
            'counterparty_id' => $name->counterparty_id,
            'approved' => $name->approved_at !== null,
            'proposed_by' => $person($name->proposer),
            'created_at' => $name->created_at?->toJSON(),
            'approved_by' => $person($name->approver),
            'approved_at' => $name->approved_at?->toJSON(),
            'document' => $document($name->document_id),
            'source_document' => $document($name->source_document_id),
            'documents' => $name->approved_at === null ? count($this->documentsNaming($name->name)) : (int) ($applied[$name->id] ?? 0),
        ])->all());
    }

    /**
     * The other names of a counterparty for its page (milestone 22, part A6): the approved remembered names that point
     * to it, oldest first. Names only, never identifiers.
     *
     * @return list<array{id: int, name: string}>
     */
    public function otherNames(int $counterpartyId): array
    {
        return array_values(array_map(fn (RememberedName $name) => ['id' => $name->id, 'name' => $name->name],
            RememberedName::query()->where('counterparty_id', $counterpartyId)->whereNotNull('approved_at')->orderBy('id')->get(['id', 'name'])->all()));
    }

    /**
     * The counterparty of an approved remembered name (milestone 22, part A3), written to the name here (P-26): the one
     * Counterparties::forName() finds by the identifiers of the name, or a new one without a name. Never for a name that
     * gives an identifier of Naše firma as it is now (our company is never a counterparty) or no valid identifier.
     */
    private function counterpartyOfName(RememberedName $name): void
    {
        $identifiers = array_values(array_filter($name->givenIdentifiers(), fn (array $identifier) => CompanyIdentifiers::normalize($identifier['kind'], $identifier['value']) !== null));
        if ($identifiers === [] || $this->nameIsOurs($name)) {
            return;
        }
        $name->forceFill(['counterparty_id' => $this->register->forName($identifiers)])->save();
    }

    /**
     * The end of refreshMany (milestone 22, part A3): every approved remembered name without a counterparty gets one
     * (counterpartyOfName()), such as a name approved before the update to 0.22.
     */
    private function counterpartiesOfNames(): void
    {
        foreach (RememberedName::query()->whereNotNull('approved_at')->whereNull('counterparty_id')->orderBy('id')->get() as $name) {
            DB::transaction(fn () => $this->counterpartyOfName($name), 3);
        }
    }

    /**
     * A new remembered name, or null when the folded name is there already (also when two people remember it at once).
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @param  array<string, mixed>  $attributes
     */
    private function storeName(string $name, array $identifiers, array $attributes): ?RememberedName
    {
        $clean = self::cleanName($name);
        $values = ['ico' => null, 'dic' => null];
        foreach ($identifiers as $identifier) {
            $values[$identifier['kind'] === CompanyIdentifiers::COMPANY ? 'ico' : 'dic'] = $identifier['value'];
        }
        $remembered = RememberedName::query()->createOrFirst(['folded' => CompanyIdentifiers::nameKey($clean)], ['name' => $clean, ...$values, ...$attributes]);

        return $remembered->wasRecentlyCreated ? $remembered : null;
    }

    /**
     * Queues the recomputation of the documents whose text contains the name (a phrase in the full text, every document
     * of the system) and of the other documents given, through refreshMany; their number.
     *
     * @param  list<int>  $also
     */
    private function recomputeNaming(string $name, array $also = []): int
    {
        $ids = array_values(array_unique([...$this->documentsNaming($name), ...$also]));
        sort($ids);
        if ($ids !== []) {
            RecomputeRememberedName::dispatch($ids);
        }

        return count($ids);
    }

    /**
     * The documents whose name, metadata, attachment texts or summary contain the name as a phrase in the full text
     * (more than the reader looks at, never fewer).
     *
     * @return list<int>
     */
    private function documentsNaming(string $name): array
    {
        $query = SearchQuery::parse('"'.str_replace('"', ' ', $name).'"', DocumentSearch::minTokenSize());

        return $query->isEmpty() ? [] : array_values(array_map('intval', $this->search->withEveryWord(null, $query, new SearchFilters)->pluck('document_id')->all()));
    }

    /**
     * What Příchozí shows of the mentions active modules found (milestone 19, part B2, informative): for each mention of
     * a type the role allows, the candidates the filing user finds in lists, looked for with the counterparty the reader
     * finds in the text of the item. Nothing is stored.
     *
     * @param  list<array{type_id: int, quote: string, dates: list<string>}>  $relations
     * @return list<array<string, mixed>>
     */
    public function hintsPreview(User $user, ?string $text, array $relations): array
    {
        $allowed = $user->isAdmin() ? null : $user->role->typeIds();
        $relations = array_values(array_filter($relations, fn (array $relation) => $allowed === null || in_array($relation['type_id'], $allowed, true)));
        if ($relations === []) {
            return [];
        }
        $ours = $this->appSettings->ourIdentifiers();
        $party = $ours === [] || $text === null ? null : $this->partyInText($text, $ours);
        $types = DocumentType::query()->whereIn('id', array_values(array_unique(array_column($relations, 'type_id'))))->get(['id', 'name', 'color', 'icon'])->keyBy('id');

        $rows = [];
        foreach ($relations as $relation) {
            $type = $types->get($relation['type_id']);
            if (! $type instanceof DocumentType) {
                continue;
            }
            $found = $this->hintCandidates($user, $type->id, $relation['dates'], $relation['quote'], $party, null) ?? [];
            $shown = array_slice($found, 0, RelationHints::SHOWN, true);
            $documents = $shown === [] ? collect() : $this->access->listedFor(Document::query(), $user)->whereIn('documents.id', array_keys($shown))
                ->with('type:id,name,code,color,icon')->get(['id', 'name', 'status', 'document_type_id', 'created_by'])->keyBy('id');
            $own = $this->firstOwnNumbers(array_keys($shown));
            $rows[] = [
                'document_type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon],
                'quote' => $relation['quote'],
                'counterparty_unknown' => $party === null || $party === [],
                'state' => $found === [] ? 'not_found' : 'candidates',
                'candidates' => array_values(array_filter(array_map(fn (int $id) => ($candidate = $documents->get($id)) instanceof Document
                    ? [...self::summary($candidate, $own[$id] ?? null), 'date' => $shown[$id]['date']] : null, array_keys($shown)))),
                'more' => count($found) > RelationHints::SHOWN,
            ];
        }

        return $rows;
    }

    /**
     * @return Collection<int, DocumentRelationHint>
     */
    private function shownHints(User $user, Document $document, ?int $hintId = null): Collection
    {
        $types = $user->isAdmin() ? null : $user->role->typeIds();

        return DocumentRelationHint::query()->with('client.module:id,name,manifest')
            ->join('api_clients as c', 'c.id', '=', 'document_relation_hints.client_id')
            ->join('modules as m', 'm.id', '=', 'c.module_id')
            ->whereNull('c.revoked_at')
            ->whereIn('m.status', array_map(fn (ModuleStatus $status) => $status->value, ExternalSuggestionProvider::MODULE_STATES))
            ->where('document_relation_hints.document_id', $document->id)
            ->when($types !== null, fn (Builder $q) => $q->whereIn('document_relation_hints.type_id', $types ?? []))
            ->when($hintId !== null, fn (Builder $q) => $q->where('document_relation_hints.id', $hintId))
            ->orderBy('m.activated_at')->orderBy('m.id')->orderBy('document_relation_hints.id')
            ->select('document_relation_hints.*')->get();
    }

    /**
     * The candidates of a mention for the user, best first (milestone 19, part B2): documents of the type the user may
     * open (the detail of $document) or finds in lists (Příchozí, without a document), never the document itself; with
     * the document, null when the mention is settled for the user — the document has an active link with one of them or
     * every one was rejected (both over all of them, before anything is cut) — and otherwise those not rejected; an
     * empty list when there is none. Which ones: hintQuery. Order: the number of matching subject words, newer first
     * (each one has a date of the mention when it has one); at most HINT_CANDIDATES, cut after the order.
     *
     * @param  list<string>  $dates
     * @param  list<array{kind: string, value: string}>|null  $party
     * @return array<int, array{date: string|null}>|null
     */
    private function hintCandidates(User $user, int $typeId, array $dates, string $quote, ?array $party, ?Document $document): ?array
    {
        $subject = SearchQuery::parse(implode(' ', $this->hints->subjectWords($quote)), DocumentSearch::minTokenSize());
        $query = $this->hintQuery($user, $typeId, $dates, $subject, $party, $document);
        if ($query === null || $query->doesntExist()) {
            return [];
        }
        if ($document !== null) {
            $ids = fn () => (clone $query)->select('documents.id');
            $linked = DB::table('document_links')->whereNull('removed_at')
                ->where(fn (QueryBuilder $q) => $q->where(fn (QueryBuilder $x) => $x->where('document_a_id', $document->id)->whereIn('document_b_id', $ids()))
                    ->orWhere(fn (QueryBuilder $x) => $x->where('document_b_id', $document->id)->whereIn('document_a_id', $ids())))
                ->exists();
            $open = (clone $query)->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('document_hint_rejections as r')->where('r.document_id', $document->id)->whereColumn('r.candidate_id', 'documents.id'));
            if ($linked || $open->doesntExist()) {
                return null;
            }
            $query = $open;
        }

        if (! $subject->isEmpty()) {
            $query->leftJoinSub($this->search->matchedWords($user, $subject, new SearchFilters(documentTypeId: $typeId)), 'w', 'w.document_id', '=', 'documents.id')
                ->orderByRaw('COALESCE(w.matched, 0) DESC');
        }
        $found = array_values(array_map('intval', $query->orderByDesc('documents.created_at')->orderByDesc('documents.id')->limit(self::HINT_CANDIDATES)->pluck('documents.id')->all()));
        $matched = [];
        foreach ($dates === [] ? [] : DB::table('document_dates')->whereIn('document_id', $found)->whereIn('date', $dates)->orderBy('date')->get(['document_id', 'date']) as $row) {
            $matched[(int) $row->document_id] ??= (string) $row->date;
        }

        $candidates = [];
        foreach ($found as $id) {
            $candidates[$id] = ['date' => $matched[$id] ?? null];
        }

        return $candidates;
    }

    /**
     * The documents that may be the one a mention names, for the user, unordered (milestone 19, part B2), or null when
     * the mention cannot name one. With a counterparty of the document: sharing it (a matching identifier,
     * CompanyIdentifiers) and having one of the dates of the mention in document_dates, or, when the mention has no
     * date, every subject word in the full text (DocumentSearch, required terms with their stems, within the user's
     * scope); a document whose identifiers have not been computed yet (unknown, never "none") is taken only as without
     * a counterparty. Without one (or while Naše firma is empty): one of the dates and every subject word — never a date
     * alone, never words alone.
     *
     * @param  list<string>  $dates
     * @param  list<array{kind: string, value: string}>|null  $party
     * @return Builder<Document>|null
     */
    private function hintQuery(User $user, int $typeId, array $dates, SearchQuery $subject, ?array $party, ?Document $document): ?Builder
    {
        $known = $party !== null && $party !== [];
        if ($dates === [] ? (! $known || $subject->isEmpty()) : (! $known && $subject->isEmpty())) {
            return null;
        }

        $query = ($document === null ? $this->access->listedFor(Document::query(), $user) : $this->access->visibleTo(Document::query(), $user))
            ->where('documents.document_type_id', $typeId)->where('documents.id', '!=', $document->id ?? 0);
        $everyWord = fn () => $this->search->withEveryWord($user, $subject, new SearchFilters(documentTypeId: $typeId));
        $sharing = fn () => $this->counterpartyRows($this->appSettings->ourIdentifiers())->select('i.document_id')->where(fn (QueryBuilder $q) => self::sharing($q, $party ?? [], 'i'));
        if ($dates !== []) {
            $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('document_dates as dd')->whereColumn('dd.document_id', 'documents.id')->whereIn('dd.date', $dates));
        }
        if (! $known) {
            $query->whereIn('documents.id', $everyWord());
        } elseif ($dates === []) {
            $query->whereIn('documents.id', $sharing())->whereIn('documents.id', $everyWord());
        } else {
            $query->where(fn (Builder $q) => $q->whereIn('documents.id', $sharing())
                ->when(! $subject->isEmpty(), fn (Builder $unknown) => $unknown->orWhere(fn (Builder $x) => $x->whereNull('documents.identifiers_refreshed_at')->whereIn('documents.id', $everyWord()))));
        }

        return $query;
    }

    /**
     * The identifiers (of the table or alias given) that match one of the list (CompanyIdentifiers::same): the same kind
     * and value, and an IČO of 8 digits with the Czech VAT number CZ and those digits, both ways.
     *
     * @param  list<array{kind: string, value: string}>  $party
     */
    private static function sharing(QueryBuilder $query, array $party, string $table = 'document_identifiers'): void
    {
        foreach ($party as $identifier) {
            $query->orWhere(fn (QueryBuilder $q) => $q->where($table.'.kind', $identifier['kind'])->where($table.'.value', $identifier['value']));
            if ($identifier['kind'] === CompanyIdentifiers::COMPANY && preg_match('/^\d{8}$/', $identifier['value']) === 1) {
                $query->orWhere(fn (QueryBuilder $q) => $q->where($table.'.kind', CompanyIdentifiers::VAT)->where($table.'.value', 'CZ'.$identifier['value']));
            }
            if ($identifier['kind'] === CompanyIdentifiers::VAT && preg_match('/^CZ(\d{8})$/', $identifier['value'], $digits) === 1) {
                $query->orWhere(fn (QueryBuilder $q) => $q->where($table.'.kind', CompanyIdentifiers::COMPANY)->where($table.'.value', $digits[1]));
            }
        }
    }

    /**
     * The anchors of a search (milestone 18, part F): documents the user finds in lists whose own number is one of
     * the canonical numbers, of the given types (any when empty).
     *
     * @param  list<string>  $canonicals
     * @param  list<int>  $typeIds
     * @return Collection<int, Document>
     */
    public function anchors(User $user, array $canonicals, array $typeIds): Collection
    {
        if ($canonicals === []) {
            return collect();
        }

        $ids = DB::table('document_references')->where('kind', DocumentReference::OWN)->whereIn('canonical', $canonicals)
            ->when($typeIds !== [], fn (QueryBuilder $q) => $q->whereIn('type_id', $typeIds))
            ->whereIn('document_id', $this->access->listedFor(Document::query(), $user)->select('documents.id'))
            ->distinct()->limit(50)->pluck('document_id')->all();

        return $ids === [] ? collect() : Document::query()->whereIn('id', $ids)->with('type:id,name,code,color,icon')->orderBy('id')->get();
    }

    /**
     * The documents linked with each anchor that the user finds in lists, of the given types (any when empty), with the
     * direction seen from the anchor.
     *
     * @param  list<int>  $anchorIds
     * @param  list<int>  $typeIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function linkedWith(User $user, array $anchorIds, array $typeIds, ?DocumentListCriteria $criteria = null): array
    {
        if ($anchorIds === []) {
            return [];
        }

        $listed = fn () => ($criteria === null ? $this->access->listedFor(Document::query(), $user) : $criteria->narrow($this->access->listedFor(Document::query(), $user)))->select('documents.id');
        $links = DocumentLink::query()->whereNull('removed_at')
            ->where(fn (Builder $pair) => $pair->where(fn (Builder $x) => $x->whereIn('document_a_id', $anchorIds)->whereIn('document_b_id', $listed()))
                ->orWhere(fn (Builder $x) => $x->whereIn('document_b_id', $anchorIds)->whereIn('document_a_id', $listed())))
            ->orderBy('id')->get();
        $others = Document::query()->whereIn('id', $links->flatMap(fn (DocumentLink $link) => [$link->document_a_id, $link->document_b_id])->unique()->values()->all())
            ->when($typeIds !== [], fn (Builder $q) => $q->whereIn('document_type_id', $typeIds))
            ->with('type:id,name,code,color,icon')->get(['id', 'name', 'status', 'document_type_id', 'type_version', 'created_by'])->keyBy('id');
        $own = $this->firstOwnNumbers(array_values(array_map('intval', $others->keys()->all())));

        $related = [];
        foreach ($anchorIds as $anchorId) {
            $related[$anchorId] = [];
        }
        foreach ($links as $link) {
            foreach ([$link->document_a_id, $link->document_b_id] as $anchorId) {
                $other = $others->get($link->other($anchorId));
                if (! isset($related[$anchorId]) || ! $other instanceof Document) {
                    continue;
                }
                $related[$anchorId][] = [...self::summary($other, $own[$other->id] ?? null), 'direction' => $link->direction === null ? null : ($link->direction === DocumentLink::BOTH ? 'both' : ($link->cites($anchorId) ? 'cites' : 'cited_by'))];
            }
        }

        return $related;
    }

    /**
     * Nalezeno přes souvislost (milestone 19, part A2): documents of the given types, in the department and status of
     * the request, that have an active link to one of the documents of other types the search found for the rest of
     * the query (best first), each with the documents it was found through. Both sides are documents the user finds
     * in lists, so a hidden document never adds one; the direct hits of the search are left out (asked through
     * $direct), at most $limit documents.
     *
     * @param  list<int>  $viaIds
     * @param  list<int>  $typeIds
     * @param  callable(list<int>): list<int>  $direct
     * @return list<array<string, mixed>>
     */
    public function foundThrough(User $user, array $viaIds, array $typeIds, ?int $departmentId, ?string $status, callable $direct, int $limit, ?DocumentListCriteria $criteria = null): array
    {
        if ($viaIds === [] || $typeIds === []) {
            return [];
        }

        $via = array_values(array_map('intval', $this->access->listedFor(Document::query(), $user)->whereIn('documents.id', $viaIds)
            ->whereNotIn('documents.document_type_id', $typeIds)->pluck('documents.id')->all()));
        if ($via === []) {
            return [];
        }
        $found = fn () => ($criteria === null ? $this->access->listedFor(Document::query(), $user) : $criteria->narrow($this->access->listedFor(Document::query(), $user)))->whereIn('documents.document_type_id', $typeIds)
            ->when($departmentId !== null, fn (Builder $q) => $q->where('documents.department_id', $departmentId))
            ->when($status !== null, fn (Builder $q) => $q->where('documents.status', $status))
            ->select('documents.id');
        $pairs = DB::table('document_links')->whereNull('removed_at')->whereIn('document_a_id', $via)->whereIn('document_b_id', $found())
            ->select(['document_a_id as via_id', 'document_b_id as document_id'])
            ->unionAll(DB::table('document_links')->whereNull('removed_at')->whereIn('document_b_id', $via)->whereIn('document_a_id', $found())
                ->select(['document_b_id as via_id', 'document_a_id as document_id']))
            ->get();

        $rank = array_flip($viaIds);
        $sorted = $pairs->sort(fn (object $x, object $y) => [$rank[(int) $x->via_id], (int) $x->document_id] <=> [$rank[(int) $y->via_id], (int) $y->document_id]);
        $through = [];
        foreach ($sorted as $pair) {
            $through[(int) $pair->document_id][] = (int) $pair->via_id;
        }
        foreach (array_intersect(array_keys($through), $direct(array_keys($through))) as $hit) {
            unset($through[$hit]);
        }
        $through = array_slice($through, 0, $limit, true);
        if ($through === []) {
            return [];
        }

        $ids = array_values(array_unique([...array_keys($through), ...array_merge(...array_values($through))]));
        $documents = Document::query()->whereIn('id', $ids)->with('type:id,name,code,color,icon')->get(['id', 'name', 'status', 'document_type_id', 'type_version', 'created_by'])->keyBy('id');
        $own = $this->firstOwnNumbers($ids);
        $blocks = [];
        foreach ($through as $documentId => $viaOf) {
            $document = $documents->get($documentId);
            if (! $document instanceof Document) {
                continue;
            }
            $blocks[] = [...self::summary($document, $own[$documentId] ?? null), 'through' => array_values(array_filter(array_map(
                fn (int $viaId) => ($other = $documents->get($viaId)) instanceof Document ? self::summary($other, $own[$viaId] ?? null) : null,
                array_values(array_unique($viaOf)),
            )))];
        }

        return $blocks;
    }

    /**
     * Which of the canonical numbers each of the documents has as its own number (search, milestone 18).
     *
     * @param  list<int>  $documentIds
     * @param  list<string>  $canonicals
     * @return array<int, list<string>>
     */
    public function ownNumbersAmong(array $documentIds, array $canonicals): array
    {
        $found = [];
        if ($documentIds === [] || $canonicals === []) {
            return $found;
        }
        foreach (DB::table('document_references')->where('kind', DocumentReference::OWN)->whereIn('document_id', $documentIds)->whereIn('canonical', $canonicals)
            ->distinct()->get(['document_id', 'canonical']) as $row) {
            $found[(int) $row->document_id][] = (string) $row->canonical;
        }

        return $found;
    }

    /**
     * The summary of a document for a search block (an anchor), with its own number.
     *
     * @return array<string, mixed>
     */
    public function describe(Document $document): array
    {
        return self::summary($document->loadMissing('type:id,name,code,color,icon'), $this->firstOwnNumbers([$document->id])[$document->id] ?? null);
    }

    /**
     * Links per type of the other document for a page of the list, counted among documents the user finds in
     * lists (listedFor); three queries for the whole page.
     *
     * @param  list<int>  $documentIds
     * @return array<int, list<array{document_type: array<string, mixed>, count: int}>>
     */
    public function summaries(User $user, array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $listed = fn () => $this->access->listedFor(Document::query(), $user)->select('documents.id');
        $pairs = DB::table('document_links')->whereNull('removed_at')->whereIn('document_a_id', $documentIds)->whereIn('document_b_id', $listed())
            ->select(['document_a_id as document_id', 'document_b_id as other_id'])
            ->unionAll(DB::table('document_links')->whereNull('removed_at')->whereIn('document_b_id', $documentIds)->whereIn('document_a_id', $listed())
                ->select(['document_b_id as document_id', 'document_a_id as other_id']))
            ->get();
        if ($pairs->isEmpty()) {
            return [];
        }

        $typeOf = Document::query()->whereIn('id', $pairs->pluck('other_id')->unique()->all())->pluck('document_type_id', 'id');
        $types = DocumentType::query()->whereIn('id', $typeOf->unique()->values()->all())->get(['id', 'name', 'color', 'icon'])->keyBy('id');

        $summaries = [];
        foreach ($pairs->groupBy('document_id') as $documentId => $rows) {
            $counts = $rows->countBy(fn ($row) => $typeOf[$row->other_id] ?? 0)->sortKeys();
            foreach ($counts as $typeId => $count) {
                $type = $types->get($typeId);
                if ($type instanceof DocumentType) {
                    $summaries[(int) $documentId][] = ['document_type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon], 'count' => (int) $count];
                }
            }
        }

        return $summaries;
    }

    /**
     * Narrows a list to documents linked with the anchor (the caller checked the user may open the anchor).
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function relatedTo(Builder $query, int $anchorId): Builder
    {
        return $query->whereExists(fn (QueryBuilder $link) => $link->selectRaw('1')->from('document_links as l')->whereNull('l.removed_at')
            ->where(fn (QueryBuilder $pair) => $pair->where(fn (QueryBuilder $x) => $x->where('l.document_a_id', $anchorId)->whereColumn('l.document_b_id', 'documents.id'))
                ->orWhere(fn (QueryBuilder $x) => $x->where('l.document_b_id', $anchorId)->whereColumn('l.document_a_id', 'documents.id'))));
    }

    /**
     * The Propojení filter of the list: with a link to a document the user finds in lists, without one, with such an
     * automatic link waiting for review because of another counterparty (review, milestone 19, only while Naše firma
     * is filled in; the ambiguity of a number is counted per viewer and is not part of it), or with a cited number of
     * an allowed type that no such document satisfies (none found, or candidates left to choose — not when a person
     * removed the link to every candidate), the same rule as the references of the detail.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function filter(Builder $query, User $user, string $linked): Builder
    {
        $listed = fn () => $this->access->listedFor(Document::query(), $user)->select('documents.id');
        $side = fn (string $own, string $other, bool $review = false) => fn (QueryBuilder $link) => $link->selectRaw('1')->from('document_links as l')->whereNull('l.removed_at')
            ->whereColumn("l.$own", 'documents.id')->whereIn("l.$other", $listed())
            ->when($review, fn (QueryBuilder $waiting) => $waiting->where('l.origin', '!=', DocumentLink::ORIGIN_MANUAL)->whereNotNull('l.counterparty_review_at'));
        $either = fn (bool $review = false) => fn (Builder $pair) => $pair->whereExists($side('document_a_id', 'document_b_id', $review))->orWhereExists($side('document_b_id', 'document_a_id', $review));

        if ($linked === 'with') {
            return $query->where($either());
        }
        if ($linked === 'without') {
            return $query->whereNotExists($side('document_a_id', 'document_b_id'))->whereNotExists($side('document_b_id', 'document_a_id'));
        }
        if ($linked === 'review') {
            return $this->appSettings->ourIdentifiers() === [] ? $query->whereRaw('1 = 0') : $query->where($either(true));
        }

        $types = $user->isAdmin() ? null : $user->role->typeIds();
        $candidate = fn (QueryBuilder $own) => $own->selectRaw('1')->from('document_references as o')
            ->where('o.kind', DocumentReference::OWN)->whereColumn('o.type_id', 'r.type_id')->whereColumn('o.canonical', 'r.canonical')
            ->whereColumn('o.document_id', '!=', 'r.document_id')->whereIn('o.document_id', $listed());
        $linkRow = fn (QueryBuilder $link) => $link->selectRaw('1')->from('document_links as k')
            ->where(fn (QueryBuilder $pair) => $pair->where(fn (QueryBuilder $x) => $x->whereColumn('k.document_a_id', 'o.document_id')->whereColumn('k.document_b_id', 'r.document_id'))
                ->orWhere(fn (QueryBuilder $x) => $x->whereColumn('k.document_b_id', 'o.document_id')->whereColumn('k.document_a_id', 'r.document_id')));

        return $query->whereExists(fn (QueryBuilder $reference) => $reference->selectRaw('1')->from('document_references as r')
            ->whereColumn('r.document_id', 'documents.id')->where('r.kind', DocumentReference::REFERENCE)->where('r.suppressed', false)
            ->when($types !== null, fn (QueryBuilder $allowed) => $allowed->whereIn('r.type_id', $types ?? []))
            ->whereNotExists(fn (QueryBuilder $own) => $candidate($own)->whereExists(fn (QueryBuilder $link) => $linkRow($link)->whereNull('k.removed_at')))
            ->where(fn (QueryBuilder $open) => $open->whereNotExists(fn (QueryBuilder $own) => $candidate($own))
                ->orWhereExists(fn (QueryBuilder $own) => $candidate($own)->whereNotExists(fn (QueryBuilder $link) => $linkRow($link)))));
    }

    public function mayLink(User $user, Document $document, Document $other): bool
    {
        return (new DocumentPolicy)->link($user, $document, $other);
    }

    /**
     * Whether the detail of the document offers adding a link: the administrator or its author (an author of the
     * other document adds the link from that document's detail).
     */
    public function mayLinkFrom(User $user, Document $document): bool
    {
        return (new DocumentPolicy)->update($user, $document);
    }

    /**
     * The other document of a request, only when the user may open it (an invisible and a missing document answer
     * alike).
     */
    public function openable(User $user, int $id): ?Document
    {
        return $this->access->visibleTo(Document::query(), $user)->find($id);
    }

    /**
     * @return Builder<DocumentLink>
     */
    private function visibleLinks(User $user, Document $document): Builder
    {
        $visible = fn () => $this->access->visibleTo(Document::query(), $user)->select('documents.id');

        return DocumentLink::query()->with(['author:id,name', 'client.module:id,name,manifest'])->whereNull('removed_at')
            ->where(fn (Builder $pair) => $pair->where(fn (Builder $x) => $x->where('document_a_id', $document->id)->whereIn('document_b_id', $visible()))
                ->orWhere(fn (Builder $x) => $x->where('document_b_id', $document->id)->whereIn('document_a_id', $visible())))
            ->orderBy('id');
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Document>
     */
    private function documents(User $user, array $ids): Collection
    {
        return $ids === [] ? collect() : $this->access->visibleTo(Document::query(), $user)->whereIn('id', $ids)
            ->with('type:id,name,code,color,icon')->get(['id', 'name', 'status', 'document_type_id', 'type_version', 'created_by'])->keyBy('id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openReferences(User $user, Document $document): array
    {
        $types = $user->isAdmin() ? null : $user->role->typeIds();
        $groups = DocumentReference::query()->where('document_id', $document->id)->where('kind', DocumentReference::REFERENCE)->where('suppressed', false)
            ->when($types !== null, fn (Builder $allowed) => $allowed->whereIn('type_id', $types ?? []))
            ->orderByRaw("FIELD(source, 'field', 'text', 'name', 'module')")->orderBy('id')->get()
            ->groupBy(fn (DocumentReference $row) => $row->type_id.'|'.$row->canonical);
        if ($groups->isEmpty()) {
            return [];
        }

        $rows = DocumentLink::query()->where(fn (Builder $q) => $q->where('document_a_id', $document->id)->orWhere('document_b_id', $document->id))->get();
        $active = $rows->whereNull('removed_at')->map(fn (DocumentLink $link) => $link->other($document->id))->values()->all();
        $removed = $rows->whereNotNull('removed_at')->map(fn (DocumentLink $link) => $link->other($document->id))->values()->all();
        $typeNames = DocumentType::query()->whereIn('id', $groups->map(fn ($rows) => $rows->first()?->type_id)->filter()->unique()->values()->all())->get(['id', 'name', 'color', 'icon'])->keyBy('id');

        $references = [];
        foreach ($groups as $rows) {
            $first = $rows->first();
            $type = $first === null ? null : $typeNames->get($first->type_id);
            if (! $first instanceof DocumentReference || ! $type instanceof DocumentType) {
                continue;
            }
            $visible = $this->visibleCandidates($user, $first->type_id, $first->canonical, $document->id);
            $candidates = array_values(array_diff($visible, $removed));
            if (array_intersect($visible, $active) !== [] || ($visible !== [] && $candidates === [])) {
                continue;
            }
            $shown = $this->documents($user, $candidates);
            $own = $this->firstOwnNumbers(array_values($shown->keys()->all()));
            $references[] = [
                'document_type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon],
                'number' => $first->number,
                'source' => $first->source,
                'source_label' => $this->sourceLabel($first->source, $first->source_key, $document),
                'state' => match (count($candidates)) {
                    0 => 'not_found',
                    1 => 'single',
                    default => 'ambiguous',
                },
                'candidates' => $shown->values()->map(fn (Document $candidate) => [...self::summary($candidate, $own[$candidate->id] ?? null), 'can_link' => $this->mayLink($user, $document, $candidate)])->all(),
            ];
        }

        return $references;
    }

    /**
     * Documents of the type with the own number, as the system matches them (every document), without the citing one.
     *
     * @return list<int>
     */
    private function candidates(int $typeId, string $canonical, int $except): array
    {
        return array_values(array_map('intval', DB::table('document_references')->where('kind', DocumentReference::OWN)->where('type_id', $typeId)
            ->where('canonical', $canonical)->where('document_id', '!=', $except)->distinct()->orderBy('document_id')->pluck('document_id')->all()));
    }

    /**
     * The same candidates, only those the user may open.
     *
     * @return list<int>
     */
    private function visibleCandidates(User $user, int $typeId, string $canonical, int $except): array
    {
        return array_values(array_map('intval', DB::table('document_references')->where('kind', DocumentReference::OWN)->where('type_id', $typeId)
            ->where('canonical', $canonical)->where('document_id', '!=', $except)
            ->whereIn('document_id', $this->access->visibleTo(Document::query(), $user)->select('documents.id'))
            ->distinct()->orderBy('document_id')->pluck('document_id')->all()));
    }

    /**
     * Candidates among the documents the user finds in lists (Příchozí).
     *
     * @return list<int>
     */
    private function listedCandidates(User $user, int $typeId, string $canonical): array
    {
        return array_values(array_map('intval', DB::table('document_references')->where('kind', DocumentReference::OWN)->where('type_id', $typeId)
            ->where('canonical', $canonical)->whereIn('document_id', $this->access->listedFor(Document::query(), $user)->select('documents.id'))
            ->distinct()->orderBy('document_id')->pluck('document_id')->all()));
    }

    /**
     * @return list<string>
     */
    private function ownNumbers(int $documentId): array
    {
        return array_values(array_unique(array_map('strval', DB::table('document_references')->where('document_id', $documentId)->where('kind', DocumentReference::OWN)->pluck('canonical')->all())));
    }

    /**
     * @param  list<int>  $documentIds
     * @return array<int, string>
     */
    private function firstOwnNumbers(array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }

        $numbers = [];
        foreach (DB::table('document_references')->whereIn('document_id', $documentIds)->where('kind', DocumentReference::OWN)
            ->orderByRaw("FIELD(source, 'field', 'text', 'name', 'module')")->orderBy('id')->get(['document_id', 'number']) as $row) {
            $numbers[(int) $row->document_id] ??= (string) $row->number;
        }

        return $numbers;
    }

    private function sourceLabel(?string $source, ?string $key, Document $citing): ?string
    {
        if ($source === DocumentReference::FROM_FIELD && $key !== null) {
            return $citing->type()->first()?->fieldsAtVersion($citing->type_version)->where('key', $key)->value('name') ?? $key;
        }

        return $source === DocumentReference::FROM_TEXT ? $key : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function summary(Document $document, ?string $ownNumber): array
    {
        return [
            'id' => $document->id,
            'name' => $document->name,
            'status' => $document->status,
            'own_number' => $ownNumber,
            'document_type' => ['id' => $document->type->id, 'name' => $document->type->name, 'color' => $document->type->color, 'icon' => $document->type->icon],
        ];
    }

    private function createAutomatic(Document $document, int $other, DocumentReference $reference): void
    {
        $client = $reference->source === DocumentReference::FROM_MODULE && $reference->client_id !== null ? ApiClient::query()->find($reference->client_id) : null;
        [$a, $b] = DocumentLink::pair($document->id, $other);
        $link = DocumentLink::query()->create([
            'document_a_id' => $a,
            'document_b_id' => $b,
            'direction' => DocumentLink::directionFrom($document->id, $other),
            'origin' => $client === null ? DocumentLink::ORIGIN_RULE : DocumentLink::ORIGIN_MODULE,
            'number' => $reference->number,
            'source' => $reference->source,
            'source_key' => $reference->source_key,
            'source_document_id' => $document->id,
            'client_id' => $client?->id,
        ]);
        $this->checkLinks([$link->id]);

        $target = Document::query()->find($other);
        if ($target instanceof Document) {
            $this->recordBothSides(AuditEventType::DocumentLinked, $document, $target, ['origin' => $client === null ? DocumentLink::ORIGIN_RULE : DocumentLink::ORIGIN_MODULE, 'source' => $reference->source], null, $client);
        }
    }

    private function deleteAutomatic(DocumentLink $link): void
    {
        $documents = Document::query()->whereIn('id', [$link->document_a_id, $link->document_b_id])->get()->keyBy('id');
        $link->delete();
        $a = $documents->get($link->document_a_id);
        $b = $documents->get($link->document_b_id);
        if ($a instanceof Document && $b instanceof Document) {
            $this->recordBothSides(AuditEventType::DocumentUnlinked, $a, $b, ['origin' => $link->origin, 'reason' => 'reference_gone'], null);
        }
    }

    /**
     * One event on each side, ids and keys only (never numbers, field values or texts).
     *
     * @param  array<string, mixed>  $context
     */
    private function recordBothSides(AuditEventType $event, Document $document, Document $other, array $context, ?Request $request, ?ApiClient $client = null): void
    {
        foreach ([[$document, $other], [$other, $document]] as [$subject, $related]) {
            $values = ['related_document_id' => $related->id, ...$context];
            match (true) {
                $client !== null => $this->audit->recordForClient($client, $event, $subject, $values),
                $request !== null => $this->audit->record($request, $event, $subject, $values),
                default => $this->audit->recordSystem($event, $subject, $values),
            };
        }
    }
}
