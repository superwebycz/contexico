<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Documents\AttachmentStore;
use App\Documents\Thumbnails;
use App\Enums\AuditEventType;
use App\Enums\ExtractionStatus;
use App\Extraction\FileTextQueue;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UploadDocumentFileRequest;
use App\Http\Resources\DocumentFileResource;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Storage\DocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentFileController extends Controller
{
    public function __construct(private readonly AuditLog $audit, private readonly DocumentStorage $storage, private readonly FileTextQueue $texts, private readonly AttachmentStore $attachments, private readonly Thumbnails $thumbnails) {}

    public function index(Document $document): AnonymousResourceCollection
    {
        return DocumentFileResource::collection($document->activeFiles()->get());
    }

    public function store(UploadDocumentFileRequest $request, Document $document): JsonResponse
    {
        abort_unless($document->isEditable(), 409, 'Only draft or rejected documents can be changed.');

        $stored = $this->attachments->store($request->uploadedFile()->getPathname());

        try {
            $file = DB::transaction(function () use ($request, $document, $stored) {
                $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
                abort_unless($locked->isEditable(), 409, 'Only draft or rejected documents can be changed.');

                $file = $this->attachments->attach($locked, $stored, $request->originalName(), $request->mimeType(), (int) $request->user()?->getAuthIdentifier());

                $this->audit->record($request, AuditEventType::FileUploaded, $locked, $this->auditContext($file));

                return $file;
            });
        } catch (Throwable $e) {
            $this->attachments->discard($stored['storage_key']);

            throw $e;
        }

        rescue(fn () => $this->texts->enqueue($file));

        return (new DocumentFileResource($file->load('text')))->response()->setStatusCode(201);
    }

    public function download(Request $request, Document $document, DocumentFile $file): StreamedResponse
    {
        abort_if($file->isRemoved(), 404);

        $stream = $this->storage->readStream($file->storage_key);

        if (! $request->isMethod('HEAD')) {
            $this->audit->record($request, AuditEventType::FileDownloaded, $document, $this->auditContext($file));
        }

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) $file->size,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, Document $document, DocumentFile $file): Response
    {
        Gate::authorize('update', $document);

        DB::transaction(function () use ($request, $document, $file) {
            $lockedDocument = Document::query()->lockForUpdate()->findOrFail($document->id);
            $locked = DocumentFile::query()->lockForUpdate()->findOrFail($file->id);
            abort_if($locked->isRemoved(), 404);
            abort_unless($lockedDocument->isEditable(), 409, 'Only draft or rejected documents can be changed.');

            $locked->forceFill(['removed_at' => now()])->save();
            DocumentFileText::query()->where('document_file_id', $locked->id)->update(['status' => ExtractionStatus::Removed->value, 'content' => null, 'content_truncated' => false, 'error_code' => null]);

            $this->audit->record($request, AuditEventType::FileRemoved, $document, $this->auditContext($locked));
        });

        $this->thumbnails->delete($file->refresh()->thumbnail);
        $file->forceFill(['thumbnail' => null])->save();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditContext(DocumentFile $file): array
    {
        return [
            'file_id' => $file->id,
            'original_name' => $file->original_name,
            'mime_type' => $file->mime_type,
            'size' => $file->size,
        ];
    }
}
