<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentType;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\SearchQuery;
use App\Settings\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one service of counterparties (milestone 22, part A2, P-26): the only writer of the counterparties, their
 * identifiers and the counterparties of documents. The automatic assignment (sync) is derived from the identifiers of
 * each document that DocumentLinks hands over (never read here: the identifiers of documents and the remembered names
 * stay with DocumentLinks) and recomputed; it never merges and never overwrites a decision of people — a name, a manual
 * choice, a merge or an identifier a person added. A document itself never changes (no metadata, updated_at, version or
 * state). What a user sees goes through DocumentAccess::listedFor and only through types with the switch Protistrany on;
 * the administrator sees every counterparty that is not merged, also without documents. The audit keeps ids, kinds of
 * identifiers and counts only, never a name or the value of an identifier. A refusal is a CounterpartyException.
 */
class Counterparties
{
    /**
     * At most this many counterparties chosen for one document by hand.
     */
    public const MAX_CHOSEN = 5;

    /**
     * The page of the register: by default and at most.
     */
    public const PER_PAGE = 25;

    public const MAX_PER_PAGE = 50;

    public function __construct(private readonly DocumentAccess $access, private readonly AuditLog $audit, private readonly AppSettings $appSettings) {}

    /**
     * The automatic counterparties of documents (a system action, no audit, only changes written), in one transaction:
     * per document the identifiers DocumentLinks computed without our company (null = unknown, nothing changes), and the
     * counterparties with a remembered name ($keep). A document of a type with the switch off loses its automatic rows; a
     * document with manual rows is left as it is. Each identifier finds its counterparty by kind and value, an IČO also
     * by the Czech DIČ CZ + its digits and the other way round; an identifier found only through that twin is added to
     * the twin's counterparty; the others found nothing make new counterparties without a name, identifiers of one
     * company (CompanyIdentifiers::same) one counterparty together. The automatic rows of a document are then exactly the
     * counterparties of its identifiers. A counterparty that lost its last row and has no name, no identifier a person
     * added, no remembered name and no counterparty merged into it is deleted in the same transaction. Concurrent runs
     * meet at the unique index of identifiers: the lookup locks (a gap lock keeps another run from adding the same
     * identifier), identifiers are inserted or ignored and read again. Part A3b: a counterparty of a document without a
     * name gets the name the document proposes for that identifier ($names, from the name field of its identifier field)
     * as a proposal waiting for a person — the first document by id wins, never over a name, never for a counterparty
     * holding an identifier of our company, no audit (propose()). A few queries per batch, whatever its size, one insert
     * for each new counterparty and one update for each name proposed. The number of documents whose rows changed (part
     * A3 of milestone 22 counts them).
     *
     * @param  array<int, list<array{kind: string, value: string}>|null>  $parties  document id => its identifiers without ours, null while unknown
     * @param  list<int>  $keep  the counterparties with a remembered name
     * @param  array<int, list<array{kind: string, value: string, name: string}>>  $names  document id => the names its fields propose for its identifiers (part A3b)
     */
    public function sync(array $parties, array $keep = [], array $names = []): int
    {
        $parties = array_filter($parties, fn (?array $party) => $party !== null);
        if ($parties === []) {
            return 0;
        }
        $ours = $this->appSettings->ourIdentifiers();

        return DB::transaction(function () use ($parties, $keep, $names, $ours) {
            $documents = DB::table('documents')->whereIn('id', array_keys($parties))->orderBy('id')->lockForUpdate()->pluck('document_type_id', 'id')
                ->mapWithKeys(fn ($typeId, $id) => [(int) $id => (int) $typeId])->all();
            if ($documents === []) {
                return 0;
            }
            $switchedOn = array_map('intval', DB::table('document_types')->whereIn('id', array_values(array_unique($documents)))->where('counterparties', true)->pluck('id')->all());
            $rows = [];
            foreach (DB::table('document_counterparties')->whereIn('document_id', array_keys($documents))->lockForUpdate()->get(['id', 'document_id', 'counterparty_id', 'source']) as $row) {
                $rows[(int) $row->document_id][(int) $row->id] = ['counterparty_id' => (int) $row->counterparty_id, 'source' => (string) $row->source];
            }

            $wanted = [];
            foreach ($documents as $documentId => $typeId) {
                if (in_array(DocumentCounterparty::MANUAL, array_column($rows[$documentId] ?? [], 'source'), true)) {
                    continue;
                }
                $wanted[$documentId] = in_array($typeId, $switchedOn, true) ? self::distinct(CompanyIdentifiers::without($parties[$documentId] ?? [], $ours)) : [];
            }
            ['sets' => $sets, 'owners' => $owners] = $this->place(array_filter($wanted, fn (array $identifiers) => $identifiers !== []));

            $now = Carbon::now();
            $this->propose($names, $wanted, $owners, $ours, $now);
            $removed = [];
            $lost = [];
            $added = [];
            $changed = [];
            foreach (array_keys($wanted) as $documentId) {
                $want = $sets[$documentId] ?? [];
                $have = array_column($rows[$documentId] ?? [], 'counterparty_id');
                foreach ($rows[$documentId] ?? [] as $rowId => $row) {
                    if (! in_array($row['counterparty_id'], $want, true)) {
                        $removed[] = $rowId;
                        $lost[] = $row['counterparty_id'];
                        $changed[$documentId] = true;
                    }
                }
                foreach (array_diff($want, $have) as $counterpartyId) {
                    $added[] = ['document_id' => $documentId, 'counterparty_id' => $counterpartyId, 'source' => DocumentCounterparty::AUTO, 'set_by' => null, 'created_at' => $now];
                    $changed[$documentId] = true;
                }
            }
            if ($removed !== []) {
                DB::table('document_counterparties')->whereIn('id', $removed)->delete();
            }
            if ($added !== []) {
                DB::table('document_counterparties')->insertOrIgnore($added);
            }
            $this->deleteOrphans(array_values(array_unique($lost)), $keep);

            return count($changed);
        }, 3);
    }

    /**
     * The counterparty of an approved remembered name (part A3 writes it to the name): the first one found by any of
     * its identifiers, company identifiers first, also through the twin of an IČO or a Czech DIČ. Only when none is
     * found a new one without a name is made, with those identifiers of the name that are still free. Never merges and
     * adds nothing to a counterparty found.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     */
    public function forName(array $identifiers): int
    {
        $identifiers = self::companyFirst(self::distinct(self::normalized($identifiers)));
        if ($identifiers === []) {
            throw new InvalidArgumentException('A remembered name gives at least one identifier.');
        }

        return DB::transaction(function () use ($identifiers) {
            $owners = $this->owners(self::withTwins($identifiers));
            $found = self::firstOwner($identifiers, $owners);
            if ($found !== null) {
                return $found;
            }
            $now = Carbon::now();
            $id = (int) DB::table('counterparties')->insertGetId(['created_at' => $now, 'updated_at' => $now]);
            DB::table('counterparty_identifiers')->insertOrIgnore(array_map(fn (array $identifier) => [...$identifier, 'counterparty_id' => $id, 'added_by' => null, 'created_at' => $now], $identifiers));
            $stored = $this->owners($identifiers);
            if (in_array($id, $stored, true)) {
                return $id;
            }
            DB::table('counterparties')->where('id', $id)->delete();

            return self::firstOwner($identifiers, $stored) ?? throw new CounterpartyException('taken');
        }, 3);
    }

