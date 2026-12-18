<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The single way a document comes into existence (POST /api/documents and filing of an incoming item).
 * Input is validated beforehand by StoreDocumentRequest; the new document is always a draft.
 */
class DocumentCreator
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $metadata  normalized metadata of the current type version
     * @param  int|null  $clientId  the module client creating the document on behalf of $author
     */
    public function create(Request $request, User $author, DocumentType $type, int $departmentId, string $name, array $metadata, ?int $clientId = null, ?string $summary = null): Document
    {
        $summary = Summary::clean($summary);

        return DB::transaction(function () use ($request, $author, $type, $departmentId, $name, $metadata, $clientId, $summary) {
            $locked = DocumentType::query()->sharedLock()->findOrFail($type->id);
            abort_if(! $locked->active || $locked->version !== $type->version, 409, 'The document type has changed. Reload the form.');

            $document = Document::create([
                'document_type_id' => $type->id,
                'type_version' => $type->version,
                'department_id' => $departmentId,
                'name' => $name,
                'metadata' => $metadata,
                'search_text' => self::searchText($type, $metadata),
                'summary' => $summary,
                'created_by' => $author->id,
            ]);

            if ($clientId !== null) {
                $document->forceFill(['created_via_client_id' => $clientId])->save();
            }

            $this->audit->record($request, AuditEventType::DocumentCreated, $document, [
                'document_type_id' => $document->document_type_id,
                'type_version' => $document->type_version,
                'department_id' => $document->department_id,
                'name' => $document->name,
                'metadata' => $document->metadata,
                ...($summary !== null ? ['summary' => $summary] : []),
                ...($clientId !== null ? ['on_behalf_of_user_id' => $author->id] : []),
            ]);

            return $document;
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function searchText(DocumentType $type, array $metadata, ?int $version = null): string
    {
        return (new MetadataSchema($type->fieldsAtVersion($version ?? $type->version)->get()))->searchText($metadata);
    }
}
