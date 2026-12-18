<?php

namespace App\Http\Controllers\Ext;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use App\Storage\DocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Approval progress (approvals:read, without comments) and attachment download (files:read) for modules.
 */
class DocumentExtrasController extends Controller
{
    public function __construct(private readonly DocumentStorage $storage, private readonly AuditLog $audit) {}

    public function approval(int $id): JsonResponse
    {
        $document = Document::query()->with(['approvalInstances.submitter:id,name', 'approvalInstances.steps.decider:id,name', 'approvalInstances.steps.approvers:id,name'])->findOrFail($id);

        return response()->json(['data' => [
            'document_id' => $document->id,
            'status' => $document->status,
            'rounds' => $document->approvalInstances->map(fn (ApprovalInstance $instance) => [
                'round' => $instance->round,
                'status' => $instance->status->value,
                'submitted_by' => ['id' => $instance->submitter->id, 'name' => $instance->submitter->name],
                'submitted_at' => $instance->submitted_at?->toJSON(),
                'finished_at' => $instance->finished_at?->toJSON(),
                'steps' => $instance->steps->map(fn (ApprovalStep $step) => [
                    'level_order' => $step->level_order,
                    'name' => $step->name,
                    'status' => $step->status->value,
                    'decided_by' => $step->decider === null ? null : ['id' => $step->decider->id, 'name' => $step->decider->name],
                    'decided_at' => $step->decided_at?->toJSON(),
                    'approvers' => $step->approvers->map(fn (User $approver) => ['id' => $approver->id, 'name' => $approver->name])->values(),
                ])->values(),
            ])->values(),
        ]]);
    }

    public function download(Request $request, int $id, int $fileId): StreamedResponse
    {
        $document = Document::query()->findOrFail($id);
        $file = DocumentFile::query()->where('document_id', $document->id)->findOrFail($fileId);
        abort_if($file->isRemoved(), 404);

        $stream = $this->storage->readStream($file->storage_key);
        $this->audit->record($request, AuditEventType::FileDownloaded, $document, ['file_id' => $file->id, 'original_name' => $file->original_name, 'mime_type' => $file->mime_type, 'size' => $file->size]);

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) $file->size,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
