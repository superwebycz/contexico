<?php

namespace Tests\Feature;

use App\Documents\BatchActor;
use App\Documents\DocumentEditRules;
use App\Documents\DocumentUpdater;
use App\Documents\MetadataSchema;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 31, part A (T3, H16): DocumentUpdater::update answers the audit event of the change, or null when nothing
 * changed and nothing was recorded; the extra context (batch_id, batch_undo_of) goes into document.updated next to the
 * changes. A number or an amount that arrives from JSON in the same value is no change once it is normalized (an
 * amount in the stored order of its keys), so the bulk change of a field finds such a document unchanged.
 */
class DocumentUpdaterResultTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $author;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->type = $this->makeType();
    }

    private function updater(): DocumentUpdater
    {
        return app(DocumentUpdater::class);
    }

    public function test_a_change_answers_its_audit_event_with_the_extra_context(): void
    {
        $document = $this->makeDocument($this->author, $this->type);
        $target = Department::factory()->create();

        $event = $this->updater()->update(BatchActor::request($this->author, null), $document, $document->name, $target->id, null, ['batch_id' => 7, 'batch_undo_of' => 3]);

        $this->assertInstanceOf(AuditEvent::class, $event);
        $stored = AuditEvent::query()->where('event', 'document.updated')->sole();
        $this->assertSame($stored->id, $event->id);
        $this->assertSame([
            'changed' => ['department_id'],
            'changes' => [['field' => 'department_id', 'from' => $document->department_id, 'to' => $target->id]],
            'batch_id' => 7,
            'batch_undo_of' => 3,
        ], $stored->context);
        $this->assertSame($target->id, $document->fresh()?->department_id);
    }

    public function test_no_change_answers_null_and_records_nothing(): void
    {
        $document = $this->makeDocument($this->author, $this->type, ['invoice_number' => 'FV-1', 'quantity' => 2]);
        DB::table('documents')->where('id', $document->id)->update(['updated_at' => '2026-01-02 03:04:05']);
        $before = DB::table('documents')->where('id', $document->id)->first();
        $request = BatchActor::request($this->author, null);

        $this->assertNull($this->updater()->update($request, $document, $document->name, $document->department_id, null, ['batch_id' => 1]));
        $this->assertNull($this->updater()->update($request, $document, $document->name, $document->department_id, ['invoice_number' => 'FV-1', 'quantity' => 2], ['batch_id' => 1]));
        $this->assertSame(0, AuditEvent::query()->count());
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first(), 'The document is not saved.');
    }

    /**
     * H16: the stored 1250 and 1250 from JSON are the same value; an amount from JSON with its keys in another order is
     * the same once normalize() puts them in the stored order (MetadataSchema::normalize), and only then.
     */
    public function test_the_same_number_and_amount_from_json_are_no_change(): void
    {
        $document = $this->makeDocument($this->author, $this->type, ['invoice_number' => 'FV-1', 'quantity' => 1250, 'amount_total' => ['value' => 1250, 'currency' => 'CZK']]);
        $stored = $document->fresh()?->metadata;
        $this->assertSame(['invoice_number' => 'FV-1', 'quantity' => 1250, 'amount_total' => ['value' => 1250, 'currency' => 'CZK']], $stored);
        /** @var array<string, mixed> $fromJson */
        $fromJson = json_decode('{"amount_total":{"currency":"CZK","value":1250},"quantity":1250,"invoice_number":"FV-1"}', true);

        $this->assertSame(['amount_total'], MetadataSchema::changedKeys($stored, $fromJson), 'Without the normalization the order of the keys of an amount would count as a change.');
        $normalized = app(DocumentEditRules::class)->validateMetadata($document, $fromJson);
        $this->assertSame([], MetadataSchema::changedKeys($stored, $normalized));
        $this->assertNull($this->updater()->update(BatchActor::request($this->author, null), $document, $document->name, $document->department_id, $normalized, ['batch_id' => 1]));
        $this->assertSame(0, AuditEvent::query()->count());

        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$document->id}", ['name' => $document->name, 'department_id' => $document->department_id, 'metadata' => $fromJson])->assertOk();
        $this->assertSame(0, AuditEvent::query()->count(), 'The detail finds no change either.');
    }

    public function test_a_changed_number_from_json_is_a_change_of_that_key_only(): void
    {
        $document = $this->makeDocument($this->author, $this->type, ['invoice_number' => 'FV-1', 'quantity' => 1250, 'amount_total' => ['value' => 1250, 'currency' => 'CZK']]);
        /** @var array<string, mixed> $fromJson */
        $fromJson = json_decode('{"amount_total":{"currency":"CZK","value":1250},"quantity":1251,"invoice_number":"FV-1"}', true);

        $event = $this->updater()->update(BatchActor::request($this->author, null), $document, $document->name, $document->department_id, app(DocumentEditRules::class)->validateMetadata($document, $fromJson), ['batch_id' => 2]);

        $this->assertNotNull($event);
        $this->assertSame(['metadata.quantity'], $event->context['changed']);
        $this->assertSame([['field' => 'metadata.quantity', 'from' => 1250, 'to' => 1251]], $event->context['changes']);
        $this->assertSame(['invoice_number' => 'FV-1', 'quantity' => 1251, 'amount_total' => ['value' => 1250, 'currency' => 'CZK']], Document::query()->findOrFail($document->id)->metadata);
    }
}
