<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The only way to change a document's name, department and metadata (web UI and modules alike). Records the
 * change of every value in the audit; a request without a change records nothing.
 */
class DocumentUpdater
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>|null  $metadata  normalized metadata, null = unchanged
     * @param  array<string, mixed>  $context  extra audit context (e.g. on_behalf_of_user_id for modules)
     * @param  string|false|null  $summary  the new summary, false = unchanged
     */
    public function update(Request $request, Document $document, string $name, int $departmentId, ?array $metadata, array $context = [], string|false|null $summary = false): ?AuditEvent
    {
        return DB::transaction(function () use ($request, $document, $name, $departmentId, $metadata, $context, $summary) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($locked->isEditable(), 409, 'Only draft or rejected documents can be changed.');
            $metadata ??= $locked->metadata;
            $summary = $summary === false ? $locked->summary : Summary::clean($summary);

            $changes = [
                ...($locked->name !== $name ? [['field' => 'name', 'from' => $locked->name, 'to' => $name]] : []),
                ...($locked->department_id !== $departmentId ? [['field' => 'department_id', 'from' => $locked->department_id, 'to' => $departmentId]] : []),
                ...($locked->summary !== $summary ? [['field' => 'summary', 'from' => $locked->summary, 'to' => $summary]] : []),
                ...array_map(fn (string $key) => ['field' => 'metadata.'.$key, 'from' => $locked->metadata[$key] ?? null, 'to' => $metadata[$key] ?? null], MetadataSchema::changedKeys($locked->metadata, $metadata)),
            ];
            $changed = array_column($changes, 'field');

            if ($changed === []) {
                return null;
            }

            $locked->update([
                'name' => $name,
                'department_id' => $departmentId,
                'metadata' => $metadata,
                'search_text' => DocumentCreator::searchText($locked->type()->firstOrFail(), $metadata, $locked->type_version),
                'summary' => $summary,
            ]);

            return $this->audit->record($request, AuditEventType::DocumentUpdated, $locked, ['changed' => $changed, 'changes' => $changes, ...$context]);
        });
    }

    /**
     * Saves or clears the summary alone (milestone 25, decision 1A): in every state of the document, under the same row
     * lock and with the same audit of the change as update(); the name, department, metadata, type version and status
     * stay. A summary without a change records nothing.
     */
    public function updateSummary(Request $request, Document $document, ?string $summary): void
    {
        DB::transaction(function () use ($request, $document, $summary) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $summary = Summary::clean($summary);
            if ($locked->summary === $summary) {
                return;
            }
            $change = ['field' => 'summary', 'from' => $locked->summary, 'to' => $summary];

            $locked->update(['summary' => $summary]);

            $this->audit->record($request, AuditEventType::DocumentUpdated, $locked, ['changed' => ['summary'], 'changes' => [$change]]);
        });
    }
}
