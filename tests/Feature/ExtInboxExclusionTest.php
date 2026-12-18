<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\FieldExtractionRule;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\InboxItemText;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

class ExtInboxExclusionTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsInbox, BuildsLinks, RefreshDatabase;

    private const TEXT = "Výplatní páska – listopad 2026\nČíslo: MZ-2026-7001\nPodle Vaší objednávky OBJ-2026-7001, rodné číslo 800101/1234.\n";

    private const SCOPES = ['inbox:read', 'inbox:text', 'inbox:suggest'];

    private const NAMES = ['prvni', 'druha', 'treti', 'ctvrta', 'pata', 'sesta'];

    private const EXCLUDED_BODY = ['error' => ['code' => 'item_excluded', 'message' => 'The item belongs to a department or type this module excludes.']];

    private const UNCLASSIFIED_BODY = ['error' => ['code' => 'item_unclassified', 'message' => 'The rules do not place the item; with exclusions set, its text is not given out.']];

    private const WINNERS = [
        'unclassified' => [null, null],
        'allowed type without department' => ['fa', null],
        'allowed type and department' => ['fa', 'Obchodní oddělení'],
        'allowed type, excluded department' => ['fa', 'Personální oddělení'],
        'excluded type, allowed department' => ['mzdy', 'Obchodní oddělení'],
        'excluded type without department' => ['mzdy', null],
    ];

    /**
     * @var array<string, DocumentType>
     */
    private array $types = [];

    /**
     * @var array<string, Department>
     */
    private array $departments = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $order = $this->linkType('Objednávka', 'obj');
        foreach (['fa' => 'Faktura', 'mzdy' => 'Mzdy'] as $code => $name) {
            $this->types[$code] = $this->linkType($name, $code);
            $this->configureLinking($this->types[$code], [$order->id => ['labels' => ['Vaší objednávky']]], ['Číslo']);
            (new FieldExtractionRule)->forceFill(['document_type_id' => $this->types[$code]->id, 'field_key' => 'number', 'priority' => 1, 'method' => 'anchor', 'labels' => ['Číslo:'], 'read' => 'token'])->save();
        }
        foreach (['Personální oddělení', 'Obchodní oddělení'] as $name) {
            $this->departments[$name] = Department::factory()->create(['name' => $name]);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>|null  $manifest
     */
    private function module(string $slug, array $settings = [], bool $declares = true, ?array $manifest = null): Module
    {
        $fields = $declares ? [['key' => 'exclude_departments', 'label' => 'Nenavrhovat pro oddělení', 'type' => 'text'], ['key' => 'exclude_types', 'label' => 'Nenavrhovat pro typy dokumentů', 'type' => 'text']] : [];
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => $manifest ?? ['settings' => [['key' => 'model', 'label' => 'Model', 'type' => 'text'], ...$fields]],
            'granted_scopes' => self::SCOPES, 'granted_events' => [], 'activated_at' => now(), 'settings' => $settings]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => substr('ctx_'.$slug, 0, 12), 'token_hash' => hash('sha256', self::token($slug)), 'scopes' => self::SCOPES])->save();

        return $module;
    }

    private static function token(string $slug): string
    {
        return 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz';
    }

    private function as(string $slug): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.self::token($slug));
    }

    private function item(string $winner, string $name = 'vyplatni.pdf', ?string $text = self::TEXT): InboxItem
    {
        [$type, $department] = self::WINNERS[$winner];
        if ($type !== null) {
            $this->classificationRule($winner, [['filename', 'contains_any', pathinfo($name, PATHINFO_FILENAME)]], ['document_type_id' => $this->types[$type]->id, 'department_id' => $department === null ? null : $this->departments[$department]->id]);
        }
        $item = $this->newItem($name);
        if ($text !== null) {
            InboxItemText::query()->updateOrCreate(['inbox_item_id' => $item->id], ['status' => ExtractionStatus::Done, 'content' => $text]);
        }

        return $item;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertRefused(TestResponse $response, string $code): void
    {
        $response->assertForbidden()->assertExactJson($code === 'item_excluded' ? self::EXCLUDED_BODY : self::UNCLASSIFIED_BODY);
        foreach (['MZ-2026-7001', 'Výplatní', 'Personální', 'Obchodní', 'vyplatni', 'mzdy', 'Mzdy', '"fa"'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), 'A refusal never carries the text, names or codes.');
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function matrix(): array
    {
        $outcomes = [
            'unclassified' => ['text', 'item_unclassified', 'item_unclassified', 'item_unclassified'],
            'allowed type without department' => ['text', 'item_unclassified', 'text', 'item_unclassified'],
            'allowed type and department' => ['text', 'text', 'text', 'text'],
            'allowed type, excluded department' => ['text', 'item_excluded', 'text', 'item_excluded'],
            'excluded type, allowed department' => ['text', 'text', 'item_excluded', 'item_excluded'],
            'excluded type without department' => ['text', 'item_unclassified', 'item_excluded', 'item_excluded'],
        ];
        $rows = [];
        foreach ($outcomes as $winner => $byExclusion) {
            foreach (['nothing', 'D', 'T', 'D and T'] as $index => $exclusion) {
                $rows["$winner / $exclusion"] = [$winner, $exclusion, $byExclusion[$index]];
            }
        }

        return $rows;
    }

    #[DataProvider('matrix')]
    public function test_the_text_is_given_or_refused_by_the_winner_and_the_exclusions_of_the_module(string $winner, string $exclusion, string $outcome): void
    {
        $item = $this->item($winner);
        $this->module('ai-modul', [
            ...(str_contains($exclusion, 'D') ? ['exclude_departments' => 'Personální oddělení'] : []),
            ...(str_contains($exclusion, 'T') ? ['exclude_types' => 'mzdy'] : []),
        ]);

        $response = $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$item->id}/text");

        if ($outcome === 'text') {
            $response->assertOk()->assertExactJson(['data' => ['inbox_item_id' => $item->id, 'text' => self::TEXT]]);
        } else {
            $this->assertRefused($response, $outcome);
        }
    }

    public function test_the_cases_of_the_probe_with_the_manifest_of_the_ai_module_and_a_mail_source(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $this->assertIsArray($manifest);
        $this->module('ai-suggest', ['exclude_departments' => 'personalni ODDĚLENÍ', 'exclude_types' => 'MZDY'], manifest: $manifest);
        $department = $this->item('allowed type, excluded department', 'mzdovy.pdf');
        $type = $this->item('excluded type without department', 'smlouva.pdf');
        $unclassified = $this->item('unclassified', 'neznamy.pdf');

        $this->assertRefused($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$department->id}/text"), 'item_excluded');
        $this->assertRefused($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$type->id}/text"), 'item_excluded');
        $this->assertRefused($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}/text"), 'item_unclassified');
        $this->assertSame('Personální oddělení', $this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$department->id}")->assertOk()->json('data.rule_suggestion.department.name'));
        $this->assertSame('mzdy', $this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$type->id}")->assertOk()->json('data.rule_suggestion.document_type.code'));
        $this->assertNull($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}")->assertOk()->json('data.rule_suggestion'));

        $unclassified->forceFill(['source_kind' => InboxItem::SOURCE_MAIL, 'mail_subject' => 'Mzdy za listopad'])->save();
        $this->assertSame('mail', $this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}")->assertOk()->json('data.source.kind'));
        $this->assertRefused($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}/text"), 'item_unclassified');

        $this->classificationRule('Podle předmětu', [['subject', 'contains_any', 'Mzdy za listopad']], ['document_type_id' => $this->types['fa']->id, 'department_id' => $this->departments['Personální oddělení']->id]);
        $this->assertRefused($this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}/text"), 'item_excluded');
        $this->assertSame('Personální oddělení', $this->as('ai-suggest')->getJson("/api/ext/v1/inbox/{$unclassified->id}")->assertOk()->json('data.rule_suggestion.department.name'), 'A rule on the message decides the text as it decides the detail.');
    }

    public function test_entries_compare_folded_as_whole_entries_and_only_commas_are_no_exclusion(): void
    {
        $excluded = $this->item('allowed type, excluded department');
        $unclassified = $this->item('unclassified', 'neznamy.pdf');
        $module = $this->module('ai-modul');
        $uri = "/api/ext/v1/inbox/{$excluded->id}/text";

        foreach (['personalni ODDĚLENÍ', "  Personální \t  oddělení ", 'Obchodní oddělení, PERSONÁLNÍ ODDELENI'] as $setting) {
            $module->forceFill(['settings' => ['exclude_departments' => $setting]])->save();
            $this->assertRefused($this->as('ai-modul')->getJson($uri), 'item_excluded');
        }

        $module->forceFill(['settings' => ['exclude_departments' => 'Personální']])->save();
        $this->assertRefused($this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$unclassified->id}/text"), 'item_unclassified');
        $this->as('ai-modul')->getJson($uri)->assertOk()->assertJsonPath('data.text', self::TEXT);

        $module->forceFill(['settings' => ['exclude_types' => 'MZDY, fa']])->save();
        $this->assertRefused($this->as('ai-modul')->getJson($uri), 'item_excluded');

        foreach ([' , ,, ', '', '   ', ",\n,"] as $setting) {
            $module->forceFill(['settings' => ['exclude_departments' => $setting, 'exclude_types' => $setting]])->save();
            $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$unclassified->id}/text")->assertOk()->assertJsonPath('data.text', self::TEXT);
            $this->as('ai-modul')->getJson($uri)->assertOk();
        }
    }

    public function test_each_module_gets_the_text_by_its_own_exclusions_and_a_module_without_the_fields_as_before(): void
    {
        $personal = $this->item('allowed type, excluded department');
        $sales = $this->item('excluded type, allowed department', 'obchodni.pdf');
        $unclassified = $this->item('unclassified', 'neznamy.pdf');
        $this->module('modul-a', ['exclude_departments' => 'Personální oddělení']);
        $this->module('modul-b', ['exclude_departments' => 'Obchodní oddělení']);
        $this->module('bez-poli', ['exclude_departments' => 'Personální oddělení, Obchodní oddělení', 'exclude_types' => 'mzdy, fa'], declares: false);

        $this->assertRefused($this->as('modul-a')->getJson("/api/ext/v1/inbox/{$personal->id}/text"), 'item_excluded');
        $this->as('modul-a')->getJson("/api/ext/v1/inbox/{$sales->id}/text")->assertOk();
        $this->as('modul-b')->getJson("/api/ext/v1/inbox/{$personal->id}/text")->assertOk();
        $this->assertRefused($this->as('modul-b')->getJson("/api/ext/v1/inbox/{$sales->id}/text"), 'item_excluded');

        foreach ([$personal, $sales, $unclassified] as $item) {
            $this->as('bez-poli')->getJson("/api/ext/v1/inbox/{$item->id}/text")->assertOk()->assertExactJson(['data' => ['inbox_item_id' => $item->id, 'text' => self::TEXT]]);
        }
        $this->assertSame(['model'], array_keys(app(ModuleSettings::class)->forModule(Module::query()->where('slug', 'bez-poli')->sole())), 'Values the manifest does not declare are not seen by the core.');
    }

    public function test_a_text_that_is_not_ready_answers_409_before_the_decision(): void
    {
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení', 'exclude_types' => 'mzdy']);
        $unclassified = $this->item('unclassified', 'neznamy.pdf', text: null);
        $excluded = $this->item('allowed type, excluded department', text: null);

        foreach ([$unclassified, $excluded] as $item) {
            $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$item->id}/text")->assertStatus(409)->assertJsonPath('error.code', 'text_not_ready');
        }
        $excluded->forceFill(['status' => InboxItemStatus::Discarded])->save();
        $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$excluded->id}/text")->assertNotFound();
    }

    public function test_the_detail_of_a_refused_item_keeps_the_type_and_the_department_without_what_the_text_holds(): void
    {
        $refused = $this->item('allowed type, excluded department');
        $allowed = $this->item('allowed type and department', 'obchodni.pdf');
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení']);
        $this->module('bez-vylouceni');
        $fa = ['id' => $this->types['fa']->id, 'code' => 'fa'];

        $detail = $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$refused->id}")->assertOk();
        $this->assertSame(['document_type' => $fa, 'department' => ['id' => $this->departments['Personální oddělení']->id, 'name' => 'Personální oddělení'], 'fields' => [], 'references' => 0], $detail->json('data.rule_suggestion'));
        $this->assertSame(['id', 'name', 'size', 'mime_type', 'status', 'text_status', 'received_at', 'source', 'rule_suggestion', 'summary'], array_keys($detail->json('data')), 'The shape of the detail stays.');
        $this->assertStringNotContainsString('MZ-2026-7001', (string) $detail->getContent());

        $unchanged = ['document_type' => $fa, 'department' => ['id' => $this->departments['Personální oddělení']->id, 'name' => 'Personální oddělení'], 'fields' => ['number'], 'references' => 1];
        $this->assertSame($unchanged, $this->as('bez-vylouceni')->getJson("/api/ext/v1/inbox/{$refused->id}")->assertOk()->json('data.rule_suggestion'), 'A module without exclusions sees the detail as before.');
        $this->assertSame(['document_type' => $fa, 'department' => ['id' => $this->departments['Obchodní oddělení']->id, 'name' => 'Obchodní oddělení'], 'fields' => ['number'], 'references' => 1],
            $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$allowed->id}")->assertOk()->json('data.rule_suggestion'), 'An allowed item keeps its fields and references.');
    }

    public function test_the_decision_of_the_text_is_the_rule_suggestion_of_the_detail_and_never_counts_as_a_match(): void
    {
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení', 'exclude_types' => 'mzdy']);
        $items = [];
        foreach (array_keys(self::WINNERS) as $index => $winner) {
            $items[$winner] = $this->item($winner, self::NAMES[$index].'.pdf');
        }
        $before = ClassificationRule::query()->orderBy('id')->get(['id', 'matched_count', 'last_matched_at'])->toArray();

        foreach ($items as $winner => $item) {
            $rule = $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->json('data.rule_suggestion');
            $text = $this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$item->id}/text");
            $department = is_array($rule) ? ($rule['department']['name'] ?? null) : null;
            $expected = match (true) {
                $department === 'Personální oddělení', is_array($rule) && $rule['document_type']['code'] === 'mzdy' => 'item_excluded',
                $department === null => 'item_unclassified',
                default => null,
            };
            $this->assertSame([self::WINNERS[$winner][0], self::WINNERS[$winner][1]], [is_array($rule) ? $rule['document_type']['code'] : null, $department], $winner);
            $this->assertSame($expected, $text->status() === 200 ? null : $text->json('error.code'), "$winner: the text follows the rule suggestion of the detail.");
            $this->assertSame($expected === null ? ['number'] : [], is_array($rule) ? $rule['fields'] : [], $winner);
            $this->as('ai-modul')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $this->types['fa']->id])->assertStatus($expected === null ? 200 : 403);
        }

        $this->assertSame($before, ClassificationRule::query()->orderBy('id')->get(['id', 'matched_count', 'last_matched_at'])->toArray(), 'Deciding never touches the statistics of the rules.');
    }

    public function test_a_change_of_the_settings_applies_to_the_next_request(): void
    {
        $item = $this->item('allowed type without department');
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení']);
        $uri = "/api/ext/v1/inbox/{$item->id}/text";
        $this->assertRefused($this->as('ai-modul')->getJson($uri), 'item_unclassified');

        $admin = User::factory()->admin()->create();
        $save = function (array $values) use ($admin): void {
            Sanctum::actingAs($admin);
            $this->withHeader('Authorization', '')->putJson('/api/admin/modules/ai-modul/settings', ['values' => $values])->assertOk();
        };

        $save(['exclude_departments' => '']);
        $this->as('ai-modul')->getJson($uri)->assertOk()->assertJsonPath('data.text', self::TEXT);
        $save(['exclude_types' => 'fa']);
        $this->assertRefused($this->as('ai-modul')->getJson($uri), 'item_excluded');
        $save(['exclude_types' => 'mzdy']);
        $this->as('ai-modul')->getJson($uri)->assertOk();
    }

    public function test_a_suggestion_for_a_refused_item_is_refused_before_its_body_and_nothing_is_stored(): void
    {
        $excluded = $this->item('allowed type, excluded department');
        $unclassified = $this->item('unclassified', 'neznamy.pdf');
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení']);
        $valid = ['document_type_id' => $this->types['fa']->id, 'department_id' => $this->departments['Obchodní oddělení']->id, 'fields' => [['key' => 'number', 'value' => 'MZ-2026-7001', 'evidence' => 'Číslo: MZ-2026-7001']],
            'references' => [['type_code' => 'obj', 'number' => 'OBJ-2026-7001', 'evidence' => 'Vaší objednávky OBJ-2026-7001']], 'relations' => [['type_code' => 'obj', 'quote' => 'rodné číslo 800101/1234']]];
        $invalid = ['fields' => [['key' => 'number', 'value' => 'x']], 'confidence' => 'jistě'];

        foreach (['item_excluded' => $excluded, 'item_unclassified' => $unclassified] as $code => $item) {
            foreach ([$valid, $invalid, []] as $body) {
                $this->assertRefused($this->as('ai-modul')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $body), $code);
            }
        }

        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->count(), 'A refusal is not audited (U3).');
        $this->as('ai-modul')->putJson('/api/ext/v1/inbox/999999/suggestion', $valid)->assertNotFound();
    }

    public function test_a_suggestion_before_the_text_is_ready_is_decided_by_the_rules_without_the_text(): void
    {
        $this->module('ai-modul', ['exclude_departments' => 'Personální oddělení']);
        $item = $this->item('unclassified', 'obchodni.pdf', text: null);
        $uri = "/api/ext/v1/inbox/{$item->id}/suggestion";
        $body = ['document_type_id' => $this->types['fa']->id, 'department_id' => $this->departments['Obchodní oddělení']->id];

        $this->assertRefused($this->as('ai-modul')->putJson($uri, $body), 'item_unclassified');
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());

        $this->classificationRule('Obchod', [['filename', 'contains_any', 'obchodni']], ['document_type_id' => $this->types['fa']->id, 'department_id' => $this->departments['Obchodní oddělení']->id]);
        $this->as('ai-modul')->putJson($uri, $body)->assertOk()->assertJsonPath('data.department_id', $this->departments['Obchodní oddělení']->id);
        $this->assertSame(1, InboxItemExternalSuggestion::query()->count());
    }

    public function test_a_module_still_deletes_its_own_suggestion_of_a_refused_item(): void
    {
        $item = $this->item('allowed type, excluded department');
        $module = $this->module('ai-modul');
        $this->as('ai-modul')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $this->types['fa']->id])->assertOk();
        $this->assertSame(1, InboxItemExternalSuggestion::query()->count());

        $module->forceFill(['settings' => ['exclude_departments' => 'Personální oddělení']])->save();
        $this->assertRefused($this->as('ai-modul')->getJson("/api/ext/v1/inbox/{$item->id}/text"), 'item_excluded');
        $this->as('ai-modul')->deleteJson("/api/ext/v1/inbox/{$item->id}/suggestion")->assertNoContent();
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
        $this->as('ai-modul')->deleteJson("/api/ext/v1/inbox/{$item->id}/suggestion")->assertNoContent();
    }
}
