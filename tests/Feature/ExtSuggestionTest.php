<?php

namespace Tests\Feature;

use App\Classification\ExternalSuggestionProvider;
use App\Classification\InboxClassifier;
use App\Classification\SuggestionService;
use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Jobs\ClassifyInboxItem;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Modules\ModuleActivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

class ExtSuggestionTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsInbox, RefreshDatabase;

    private DocumentType $type;

    private Department $department;

    private InboxItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->type = $this->makeType([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
        ]);
        $this->department = Department::factory()->create();
        $this->item = $this->newItem('faktura.pdf');
    }

    private function client(string $slug, string $activatedAt = '2026-10-01 10:00:00'): ApiClient
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => $activatedAt]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.$slug, 'token_hash' => hash('sha256', 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => ['inbox:suggest']]);
        $client->save();

        return $client;
    }

    private function as(string $slug): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return ['document_type_id' => $this->type->id, 'department_id' => $this->department->id, 'fields' => [
            ['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042'],
            ['key' => 'due_date', 'value' => '2026-10-15', 'evidence' => null],
            ['key' => 'total', 'value' => ['value' => 12345.5, 'currency' => 'CZK'], 'evidence' => '<b>12 345,50 Kč</b>'],
        ], ...$overrides];
    }

    public function test_a_module_suggestion_is_validated_like_a_document_and_stored(): void
    {
        $client = $this->client('ai');

        $this->as('ai')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body())->assertOk()
            ->assertJsonPath('data.fields', ['invoice_number' => 'FV-2026-0042', 'due_date' => '2026-10-15', 'total' => ['value' => 12345.5, 'currency' => 'CZK']]);

        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame([$client->id, $this->type->id, $this->department->id], [$stored->api_client_id, $stored->document_type_id, $stored->department_id]);
        $this->assertSame('<b>12 345,50 Kč</b>', $stored->fields['total']['evidence'] ?? null, 'Stored as plain text; the client escapes it.');
        $this->assertNull($this->item->refresh()->assigned_to, 'A suggestion never assigns.');
        $this->assertSame(['item_id' => $this->item->id, 'document_type_id' => $this->type->id, 'department_id' => $this->department->id, 'fields' => 3, 'summary' => false], AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->sole()->context);

        $this->as('ai')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", ['department_id' => $this->department->id])->assertOk();
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->document_type_id, 'A new PUT replaces the previous suggestion.');
    }

    public function test_invalid_suggestions_are_refused(): void
    {
        $this->client('ai');
        $uri = "/api/ext/v1/inbox/{$this->item->id}/suggestion";
        $inactive = $this->makeType(active: false);

        $cases = [
            'fields.neexistuje' => $this->body(['fields' => [['key' => 'neexistuje', 'value' => 'x']]]),
            'fields.due_date' => $this->body(['fields' => [['key' => 'due_date', 'value' => '15. 10. 2026']]]),
            'fields.total.currency' => $this->body(['fields' => [['key' => 'total', 'value' => ['value' => 1, 'currency' => 'XXX']]]]),
            'fields' => $this->body(['document_type_id' => null]),
            'document_type_id' => $this->body(['document_type_id' => $inactive->id]),
            'fields.0.evidence' => $this->body(['fields' => [['key' => 'invoice_number', 'value' => 'A', 'evidence' => str_repeat('a', 201)]]]),
        ];

        foreach ($cases as $field => $body) {
            $this->as('ai')->putJson($uri, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }

        $this->item->forceFill(['status' => InboxItemStatus::Discarded])->save();
        $this->as('ai')->putJson($uri, $this->body())->assertStatus(409)->assertJsonPath('error.code', 'item_not_new');
        $this->as('ai')->putJson('/api/ext/v1/inbox/999999/suggestion', $this->body())->assertNotFound();
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
    }

    public function test_rules_come_first_then_modules_by_activation_time(): void
    {
        $this->client('pozdejsi', '2026-10-02 10:00:00');
        $early = $this->client('drivejsi', '2026-10-01 10:00:00');
        $other = $this->makeType();
        $this->as('pozdejsi')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body(['document_type_id' => $other->id, 'fields' => []]))->assertOk();
        $this->as('drivejsi')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body())->assertOk();
        $service = app(SuggestionService::class);

        $suggestion = $service->classification($this->item, 'bez pravidla');
        $this->assertSame([$this->type->id, 'module:'.$early->id], [$suggestion?->documentTypeId, $suggestion?->provider], 'The module activated first wins.');
        $fields = $service->fields($this->item, 'Číslo faktury: RULE-1', $this->type);
        $this->assertSame(['FV-2026-0042', 'module:'.$early->id], [$fields['invoice_number']['value'], $fields['invoice_number']['provider']]);

        $rule = $this->classificationRule('Pravidlo', [['text', 'contains_any', 'faktura']], ['document_type_id' => $other->id]);
        $suggestion = app(SuggestionService::class)->classification($this->item, 'faktura');
        $this->assertSame([$other->id, 'rules'], [$suggestion?->documentTypeId, $suggestion?->provider], 'Rules come before modules.');
        $this->assertSame($rule->id, $suggestion?->ruleId);
    }

    public function test_suggestions_disappear_on_delete_filing_and_deactivation(): void
    {
        $client = $this->client('ai');
        $uri = "/api/ext/v1/inbox/{$this->item->id}/suggestion";

        $this->as('ai')->putJson($uri, $this->body())->assertOk();
        $this->as('ai')->deleteJson($uri)->assertNoContent();
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionDeleted->value)->count());

        $this->as('ai')->putJson($uri, $this->body())->assertOk();
        $module = $client->module;
        $this->assertNotNull($module);
        app(ModuleActivation::class)->deactivate(Request::create('/'), $module);
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());

        Carbon::setTestNow();
        $this->client('dalsi');
        $this->as('dalsi')->putJson($uri, $this->body())->assertOk();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum')->withHeader('Authorization', '')
            ->postJson("/api/inbox/{$this->item->id}/discard")->assertOk();
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count(), 'Leaving the new state removes module suggestions in the same transaction.');
    }

    public function test_the_inbox_shows_which_module_suggested_the_type_and_fields(): void
    {
        config(['contexico.classification.enabled' => true]);
        $this->client('ai');
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body())->assertOk();
        Queue::assertPushed(ClassifyInboxItem::class);
        (new ClassifyInboxItem($this->item->id, false))->handle(app(InboxClassifier::class));

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')->withHeader('Authorization', '');
        $this->getJson("/api/inbox/{$this->item->id}")->assertOk()
            ->assertJsonPath('data.suggestion.module_name', 'Modul ai')
            ->assertJsonPath('data.suggestion.rule_name', null)
            ->assertJsonPath('data.suggestion.document_type.id', $this->type->id);
        $this->getJson("/api/inbox/{$this->item->id}/field-suggestions?document_type_id={$this->type->id}")->assertOk()
            ->assertJsonPath('data.fields.invoice_number.module_name', 'Modul ai')
            ->assertJsonPath('data.fields.invoice_number.evidence', 'Číslo faktury: FV-2026-0042');
        $this->get("/inbox/{$this->item->id}")->assertOk()->assertSee(__('dms.classification.suggestion.by_module', ['name' => '']));

        Queue::fake();
        $module = Module::query()->where('slug', 'ai')->sole();
        app(ModuleActivation::class)->deactivate(Request::create('/'), $module);
        Queue::assertPushed(ClassifyInboxItem::class, fn (ClassifyInboxItem $job) => $job->itemId === $this->item->id);
        (new ClassifyInboxItem($this->item->id, false))->handle(app(InboxClassifier::class));
        $this->getJson("/api/inbox/{$this->item->id}")->assertOk()->assertJsonPath('data.suggestion.status', 'none')->assertJsonPath('data.suggestion.module_name', null);
    }

    public function test_confidence_reason_and_truncation_are_stored_as_plain_validated_values(): void
    {
        $client = $this->client('ai');
        $client->forceFill(['scopes' => ['inbox:suggest', 'inbox:read']])->save();
        $uri = "/api/ext/v1/inbox/{$this->item->id}/suggestion";
        $body = $this->body([
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042', 'confidence' => 'medium']],
            'confidence' => 'high', 'reason' => "<b>Faktura</b>\u{202E} podle\nčísla", 'truncated' => true,
        ]);

        $this->as('ai')->putJson($uri, $body)->assertOk();

        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame(['high', 'Faktura podle čísla', true, 'medium'], [$stored->confidence, $stored->reason, $stored->truncated, $stored->fields['invoice_number']['confidence'] ?? null]);
        $fields = app(SuggestionService::class)->fields($this->item, 'x', $this->type);
        $this->assertSame('medium', $fields['invoice_number']['confidence'] ?? null);

        foreach ([['confidence' => 'jistě'], ['reason' => str_repeat('a', 201)], ['truncated' => 'možná'], ['fields' => [['key' => 'invoice_number', 'value' => 'A', 'confidence' => 'top']]]] as $invalid) {
            $this->as('ai')->putJson($uri, $this->body($invalid))->assertStatus(422);
        }
        $this->as('ai')->putJson($uri, $this->body(['fields' => []]))->assertOk();
        $this->assertSame([null, null, false], [InboxItemExternalSuggestion::query()->sole()->confidence, InboxItemExternalSuggestion::query()->sole()->reason, InboxItemExternalSuggestion::query()->sole()->truncated], 'Older modules that send none of it still work.');
    }

    public function test_the_audit_says_truncated_exactly_when_the_stored_suggestion_is_truncated(): void
    {
        $this->client('ai');
        $uri = "/api/ext/v1/inbox/{$this->item->id}/suggestion";
        $base = ['item_id' => $this->item->id, 'document_type_id' => $this->type->id, 'department_id' => $this->department->id, 'fields' => 3, 'summary' => false];

        foreach ([[true, true], [1, true], ['1', true], [false, false], [0, false], ['0', false], [null, false]] as [$sent, $truncated]) {
            $this->as('ai')->putJson($uri, $this->body(['truncated' => $sent]))->assertOk();

            $label = 'truncated '.var_export($sent, true);
            $this->assertSame($truncated, InboxItemExternalSuggestion::query()->sole()->truncated, $label);
            $context = AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->orderByDesc('id')->firstOrFail()->context;
            $this->assertSame($truncated ? [...$base, 'truncated' => true] : $base, $context, $label.': only a flag, and only when the stored suggestion is truncated.');
        }

        $this->as('ai')->putJson($uri, $this->body())->assertOk();
        $context = AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->orderByDesc('id')->firstOrFail()->context;
        $this->assertArrayNotHasKey('truncated', $context, 'Older modules that send no flag leave the audit as before.');
        $this->assertSame(8, AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->count());
    }

    public function test_modules_see_what_the_rules_suggest_without_touching_rule_statistics(): void
    {
        $client = $this->client('ai');
        $client->forceFill(['scopes' => ['inbox:read']])->save();
        $uri = "/api/ext/v1/inbox/{$this->item->id}";

        $this->as('ai')->getJson($uri)->assertOk()->assertJsonPath('data.rule_suggestion', null);

        $rule = $this->classificationRule('Faktury', [['filename', 'contains_any', 'faktura']], ['document_type_id' => $this->type->id, 'department_id' => $this->department->id]);
        $data = $this->as('ai')->getJson($uri)->assertOk()->json('data.rule_suggestion');

        $this->assertSame(['id' => $this->type->id, 'code' => $this->type->code], $data['document_type']);
        $this->assertSame(['id' => $this->department->id, 'name' => $this->department->name], $data['department']);
        $this->assertSame([], $data['fields']);
        $this->assertSame([0, null], [$rule->refresh()->matched_count, $rule->last_matched_at], 'Reading through the API does not count as a match.');
    }

    public function test_the_inbox_shows_the_module_confidence_reason_and_truncation(): void
    {
        config(['contexico.classification.enabled' => true]);
        $this->client('ai');
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body([
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042', 'confidence' => 'medium']],
            'confidence' => 'low', 'reason' => 'Číslo faktury nalezeno, splatnost chybí.', 'truncated' => true,
        ]))->assertOk();
        (new ClassifyInboxItem($this->item->id, false))->handle(app(InboxClassifier::class));

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')->withHeader('Authorization', '');
        $this->getJson("/api/inbox/{$this->item->id}")->assertOk()
            ->assertJsonPath('data.suggestion.module_note', ['confidence' => 'low', 'reason' => 'Číslo faktury nalezeno, splatnost chybí.', 'truncated' => true, 'dropped' => []]);
        $this->getJson("/api/inbox/{$this->item->id}/field-suggestions?document_type_id={$this->type->id}")->assertOk()
            ->assertJsonPath('data.fields.invoice_number.confidence', 'medium');
        $this->get("/inbox/{$this->item->id}")->assertOk()->assertSee('suggestion-module-note', false)->assertSee(__('dms.classification.suggestion.truncated'));

        $this->assertNull(ExternalSuggestionProvider::moduleNote($this->item, 'rules', null));
        $this->assertNull(ExternalSuggestionProvider::moduleNote($this->item, 'module:999999', null));
    }

    public function test_the_codes_of_left_out_values_are_stored_and_shown_without_any_content(): void
    {
        config(['contexico.classification.enabled' => true]);
        $this->client('ai');
        $uri = "/api/ext/v1/inbox/{$this->item->id}/suggestion";
        $this->as('ai')->putJson($uri, $this->body([
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042']],
            'dropped' => ['total' => 'invalid_value', 'due_date' => 'evidence_not_in_text', 'department' => 'unknown_department', '#3' => 'not_a_field_of_type'],
        ]))->assertOk();
        $this->assertSame(['total' => 'invalid_value', 'due_date' => 'evidence_not_in_text', 'department' => 'unknown_department', '#3' => 'not_a_field_of_type'], InboxItemExternalSuggestion::query()->sole()->dropped);
        (new ClassifyInboxItem($this->item->id, false))->handle(app(InboxClassifier::class));

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')->withHeader('Authorization', '');
        $this->getJson("/api/inbox/{$this->item->id}")->assertOk()->assertJsonPath('data.suggestion.module_note.dropped', [
            ['key' => 'total', 'name' => 'Celkem', 'code' => 'invalid_value'],
            ['key' => 'due_date', 'name' => 'Splatnost', 'code' => 'evidence_not_in_text'],
            ['key' => 'department', 'name' => 'Oddělení', 'code' => 'unknown_department'],
            ['key' => '#3', 'name' => null, 'code' => 'not_a_field_of_type'],
        ]);
        $this->get("/inbox/{$this->item->id}")->assertOk()->assertSee('suggestion-dropped', false)->assertSee(__('dms.classification.suggestion.dropped_reasons.evidence_not_in_text'));

        foreach ([['dropped' => ['total' => 'model_was_tired']], ['dropped' => ['Vložený text dokladu' => 'invalid_value']], ['dropped' => ['total' => ['invalid_value']]], ['dropped' => array_fill_keys(array_map(fn (int $i) => 'k'.$i, range(1, 101)), 'invalid_value')]] as $invalid) {
            $this->as('ai')->putJson($uri, $this->body($invalid))->assertStatus(422);
        }
        $this->as('ai')->putJson($uri, $this->body())->assertOk();
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->dropped, 'A module that sends no codes (older modules) clears them.');
    }

    public function test_a_module_note_names_no_field_of_a_type_outside_the_role_of_the_reader(): void
    {
        config(['contexico.classification.enabled' => true]);
        $this->client('ai');
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$this->item->id}/suggestion", $this->body([
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042']],
            'dropped' => ['total' => 'invalid_value', 'department' => 'unknown_department', '#3' => 'not_a_field_of_type'],
        ]))->assertOk();
        (new ClassifyInboxItem($this->item->id, false))->handle(app(InboxClassifier::class));
        $outside = Role::query()->create(['name' => 'Podatelna smluv', 'name_key' => 'podatelna-smluv', 'can_process_inbox' => true]);
        $outside->documentTypes()->sync([$this->makeType()->id]);
        $inside = Role::query()->create(['name' => 'Podatelna faktur', 'name_key' => 'podatelna-faktur', 'can_process_inbox' => true]);
        $inside->documentTypes()->sync([$this->type->id]);
        $every = [
            ['key' => 'total', 'name' => 'Celkem', 'code' => 'invalid_value'],
            ['key' => 'department', 'name' => 'Oddělení', 'code' => 'unknown_department'],
            ['key' => '#3', 'name' => null, 'code' => 'not_a_field_of_type'],
        ];

        foreach ([[$outside, [$every[1]]], [$inside, $every]] as [$role, $dropped]) {
            $reader = User::factory()->create(['role_id' => $role->id]);
            $this->item->forceFill(['assigned_to' => $reader->id])->save();
            $this->app['auth']->forgetGuards();
            $this->actingAs($reader, 'sanctum')->withHeader('Authorization', '');
            $this->getJson("/api/inbox/{$this->item->id}")->assertOk()
                ->assertJsonPath('data.suggestion.document_type.id', $this->type->id)
                ->assertJsonPath('data.suggestion.module_note.dropped', $dropped);
        }
        $this->assertSame([$every[1]], ExternalSuggestionProvider::moduleNote($this->item, 'module:'.ApiClient::query()->value('id'), null)['dropped'] ?? null, 'Without a reader no field of the type.');
    }
}
