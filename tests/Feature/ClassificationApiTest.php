<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\FieldExtractionRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsClassification;
use Tests\TestCase;

class ClassificationApiTest extends TestCase
{
    use BuildsClassification, RefreshDatabase;

    private User $admin;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->type = DocumentType::factory()->create(['name' => 'Faktura']);
        $this->type->defineFields([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
        ]);
        Sanctum::actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Faktury Alza',
            'enabled' => true,
            'document_type_id' => $this->type->id,
            'department_id' => null,
            'assign_to_user_id' => null,
            'conditions' => [
                ['source' => 'filename', 'operator' => 'contains_any', 'value' => 'alza*', 'negate' => false],
                ['source' => 'text', 'operator' => 'contains_any', 'value' => "daňový doklad\nfaktura", 'negate' => false],
            ],
        ];
    }

    public function test_every_endpoint_requires_authentication_and_the_admin_role(): void
    {
        $rule = $this->classificationRule('pravidlo', [['text', 'contains_any', 'faktura']]);
        $endpoints = [
            ['getJson', '/api/classification-rules'], ['postJson', '/api/classification-rules'], ['getJson', "/api/classification-rules/$rule->id"],
            ['putJson', "/api/classification-rules/$rule->id"], ['deleteJson', "/api/classification-rules/$rule->id"], ['postJson', '/api/classification-rules/reorder'],
            ['getJson', "/api/document-types/{$this->type->id}/extraction-rules"], ['putJson', "/api/document-types/{$this->type->id}/extraction-rules"],
            ['postJson', '/api/classification/test'], ['postJson', '/api/admin/classification/recompute'],
        ];

        Sanctum::actingAs(User::factory()->create());
        foreach ($endpoints as [$method, $uri]) {
            $this->{$method}($uri)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        foreach ($endpoints as [$method, $uri]) {
            $this->withHeader('Authorization', '')->{$method}($uri)->assertUnauthorized();
        }
        $this->assertSame(1, ClassificationRule::query()->count());
    }

    public function test_admin_creates_a_rule_with_conditions_appended_to_the_end(): void
    {
        $existing = $this->classificationRule('starší', [['text', 'contains_any', 'smlouva']]);
        $department = Department::factory()->create(['name' => 'Nákup']);
        $user = User::factory()->create(['name' => 'Účetní']);

        $data = $this->postJson('/api/classification-rules', $this->payload(['department_id' => $department->id, 'assign_to_user_id' => $user->id]))->assertCreated()->json('data');

        $this->assertSame(['id', 'name', 'priority', 'enabled', 'document_type', 'department', 'assign_to', 'conditions', 'skip_reason', 'last_error', 'last_error_at', 'matched_count', 'last_matched_at', 'updated_at'], array_keys($data));
        $this->assertGreaterThan($existing->priority, $data['priority']);
        $this->assertSame(['id' => $department->id, 'name' => 'Nákup', 'active' => true], $data['department']);
        $this->assertSame(['id' => $user->id, 'name' => 'Účetní'], $data['assign_to']);
        $this->assertSame([
            ['source' => 'filename', 'operator' => 'contains_any', 'value' => 'alza*', 'negate' => false],
            ['source' => 'text', 'operator' => 'contains_any', 'value' => "daňový doklad\nfaktura", 'negate' => false],
        ], $data['conditions']);
        $event = AuditEvent::query()->where('event', AuditEventType::ClassificationRuleCreated->value)->sole();
        $this->assertSame(['name' => 'Faktury Alza'], $event->context);
        $this->assertSame($this->admin->id, $event->actor_id);
    }

    public function test_validation_of_rules_and_conditions(): void
    {
        $this->classificationRule('Obsazený název', [['text', 'contains_any', 'x']]);
        $inactive = DocumentType::factory()->create(['active' => false]);
        $cases = [
            'name' => [['name' => ''], ['name' => str_repeat('a', 121)], ['name' => 'Obsazený název'], ['name' => ['x']]],
            'enabled' => [['enabled' => 'yes']],
            'document_type_id' => [['document_type_id' => null], ['document_type_id' => 999999], ['document_type_id' => $inactive->id]],
            'department_id' => [['department_id' => 999999]],
            'assign_to_user_id' => [['assign_to_user_id' => 999999]],
            'conditions' => [['conditions' => []], ['conditions' => array_fill(0, 11, ['source' => 'text', 'operator' => 'contains_any', 'value' => 'a'])], ['conditions' => 'x']],
            'conditions.0.source' => [['conditions' => [['source' => 'email', 'operator' => 'contains_any', 'value' => 'a']]]],
            'conditions.0.operator' => [['conditions' => [['source' => 'text', 'operator' => 'like', 'value' => 'a']]]],
            'conditions.0.value' => [
                ['conditions' => [['source' => 'text', 'operator' => 'contains_any', 'value' => '']]],
                ['conditions' => [['source' => 'text', 'operator' => 'contains_any', 'value' => str_repeat('a', 501)]]],
                ['conditions' => [['source' => 'text', 'operator' => 'contains_any', 'value' => "\n*\n "]]],
                ['conditions' => [['source' => 'text', 'operator' => 'regex', 'value' => '(unclosed']]],
            ],
        ];

        foreach ($cases as $field => $bodies) {
            foreach ($bodies as $body) {
                $this->postJson('/api/classification-rules', $this->payload($body))->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->assertSame(1, ClassificationRule::query()->count());
    }

    public function test_regex_error_message_is_clear(): void
    {
        $message = $this->postJson('/api/classification-rules', $this->payload(['conditions' => [['source' => 'text', 'operator' => 'regex', 'value' => '([a-z]']]]))
            ->assertStatus(422)->json('errors')['conditions.0.value'][0];

        $this->assertStringStartsWith('Neplatný regulární výraz:', $message);
        $this->assertStringContainsString('missing closing parenthesis', $message);
    }

    public function test_limits_of_ten_conditions_and_two_hundred_rules(): void
    {
        $ten = array_fill(0, 10, ['source' => 'text', 'operator' => 'contains_any', 'value' => 'a', 'negate' => false]);
        $this->postJson('/api/classification-rules', $this->payload(['conditions' => $ten]))->assertCreated();

        config(['contexico.classification.max_rules' => 2]);
        $this->postJson('/api/classification-rules', $this->payload(['name' => 'druhé']))->assertCreated();
        $this->postJson('/api/classification-rules', $this->payload(['name' => 'třetí']))->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_update_replaces_the_rule_and_its_conditions_and_clears_the_error_flag(): void
    {
        $rule = $this->classificationRule('původní', [['text', 'contains_any', 'a'], ['text', 'contains_any', 'b']]);
        $rule->forceFill(['last_error' => 'regex_error', 'matched_count' => 5])->save();

        $data = $this->putJson("/api/classification-rules/$rule->id", $this->payload(['name' => 'původní', 'conditions' => [['source' => 'text', 'operator' => 'regex', 'value' => 'FV-\d+']]]))->assertOk()->json('data');

        $this->assertCount(1, $data['conditions']);
        $this->assertNull($data['last_error']);
        $this->assertSame(5, $data['matched_count']);
        $this->assertSame($rule->priority, $data['priority']);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::ClassificationRuleUpdated->value)->count());
    }

    public function test_delete_removes_the_rule_with_its_conditions(): void
    {
        $rule = $this->classificationRule('smazat', [['text', 'contains_any', 'a']]);

        $this->deleteJson("/api/classification-rules/$rule->id")->assertNoContent();

        $this->assertSame(0, ClassificationRule::query()->count());
        $this->assertDatabaseCount('classification_rule_conditions', 0);
        $this->getJson("/api/classification-rules/$rule->id")->assertNotFound();
        $this->assertSame(['name' => 'smazat'], AuditEvent::query()->where('event', AuditEventType::ClassificationRuleDeleted->value)->sole()->context);
    }

    public function test_reorder_must_contain_every_rule(): void
    {
        $a = $this->classificationRule('a', [['text', 'contains_any', 'a']]);
        $b = $this->classificationRule('b', [['text', 'contains_any', 'b']]);
        $c = $this->classificationRule('c', [['text', 'contains_any', 'c']]);

        $this->postJson('/api/classification-rules/reorder', ['ids' => [$c->id, $a->id]])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->postJson('/api/classification-rules/reorder', ['ids' => [$c->id, $a->id, $b->id, 999]])->assertStatus(422);
        $this->postJson('/api/classification-rules/reorder', ['ids' => [$c->id, $c->id, $a->id]])->assertStatus(422);

        $data = $this->postJson('/api/classification-rules/reorder', ['ids' => [$c->id, $a->id, $b->id]])->assertOk()->json('data');

        $this->assertSame(['c', 'a', 'b'], array_column($data, 'name'));
        $this->assertSame([1, 2, 3], array_column($data, 'priority'));
    }

    public function test_list_reports_skip_reasons_and_errors(): void
    {
        $this->classificationRule('vypnuté', [['text', 'contains_any', 'a']], ['enabled' => false]);
        $this->classificationRule('neaktivní typ', [['text', 'contains_any', 'a']], ['document_type_id' => DocumentType::factory()->create(['active' => false])->id]);
        $this->classificationRule('chybné', [['text', 'regex', '(a+)+$']], ['last_error' => 'regex_error']);

        $data = $this->getJson('/api/classification-rules')->assertOk()->json('data');

        $this->assertSame(['disabled', 'inactive_type', null], array_column($data, 'skip_reason'));
        $this->assertSame('regex_error', $data[2]['last_error']);
    }

    public function test_field_rules_are_replaced_as_a_whole_and_never_create_a_type_version(): void
    {
        $version = $this->type->version;
        $body = ['rules' => [
            ['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['Číslo faktury', 'Faktura č.'], 'read' => 'token'],
            ['field_key' => 'due_date', 'method' => 'regex', 'pattern' => 'splatnosti:\s*(.+)'],
        ]];

        $data = $this->putJson("/api/document-types/{$this->type->id}/extraction-rules", $body)->assertOk()->json('data');

        $this->assertSame($version, $this->type->refresh()->version);
        $this->assertSame(['invoice_number', 'due_date'], array_column($data['rules'], 'field_key'));
        $this->assertSame([1, 2], array_column($data['rules'], 'priority'));
        $this->assertNull($data['rules'][1]['labels']);
        $this->assertSame([1, 1], array_column($data['rules'], 'occurrence'), 'The first occurrence by default.');
        $this->assertSame([null, null], array_column($data['rules'], 'scope_after'));
        $this->assertSame([null, null], array_column($data['rules'], 'scope_before'));
        $this->putJson("/api/document-types/{$this->type->id}/extraction-rules", ['rules' => [$body['rules'][1]]])->assertOk();
        $this->assertSame(1, FieldExtractionRule::query()->count());
        $this->assertSame(['document_type_id' => $this->type->id, 'count' => 1], AuditEvent::query()->where('event', AuditEventType::ExtractionRulesUpdated->value)->latest('id')->firstOrFail()->context);
    }

    public function test_occurrence_scope_and_read_are_stored_for_both_methods(): void
    {
        $uri = "/api/document-types/{$this->type->id}/extraction-rules";
        $labels = array_map(fn (int $i) => "Štítek $i", range(1, 10));
        $body = ['rules' => [
            ['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => $labels, 'read' => 'line_full', 'occurrence' => -1, 'scope_after' => ['  Dodavatel  '], 'scope_before' => ['Odběratel']],
            ['field_key' => 'due_date', 'method' => 'regex', 'pattern' => 'splatnosti:\s*(.+)', 'occurrence' => 10, 'scope_after' => ['Odběratel'], 'read' => 'line', 'labels' => ['x']],
            ['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['Číslo'], 'read' => 'line', 'occurrence' => null, 'scope_after' => [], 'scope_before' => null],
        ]];

        $rules = $this->putJson($uri, $body)->assertOk()->json('data.rules');

        $this->assertSame([-1, 10, 1], array_column($rules, 'occurrence'));
        $this->assertSame([['Dodavatel'], ['Odběratel'], null], array_column($rules, 'scope_after'));
        $this->assertSame([['Odběratel'], null, null], array_column($rules, 'scope_before'));
        $this->assertSame(['line_full', null, 'line'], array_column($rules, 'read'));
        $this->assertSame([$labels, null, ['Číslo']], array_column($rules, 'labels'));
        $this->assertSame($rules, $this->getJson($uri)->assertOk()->json('data.rules'));
    }

    public function test_field_rule_validation(): void
    {
        $uri = "/api/document-types/{$this->type->id}/extraction-rules";
        $cases = [
            'rules.0.field_key' => [['field_key' => 'neexistuje', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'token']],
            'rules.0.method' => [['field_key' => 'invoice_number', 'method' => 'ml']],
            'rules.0.labels' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => [], 'read' => 'token'], ['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => range('a', 'k'), 'read' => 'token']],
            'rules.0.read' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'word']],
            'rules.0.occurrence' => array_map(fn ($o) => ['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'token', 'occurrence' => $o], ['second', 0, -2, 11, 1.5]),
            'rules.0.scope_after' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'token', 'scope_after' => ['a', 'b', 'c', 'd', 'e', 'f']], ['field_key' => 'invoice_number', 'method' => 'regex', 'pattern' => '(a)', 'scope_after' => 'Dodavatel']],
            'rules.0.scope_after.0' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'token', 'scope_after' => [str_repeat('a', 101)]]],
            'rules.0.scope_before' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => ['a'], 'read' => 'token', 'scope_before' => ['a', 'b', 'c', 'd', 'e', 'f']]],
            'rules.0.labels.0' => [['field_key' => 'invoice_number', 'method' => 'anchor', 'labels' => [str_repeat('a', 101)], 'read' => 'token']],
            'rules.0.pattern' => [
                ['field_key' => 'invoice_number', 'method' => 'regex', 'pattern' => '(unclosed'],
                ['field_key' => 'invoice_number', 'method' => 'regex', 'pattern' => 'bez skupiny'],
                ['field_key' => 'invoice_number', 'method' => 'regex', 'pattern' => '(a)(b)'],
                ['field_key' => 'invoice_number', 'method' => 'regex', 'pattern' => '('.str_repeat('a', 500).')'],
            ],
        ];

        foreach ($cases as $field => $rules) {
            foreach ($rules as $rule) {
                $this->putJson($uri, ['rules' => [$rule]])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->putJson($uri, [])->assertStatus(422);
        $this->assertSame(0, FieldExtractionRule::query()->count());
        $this->putJson('/api/document-types/999999/extraction-rules', ['rules' => []])->assertNotFound();
    }

    public function test_field_rule_of_a_removed_field_is_reported(): void
    {
        $this->putJson("/api/document-types/{$this->type->id}/extraction-rules", ['rules' => [['field_key' => 'due_date', 'method' => 'anchor', 'labels' => ['Splatnost'], 'read' => 'line']]])->assertOk();
        $this->type->replaceFields([['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        $this->assertTrue($this->getJson("/api/document-types/{$this->type->id}/extraction-rules")->json('data.rules.0.field_missing'));
    }

    public function test_try_it_with_a_sample_text_shows_every_rule_the_winner_and_field_values_without_storing_anything(): void
    {
        $first = $this->classificationRule('faktury', [['text', 'contains_any', 'faktura']], ['document_type_id' => $this->type->id]);
        $this->classificationRule('také faktury', [['text', 'contains_any', 'faktura']]);
        $this->classificationRule('smlouvy', [['text', 'contains_any', 'smlouva']]);
        FieldExtractionRule::query()->forceCreate(['document_type_id' => $this->type->id, 'field_key' => 'invoice_number', 'priority' => 1, 'method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);
        $events = AuditEvent::query()->count();

        $data = $this->postJson('/api/classification/test', ['text' => "Faktura\nČíslo faktury: <script>FV-1</script>", 'filename' => 'a.pdf'])->assertOk()->json('data');

        $this->assertSame(['id' => $first->id, 'name' => 'faktury'], $data['winner']);
        $this->assertSame(['matched', 'matched', 'not_matched'], array_column($data['rules'], 'result'));
        $this->assertSame([true, false, false], array_column($data['rules'], 'winner'));
        $this->assertSame('<script>FV-1</script>', $data['fields'][0]['value'], 'Values are user content returned as text.');
        $this->assertSame(['label' => 'Číslo faktury', 'occurrence' => 1, 'scope' => false], array_intersect_key($data['fields'][0], array_flip(['label', 'occurrence', 'scope'])), 'The tool shows the label and the occurrence used.');
        $this->assertNull($data['text_preview'], 'Sample text is not echoed back as a preview.');
        $this->assertSame($events, AuditEvent::query()->count(), 'The tool is not audited.');
        $this->assertSame(0, $first->refresh()->matched_count, 'The tool changes no statistics.');
    }

    public function test_try_it_validates_the_input(): void
    {
        $this->postJson('/api/classification/test', [])->assertStatus(422)->assertJsonValidationErrors(['inbox_item_id', 'text']);
        $this->postJson('/api/classification/test', ['text' => str_repeat('a', 50001)])->assertStatus(422)->assertJsonValidationErrors('text');
        $this->postJson('/api/classification/test', ['text' => 'a', 'inbox_item_id' => 1])->assertStatus(422);
        $this->postJson('/api/classification/test', ['inbox_item_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('inbox_item_id');
        $this->postJson('/api/classification/test', ['text' => 'a', 'document_type_id' => DocumentType::factory()->create(['active' => false])->id])->assertStatus(422)->assertJsonValidationErrors('document_type_id');
        $this->postJson('/api/classification/test', ['text' => str_repeat('a', 50000)])->assertOk();
    }

    public function test_try_it_is_rate_limited(): void
    {
        config(['contexico.classification.test_per_minute' => 2]);

        $this->postJson('/api/classification/test', ['text' => 'a'])->assertOk();
        $this->postJson('/api/classification/test', ['text' => 'a'])->assertOk();
        $this->postJson('/api/classification/test', ['text' => 'a'])->assertStatus(429);
    }

    public function test_rule_names_and_values_are_returned_as_plain_json_text(): void
    {
        $this->postJson('/api/classification-rules', $this->payload(['name' => '<img src=x onerror=alert(1)>', 'conditions' => [['source' => 'text', 'operator' => 'contains_any', 'value' => '<script>alert(1)</script>']]]))->assertCreated();

        $rule = $this->getJson('/api/classification-rules')->json('data.0');
        $this->assertSame('<img src=x onerror=alert(1)>', $rule['name']);
        $this->assertSame('<script>alert(1)</script>', $rule['conditions'][0]['value']);
    }
}
