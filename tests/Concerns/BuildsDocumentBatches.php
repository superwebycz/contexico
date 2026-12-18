<?php

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

/**
 * Milestone 31, part B: the dry run and the start of a bulk change over the API as the screen sends them, and a change
 * left in the database as another start would leave it (queued or running, some items processed). Part C: the dry run
 * and the start of the undo of a change.
 */
trait BuildsDocumentBatches
{
    /**
     * The data of the dry run of the action over the selection as the user.
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    protected function dryRun(User $user, array $selection, string $action, array $value): array
    {
        Sanctum::actingAs($user);
        $data = $this->postJson('/api/document-batches/preview', ['selection' => $selection, 'action' => $action, 'value' => $value])->assertOk()->json('data');
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * Starts the change the dry run of the same body showed (its expected count and fingerprint, unless $sent gives
     * others), as the user.
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $sent  replaces parts of the body of the start
     * @return TestResponse<Response>
     */
    protected function startBatch(User $user, array $selection, string $action, array $value, array $sent = []): TestResponse
    {
        $dryRun = $this->dryRun($user, $selection, $action, $value);

        return $this->postJson('/api/document-batches', [...['selection' => $selection, 'action' => $action, 'value' => $value, 'expected_count' => $dryRun['expected_count'], 'fingerprint' => $dryRun['fingerprint']], ...$sent]);
    }

    /**
     * The data of the dry run of the undo of the change as the user.
     *
     * @return array<string, mixed>
     */
    protected function undoDryRun(User $user, DocumentBatch $batch): array
    {
        Sanctum::actingAs($user);
        $data = $this->postJson('/api/document-batches/preview', ['undo_of' => $batch->id])->assertOk()->json('data');
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * Starts the undo of the change its dry run showed (its expected count and fingerprint, unless $sent gives others),
     * as the user.
     *
     * @param  array<string, mixed>  $sent  replaces parts of the body of the start
     * @return TestResponse<Response>
     */
    protected function startUndo(User $user, DocumentBatch $batch, array $sent = []): TestResponse
    {
        $dryRun = $this->undoDryRun($user, $batch);

        return $this->postJson('/api/document-batches/'.$batch->id.'/undo', [...['expected_count' => $dryRun['expected_count'], 'fingerprint' => $dryRun['fingerprint']], ...$sent]);
    }

    /**
     * A change of the user over the documents as a start leaves it, in the state, with the first $processed items
     * changed and the others pending, last moved $secondsAgo.
     *
     * @param  list<Document>  $documents
     */
    protected function leftBatch(User $user, array $documents, string $status = DocumentBatch::RUNNING, int $processed = 0, int $secondsAgo = 0): DocumentBatch
    {
        $at = Carbon::now()->subSeconds($secondsAgo);
        $batch = new DocumentBatch;
        $batch->forceFill(['user_id' => $user->id, 'action' => DocumentBatch::DEPARTMENT, 'value' => ['department_id' => $documents[0]->department_id], 'selection' => DocumentBatch::SELECTION_IDS,
            'status' => $status, 'total' => count($documents), 'ip_address' => '198.51.100.20', 'started_at' => $at, 'created_at' => $at, 'updated_at' => $at])->save();
        foreach (array_values($documents) as $index => $document) {
            $item = new DocumentBatchItem;
            $item->forceFill(['document_batch_id' => $batch->id, 'document_id' => $document->id, 'position' => $index + 1, 'outcome' => $index < $processed ? DocumentBatchItem::CHANGED : DocumentBatchItem::PENDING])->save();
        }
        DocumentBatch::query()->whereKey($batch->id)->update(['updated_at' => $at]);

        return $batch->refresh();
    }
}
