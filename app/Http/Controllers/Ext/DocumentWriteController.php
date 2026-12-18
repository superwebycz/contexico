<?php

namespace App\Http\Controllers\Ext;

use App\Audit\AuditLog;
use App\Documents\AttachmentStore;
use App\Documents\DocumentCreator;
use App\Documents\DocumentUpdater;
use App\Enums\AuditEventType;
use App\ExtApi\ClientContext;
use App\ExtApi\DocumentPresenter;
use App\ExtApi\ExtApiException;
use App\Extraction\FileTextQueue;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ext\StoreClientDocumentRequest;
use App\Http\Requests\Ext\UpdateClientDocumentRequest;
use App\Http\Requests\Ext\UploadClientFileRequest;
use App\Models\Document;
use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes of modules through the same services and validation as the web UI: drafts created on behalf of an
 * active user (who becomes the author), edits and attachments only of drafts this client created.
 */
class DocumentWriteController extends Controller
{
    private const RELATIONS = ['type:id,name,code', 'department:id,name', 'author:id,name', 'activeFiles.text'];

    public function __construct(private readonly DocumentCreator $creator, private readonly DocumentUpdater $updater, private readonly AttachmentStore $attachments, private readonly FileTextQueue $texts, private readonly AuditLog $audit) {}

    public function store(StoreClientDocumentRequest $request): JsonResponse
    {
        $client = ClientContext::of($request);
        $key = $request->header('Idempotency-Key');
        $hash = hash('sha256', (string) json_encode($request->validated()));

        if ($key !== null) {
            if (preg_match('/^[\x21-\x7E]{8,64}$/', $key) !== 1) {
                throw new ExtApiException(422, 'invalid_idempotency_key', 'Idempotency-Key must have 8–64 visible characters.');
            }

            $existing = IdempotencyKey::query()->where('api_client_id', $client->id)->where('key', $key)->where('expires_at', '>', Carbon::now())->first();

            if ($existing !== null) {
                if ($existing->request_hash !== $hash) {
                    throw new ExtApiException(422, 'idempotency_key_reuse', 'The Idempotency-Key was used with a different request.');
                }

                return response()->json(['data' => DocumentPresenter::detail(Document::query()->with(self::RELATIONS)->findOrFail($existing->document_id))]);
            }
        }

        $author = User::query()->findOrFail($request->integer('on_behalf_of_user_id'));

        try {
            $document = DB::transaction(function () use ($request, $client, $author, $key, $hash) {
                $document = $this->creator->create($request, $author, $request->documentType(), $request->integer('department_id'), (string) $request->validated('name'), $request->metadata(), $client->id, $request->summary());

                if ($key !== null) {
                    IdempotencyKey::query()->where('api_client_id', $client->id)->where('key', $key)->delete();
                    (new IdempotencyKey)->forceFill(['api_client_id' => $client->id, 'key' => $key, 'request_hash' => $hash, 'document_id' => $document->id, 'expires_at' => Carbon::now()->addDay()])->save();
                }

                return $document;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ExtApiException(409, 'idempotency_conflict', 'A request with the same Idempotency-Key is in progress.');
        }

        return response()->json(['data' => DocumentPresenter::detail($document->load(self::RELATIONS))], 201);
    }

    public function update(UpdateClientDocumentRequest $request): JsonResponse
    {
        $document = $this->document($request->route('document'));
        $this->updater->update($request, $document, (string) $request->validated('name'), $request->integer('department_id'), $request->metadata(), ['on_behalf_of_user_id' => $document->created_by], $request->summary());

        return response()->json(['data' => DocumentPresenter::detail($document->refresh()->load(self::RELATIONS))]);
    }

    public function upload(UploadClientFileRequest $request): JsonResponse
    {
        $document = $this->document($request->route('document'));
        $stored = $this->attachments->store($request->uploadedFile()->getPathname());

        try {
            $file = DB::transaction(function () use ($request, $document, $stored) {
                $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
                abort_unless($locked->isEditable(), 409, 'Only draft or rejected documents can be changed.');
                $file = $this->attachments->attach($locked, $stored, $request->originalName(), $request->mimeType(), $locked->created_by);
                $this->audit->record($request, AuditEventType::FileUploaded, $locked, ['file_id' => $file->id, 'original_name' => $file->original_name, 'mime_type' => $file->mime_type, 'size' => $file->size, 'on_behalf_of_user_id' => $locked->created_by]);

                return $file;
            });
        } catch (Throwable $e) {
            $this->attachments->discard($stored['storage_key']);

            throw $e;
        }

        rescue(fn () => $this->texts->enqueue($file));

        return response()->json(['data' => ['id' => $file->id, 'name' => $file->original_name, 'size' => $file->size, 'mime_type' => $file->mime_type]], 201);
    }

    private function document(mixed $document): Document
    {
        abort_unless($document instanceof Document, 404);

        return $document;
    }
}