    /**
     * Replaces every counterparty of the document with the counterparties a person chose (manual rows; a merged one
     * stands for its target), each visible to the user, none holding an identifier of our company, at most MAX_CHOSEN.
     * Automatic rows stop until restore(). A counterparty merged or gone meanwhile is refused like a missing one (the
     * chosen ones are locked with the document). Audit document.counterparty_set with the ids, the previous source and
     * the count; the same manual choice again changes nothing. The document itself is never saved.
     *
     * @param  list<int>  $counterpartyIds
     * @return list<int> the chosen counterparties
     */
    public function choose(Request $request, User $user, Document $document, array $counterpartyIds): array
    {
        return $this->chooseWithResult($request, $user, $document, $counterpartyIds)->ids;
    }

    /**
     * choose() with the result of the bulk change of documents (milestone 31, T3): the extra audit context (batch_id,
     * batch_undo_of) joins the keys of document.counterparty_set without replacing one, and the answer tells whether the
     * rows changed, the source and the counterparties of the document before (read under the lock of the document, the
     * same manual choice again is no change: sameChoice()) and the event written.
     *
     * @param  list<int>  $counterpartyIds
     * @param  array<string, mixed>  $context  extra audit context
     */
    public function chooseWithResult(Request $request, User $user, Document $document, array $counterpartyIds, array $context = []): CounterpartyChange
    {
        $this->guard($document);
        $chosen = $this->checkChoice($user, $counterpartyIds);

        return DB::transaction(function () use ($request, $user, $document, $chosen, $context) {
            DB::table('documents')->where('id', $document->id)->lockForUpdate()->value('id');
            if ($this->lockCounterparties($chosen) !== count($chosen)) {
                throw new CounterpartyException('not_found');
            }
            $rows = $this->lockedRowsOf($document->id);
            $previous = self::sourceOf($rows);
            $before = self::idsOf($rows);
            if (self::sameChoice($rows, $chosen)) {
                return new CounterpartyChange(false, $previous, $before, $chosen, null);
            }
            $now = Carbon::now();
            DB::table('document_counterparties')->where('document_id', $document->id)->delete();
            DB::table('document_counterparties')->insert(array_map(fn (int $id) => ['document_id' => $document->id, 'counterparty_id' => $id, 'source' => DocumentCounterparty::MANUAL, 'set_by' => $user->id, 'created_at' => $now], $chosen));
            $event = $this->audit->record($request, AuditEventType::DocumentCounterpartySet, $document, ['counterparty_ids' => $chosen, 'previous_source' => $previous, 'count' => count($chosen)] + $context);

            return new CounterpartyChange(true, $previous, $before, $chosen, $event->id);
        }, 3);
    }

    /**
     * Ends the manual choice of the document: its manual rows go and the automatic ones come back from the identifiers
     * DocumentLinks computed without our company (null while unknown: none until the next recomputation), the
     * counterparties with a remembered name in $keep and the names the document proposes (part A3b) as in sync(). Audit
     * document.counterparty_cleared with the number of the automatic counterparties the document has again; without a
     * manual choice nothing happens. The document itself is never saved.
     *
     * @param  list<array{kind: string, value: string}>|null  $party
     * @param  list<int>  $keep
     * @param  list<array{kind: string, value: string, name: string}>  $names
     * @return int the automatic counterparties of the document
     */
    public function restore(Request $request, Document $document, ?array $party, array $keep = [], array $names = []): int
    {
        return count($this->restoreWithResult($request, $document, $party, $keep, $names)->ids);
    }

    /**
     * restore() with the result of the bulk change of documents (milestone 31, T3): the extra audit context (batch_id,
     * batch_undo_of) joins the keys of document.counterparty_cleared without replacing one, and the answer tells whether
     * a manual choice ended, the source and the counterparties of the document before (read under the lock of the
     * document), its automatic counterparties after (without a manual choice those it has, unchanged) and the event
     * written.
     *
     * @param  list<array{kind: string, value: string}>|null  $party
     * @param  list<int>  $keep
     * @param  list<array{kind: string, value: string, name: string}>  $names
     * @param  array<string, mixed>  $context  extra audit context
     */
    public function restoreWithResult(Request $request, Document $document, ?array $party, array $keep = [], array $names = [], array $context = []): CounterpartyChange
    {
        $this->guard($document);

        return DB::transaction(function () use ($request, $document, $party, $keep, $names, $context) {
            DB::table('documents')->where('id', $document->id)->lockForUpdate()->value('id');
            $rows = $this->lockedRowsOf($document->id);
            $previous = self::sourceOf($rows);
            $before = self::idsOf($rows);
            if ($previous !== DocumentCounterparty::MANUAL) {
                return new CounterpartyChange(false, $previous, $before, $before, null);
            }
            DB::table('document_counterparties')->where('document_id', $document->id)->where('source', DocumentCounterparty::MANUAL)->delete();
            $this->sync([$document->id => $party], $keep, [$document->id => $names]);
            $ids = self::idsOf($this->lockedRowsOf($document->id));
            $event = $this->audit->record($request, AuditEventType::DocumentCounterpartyCleared, $document, ['count' => count($ids)] + $context);

            return new CounterpartyChange(true, $previous, $before, $ids, $event->id);
        }, 3);
    }

    /**
     * The checks of a manual choice before any document (milestone 31, T5), the same choose() makes: at least one, at
     * most MAX_CHOSEN, each visible to the user (visibleFor, a merged one as its target), none holding an identifier of
     * our company. Returns the counterparties the choice stands for, sorted; CounterpartyException max, not_found or
     * ours otherwise. The bulk change asks it for its value instead of reading the counterparties itself.
     *
     * @param  list<int>  $counterpartyIds
     * @return list<int>
     *
     * @throws CounterpartyException
     */
    public function checkChoice(User $user, array $counterpartyIds): array
    {
        $requested = array_values(array_unique(array_map('intval', $counterpartyIds)));
        if ($requested === []) {
            throw new InvalidArgumentException('Choose at least one counterparty; restore() brings the automatic ones back.');
        }
        if (count($requested) > self::MAX_CHOSEN) {
            throw new CounterpartyException('max');
        }
        $chosen = [];
        foreach ($requested as $id) {
            $counterparty = $this->visibleFor($user, $id) ?? throw new CounterpartyException('not_found');
            $chosen[$counterparty->id] = $counterparty->id;
        }
        $chosen = array_values($chosen);
        sort($chosen);
        $ours = $this->appSettings->ourIdentifiers();
        $held = array_values(array_map(fn (CounterpartyIdentifier $identifier) => ['kind' => $identifier->kind, 'value' => $identifier->value],
            CounterpartyIdentifier::query()->whereIn('counterparty_id', $chosen)->get(['kind', 'value'])->all()));
        if (CompanyIdentifiers::without($held, $ours) !== $held) {
            throw new CounterpartyException('ours');
        }

        return $chosen;
    }

    /**
     * Whether the document has a manual choice of exactly these counterparties (milestone 31, T12: an undo restores a
     * document only while it still has the choice the change wrote), a merged one counted as its target (currentId());
     * read like manualChoice(), locking only the rows of the document, so it never locks a counterparty after them.
     *
     * @param  list<int>  $counterpartyIds
     */
    public function hasManualChoice(int $documentId, array $counterpartyIds): bool
    {
        $wanted = array_values(array_unique(array_map(fn (int $id) => $this->currentId($id), $counterpartyIds)));
        sort($wanted);

        return $this->manualChoice($documentId) === $wanted;
    }

    /**
     * The counterparties chosen by hand for the document (milestone 31, T3), sorted, or null when it has no manual row
     * (automatic counterparties or none). Read with a lock, so inside a transaction holding the document it is what the
     * rows are now; the bulk change compares with it what an undo may restore and never reads the rows itself. It locks
     * only the rows of the document, as restore() and sync() lock them before any counterparty: a choose() after it
     * would lock the counterparties after the rows, the other order than merge() (counterparties, then rows of
     * documents); a caller that chooses afterwards calls wouldChange() with those counterparties first, which locks them
     * before the rows.
     *
     * @return list<int>|null
     */
    public function manualChoice(int $documentId): ?array
    {
        $rows = $this->lockedRowsOf($documentId)->where('source', DocumentCounterparty::MANUAL);

        return $rows->isEmpty() ? null : self::idsOf($rows);
    }

