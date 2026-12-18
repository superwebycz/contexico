<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentBatchDryRun;
use App\Documents\DocumentBatches;
use App\Documents\DocumentBatchException;
use App\Documents\DocumentBatchPresenter;
use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Documents\DocumentBatchSelection;
use App\Documents\DocumentBatchSettings;
use App\Documents\DocumentBatchStarter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DocumentBatchItemsRequest;
use App\Http\Requests\Api\DocumentBatchRequest;
use App\Http\Requests\Api\DocumentBatchUndoRequest;
use App\Models\DocumentBatch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bulk changes of documents (milestone 31, T6, T10, T11, T13): the dry run before the confirmation, the start, the
 * stop, the detail of a change, its skipped documents page by page and the overview with the last changes of the
 * reader. The order of the answers of the dry run and the start is 404 of the criteria of a filter (the request
 * evaluates them first), 422 of the shape of the request, 409 of the state (our_company_missing, then batch_running
 * without the lock), 422 of the content of the selection (the refusals of the criteria, too_many) and of the value,
 * 503 filter_timeout of a slow filter of a field, for the start 409 selection_changed and 409 batch_running again
 * under the lock of the start; the dry run answers 200 and writes nothing, a start 200 with the change finished in
 * the request or 202 with the change the queue goes on with. A change of someone else is 404 (the binding), a stop of
 * a change no longer queued or running 409 not_active. The undo of a change (T12) has its dry run ({undo_of}) and its
 * start: 404 for a change the reader does not reach, 422 of the shape, 409 undo_not_allowed unless the reader may
 * undo it (DocumentBatch::undoableBy()), 409 our_company_missing, 409 batch_running, 409 selection_changed, under the
 * lock of the start 409 batch_running and undo_not_allowed again; the limit of the settings does not apply. The
 * documents come only through DocumentBatches; this controller names none.
 */
class DocumentBatchController extends Controller
{
    /**
     * The selection and the limit; the rules are resolved per run (preview(), store()).
     */
    public function __construct(private readonly DocumentBatches $batches, private readonly DocumentBatchSettings $settings) {}

    /**
     * The overview for every signed-in user: the last changes of the reader (every change for an administrator), the
     * active change of the installation as its state and progress, and the limit of a change with the size of a small
     * one (meta).
     */
    public function index(Request $request, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json($presenter->overview($user));
    }

