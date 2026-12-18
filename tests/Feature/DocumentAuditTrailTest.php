<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Models\Department;
use App\Models\Document;
use App\Models\User;
use App\Settings\AppSettings;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentAuditTrailTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    private User $author;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->department = Department::factory()->create(['name' => 'Finance']);
    }

    /**
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    private function fields(): array
    {
        return [
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'owner', 'name' => 'Vlastník', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
            ['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null],
        ];
    }

    private function created(): Document
    {
        $type = $this->makeType($this->fields());
        Sanctum::actingAs($this->author);
        $id = (int) $this->postJson('/api/documents', $this->documentPayload($type, $this->department, ['name' => 'faktura_04_202604703', 'metadata' => ['invoice_number' => 'FV-04', 'note' => 'první verze']]))->assertCreated()->json('data.id');

        return Document::query()->whereKey($id)->firstOrFail();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function trail(Document $document): array
    {
        Sanctum::actingAs($this->admin);

        return $this->getJson("/api/documents/{$document->id}/audit")->assertOk()->json('data');
    }

    public function test_every_value_change_is_described_with_labels_and_readable_values(): void
    {
        $document = $this->created();
        $other = Department::factory()->create(['name' => 'Nákup']);
        $owner = User::factory()->create(['name' => 'Petr Dvořák']);

        $this->putJson("/api/documents/{$document->id}", ['name' => 'Faktura 04', 'department_id' => $other->id, 'metadata' => [
            'invoice_number' => 'FV-04-OPRAVA', 'due_date' => '2026-10-15', 'total' => ['value' => 12345.5, 'currency' => 'CZK'], 'owner' => $owner->id,
        ]])->assertOk();
        $owner->forceFill(['active' => false])->save();

        [$updated, $created] = $this->trail($document);

        $this->assertSame('document.updated', $updated['event']);
        $this->assertSame('127.0.0.1', $updated['ip_address']);
        $this->assertSame([
            ['field' => 'Název dokladu', 'action' => 'changed', 'from' => 'faktura_04_202604703', 'to' => 'Faktura 04'],
            ['field' => 'Oddělení', 'action' => 'changed', 'from' => 'Finance', 'to' => 'Nákup'],
            ['field' => 'Číslo faktury', 'action' => 'changed', 'from' => 'FV-04', 'to' => 'FV-04-OPRAVA'],
            ['field' => 'Datum splatnosti', 'action' => 'added', 'from' => '', 'to' => '15. 10. 2026'],
            ['field' => 'Celkem', 'action' => 'added', 'from' => '', 'to' => '12 345,50 CZK'],
            ['field' => 'Vlastník', 'action' => 'added', 'from' => '', 'to' => 'Petr Dvořák (neaktivní)'],
            ['field' => 'Poznámka', 'action' => 'removed', 'from' => 'první verze', 'to' => ''],
        ], $updated['changes']);

        $this->assertSame('document.created', $created['event']);
        $this->assertSame([
            ['field' => 'Název dokladu', 'action' => 'added', 'from' => '', 'to' => 'faktura_04_202604703'],
            ['field' => 'Oddělení', 'action' => 'added', 'from' => '', 'to' => 'Finance'],
            ['field' => 'Číslo faktury', 'action' => 'added', 'from' => '', 'to' => 'FV-04'],
            ['field' => 'Poznámka', 'action' => 'added', 'from' => '', 'to' => 'první verze'],
        ], $created['changes']);
        $this->assertSame('Autorka', $created['actor']['name']);
    }

    public function test_dates_and_amounts_follow_the_language_of_the_reader(): void
    {
        $document = $this->created();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'Faktura 04', 'department_id' => $this->department->id, 'metadata' => [
            'invoice_number' => 'FV-04', 'due_date' => '2026-10-15', 'total' => ['value' => 12345.5, 'currency' => 'CZK'],
        ]])->assertOk();
        $changes = fn () => array_column($this->trail($document)[0]['changes'], 'to', 'field');

        app(UserAccounts::class)->setLocale($this->admin, 'en');
        $this->assertSame(['Document name' => 'Faktura 04', 'Datum splatnosti' => '10/15/2026', 'Celkem' => '12,345.50 CZK', 'Poznámka' => ''], $changes(), 'English (en-US): month/day/year, a decimal point and thousands commas; the labels of the type stay as entered.');

        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::DEFAULT_LOCALE, 'en');
        app(UserAccounts::class)->setLocale($this->admin, 'cs');
        $this->assertSame(['Název dokladu' => 'Faktura 04', 'Datum splatnosti' => '15. 10. 2026', 'Celkem' => '12 345,50 CZK', 'Poznámka' => ''], $changes(), 'The language of the reader, not the default of the instance.');
    }

    public function test_events_before_values_were_recorded_list_the_changed_fields(): void
    {
        $document = $this->created();
        DB::table('audit_events')->insert(['actor_id' => $this->author->id, 'event' => 'document.updated', 'subject_type' => AuditLog::SUBJECT_DOCUMENT, 'subject_id' => $document->id,
            'context' => json_encode(['changed' => ['name', 'metadata.due_date']]), 'ip_address' => '10.0.0.9', 'created_at' => '2030-01-01 00:00:00']);

        $old = $this->trail($document)[0];

        $this->assertNull($old['changes']);
        $this->assertSame(['Název dokladu', 'Datum splatnosti'], $old['unrecorded']);
        $this->assertSame('10.0.0.9', $old['ip_address']);
    }

    public function test_the_audit_is_admin_only_and_values_never_reach_other_views(): void
    {
        $document = $this->created();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'Tajný nový název', 'department_id' => $this->department->id, 'metadata' => ['invoice_number' => 'FV-04']])->assertOk();

        Sanctum::actingAs($this->author);
        $this->getJson("/api/documents/{$document->id}/audit")->assertForbidden();
        $history = (string) $this->getJson("/api/documents/{$document->id}/history")->assertOk()->getContent();
        $activity = (string) $this->getJson('/api/activity')->assertOk()->getContent();
        $this->assertStringNotContainsString('první verze', $history.$activity, 'Values only in the administrator audit.');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/documents/999999/audit')->assertNotFound();
        $this->postJson("/api/documents/{$document->id}/audit")->assertStatus(405);
        $this->getJson("/api/documents/{$document->id}/audit?cursor=x")->assertStatus(422);
        $first = $this->getJson("/api/documents/{$document->id}/audit?limit=1")->assertOk();
        $this->assertCount(1, $first->json('data'));
        $this->assertCount(1, $this->getJson("/api/documents/{$document->id}/audit?limit=1&cursor=".$first->json('next_cursor'))->json('data'));
    }

    public function test_the_button_and_popup_are_rendered_only_for_administrators(): void
    {
        $document = $this->created();

        $this->actingAs($this->admin, 'web')->get("/documents/{$document->id}")->assertOk()->assertSee('id="document-audit-open"', false)->assertSee('/audit', false);
        $this->actingAs($this->author, 'web')->get("/documents/{$document->id}")->assertOk()->assertDontSee('id="document-audit-open"', false)->assertDontSee('id="document-audit"', false);
    }
}