    /**
     * Whether choosing the counterparties by hand would change the rows of the document (milestone 31, T3): false only
     * for a manual choice of exactly these, a merged one counted as its target (currentId()); the same comparison as
     * choose() makes under the lock of the document (sameChoice()), read with locks in the same order as there: the
     * counterparties first, then the rows of the document (lockCounterparties()), so that the choose() after it inside
     * the transaction of the document takes no lock of a counterparty after the rows (merge() locks in that order; the
     * other order deadlocks with it).
     * The check of a document in the bulk change asks this instead of comparing by itself.
     *
     * @param  list<int>  $chosen
     */
    public function wouldChange(Document $document, array $chosen): bool
    {
        $wanted = array_values(array_unique(array_map(fn (int $id) => $this->currentId($id), $chosen)));
        sort($wanted);
        $this->lockCounterparties($wanted);

        return ! self::sameChoice($this->lockedRowsOf($document->id), $wanted);
    }

    /**
     * Names the counterparty (cleaned like a remembered name, at least two characters with a letter or a digit): an
     * unnamed one, or one with only a name a document proposed (part A3b), anyone who sees it (visibleFor), a named one
     * only the administrator (403 otherwise). Audit counterparty.named or counterparty.renamed without the name; the
     * same name again changes nothing, except that it confirms a proposal as the person's name (counterparty.named).
     */
    public function name(Request $request, User $user, Counterparty $counterparty, string $name): Counterparty
    {
        if ($this->visibleFor($user, $counterparty->id)?->id !== $counterparty->id) {
            throw new CounterpartyException('not_found', 404);
        }
        if ($counterparty->name !== null && ! $counterparty->nameProposed() && ! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }
        $clean = self::cleanName($name);

        return DB::transaction(fn () => $this->rename($request, $counterparty->id, $clean, $user), 3);
    }

    /**
     * Names the counterparty of an identifier for the demo data (part C, a system action: the audit has no actor),
     * found as forName() finds it or made with that identifier.
     */
    public function nameByIdentifier(string $kind, string $value, string $name): int
    {
        $identifier = self::normalized([['kind' => $kind, 'value' => $value]]);
        if ($identifier === []) {
            throw new InvalidArgumentException('The identifier is not valid.');
        }
        $clean = self::cleanName($name);

        return DB::transaction(function () use ($identifier, $clean) {
            $id = $this->forName($identifier);
            $this->rename(null, $id, $clean, null);

            return $id;
        }, 3);
    }

