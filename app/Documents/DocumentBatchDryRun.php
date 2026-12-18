<?php

namespace App\Documents;

use App\Enums\DocumentBatchReason;
use App\Models\Document;
use App\Models\User;
use Closure;

/**
 * What a bulk change of documents would do (milestone 31, T5, refinement 9), before the user confirms it: every
 * document of the selection goes through the one check of a document (DocumentBatchRules::check), and the answer
 * counts the documents that change, those already holding the value and the skipped ones by reason, with the names of
 * at most contexico.document_batches.samples documents to change and as many skipped ones, ascending by id. Names
 * are only those of documents of the list of the user; a ticked id the user does not find there is only
 * counted (not_found). The expected count and the fingerprint (DocumentBatches::fingerprint) tie the start to exactly
 * these documents and this action. The dry run of an undo (T12) checks the documents the undone change changed, each
 * by its own action (the value it had before, expecting what the change wrote), with the same counts and samples and
 * the fingerprint of the undo. Nothing is written: no change, no item, no audit.
 */
final class DocumentBatchDryRun
{
    /**
     * The documents come from DocumentBatches; the rules are those of the run (one instance per run).
     */
    public function __construct(private readonly DocumentBatches $batches, private readonly DocumentBatchRules $rules) {}

    /**
     * The dry run of the action over the selection: total (the documents of the selection in the list of the user),
     * not_found, change, unchanged, skipped by reason (in the order of DocumentBatchReason), the samples and
     * expected_count (= total) with the fingerprint for the start.
     *
     * @return array{total: int, not_found: int, change: int, unchanged: int, skipped: object, samples: array{change: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string, reason: string}>}, expected_count: int, fingerprint: string}
     */
    public function run(User $user, DocumentBatchSelection $selection, DocumentBatchAction $action): array
    {
        return $this->tally($user, $selection->ids, $selection->notFound, fn () => $action, DocumentBatches::fingerprint($selection->ids, $action->subject()));
    }

    /**
     * The dry run of the undo (T12) in the shape of run(): the documents the undone change changed that the user finds
     * in the list, each checked by its own action; the others are counted as not_found; expected_count is the number
     * of the documents the change changed and the fingerprint that of the undo.
     *
     * @return array{total: int, not_found: int, change: int, unchanged: int, skipped: object, samples: array{change: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string, reason: string}>}, expected_count: int, fingerprint: string}
     */
    public function undo(User $user, DocumentBatchUndo $undo): array
    {
        return $this->tally($user, $undo->ids, 0, fn (Document $document) => $undo->actionFor($document->id), $undo->fingerprint());
    }

    /**
     * Checks every document of the ids the user finds in the list by its action and counts the outcomes.
     *
     * @param  list<int>  $ids  ascending
     * @param  int  $notFound  ids counted as not found before
     * @param  Closure(Document): DocumentBatchAction  $actionOf  the action of a document
     * @return array{total: int, not_found: int, change: int, unchanged: int, skipped: object, samples: array{change: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string, reason: string}>}, expected_count: int, fingerprint: string}
     */
    private function tally(User $user, array $ids, int $notFound, Closure $actionOf, string $fingerprint): array
    {
        $max = max(0, (int) config('contexico.document_batches.samples'));
        $change = 0;
        $unchanged = 0;
        $skipped = [];
        $samples = ['change' => [], 'skipped' => []];
        $seen = 0;
        foreach ($this->batches->listedDocuments($user, $ids) as $document) {
            $seen++;
            $action = $actionOf($document);
            $verdict = $this->rules->check($user, $document, $action);
            if ($verdict->reason !== null) {
                $skipped[$verdict->reason->value] = ($skipped[$verdict->reason->value] ?? 0) + 1;
                if (count($samples['skipped']) < $max) {
                    $samples['skipped'][] = ['id' => $document->id, 'name' => $document->name, 'reason' => $verdict->reason->value];
                }
            } elseif ($verdict->outcome === DocumentBatchVerdict::UNCHANGED) {
                $unchanged++;
            } else {
                $change++;
                if (count($samples['change']) < $max) {
                    $samples['change'][] = ['id' => $document->id, 'name' => $document->name];
                }
            }
        }
        $ordered = [];
        foreach (DocumentBatchReason::cases() as $reason) {
            if (isset($skipped[$reason->value])) {
                $ordered[$reason->value] = $skipped[$reason->value];
            }
        }

        return [
            'total' => $seen,
            'not_found' => $notFound + count($ids) - $seen,
            'change' => $change,
            'unchanged' => $unchanged,
            'skipped' => (object) $ordered,
            'samples' => $samples,
            'expected_count' => count($ids),
            'fingerprint' => $fingerprint,
        ];
    }
}
