<?php

namespace Tests\Feature;

use App\Classification\ClassificationSuggestion;
use App\Classification\InboxClassifier;
use App\Classification\RulesSuggestionProvider;
use App\Classification\SuggestionProvider;
use App\Classification\SuggestionService;
use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Enums\SuggestionStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\GenerateThumbnail;
use App\Jobs\RecomputeSuggestions;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFileText;
use App\Models\DocumentType;
use App\Models\FieldExtractionRule;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\InboxItemSuggestion;
use App\Models\InboxItemText;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

class InboxSuggestionsTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsFileTexts, BuildsInbox, RefreshDatabase;

    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-0042\nDatum splatnosti: 15. 10. 2026\n";

    private User $admin;

    private User $clerk;

    private DocumentType $type;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->clerk = User::factory()->create(['name' => 'Účetní']);
        $this->type = $this->makeType([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
        ]);
        $this->department = Department::factory()->create();
        FieldExtractionRule::query()->forceCreate(['document_type_id' => $this->type->id, 'field_key' => 'invoice_number', 'priority' => 1, 'method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);
        FieldExtractionRule::query()->forceCreate(['document_type_id' => $this->type->id, 'field_key' => 'due_date', 'priority' => 2, 'method' => 'anchor', 'labels' => ['Datum splatnosti'], 'read' => 'line']);
        $this->fakeExtractor((new FakeTextExtractor)->returns(self::TEXT));
    }

    /**
     * Take-over, then the queued jobs run synchronously in order.
     */
    private function arrive(string $name = 'faktura.pdf'): InboxItem
    {
        $queue = Queue::fake();
        $item = $this->newItem($name);
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            if ($job->itemId === $item->id) {
                $job->handle($this->app->make(InboxTextProcessor::class));
            }
        }
        foreach ($queue->pushed(ClassifyInboxItem::class) as $job) {
            if ($job->itemId === $item->id) {
                $job->handle($this->app->make(InboxClassifier::class));
            }
        }

        return $item->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoiceRule(array $attributes = []): ClassificationRule
    {
        return $this->classificationRule('Faktury', [['text', 'contains_any', 'daňový doklad']], ['document_type_id' => $this->type->id, 'department_id' => $this->department->id, 'assign_to_user_id' => $this->clerk->id, ...$attributes]);
    }

    public function test_suggestion_is_stored_after_the_extraction_and_the_item_is_assigned_by_the_rule(): void
    {
        $rule = $this->invoiceRule();

        $item = $this->arrive();

        $stored = InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame(SuggestionStatus::Suggested, $stored->status);
        $this->assertSame('rules', $stored->provider);
        $this->assertSame([$rule->id, $this->type->id, $this->department->id, $this->clerk->id], [$stored->rule_id, $stored->document_type_id, $stored->department_id, $stored->assigned_user_id]);
        $this->assertSame($this->clerk->id, $item->assigned_to);
        $this->assertNull($item->assigned_by, 'Assigned by the system.');
        $this->assertSame(1, $rule->refresh()->matched_count);
        $suggested = AuditEvent::query()->where('event', AuditEventType::InboxItemSuggested->value)->sole();
        $this->assertNull($suggested->actor_id);
        $this->assertSame(['item_id' => $item->id, 'rule_id' => $rule->id, 'document_type_id' => $this->type->id, 'provider' => 'rules'], $suggested->context);
        $assigned = AuditEvent::query()->where('event', AuditEventType::InboxItemAssigned->value)->sole();
        $this->assertNull($assigned->actor_id);
    }

    public function test_no_matching_rule_means_status_none_and_no_assignment(): void
    {
        $this->classificationRule('Smlouvy', [['text', 'contains_any', 'smlouva']]);

        $item = $this->arrive();

        $this->assertSame(SuggestionStatus::None, InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole()->status);
        $this->assertNull($item->assigned_to);
    }

    public function test_classification_by_the_file_name_works_without_text(): void
    {
        $this->fakeExtractor((new FakeTextExtractor)->fails(ExtractionError::CorruptFile));
        $this->classificationRule('Podle názvu', [['filename', 'contains_any', 'faktura*']], ['document_type_id' => $this->type->id]);

        $item = $this->arrive();

        $this->assertSame(ExtractionStatus::Failed, InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->status);
        $this->assertSame($this->type->id, InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole()->document_type_id);
    }

    public function test_manual_assignment_is_never_overwritten_and_recompute_never_assigns(): void
    {
        $this->invoiceRule();
        $other = User::factory()->create();
        Queue::fake();
        $item = $this->newItem();
        $item->forceFill(['assigned_to' => $other->id, 'assigned_by' => $this->admin->id])->save();
        (new ExtractInboxItemText($item->id, true))->handle($this->app->make(InboxTextProcessor::class));
        app(InboxClassifier::class)->classify($item, true);

        $this->assertSame($other->id, $item->refresh()->assigned_to);

        $item->forceFill(['assigned_to' => null, 'assigned_by' => null])->save();
        (new RecomputeSuggestions)->handle(app(InboxClassifier::class), app(InboxTextProcessor::class));
        $this->assertNull($item->refresh()->assigned_to, 'Recompute does not assign.');
    }

    public function test_reading_the_suggestion_computes_nothing_and_rule_changes_do_not_recompute(): void
    {
        $rule = $this->invoiceRule();
        $item = $this->arrive();
        $item->forceFill(['assigned_to' => $this->clerk->id])->save();
        Sanctum::actingAs($this->clerk);

        $rule->forceFill(['enabled' => false])->save();
        $data = $this->getJson("/api/inbox/$item->id/suggestion")->assertOk()->json('data');

        $this->assertSame('suggested', $data['status']);
        $this->assertSame(['id' => $rule->id, 'name' => 'Faktury'], $data['rule']);
        $this->assertSame(1, $rule->refresh()->matched_count, 'Reading computed nothing.');
    }

    public function test_reclassify_is_admin_only_and_uses_the_current_rules(): void
    {
        $first = $this->invoiceRule(['assign_to_user_id' => null]);
        $item = $this->arrive();
        $second = $this->classificationRule('Přednostní', [['text', 'contains_any', 'faktura']], ['document_type_id' => $this->type->id]);
        $second->forceFill(['priority' => 0])->save();

        Sanctum::actingAs($this->clerk);
        $this->postJson("/api/inbox/$item->id/reclassify")->assertNotFound();
        $item->forceFill(['assigned_to' => $this->clerk->id])->save();
        $this->postJson("/api/inbox/$item->id/reclassify")->assertForbidden();

        Sanctum::actingAs($this->admin);
        Queue::fake();
        $this->postJson("/api/inbox/$item->id/reclassify")->assertStatus(202);

        $this->assertNotSame($second->id, InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole()->rule_id, 'The request only queues the classification.');
        Queue::assertPushed(ClassifyInboxItem::class, fn (ClassifyInboxItem $job) => $job->itemId === $item->id && ! $job->allowAssign);
        (new ClassifyInboxItem($item->id))->handle($this->app->make(InboxClassifier::class));
        $this->assertSame($second->id, InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole()->rule_id);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($this->clerk->id, $item->refresh()->assigned_to);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::InboxItemReclassifyRequested->value)->count());
    }

    public function test_recompute_handles_new_items_up_to_the_limit_and_extracts_missing_texts_first(): void
    {
        $this->invoiceRule(['assign_to_user_id' => null]);
        $withText = $this->arrive('a.pdf');
        Queue::fake();
        $withoutText = $withText->replicate(['source_fingerprint']);
        $withoutText->forceFill(['original_name' => 'b.pdf', 'source_fingerprint' => str_repeat('b', 64)])->save();
        InboxItemSuggestion::query()->delete();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/classification/recompute')->assertStatus(202);
        Queue::assertPushed(RecomputeSuggestions::class);
        (new RecomputeSuggestions)->handle(app(InboxClassifier::class), app(InboxTextProcessor::class));

        $this->assertSame(SuggestionStatus::Suggested, InboxItemSuggestion::query()->where('inbox_item_id', $withText->id)->sole()->status);
        Queue::assertPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->itemId === $withoutText->id && ! $job->allowAssign);
        $summary = cache()->get(RecomputeSuggestions::SUMMARY);
        $this->assertSame([2, 1, 0, 1], [$summary['items'], $summary['suggested'], $summary['none'], $summary['waiting_for_text']]);

        config(['contexico.classification.recompute_limit' => 1]);
        (new RecomputeSuggestions)->handle(app(InboxClassifier::class), app(InboxTextProcessor::class));
        $this->assertSame(1, cache()->get(RecomputeSuggestions::SUMMARY)['items']);
    }

    public function test_field_suggestions_for_the_chosen_type_only_for_who_may_file(): void
    {
        $this->invoiceRule(['assign_to_user_id' => null]);
        $item = $this->arrive();

        Sanctum::actingAs($this->clerk);
        $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->assertNotFound();
        $item->forceFill(['assigned_to' => $this->clerk->id])->save();

        $data = $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->assertOk()->json('data');

        $this->assertSame('FV-2026-0042', $data['fields']['invoice_number']['value']);
        $this->assertSame('2026-10-15', $data['fields']['due_date']['value']);
        $this->assertLessThanOrEqual(80, mb_strlen($data['fields']['due_date']['evidence']));
        $this->getJson("/api/inbox/$item->id/field-suggestions")->assertStatus(422);
        $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id=999999")->assertStatus(422);
        $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id=".DocumentType::factory()->create(['active' => false])->id)->assertStatus(422);
    }

    public function test_a_type_outside_the_role_answers_like_a_missing_type_in_field_suggestions_and_related(): void
    {
        $other = $this->makeType([['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $inactive = $this->makeType(active: false);
        $role = Role::query()->create(['name' => 'Podatelna objednávek', 'name_key' => 'podatelna-objednavek', 'can_process_inbox' => true]);
        $role->documentTypes()->sync([$other->id]);
        $clerk = User::factory()->create(['role_id' => $role->id]);
        $item = $this->arrive();
        $item->forceFill(['assigned_to' => $clerk->id, 'assigned_by' => $this->admin->id, 'assigned_at' => now()])->save();
        $messages = [];

        foreach (['cs', 'en'] as $locale) {
            $clerk->forceFill(['locale' => $locale])->save();
            Sanctum::actingAs($clerk);
            foreach (['field-suggestions', 'related'] as $path) {
                $missing = $this->getJson("/api/inbox/$item->id/$path?document_type_id=999999")->assertStatus(422)->json();
                $this->assertSame($missing, $this->getJson("/api/inbox/$item->id/$path?document_type_id={$this->type->id}")->assertStatus(422)->json(), "$path, $locale: a type outside the role answers like a missing one.");
                $this->assertSame($missing, $this->getJson("/api/inbox/$item->id/$path?document_type_id=$inactive->id")->assertStatus(422)->json(), "$path, $locale: an inactive type answers like a missing one.");
                $this->getJson("/api/inbox/$item->id/$path?document_type_id=$other->id")->assertOk()->assertJsonPath('data.document_type_id', $other->id);
                $messages[$locale] = $missing['message'];
            }
        }
        $this->assertNotSame($messages['cs'], $messages['en']);

        Sanctum::actingAs($this->admin);
        $this->assertSame('FV-2026-0042', $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->assertOk()->json('data.fields.invoice_number.value'));
        $this->getJson("/api/inbox/$item->id/related?document_type_id={$this->type->id}")->assertOk()->assertJsonPath('data.document_type_id', $this->type->id);
    }

    public function test_each_field_suggestion_names_its_source_by_the_field_rule_or_the_module(): void
    {
        $item = $this->arrive();
        FieldExtractionRule::query()->where('field_key', 'due_date')->delete();
        $module = (new Module)->forceFill(['slug' => 'navrhy', 'name' => 'Modul návrhů', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'navrhy', 'token_prefix' => 'ctx_navrhy', 'token_hash' => hash('sha256', 'ctx_navrhy-token'), 'scopes' => ['inbox:suggest']]);
        $client->save();
        InboxItemExternalSuggestion::query()->create(['inbox_item_id' => $item->id, 'api_client_id' => $client->id, 'document_type_id' => $this->type->id, 'fields' => [
            'invoice_number' => ['value' => 'MODUL-1', 'evidence' => 'Číslo faktury: FV-2026-0042', 'confidence' => 'low'],
            'due_date' => ['value' => '2026-10-15', 'evidence' => 'Datum splatnosti: 15. 10. 2026', 'confidence' => 'high'],
        ]]);
        $rule = FieldExtractionRule::query()->where('field_key', 'invoice_number')->sole();

        Sanctum::actingAs($this->admin);
        $fields = $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->assertOk()->json('data.fields');

        $this->assertSame(['value' => 'FV-2026-0042', 'rule_id' => $rule->id, 'module_name' => null, 'confidence' => null], array_intersect_key($fields['invoice_number'], array_flip(['value', 'rule_id', 'module_name', 'confidence'])), 'A field rule wins and names itself by rule_id only.');
        $this->assertSame(['value' => '2026-10-15', 'rule_id' => null, 'module_name' => 'Modul návrhů', 'confidence' => 'high'], array_intersect_key($fields['due_date'], array_flip(['value', 'rule_id', 'module_name', 'confidence'])), 'A module value names its module and never a rule.');
        $this->assertSame('Datum splatnosti: 15. 10. 2026', $fields['due_date']['evidence']);
    }

    public function test_filing_copies_the_text_without_second_ocr_and_audits_only_counts(): void
    {
        $rule = $this->invoiceRule();
        $item = $this->arrive();
        $fake = $this->fakeExtractor((new FakeTextExtractor)->returns('jiný text'));
        Sanctum::actingAs($this->clerk);

        $documentId = $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department, ['metadata' => ['invoice_number' => 'FV-2026-0042', 'due_date' => '2026-10-16']]))->assertCreated()->json('data.document_id');

        $text = DocumentFileText::query()->whereHas('file', fn ($q) => $q->where('document_id', $documentId))->sole();
        $this->assertSame(ExtractionStatus::Done, $text->status, 'Done right after the document exists.');
        $this->assertSame([], $fake->calls, 'No second OCR.');
        $this->assertSame(ExtractionStatus::Removed, InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->status);
        $this->assertNull(InboxItemText::query()->where('inbox_item_id', $item->id)->value('content'));
        $converted = AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole();
        $this->assertSame(['item_id' => $item->id, 'document_id' => $documentId, 'rule_id' => $rule->id, 'suggested_fields' => 2, 'accepted_fields' => 1, 'changed_fields' => 1, 'summary' => 'none'], $converted->context);
        $this->assertStringNotContainsString('FV-2026', (string) json_encode($converted->context));
    }

    public function test_the_thumbnail_follows_the_text_of_the_item_and_filing_queues_the_thumbnail_of_the_new_attachment(): void
    {
        $this->invoiceRule();
        $item = $this->arrive();
        Queue::assertPushed(GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::INBOX && $job->id === $item->id);
        Sanctum::actingAs($this->clerk);

        $documentId = $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department, ['metadata' => ['invoice_number' => 'FV-2026-0042']]))->assertCreated()->json('data.document_id');

        $fileId = Document::query()->findOrFail((int) $documentId)->files()->sole()->id;
        Queue::assertPushed(GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::FILE && $job->id === $fileId);
        Queue::assertNotPushed(ExtractFileText::class, fn (ExtractFileText $job) => $job->fileId === $fileId);
    }

    public function test_discarding_removes_the_text(): void
    {
        $item = $this->arrive();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/inbox/$item->id/discard")->assertOk();

        $this->assertSame(ExtractionStatus::Removed, InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->status);
    }

    public function test_extracted_text_never_leaks_through_incoming_item_endpoints(): void
    {
        $this->invoiceRule();
        $item = $this->arrive();
        Sanctum::actingAs($this->admin);

        foreach (['/api/inbox', "/api/inbox/$item->id", "/api/inbox/$item->id/suggestion", "/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}", '/api/admin/inbox/status', '/api/classification-rules'] as $uri) {
            $this->assertStringNotContainsString('daňový doklad', (string) $this->getJson($uri)->assertOk()->getContent(), $uri);
        }
        $this->assertStringContainsString('daňový doklad', (string) $this->postJson('/api/classification/test', ['inbox_item_id' => $item->id])->assertOk()->json('data.text_preview'));
    }

    public function test_rule_values_are_converted_by_the_field_type_and_filing_keeps_them(): void
    {
        $type = $this->makeType([
            ['key' => 'variable_symbol', 'name' => 'Variabilní symbol', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem k úhradě', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);
        foreach ([['variable_symbol', 'Variabilní symbol', 'token'], ['total', 'Celkem k úhradě', 'line'], ['due_date', 'Datum splatnosti', 'line'], ['supplier', 'Dodavatel', 'line']] as $priority => [$key, $label, $read]) {
            FieldExtractionRule::query()->forceCreate(['document_type_id' => $type->id, 'field_key' => $key, 'priority' => $priority + 1, 'method' => 'anchor', 'labels' => [$label], 'read' => $read]);
        }
        $this->fakeExtractor((new FakeTextExtractor)->returns("Faktura\nDodavatel: Kontrolní dodavatel s.r.o.\nVariabilní symbol: 20260042\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 12 345,50 Kč\n"));
        $item = $this->arrive();
        Sanctum::actingAs($this->admin);

        $suggested = $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id=$type->id")->assertOk()->json('data.fields');
        $values = array_map(fn (array $field) => $field['value'], (array) $suggested);
        ksort($values);
        $this->assertSame(['due_date' => '2026-10-15', 'supplier' => 'Kontrolní dodavatel s.r.o.', 'total' => ['value' => 12345.5, 'currency' => 'CZK'], 'variable_symbol' => 20260042], $values, 'Converted by the field type before any validation: a number, an amount with currency, a date.');

        $id = (int) $this->postJson("/api/inbox/$item->id/convert", ['name' => 'Faktura', 'document_type_id' => $type->id, 'department_id' => $this->department->id, 'metadata' => $values])->assertCreated()->json('data.document_id');
        $stored = Document::query()->findOrFail($id)->metadata;
        ksort($stored);
        $this->assertSame($values, $stored, 'A rule with a valid output never ends as an empty field.');

        $second = $this->arrive('dalsi.pdf');
        $this->postJson("/api/inbox/$second->id/convert", ['name' => 'Faktura 2', 'document_type_id' => $type->id, 'department_id' => $this->department->id, 'metadata' => ['variable_symbol' => '20260042', 'total' => ['value' => '12345.5', 'currency' => 'CZK']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['metadata.variable_symbol', 'metadata.total.value']);
    }

    public function test_incoming_item_responses_carry_the_text_status_and_the_suggestion_summary(): void
    {
        $this->invoiceRule();
        $item = $this->arrive();
        Sanctum::actingAs($this->clerk);

        $data = $this->getJson("/api/inbox/$item->id")->assertOk()->json('data');

        $this->assertSame('done', $data['text_status']);
        $this->assertSame(['status' => 'suggested', 'rule_name' => 'Faktury', 'module_name' => null, 'module_note' => null, 'summary' => null, 'document_type' => ['id' => $this->type->id, 'name' => $this->type->name, 'color' => $this->type->color, 'icon' => $this->type->icon], 'department' => ['id' => $this->department->id, 'name' => $this->department->name]], $data['suggestion']);
        $this->assertSame('Faktury', $this->getJson('/api/inbox')->json('data.0.suggestion.rule_name'));
    }

    public function test_disabled_classification_computes_and_shows_nothing_and_manual_filing_works(): void
    {
        config(['contexico.classification.enabled' => false]);
        $this->invoiceRule();
        $item = $this->arrive();
        Sanctum::actingAs($this->admin);

        $this->assertSame(0, InboxItemSuggestion::query()->count());
        $this->getJson("/api/inbox/$item->id/suggestion")->assertOk()->assertJsonPath('data', null);
        $this->assertSame([], $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->json('data.fields'));
        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department))->assertCreated();
    }

    public function test_the_whole_flow_makes_no_network_request(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        $this->invoiceRule();
        $item = $this->arrive();
        Sanctum::actingAs($this->clerk);

        $this->getJson("/api/inbox/$item->id/field-suggestions?document_type_id={$this->type->id}")->assertOk();
        $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department))->assertCreated();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/classification/test', ['text' => self::TEXT, 'document_type_id' => $this->type->id])->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_second_provider_plugs_in_without_changing_the_core(): void
    {
        $this->invoiceRule(['assign_to_user_id' => null, 'department_id' => null]);
        $otherDepartment = Department::factory()->create();
        $second = new class($otherDepartment->id) implements SuggestionProvider
        {
            public function __construct(private readonly int $department) {}

            public function key(): string
            {
                return 'fake';
            }

            public function suggestClassification(InboxItem $item, ?string $text): ClassificationSuggestion
            {
                return new ClassificationSuggestion('fake', null, $this->department);
            }

            public function suggestFields(InboxItem $item, ?string $text, DocumentType $documentType): array
            {
                return ['invoice_number' => ['value' => 'Z-FAKE', 'rule_id' => null, 'evidence' => ''], 'due_date' => ['value' => '2030-01-01', 'rule_id' => null, 'evidence' => '']];
            }
        };
        $this->app->instance(SuggestionService::class, new SuggestionService([$this->app->make(RulesSuggestionProvider::class), $second]));

        $item = $this->arrive();

        $stored = InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame([$this->type->id, $otherDepartment->id, 'rules'], [$stored->document_type_id, $stored->department_id, $stored->provider], 'Composed per attribute in provider order.');
        $fields = app(InboxClassifier::class)->fields($item, $this->type);
        $this->assertSame('FV-2026-0042', $fields['invoice_number']['value'], 'The first provider wins per key.');
        $this->assertSame('rules', $fields['invoice_number']['provider']);

        $this->app->instance(SuggestionService::class, new SuggestionService([$second, $this->app->make(RulesSuggestionProvider::class)]));
        $this->assertSame('Z-FAKE', app(InboxClassifier::class)->fields($item, $this->type)['invoice_number']['value']);
    }
}