    /**
     * Merges the source into the target (administrator only, irreversible; 422 same or merged): the identifiers, the
     * rows of documents (a document with both keeps one row, a manual one stays manual) and the counterparties merged
     * into the source earlier go to the target; an unnamed target takes the name of the source, and a target with only a
     * proposed name (part A3b) the name of a person or the system the source has; the source points to the target. Audit
     * counterparty.merged with counts only. The documents whose manual rows are the target's now, whose
     * checks of links read its identifiers.
     *
     * @return list<int>
     */
    public function merge(Request $request, User $user, Counterparty $source, Counterparty $target): array
    {
        if (! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }
        if ($source->id === $target->id) {
            throw new CounterpartyException('same');
        }

        return DB::transaction(function () use ($request, $user, $source, $target) {
            $locked = Counterparty::query()->whereIn('id', [$source->id, $target->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked->get($source->id);
            $into = $locked->get($target->id);
            if (! $from instanceof Counterparty || ! $into instanceof Counterparty) {
                throw new CounterpartyException('not_found', 404);
            }
            if ($from->merged_into_id !== null || $into->merged_into_id !== null) {
                throw new CounterpartyException('merged');
            }

            $identifiers = DB::table('counterparty_identifiers')->where('counterparty_id', $from->id)->update(['counterparty_id' => $into->id]);
            $moving = DB::table('document_counterparties')->where('counterparty_id', $from->id)->lockForUpdate()->get(['id', 'document_id', 'source', 'set_by']);
            $staying = DB::table('document_counterparties')->where('counterparty_id', $into->id)->whereIn('document_id', $moving->pluck('document_id')->all())->lockForUpdate()->get(['id', 'document_id', 'source'])->keyBy('document_id');
            $duplicates = [];
            foreach ($moving as $row) {
                $kept = $staying->get($row->document_id);
                if ($kept === null) {
                    continue;
                }
                $duplicates[] = (int) $row->id;
                if ($row->source === DocumentCounterparty::MANUAL && $kept->source !== DocumentCounterparty::MANUAL) {
                    DB::table('document_counterparties')->where('id', $kept->id)->update(['source' => DocumentCounterparty::MANUAL, 'set_by' => $row->set_by]);
                }
            }
            if ($duplicates !== []) {
                DB::table('document_counterparties')->whereIn('id', $duplicates)->delete();
            }
            DB::table('document_counterparties')->where('counterparty_id', $from->id)->update(['counterparty_id' => $into->id]);
            $merges = DB::table('counterparties')->where('merged_into_id', $from->id)->update(['merged_into_id' => $into->id]);
            if ($from->name !== null && ($into->name === null || ($into->nameProposed() && ! $from->nameProposed()))) {
                $into->forceFill(['name' => $from->name, 'name_source' => $from->name_source, 'named_by' => $from->named_by])->save();
            }
            $from->forceFill(['merged_into_id' => $into->id, 'merged_by' => $user->id, 'merged_at' => Carbon::now()])->save();
            $this->audit->recordCounterparty($request, AuditEventType::CounterpartyMerged, $from->id, ['into_id' => $into->id, 'count' => $moving->count(), 'identifiers' => $identifiers, 'merges' => $merges]);

            return $this->documentsOf($into->id, DocumentCounterparty::MANUAL);
        }, 3);
    }

    /**
     * Adds an identifier to the counterparty (administrator only): normalized as the reader does (422 invalid), never one
     * of our company (ours), never one another counterparty holds or one whose twin it holds (taken, with that
     * counterparty), never one it holds already (taken without a counterparty: there is nothing to merge with). Audit
     * counterparty.identifier_added with its kind. The documents with manual rows of the counterparty, whose checks of
     * links read its identifiers.
     *
     * @return list<int>
     */
    public function addIdentifier(Request $request, User $user, Counterparty $counterparty, string $kind, string $value): array
    {
        if (! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }
        $normalized = in_array($kind, [CompanyIdentifiers::COMPANY, CompanyIdentifiers::VAT], true) ? CompanyIdentifiers::normalize($kind, $value) : null;
        if ($normalized === null) {
            throw new CounterpartyException('invalid');
        }
        $identifier = ['kind' => $kind, 'value' => $normalized];
        if (CompanyIdentifiers::without([$identifier], $this->appSettings->ourIdentifiers()) === []) {
            throw new CounterpartyException('ours');
        }

        return DB::transaction(function () use ($request, $user, $counterparty, $identifier) {
            $locked = $this->locked($counterparty->id);
            $owners = $this->owners(self::twins($identifier));
            foreach (self::twins($identifier) as $n => $twin) {
                $owner = $owners[self::key($twin)] ?? null;
                if ($owner !== null && ($n === 0 || $owner !== $locked->id)) {
                    throw new CounterpartyException('taken', 422, $owner === $locked->id ? null : $owner);
                }
            }
            $inserted = DB::table('counterparty_identifiers')->insertOrIgnore([[...$identifier, 'counterparty_id' => $locked->id, 'added_by' => $user->id, 'created_at' => Carbon::now()]]);
            if ($inserted === 0) {
                $owner = $this->owners([$identifier])[self::key($identifier)] ?? null;
                throw new CounterpartyException('taken', 422, $owner === $locked->id ? null : $owner);
            }
            $this->audit->recordCounterparty($request, AuditEventType::CounterpartyIdentifierAdded, $locked->id, ['kind' => $identifier['kind']]);

            return $this->documentsOf($locked->id, DocumentCounterparty::MANUAL);
        }, 3);
    }

    /**
     * Removes an identifier of the counterparty (administrator only): never its last one (last_identifier), never an IČO
     * or Czech DIČ of the same company as another identifier it keeps (same_company: the synchronization would find the
     * documents through that one again). Audit counterparty.identifier_removed with its kind. The documents with manual
     * rows of the counterparty (their checks of links) and with automatic rows (to synchronize again: the number removed
     * gets a counterparty of its own).
     *
     * @return array{manual: list<int>, auto: list<int>}
     */
    public function removeIdentifier(Request $request, User $user, Counterparty $counterparty, int $identifierId): array
    {
        if (! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }

        return DB::transaction(function () use ($request, $counterparty, $identifierId) {
            $locked = $this->locked($counterparty->id);
            $identifiers = CounterpartyIdentifier::query()->where('counterparty_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $removed = $identifiers->firstWhere('id', $identifierId);
            if (! $removed instanceof CounterpartyIdentifier) {
                throw new CounterpartyException('not_found', 404);
            }
            if ($identifiers->count() === 1) {
                throw new CounterpartyException('last_identifier');
            }
            foreach ($identifiers as $other) {
                if ($other->id !== $removed->id && CompanyIdentifiers::same(['kind' => $removed->kind, 'value' => $removed->value], ['kind' => $other->kind, 'value' => $other->value])) {
                    throw new CounterpartyException('same_company');
                }
            }
            $removed->delete();
            $this->audit->recordCounterparty($request, AuditEventType::CounterpartyIdentifierRemoved, $locked->id, ['kind' => $removed->kind]);

            return ['manual' => $this->documentsOf($locked->id, DocumentCounterparty::MANUAL), 'auto' => $this->documentsOf($locked->id, DocumentCounterparty::AUTO)];
        }, 3);
    }

    /**
     * The counterparty of the id the user sees, a merged one as its target (only when the user sees the target), or
     * null like a missing one: the administrator sees every counterparty that is not merged, also without documents;
     * a user one with a document the user finds in lists (DocumentAccess::listedFor) of a type with the switch on.
     */
    public function visibleFor(User $user, int $id): ?Counterparty
    {
        $counterparty = Counterparty::query()->find($id);
        if ($counterparty?->merged_into_id !== null) {
            $counterparty = Counterparty::query()->find($counterparty->merged_into_id);
        }
        if (! $counterparty instanceof Counterparty || $counterparty->merged_into_id !== null) {
            return null;
        }
        if ($user->isAdmin()) {
            return $counterparty;
        }

        return DB::table('document_counterparties')->where('counterparty_id', $counterparty->id)->whereIn('document_id', $this->listed($user))->exists() ? $counterparty : null;
    }

    /**
     * The register for the user, ordered by name (unnamed last), then id: the counterparties visibleFor() gives, with
     * their identifiers and the number of their documents the user finds in lists of types with the switch on, counted
     * per page. A query that normalizes as an identifier ("123 45 678", "gb 123 4567 89", "12-3456789") finds it exactly,
     * also through the twin of an IČO or a Czech DIČ, and when it has a letter ("Studio 2024") also the names; any other
     * query searches the names in the full text (every word a prefix, 422 query_too_short without a word the full text
     * keeps). Only the administrator may ask for those without documents (403 not_allowed otherwise). Empty while Naše
     * firma is empty. name_proposed: the name is only a proposal of a document (part A3b).
     *
     * @return LengthAwarePaginator<int, array{id: int, name: string|null, name_proposed: bool, identifiers: list<array{kind: string, value: string}>, documents_count: int}>
     */
    public function listFor(User $user, ?string $q, int $perPage = self::PER_PAGE, bool $withoutDocuments = false, ?int $page = null): LengthAwarePaginator
    {
        if ($withoutDocuments && ! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page ??= Paginator::resolveCurrentPage();
        $options = ['path' => Paginator::resolveCurrentPath()];
        if ($this->ourCompanyMissing()) {
            return new LengthAwarePaginator([], 0, $perPage, $page, $options);
        }

        $query = Counterparty::query()->whereNull('counterparties.merged_into_id');
        $q = trim((string) $q);
        if ($q !== '') {
            $searched = self::searchedIdentifiers($q);
            if ($searched !== []) {
                $held = fn (QueryBuilder $held) => $held->selectRaw('1')->from('counterparty_identifiers as i')->whereColumn('i.counterparty_id', 'counterparties.id')
                    ->where(function (QueryBuilder $any) use ($searched) {
                        foreach ($searched as $identifier) {
                            $any->orWhere(fn (QueryBuilder $one) => $one->where('i.kind', $identifier['kind'])->where('i.value', $identifier['value']));
                        }
                    });
                $words = preg_match('/\p{L}/u', $q) === 1 ? SearchQuery::parse($q, DocumentSearch::minTokenSize())->boolean() : '';
                if ($words === '') {
                    $query->whereExists($held);
                } else {
                    $query->where(fn (Builder $either) => $either->whereExists($held)->orWhereRaw('MATCH(counterparties.name) AGAINST (? IN BOOLEAN MODE)', [$words]));
                }
            } else {
                $words = SearchQuery::parse($q, DocumentSearch::minTokenSize())->boolean();
                if ($words === '') {
                    throw new CounterpartyException('query_too_short');
                }
                $query->whereRaw('MATCH(counterparties.name) AGAINST (? IN BOOLEAN MODE)', [$words]);
            }
        }
        $rows = fn (QueryBuilder $row) => $row->selectRaw('1')->from('document_counterparties as dc')->whereColumn('dc.counterparty_id', 'counterparties.id')->whereIn('dc.document_id', $this->listed($user));
        if (! $user->isAdmin()) {
            $query->whereExists($rows);
        } elseif ($withoutDocuments) {
            $query->whereNotExists($rows);
        }

        $found = $query->orderByRaw('counterparties.name IS NULL')->orderBy('counterparties.name')->orderBy('counterparties.id')
            ->paginate($perPage, ['counterparties.id', 'counterparties.name', 'counterparties.name_source'], 'page', $page);
        $ids = array_values(array_map(fn (Counterparty $counterparty) => $counterparty->id, $found->items()));
        $counts = $this->counts($user, $ids);
        $identifiers = $this->identifiersOf($ids);
        $items = array_map(fn (Counterparty $counterparty) => [
            'id' => $counterparty->id,
            'name' => $counterparty->name,
            'name_proposed' => $counterparty->nameProposed(),
            'identifiers' => array_map(fn (array $identifier) => ['kind' => $identifier['kind'], 'value' => $identifier['value']], $identifiers[$counterparty->id] ?? []),
            'documents_count' => $counts[$counterparty->id] ?? 0,
        ], $found->items());

        return new LengthAwarePaginator($items, $found->total(), $found->perPage(), $found->currentPage(), $options);
    }

    /**
     * The page of a counterparty visibleFor() gave: its identifiers (by_person for one a person added), the number of its
     * documents the user finds in lists of types with the switch on, the same by type, and what the user may do (name
     * an unnamed one or confirm or correct a name a document proposed, name_proposed, part A3b; rename a name of a person
     * or the system and manage as the administrator). The other names come from DocumentLinks.
     *
     * @return array{id: int, name: string|null, name_proposed: bool, identifiers: list<array{id: int, kind: string, value: string, by_person: bool}>, documents_count: int, by_type: list<array{document_type: array{id: int, name: string, color: int, icon: string}, count: int}>, can_name: bool, can_rename: bool, can_manage: bool}
     */
    public function detailFor(User $user, Counterparty $counterparty): array
    {
        $counts = $this->access->listedFor(Document::query(), $user)
            ->whereIn('documents.document_type_id', self::switchedOn())
            ->whereExists(fn (QueryBuilder $row) => $row->selectRaw('1')->from('document_counterparties as dc')->whereColumn('dc.document_id', 'documents.id')->where('dc.counterparty_id', $counterparty->id))
            ->groupBy('documents.document_type_id')->selectRaw('documents.document_type_id AS type_id, COUNT(*) AS documents')->toBase()->pluck('documents', 'type_id');
        $types = $counts->isEmpty() ? collect() : DocumentType::query()->whereIn('id', $counts->keys()->all())->orderBy('name')->orderBy('id')->get(['id', 'name', 'color', 'icon']);
        $byType = array_values(array_map(fn (DocumentType $type) => [
            'document_type' => ['id' => (int) $type->getKey(), 'name' => (string) $type->getAttribute('name'), 'color' => $type->color, 'icon' => $type->icon],
            'count' => (int) $counts[$type->getKey()],
        ], $types->all()));
        $admin = $user->isAdmin();

        return [
            'id' => $counterparty->id,
            'name' => $counterparty->name,
            'name_proposed' => $counterparty->nameProposed(),
            'identifiers' => array_map(fn (array $identifier) => ['id' => $identifier['id'], 'kind' => $identifier['kind'], 'value' => $identifier['value'], 'by_person' => $identifier['by_person']], $this->identifiersOf([$counterparty->id])[$counterparty->id] ?? []),
            'documents_count' => array_sum(array_column($byType, 'count')),
            'by_type' => $byType,
            'can_name' => $counterparty->name === null || $counterparty->nameProposed(),
            'can_rename' => $admin && $counterparty->name !== null && ! $counterparty->nameProposed(),
            'can_manage' => $admin,
        ];
    }

    /**
     * The counterparties of a document for its detail (who opened it, DocumentAccess::visibleTo, sees their names):
     * off for a type with the switch off, our_company_missing while Naše firma is empty, manual (with who chose them and
     * when), auto, pending while the document has not been computed yet, otherwise none; visible tells whether the user
     * may open the page of the counterparty, name_proposed whether its name is only a proposal of a document (part A3b).
     *
     * @return array{state: string, counterparties: list<array{id: int, name: string|null, name_proposed: bool, identifiers: list<array{kind: string, value: string}>, visible: bool}>, set_by: array{id: int, name: string}|null, set_at: string|null}
     */
    public function ofDocument(User $user, Document $document): array
    {
        $none = ['counterparties' => [], 'set_by' => null, 'set_at' => null];
        if (! $this->switchedOnFor($document)) {
            return ['state' => 'off', ...$none];
        }
        if ($this->ourCompanyMissing()) {
            return ['state' => 'our_company_missing', ...$none];
        }
        $rows = DB::table('document_counterparties as dc')->join('counterparties as c', 'c.id', '=', 'dc.counterparty_id')->leftJoin('users as u', 'u.id', '=', 'dc.set_by')
            ->where('dc.document_id', $document->id)->orderByRaw('c.name IS NULL')->orderBy('c.name')->orderBy('c.id')
            ->get(['c.id', 'c.name', 'c.name_source', 'dc.source', 'dc.set_by', 'dc.created_at', 'u.name as set_by_name']);
        if ($rows->isEmpty()) {
            $computed = DB::table('documents')->where('id', $document->id)->value('counterparties_refreshed_at') !== null;

            return ['state' => $computed ? 'none' : 'pending', ...$none];
        }
        $ids = array_values(array_map(fn ($row) => (int) $row->id, $rows->all()));
        $identifiers = $this->identifiersOf($ids);
        $visible = $user->isAdmin() ? $ids : array_map('intval', DB::table('document_counterparties')->whereIn('counterparty_id', $ids)->whereIn('document_id', $this->listed($user))->distinct()->pluck('counterparty_id')->all());
        $manual = $rows->firstWhere('source', DocumentCounterparty::MANUAL);

        return [
            'state' => $manual === null ? DocumentCounterparty::AUTO : DocumentCounterparty::MANUAL,
            'counterparties' => array_values(array_map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name === null ? null : (string) $row->name,
                'name_proposed' => self::proposed($row->name, $row->name_source),
                'identifiers' => array_map(fn (array $identifier) => ['kind' => $identifier['kind'], 'value' => $identifier['value']], $identifiers[(int) $row->id] ?? []),
                'visible' => in_array((int) $row->id, $visible, true),
            ], $rows->all())),
            'set_by' => $manual === null || $manual->set_by === null ? null : ['id' => (int) $manual->set_by, 'name' => (string) $manual->set_by_name],
            'set_at' => $manual === null || $manual->created_at === null ? null : Carbon::parse((string) $manual->created_at)->toJSON(),
        ];
    }

    /**
     * The counterparties of a page of the list (with=counterparty), only of documents the user finds in lists of types
     * with the switch on: per document id, ordered by name (unnamed last), each with whether its name is only a proposal
     * of a document (part A3b), its first identifier (company identifiers first) and the source of its row. Two queries
     * for the whole page.
     *
     * @param  list<int>  $documentIds
     * @return array<int, list<array{id: int, name: string|null, name_proposed: bool, identifier: array{kind: string, value: string}|null, source: string}>>
     */
    public function forDocuments(User $user, array $documentIds): array
    {
        $parties = array_fill_keys($documentIds, []);
        if ($documentIds === []) {
            return $parties;
        }
        $rows = DB::table('document_counterparties as dc')->join('counterparties as c', 'c.id', '=', 'dc.counterparty_id')
            ->whereIn('dc.document_id', $this->listed($user)->whereIn('documents.id', $documentIds))
            ->orderBy('dc.document_id')->orderByRaw('c.name IS NULL')->orderBy('c.name')->orderBy('c.id')
            ->get(['dc.document_id', 'c.id', 'c.name', 'c.name_source', 'dc.source']);
        $first = [];
        $ids = array_values(array_unique(array_map(fn ($row) => (int) $row->id, $rows->all())));
        if ($ids !== []) {
            foreach (DB::table('counterparty_identifiers')->whereIn('counterparty_id', $ids)->orderByRaw("FIELD(kind, 'company', 'vat')")->orderBy('id')->get(['counterparty_id', 'kind', 'value']) as $identifier) {
                $first[(int) $identifier->counterparty_id] ??= ['kind' => (string) $identifier->kind, 'value' => (string) $identifier->value];
            }
        }
        foreach ($rows as $row) {
            $parties[(int) $row->document_id][] = ['id' => (int) $row->id, 'name' => $row->name === null ? null : (string) $row->name, 'name_proposed' => self::proposed($row->name, $row->name_source),
                'identifier' => $first[(int) $row->id] ?? null, 'source' => (string) $row->source];
        }

        return $parties;
    }

    /**
     * Narrows the list of the user (a query that starts with DocumentAccess::listedFor for this user) to the documents
     * of the counterparty (the target of a merged one) of types with the switch on, so its total is the count on the
     * page of the counterparty.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function filter(Builder $query, User $user, Counterparty $counterparty): Builder
    {
        return $query->whereIn('documents.document_type_id', self::switchedOn())
            ->whereExists(fn (QueryBuilder $row) => $row->selectRaw('1')->from('document_counterparties as dcf')->whereColumn('dcf.document_id', 'documents.id')
                ->where('dcf.counterparty_id', $counterparty->merged_into_id ?? $counterparty->id));
    }

    /**
     * Narrows the list of the user (a query that starts with DocumentAccess::listedFor for this user) to the documents
     * without a business partner (milestone 23, part A3, counterparty_id=none): a type with the switch on, no row of
     * a counterparty, and the counterparties already computed (a document waiting for its first computation is not
     * "without" yet). The types come as a list of ids: as a subquery MariaDB joins document_types first and sorts the
     * page in a temporary table (4× slower, CP-148).
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function withoutCounterparty(Builder $query, User $user): Builder
    {
        return $query->whereIn('documents.document_type_id', array_values(array_map('intval', self::switchedOn()->pluck('id')->all())))
            ->whereNotExists(fn (QueryBuilder $row) => $row->selectRaw('1')->from('document_counterparties as dcn')->whereColumn('dcn.document_id', 'documents.id'))
            ->whereNotNull('documents.counterparties_refreshed_at');
    }

    /**
     * The identifiers of the counterparties chosen by hand for documents of types with the switch on (the checks of
     * links compare them instead of the document's own, part A3), company identifiers first, each once; a document
     * without a manual choice is not in the result. Our company is left out by the caller.
     *
     * @param  list<int>  $documentIds
     * @return array<int, list<array{kind: string, value: string}>>
     */
    public function manualIdentifiers(array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }
        $found = [];
        foreach (DB::table('document_counterparties as dc')->join('documents as d', 'd.id', '=', 'dc.document_id')->join('document_types as t', 't.id', '=', 'd.document_type_id')
            ->leftJoin('counterparty_identifiers as i', 'i.counterparty_id', '=', 'dc.counterparty_id')
            ->whereIn('dc.document_id', $documentIds)->where('dc.source', DocumentCounterparty::MANUAL)->where('t.counterparties', true)
            ->orderBy('dc.document_id')->orderByRaw("FIELD(i.kind, 'company', 'vat')")->orderBy('i.id')->get(['dc.document_id', 'i.kind', 'i.value']) as $row) {
            $found[(int) $row->document_id] ??= [];
            if ($row->kind !== null) {
                $found[(int) $row->document_id][$row->kind.'|'.$row->value] ??= ['kind' => (string) $row->kind, 'value' => (string) $row->value];
            }
        }

        return array_map(fn (array $identifiers) => array_values($identifiers), $found);
    }

    /**
     * Whether counterparties are in use (the menu, /api/me): Naše firma is filled in and a type has the switch on.
     */
    public function available(): bool
    {
        return ! $this->ourCompanyMissing() && DocumentType::query()->where('counterparties', true)->exists();
    }

    /**
     * Whether Naše firma is empty: the register is empty then (our own IČO would be a counterparty everywhere).
     */
    public function ourCompanyMissing(): bool
    {
        return $this->appSettings->ourIdentifiers() === [];
    }

    /**
     * The counterparties of the identifiers (steps 2–5 of sync()) per document: an identifier stored is found by kind and
     * value, one whose twin is stored is added to the twin's counterparty, the rest make new counterparties without a
     * name (identifiers of one company together); every identifier is then stored, and a document has the counterparties
     * that hold its identifiers. A new counterparty that ends without an identifier (another run took them meanwhile)
     * goes at once. With the counterparty holding each identifier, by "kind|value" (the names proposed, part A3b).
     *
     * @param  array<int, list<array{kind: string, value: string}>>  $wanted
     * @return array{sets: array<int, list<int>>, owners: array<string, int>}
     */
    private function place(array $wanted): array
    {
        if ($wanted === []) {
            return ['sets' => [], 'owners' => []];
        }
        $owners = $this->owners(self::withTwins(array_merge(...array_values($wanted))));
        $now = Carbon::now();
        $planned = [];
        $created = [];
        foreach ($wanted as $identifiers) {
            $missing = [];
            foreach ($identifiers as $identifier) {
                if (isset($owners[self::key($identifier)])) {
                    continue;
                }
                $owner = self::firstOwner([$identifier], $owners);
                if ($owner === null) {
                    $missing[] = $identifier;

                    continue;
                }
                $owners[self::key($identifier)] = $owner;
                $planned[self::key($identifier)] = [...$identifier, 'counterparty_id' => $owner];
            }
            foreach (self::companies($missing) as $company) {
                $id = (int) DB::table('counterparties')->insertGetId(['created_at' => $now, 'updated_at' => $now]);
                $created[] = $id;
                foreach ($company as $identifier) {
                    $owners[self::key($identifier)] = $id;
                    $planned[self::key($identifier)] = [...$identifier, 'counterparty_id' => $id];
                }
            }
        }
        if ($planned !== []) {
            DB::table('counterparty_identifiers')->insertOrIgnore(array_values(array_map(fn (array $row) => [...$row, 'added_by' => null, 'created_at' => $now], $planned)));
            $stored = $this->owners(array_values(array_map(fn (array $row) => ['kind' => $row['kind'], 'value' => $row['value']], $planned)));
            $owners = [...$owners, ...$stored];
            $empty = array_values(array_diff($created, $stored));
            if ($empty !== []) {
                DB::table('counterparties')->whereIn('id', $empty)->delete();
            }
        }

        $sets = [];
        foreach ($wanted as $documentId => $identifiers) {
            $set = [];
            foreach ($identifiers as $identifier) {
                $owner = $owners[self::key($identifier)] ?? null;
                if ($owner !== null) {
                    $set[$owner] = $owner;
                }
            }
            $sets[$documentId] = array_values($set);
        }

        return ['sets' => $sets, 'owners' => $owners];
    }

    /**
     * The names the documents propose (part A3b, the decision of the user of 2026-11-13) for the counterparties of their
     * identifiers, as in sync(): per counterparty the first name of the first document (by id) that has it among its
     * identifiers without ours, cleaned like a name of a person (proposable()). A proposal goes only to a counterparty
     * without a name, not merged and holding no identifier of our company; it is read under a lock and written only while
     * the name is still null, so of two runs proposing at once only one name stays and a name is never overwritten. No
     * person (named_by null) and no audit: the name waits for a person to confirm or correct it.
     *
     * @param  array<int, list<array{kind: string, value: string, name: string}>>  $names
     * @param  array<int, list<array{kind: string, value: string}>>  $wanted  the identifiers of each document synchronized, without ours, by document id
     * @param  array<string, int>  $owners  the counterparty holding each of them, by "kind|value"
     * @param  list<array{kind: string, value: string}>  $ours
     */
    private function propose(array $names, array $wanted, array $owners, array $ours, Carbon $now): void
    {
        $proposed = [];
        foreach ($wanted as $documentId => $identifiers) {
            $keys = array_map(fn (array $identifier) => self::key($identifier), $identifiers);
            foreach ($names[$documentId] ?? [] as $name) {
                $owner = in_array(self::key($name), $keys, true) ? ($owners[self::key($name)] ?? null) : null;
                $clean = self::proposable($name['name']);
                if ($owner !== null && $clean !== null) {
                    $proposed[$owner] ??= $clean;
                }
            }
        }
        if ($proposed === []) {
            return;
        }
        $unnamed = array_map('intval', DB::table('counterparties')->whereIn('id', array_keys($proposed))->whereNull('name')->whereNull('merged_into_id')->orderBy('id')->lockForUpdate()->pluck('id')->all());
        if ($unnamed !== [] && $ours !== []) {
            $held = [];
            foreach (DB::table('counterparty_identifiers')->whereIn('counterparty_id', $unnamed)->orderBy('id')->get(['counterparty_id', 'kind', 'value']) as $row) {
                $held[(int) $row->counterparty_id][] = ['kind' => (string) $row->kind, 'value' => (string) $row->value];
            }
            $unnamed = array_values(array_filter($unnamed, fn (int $id) => CompanyIdentifiers::without($held[$id] ?? [], $ours) === ($held[$id] ?? [])));
        }
        foreach ($unnamed as $id) {
            DB::table('counterparties')->where('id', $id)->whereNull('name')->whereNull('merged_into_id')
                ->update(['name' => $proposed[$id], 'name_source' => Counterparty::NAME_FROM_DOCUMENT, 'named_by' => null, 'updated_at' => $now]);
        }
    }

    /**
     * Which counterparty holds each of the identifiers, by "kind|value", read with a lock: the latest committed rows, and
     * a gap lock where an identifier is missing, so another transaction cannot add it before this one ends.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return array<string, int>
     */
    private function owners(array $identifiers): array
    {
        if ($identifiers === []) {
            return [];
        }
        $wanted = [];
        foreach ($identifiers as $identifier) {
            $wanted[self::key($identifier)] = true;
        }
        $owners = [];
        foreach (DB::table('counterparty_identifiers')->whereIn('kind', array_values(array_unique(array_column($identifiers, 'kind'))))
            ->whereIn('value', array_values(array_unique(array_column($identifiers, 'value'))))->lockForUpdate()->get(['kind', 'value', 'counterparty_id']) as $row) {
            $key = $row->kind.'|'.$row->value;
            if (isset($wanted[$key])) {
                $owners[$key] = (int) $row->counterparty_id;
            }
        }

        return $owners;
    }

    /**
     * Deletes the counterparties among those given (which lost a row) that nothing keeps: no row of a document, no name
     * (a name a document only proposed, part A3b, keeps nothing), no identifier a person added, no remembered name
     * ($keep), not merged and nothing merged into them.
     *
     * @param  list<int>  $counterpartyIds
     * @param  list<int>  $keep
     */
    private function deleteOrphans(array $counterpartyIds, array $keep): void
    {
        $candidates = array_values(array_diff($counterpartyIds, array_map('intval', $keep)));
        if ($candidates === []) {
            return;
        }
        $unnamed = array_map('intval', DB::table('counterparties')->whereIn('id', $candidates)->where(fn (QueryBuilder $q) => $q->whereNull('name')->orWhere('name_source', Counterparty::NAME_FROM_DOCUMENT))
            ->whereNull('merged_into_id')->orderBy('id')->lockForUpdate()->pluck('id')->all());
        if ($unnamed === []) {
            return;
        }
        $kept = [
            ...DB::table('document_counterparties')->whereIn('counterparty_id', $unnamed)->lockForUpdate()->pluck('counterparty_id')->all(),
            ...DB::table('counterparty_identifiers')->whereIn('counterparty_id', $unnamed)->whereNotNull('added_by')->lockForUpdate()->pluck('counterparty_id')->all(),
            ...DB::table('counterparties')->whereIn('merged_into_id', $unnamed)->lockForUpdate()->pluck('merged_into_id')->all(),
        ];
        $orphans = array_values(array_diff($unnamed, array_map('intval', $kept)));
        if ($orphans !== []) {
            DB::table('counterparties')->whereIn('id', $orphans)->delete();
        }
    }

    /**
     * Names the counterparty in the transaction of the caller: a named one only by the administrator or by the system
     * without a user, never a merged one; a name a document only proposed (part A3b) counts as none, and the same name
     * confirms it. The name of a person, or of the system without a user, is final. Audit without the name.
     */
    private function rename(?Request $request, int $counterpartyId, string $name, ?User $user): Counterparty
    {
        $locked = $this->locked($counterpartyId);
        $proposed = $locked->nameProposed();
        if ($locked->name !== null && ! $proposed && $user !== null && ! $user->isAdmin()) {
            throw new CounterpartyException('not_allowed', 403);
        }
        if ($locked->name === $name && ! $proposed) {
            return $locked;
        }
        $event = $locked->name === null || $proposed ? AuditEventType::CounterpartyNamed : AuditEventType::CounterpartyRenamed;
        $locked->forceFill(['name' => $name, 'name_source' => $user === null ? Counterparty::NAME_FROM_SYSTEM : Counterparty::NAME_FROM_PERSON, 'named_by' => $user?->id])->save();
        $this->audit->recordCounterparty($request, $event, $locked->id);

        return $locked;
    }

    /**
     * The counterparty under a row lock (404 when it is gone, 422 merged when it was merged meanwhile).
     */
    private function locked(int $counterpartyId): Counterparty
    {
        $locked = Counterparty::query()->lockForUpdate()->find($counterpartyId);
        if (! $locked instanceof Counterparty) {
            throw new CounterpartyException('not_found', 404);
        }
        if ($locked->merged_into_id !== null) {
            throw new CounterpartyException('merged');
        }

        return $locked;
    }

    /**
     * The documents with rows of the counterparty of the source (manual or auto; either without a source, for the queued
     * recomputation of part A3), by id.
     *
     * @return list<int>
     */
    public function documentsOf(int $counterpartyId, ?string $source = null): array
    {
        return array_values(array_map('intval', DB::table('document_counterparties')->where('counterparty_id', $counterpartyId)->when($source !== null, fn (QueryBuilder $q) => $q->where('source', $source))
            ->orderBy('document_id')->pluck('document_id')->all()));
    }

    /**
     * The counterparty an id stands for now (a system read for the queued recomputation of part A3): the target of a
     * merged one (a merge moves the counterparties merged into the source to its target, so one step is enough),
     * otherwise the id itself, also when it is gone.
     */
    public function currentId(int $counterpartyId): int
    {
        $target = DB::table('counterparties')->where('id', $counterpartyId)->value('merged_into_id');

        return $target === null ? $counterpartyId : (int) $target;
    }

    /**
     * The identifiers of the counterparties, company identifiers first, by counterparty.
     *
     * @param  list<int>  $counterpartyIds
     * @return array<int, list<array{id: int, kind: string, value: string, by_person: bool}>>
     */
    private function identifiersOf(array $counterpartyIds): array
    {
        $found = [];
        if ($counterpartyIds === []) {
            return $found;
        }
        foreach (DB::table('counterparty_identifiers')->whereIn('counterparty_id', $counterpartyIds)->orderByRaw("FIELD(kind, 'company', 'vat')")->orderBy('id')->get(['id', 'counterparty_id', 'kind', 'value', 'added_by']) as $row) {
            $found[(int) $row->counterparty_id][] = ['id' => (int) $row->id, 'kind' => (string) $row->kind, 'value' => (string) $row->value, 'by_person' => $row->added_by !== null];
        }

        return $found;
    }

    /**
     * The number of documents of each counterparty the user finds in lists of types with the switch on.
     *
     * @param  list<int>  $counterpartyIds
     * @return array<int, int>
     */
    private function counts(User $user, array $counterpartyIds): array
    {
        if ($counterpartyIds === []) {
            return [];
        }

        return array_map('intval', DB::table('document_counterparties')->whereIn('counterparty_id', $counterpartyIds)->whereIn('document_id', $this->listed($user))
            ->groupBy('counterparty_id')->selectRaw('counterparty_id, COUNT(*) AS documents')->pluck('documents', 'counterparty_id')->all());
    }

    /**
     * The ids of the documents the user finds in lists (DocumentAccess::listedFor) of types with the switch on.
     *
     * @return Builder<Document>
     */
    private function listed(User $user): Builder
    {
        return $this->access->listedFor(Document::query(), $user)->whereIn('documents.document_type_id', self::switchedOn())->select('documents.id');
    }

    /**
     * The types with the switch Protistrany on.
     *
     * @return Builder<DocumentType>
     */
    private static function switchedOn(): Builder
    {
        return DocumentType::query()->where('counterparties', true)->select('id');
    }

    private function switchedOnFor(Document $document): bool
    {
        return (bool) DocumentType::query()->whereKey($document->document_type_id)->value('counterparties');
    }

    /**
     * Locks the rows of the counterparties (milestone 31, T3) and counts those that are not merged. choose() and
     * wouldChange() take it before the rows of the document's counterparties, the order of merge() (counterparties,
     * then rows of documents): locking the rows first would let a merge hold the counterparty and wait for the rows.
     *
     * @param  list<int>  $counterpartyIds
     */
    private function lockCounterparties(array $counterpartyIds): int
    {
        return DB::table('counterparties')->whereIn('id', $counterpartyIds)->whereNull('merged_into_id')->lockForUpdate()->count();
    }

    /**
     * The rows of the counterparties of the document with their source, read with a lock (FOR UPDATE reads what is
     * committed now, also when the transaction read the table before).
     *
     * @return Collection<int, \stdClass>
     */
    private function lockedRowsOf(int $documentId): Collection
    {
        return DB::table('document_counterparties')->where('document_id', $documentId)->lockForUpdate()->get(['counterparty_id', 'source']);
    }

    /**
     * The source of the rows of a document: manual when one of them is a manual choice, auto when there are only
     * automatic ones, null without a row.
     *
     * @param  Collection<int, \stdClass>  $rows
     */
    private static function sourceOf(Collection $rows): ?string
    {
        return match (true) {
            $rows->contains('source', DocumentCounterparty::MANUAL) => DocumentCounterparty::MANUAL,
            $rows->isNotEmpty() => DocumentCounterparty::AUTO,
            default => null,
        };
    }

    /**
     * The counterparties of the rows, sorted.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<int>
     */
    private static function idsOf(Collection $rows): array
    {
        $ids = array_values(array_map('intval', $rows->pluck('counterparty_id')->all()));
        sort($ids);

        return $ids;
    }

    /**
     * Whether the rows already are a manual choice of exactly these counterparties (sorted): choosing them again
     * changes nothing.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @param  list<int>  $chosen
     */
    private static function sameChoice(Collection $rows, array $chosen): bool
    {
        return self::sourceOf($rows) === DocumentCounterparty::MANUAL && self::idsOf($rows) === $chosen;
    }

    /**
     * A manual choice needs the switch of the document's type (409 counterparties_off) and Naše firma (409
     * our_company_missing).
     */
    public function guard(Document $document): void
    {
        if (! $this->switchedOnFor($document)) {
            throw new CounterpartyException('counterparties_off', 409);
        }
        if ($this->ourCompanyMissing()) {
            throw new CounterpartyException('our_company_missing', 409);
        }
    }

    /**
     * A name cleaned like a remembered name (DocumentLinks::cleanName: tags, control, zero-width and bidi characters out,
     * whitespace collapsed), cut to Counterparty::MAX characters; 422 name with fewer than two characters or without a
     * letter or a digit.
     */
    private static function cleanName(string $name): string
    {
        return self::proposable($name) ?? throw new CounterpartyException('name');
    }

    /**
     * A name cleaned as cleanName() cleans it, or null where cleanName() refuses it (a name a document proposes, part
     * A3b, is then left out).
     */
    private static function proposable(string $name): ?string
    {
        $clean = trim(mb_substr(RelationHints::clean($name), 0, Counterparty::MAX));

        return mb_strlen($clean) < 2 || preg_match('/[\p{L}\p{N}]/u', $clean) !== 1 ? null : $clean;
    }

    /**
     * Whether a name read with its source is only a proposal of a document (part A3b), as Counterparty::nameProposed().
     */
    private static function proposed(mixed $name, mixed $source): bool
    {
        return $name !== null && $source === Counterparty::NAME_FROM_DOCUMENT;
    }

    /**
     * The identifiers a query of the register stands for: every kind it normalizes as, with the twins.
     *
     * @return list<array{kind: string, value: string}>
     */
    private static function searchedIdentifiers(string $q): array
    {
        $found = [];
        foreach ([CompanyIdentifiers::COMPANY, CompanyIdentifiers::VAT] as $kind) {
            $value = CompanyIdentifiers::normalize($kind, $q);
            if ($value !== null) {
                $found = [...$found, ...self::twins(['kind' => $kind, 'value' => $value])];
            }
        }

        return self::distinct($found);
    }

    /**
     * The identifier first, then the one CompanyIdentifiers::same() matches under the other kind: an IČO of 8 digits and
     * the Czech DIČ CZ + the same digits.
     *
     * @param  array{kind: string, value: string}  $identifier
     * @return list<array{kind: string, value: string}>
     */
    private static function twins(array $identifier): array
    {
        $twins = [['kind' => $identifier['kind'], 'value' => $identifier['value']]];
        if ($identifier['kind'] === CompanyIdentifiers::COMPANY && preg_match('/^\d{8}$/', $identifier['value']) === 1) {
            $twins[] = ['kind' => CompanyIdentifiers::VAT, 'value' => 'CZ'.$identifier['value']];
        } elseif ($identifier['kind'] === CompanyIdentifiers::VAT && preg_match('/^CZ(\d{8})$/', $identifier['value'], $digits) === 1) {
            $twins[] = ['kind' => CompanyIdentifiers::COMPANY, 'value' => $digits[1]];
        }

        return $twins;
    }

    /**
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<array{kind: string, value: string}>
     */
    private static function withTwins(array $identifiers): array
    {
        return self::distinct(array_merge([], ...array_map(fn (array $identifier) => self::twins($identifier), $identifiers)));
    }

    /**
     * The counterparty of the first identifier that has one, by the identifier itself or its twin.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @param  array<string, int>  $owners
     */
    private static function firstOwner(array $identifiers, array $owners): ?int
    {
        foreach ($identifiers as $identifier) {
            foreach (self::twins($identifier) as $twin) {
                if (isset($owners[self::key($twin)])) {
                    return $owners[self::key($twin)];
                }
            }
        }

        return null;
    }

    /**
     * The identifiers split into companies: those that CompanyIdentifiers::same() matches together.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<list<array{kind: string, value: string}>>
     */
    private static function companies(array $identifiers): array
    {
        $companies = [];
        foreach ($identifiers as $identifier) {
            foreach ($companies as $n => $company) {
                foreach ($company as $member) {
                    if (CompanyIdentifiers::same($identifier, $member)) {
                        $companies[$n][] = $identifier;

                        continue 3;
                    }
                }
            }
            $companies[] = [$identifier];
        }

        return array_values($companies);
    }

    /**
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<array{kind: string, value: string}>
     */
    private static function distinct(array $identifiers): array
    {
        $distinct = [];
        foreach ($identifiers as $identifier) {
            $distinct[self::key($identifier)] ??= ['kind' => $identifier['kind'], 'value' => $identifier['value']];
        }

        return array_values($distinct);
    }

    /**
     * The identifiers normalized as the reader normalizes them, those of no kind or no valid value left out.
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<array{kind: string, value: string}>
     */
    private static function normalized(array $identifiers): array
    {
        $normalized = [];
        foreach ($identifiers as $identifier) {
            $value = in_array($identifier['kind'], [CompanyIdentifiers::COMPANY, CompanyIdentifiers::VAT], true) ? CompanyIdentifiers::normalize($identifier['kind'], $identifier['value']) : null;
            if ($value !== null) {
                $normalized[] = ['kind' => $identifier['kind'], 'value' => $value];
            }
        }

        return $normalized;
    }

    /**
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @return list<array{kind: string, value: string}>
     */
    private static function companyFirst(array $identifiers): array
    {
        return [...array_values(array_filter($identifiers, fn (array $identifier) => $identifier['kind'] === CompanyIdentifiers::COMPANY)),
            ...array_values(array_filter($identifiers, fn (array $identifier) => $identifier['kind'] !== CompanyIdentifiers::COMPANY))];
    }

    /**
     * @param  array{kind: string, value: string}  $identifier
     */
    private static function key(array $identifier): string
    {
        return $identifier['kind'].'|'.$identifier['value'];
    }
}