    /**
     * The detail of a change of the reader (any change for an administrator; the binding answers 404 otherwise).
     */
    public function show(Request $request, DocumentBatch $documentBatch, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $presenter->detail($documentBatch, $user)]);
    }

    /**
     * Starts the change the dry run showed (T6): the state (our_company_missing, an active change), the selection
     * evaluated once, outside the lock of the start, the value, then the same documents with the same action as the
     * fingerprint and the expected count of the dry run (409 selection_changed otherwise); the change and its items are
     * written under the lock of the start. A small change (at most contexico.document_batches.sync_max documents) runs
     * in this request for at most sync_seconds and answers 200 when it is over, 202 when the queue goes on with the
     * rest; a larger one answers 202 at once, queued.
     */
    public function store(DocumentBatchRequest $request, DocumentBatchRules $rules, DocumentBatchStarter $starter, DocumentBatchProcessor $processor, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $this->user($request);
        $rules->guard($request->action());
        $starter->ensureIdle($user);
        $selection = $this->selection($request, $user);
        $action = $rules->action($user, $request->action(), $request->value());
        if (count($selection->ids) !== $request->expectedCount() || ! hash_equals(DocumentBatches::fingerprint($selection->ids, $action->subject()), $request->fingerprint())) {
            throw new DocumentBatchException('selection_changed', 409);
        }
        $batch = $starter->start($user, $request->ip(), $selection, $action);
        $over = $batch->status !== DocumentBatch::QUEUED && $processor->runInRequest($batch, $action);

        return response()->json(['data' => $presenter->detail($batch->refresh(), $user)], $over ? 200 : 202);
    }

    /**
     * Starts the undo of a change of the reader (any change for an administrator; the binding answers 404 otherwise)
     * that its dry run showed (T12): whether the reader may undo it, the state, the documents the change changed and
     * the fingerprint of the undo with the expected count of its dry run (409 selection_changed otherwise); the undo
     * and its items are written under the lock of the start, in the name of the reader. It runs in this request like a
     * change (200 when it is over, 202 when the queue goes on with it).
     */
    public function undo(DocumentBatchUndoRequest $request, DocumentBatch $documentBatch, DocumentBatchRules $rules, DocumentBatchStarter $starter, DocumentBatchProcessor $processor, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        self::ensureUndoable($documentBatch, $user);
        $rules->guard($documentBatch->action);
        $starter->ensureIdle($user);
        $undo = $rules->undo($documentBatch);
        if (count($undo->ids) !== $request->expectedCount() || ! hash_equals($undo->fingerprint(), $request->fingerprint())) {
            throw new DocumentBatchException('selection_changed', 409);
        }
        $batch = $starter->startUndo($user, $request->ip(), $undo);
        $over = $batch->status !== DocumentBatch::QUEUED && $processor->runInRequest($batch, $undo->action);

        return response()->json(['data' => $presenter->detail($batch->refresh(), $user)], $over ? 200 : 202);
    }

    /**
     * Stops a queued or running change of the reader (any change for an administrator; the binding answers 404
     * otherwise) after the document in progress (T11): its pending documents stay as they are, skipped as stopped;
     * 409 not_active when the change is no longer queued or running.
     */
    public function stop(Request $request, DocumentBatch $documentBatch, DocumentBatchProcessor $processor, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        if (! $processor->stop($documentBatch, $user, $request)) {
            throw new DocumentBatchException('not_active', 409);
        }

        return response()->json(['data' => $presenter->detail($documentBatch->refresh(), $user)]);
    }

    /**
     * The skipped documents of a change of the reader (refinement 16), DocumentBatchPresenter::ITEMS_PER_PAGE a page in
     * the order of the processing: {id, name, reason} of those the reader finds in the list today, the others only
     * counted as not_found.
     */
    public function items(DocumentBatchItemsRequest $request, DocumentBatch $documentBatch, DocumentBatchPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json($presenter->skipped($documentBatch, $user, $request->page()));
    }

    /**
     * What the change would do: the counts, the samples, the expected count and the fingerprint for the start. The
     * rules are resolved for this run only and shared by the checks of the whole action and the dry run, so the schema
     * of a type version is read once. With undo_of, what the undo of that change would do (T12): 404 for a change the
     * reader does not reach, 409 undo_not_allowed, 409 our_company_missing.
     */
    public function preview(DocumentBatchRequest $request, DocumentBatchRules $rules): JsonResponse
    {
        $user = $this->user($request);
        $undoOf = $request->undoOf();
        if ($undoOf !== null) {
            $original = DocumentBatch::query()->readableBy($user)->findOrFail($undoOf);
            self::ensureUndoable($original, $user);
            $rules->guard($original->action);

            return response()->json(['data' => (new DocumentBatchDryRun($this->batches, $rules))->undo($user, $rules->undo($original))]);
        }
        $rules->guard($request->action());
        $selection = $this->selection($request, $user);
        $action = $rules->action($user, $request->action(), $request->value());

        return response()->json(['data' => (new DocumentBatchDryRun($this->batches, $rules))->run($user, $selection, $action)]);
    }

    /**
     * The documents of the request, evaluated once: the ticked ids, or every document by the criteria of the filter,
     * within the limit of the settings.
     */
    private function selection(DocumentBatchRequest $request, User $user): DocumentBatchSelection
    {
        $limit = $this->settings->limit();

        return $request->mode() === DocumentBatch::SELECTION_IDS
            ? $this->batches->selectIds($user, $request->ids(), $limit)
            : $this->batches->selectFilter($request->criteria(), $limit);
    }

    /**
     * 409 undo_not_allowed unless the user may undo the change now (T12).
     *
     * @throws DocumentBatchException
     */
    private static function ensureUndoable(DocumentBatch $batch, User $user): void
    {
        if (! $batch->undoableBy($user)) {
            throw new DocumentBatchException('undo_not_allowed', 409);
        }
    }

    /**
     * The signed-in user of the request.
     */
    private function user(DocumentBatchRequest $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
