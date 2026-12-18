<?php

namespace Tests\Unit;

use App\Modules\Catalog;
use App\Modules\ManifestValidator;
use App\Modules\ModuleCapabilities;
use App\Modules\SettingsSchema;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Milestone 19, part B1: the "capabilities" of a module manifest — a closed catalogue, each capability optionally
 * switched by a boolean setting; an unknown capability is left out with a warning (a newer module on this core) and an
 * older core ignores the whole key.
 *
 * @phpstan-import-type Field from SettingsSchema
 */
class ModuleCapabilitiesTest extends TestCase
{
    /**
     * @return list<Field>
     */
    private static function fields(): array
    {
        return SettingsSchema::parse([
            ['key' => 'linking_words', 'label' => 'Návrh slov pro typ', 'type' => 'boolean', 'default' => true],
            ['key' => 'model', 'label' => 'Model', 'type' => 'text'],
        ])['fields'] ?? [];
    }

    public function test_known_capabilities_are_kept_with_their_switch_and_unknown_ones_are_left_out_with_a_warning(): void
    {
        $this->assertSame(['linking_words', 'reports', 'filter_assistant', 'document_assistant'], array_keys(Catalog::CAPABILITIES));
        $this->assertSame(['capabilities' => [['key' => 'linking_words', 'setting' => 'linking_words']], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([['key' => 'linking_words', 'setting' => 'linking_words']], self::fields()));
        $this->assertSame(['capabilities' => [['key' => 'linking_words', 'setting' => null]], 'reason' => null, 'warnings' => ['unknown_capability:future_thing']], ModuleCapabilities::parse([['key' => 'future_thing'], ['key' => 'linking_words']], self::fields()));
        $this->assertSame(['capabilities' => [], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([], []));
    }

    public function test_an_invalid_list_or_a_known_capability_with_a_bad_switch_is_refused(): void
    {
        foreach ([
            'not a list' => 'linking_words',
            'object' => ['linking_words' => true],
            'duplicate' => [['key' => 'linking_words'], ['key' => 'linking_words']],
            'missing setting' => [['key' => 'linking_words', 'setting' => 'nothing']],
            'text setting' => [['key' => 'linking_words', 'setting' => 'model']],
            'setting not a string' => [['key' => 'linking_words', 'setting' => true]],
        ] as $case => $capabilities) {
            $this->assertSame('invalid_capabilities', ModuleCapabilities::parse($capabilities, self::fields())['reason'], $case);
        }
        $this->assertNotSame('dms.modules.reasons.invalid_capabilities', __('dms.modules.reasons.invalid_capabilities'));
        $this->assertNotSame('dms.modules.unknown_capability', __('dms.modules.unknown_capability'));
    }

    public function test_unknown_or_unreadable_entries_are_left_out_with_a_warning_whatever_their_switch(): void
    {
        $parsed = ModuleCapabilities::parse([
            ['key' => 'future_thing', 'setting' => 'future_select'],
            ['key' => 'future_thing', 'setting' => 'model'],
            ['key' => 'Linking-Words'],
            ['key' => "bad\u{202E}<key>"],
            'linking_words',
            ['setting' => 'linking_words'],
            ...array_map(fn (int $i) => ['key' => 'future_'.$i], range(1, ModuleCapabilities::MAX + 5)),
            ['key' => 'linking_words', 'setting' => 'linking_words'],
        ], self::fields());

        $this->assertNull($parsed['reason'], 'A newer module keeps working on this core.');
        $this->assertSame([['key' => 'linking_words', 'setting' => 'linking_words']], $parsed['capabilities'], 'A known capability after many unknown ones still counts.');
        $this->assertSame(['unknown_capability:future_thing', 'unknown_capability:Linking-Words', 'unknown_capability:bad????key?', 'unknown_capability:?',
            'unknown_capability:future_1', 'unknown_capability:future_2', 'unknown_capability:future_3', 'unknown_capability:future_4', 'unknown_capability:future_5', 'unknown_capability:future_6'], $parsed['warnings'], 'At most 10 warnings, each once, the key made printable.');
        $this->assertSame(['capabilities' => [], 'reason' => null, 'warnings' => ['unknown_capability:'.str_repeat('x', 40)]], ModuleCapabilities::parse([['key' => str_repeat('x', 60)]], []));
    }

    public function test_the_manifest_keeps_capabilities_and_reports_their_problems(): void
    {
        $manifest = ['manifest_version' => 1, 'id' => 'slova-demo', 'name' => 'Slova', 'version' => '1.0.0', 'author' => 'A',
            'settings' => [['key' => 'linking_words', 'label' => 'Návrh slov pro typ', 'type' => 'boolean', 'default' => true]]];
        $validator = app(ManifestValidator::class);

        $plain = $validator->validate('slova-demo', (string) json_encode($manifest));
        $this->assertSame([null, [], []], [$plain['reason'], $plain['warnings'], $plain['manifest']['capabilities'] ?? null], 'Without the key the module offers nothing.');

        $capabilities = [['key' => 'linking_words', 'setting' => 'linking_words'], ['key' => 'future_thing']];
        $this->assertSame('webhook_required', $validator->validate('slova-demo', (string) json_encode([...$manifest, 'capabilities' => $capabilities]))['reason'], 'Milestone 20: the core asks about a capability at the webhook URL.');
        $offered = $validator->validate('slova-demo', (string) json_encode([...$manifest, 'webhook_url' => 'http://127.0.0.1:9301/hook', 'capabilities' => $capabilities]));
        $this->assertNull($offered['reason']);
        $this->assertSame(['unknown_capability:future_thing'], $offered['warnings']);
        $this->assertSame([['key' => 'linking_words', 'setting' => 'linking_words']], $offered['manifest']['capabilities'] ?? null);

        $this->assertSame('invalid_capabilities', $validator->validate('slova-demo', (string) json_encode([...$manifest, 'webhook_url' => 'http://127.0.0.1:9301/hook', 'capabilities' => [['key' => 'linking_words', 'setting' => 'missing']]]))['reason']);

        config(['contexico.version' => '0.19.0']);
        $shipped = $validator->validate('ai-suggest', (string) file_get_contents(base_path('modules/ai-suggest/manifest.json')));
        $this->assertSame([null, []], [$shipped['reason'], $shipped['warnings']]);
        $this->assertSame([['key' => 'linking_words', 'setting' => 'linking_words'], ['key' => 'filter_assistant', 'setting' => 'filter_assistant'], ['key' => 'document_assistant', 'setting' => 'document_assistant']], $shipped['manifest']['capabilities'] ?? null);
        $switch = array_column((array) ($shipped['manifest']['settings'] ?? []), null, 'key')['linking_words'] ?? [];
        $this->assertSame(['boolean', true], [$switch['type'] ?? null, $switch['default'] ?? null], 'On by default: nothing is spent until the administrator clicks.');
        $assistant = array_column((array) ($shipped['manifest']['settings'] ?? []), null, 'key')['filter_assistant'] ?? [];
        $this->assertSame(['boolean', false], [$assistant['type'] ?? null, $assistant['default'] ?? null], 'Milestone 23: off by default, every user of the list may ask once it is on.');
        $document = array_column((array) ($shipped['manifest']['settings'] ?? []), null, 'key')['document_assistant'] ?? [];
        $this->assertSame(['boolean', false], [$document['type'] ?? null, $document['default'] ?? null], 'Milestone 25: off by default, the text of a document leaves only once the administrator switches it on.');
    }

    public function test_the_document_assistant_is_a_known_capability_and_nothing_is_asked_while_modules_are_off(): void
    {
        $this->assertSame('document_assistant', ModuleCapabilities::DOCUMENT_ASSISTANT);
        $this->assertSame('POST <base>/document-assistant', Catalog::CAPABILITIES[ModuleCapabilities::DOCUMENT_ASSISTANT]);
        $fields = SettingsSchema::parse([['key' => 'document_assistant', 'label' => 'AI u dokladu', 'type' => 'boolean', 'default' => false]])['fields'] ?? [];
        $this->assertSame(['capabilities' => [['key' => 'document_assistant', 'setting' => 'document_assistant']], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([['key' => 'document_assistant', 'setting' => 'document_assistant']], $fields));

        config(['contexico.modules.enabled' => false]);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame([], ModuleCapabilities::offering(ModuleCapabilities::DOCUMENT_ASSISTANT));
        $this->assertSame(['filter_assistant' => false, 'document_assistant' => false], ModuleCapabilities::available([ModuleCapabilities::FILTER_ASSISTANT, ModuleCapabilities::DOCUMENT_ASSISTANT]));
        $this->assertSame(0, $queries, 'Modules off: no query.');
    }

    public function test_the_filter_assistant_is_a_known_capability_and_nothing_is_asked_while_modules_are_off(): void
    {
        $this->assertSame('filter_assistant', ModuleCapabilities::FILTER_ASSISTANT);
        $this->assertSame('POST <base>/filter-assistant', Catalog::CAPABILITIES[ModuleCapabilities::FILTER_ASSISTANT]);
        $fields = SettingsSchema::parse([['key' => 'filter_assistant', 'label' => 'Asistent filtrů', 'type' => 'boolean', 'default' => false]])['fields'] ?? [];
        $this->assertSame(['capabilities' => [['key' => 'filter_assistant', 'setting' => 'filter_assistant']], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([['key' => 'filter_assistant', 'setting' => 'filter_assistant']], $fields));

        config(['contexico.modules.enabled' => false]);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame([], ModuleCapabilities::offering(ModuleCapabilities::FILTER_ASSISTANT));
        $this->assertSame(['reports' => false, 'filter_assistant' => false], ModuleCapabilities::available([ModuleCapabilities::REPORTS, ModuleCapabilities::FILTER_ASSISTANT]));
        $this->assertSame([], ModuleCapabilities::available([]));
        $this->assertSame(0, $queries, 'Modules off: no query.');
    }

    public function test_reports_are_a_known_capability_whose_switch_is_optional(): void
    {
        $this->assertSame('POST <base>/reports, POST <base>/reports/result', Catalog::CAPABILITIES[ModuleCapabilities::REPORTS]);
        $this->assertSame('medium', Catalog::SCOPES['stats:read']);
        $this->assertSame(['capabilities' => [['key' => 'reports', 'setting' => null]], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([['key' => 'reports']], []));
        $switch = SettingsSchema::parse([['key' => 'approvals_report', 'label' => 'Report Kdo kolik schválil', 'type' => 'boolean', 'default' => true]])['fields'] ?? [];
        $this->assertSame(['capabilities' => [['key' => 'reports', 'setting' => 'approvals_report']], 'reason' => null, 'warnings' => []], ModuleCapabilities::parse([['key' => 'reports', 'setting' => 'approvals_report']], $switch));
    }

    public function test_the_shipped_reports_module_asks_for_summaries_only_and_offers_reports_with_a_switch(): void
    {
        $validator = app(ManifestValidator::class);
        $raw = (string) file_get_contents(base_path('modules/reports/manifest.json'));

        config(['contexico.version' => '0.19.0']);
        $this->assertSame('incompatible_version', $validator->validate('reports', $raw)['reason']);
        config(['contexico.version' => '0.20.0']);
        $shipped = $validator->validate('reports', $raw);
        $this->assertSame([null, []], [$shipped['reason'], $shipped['warnings']]);
        $this->assertSame(['Reporty', 'Reports'], [$shipped['manifest']['name'] ?? null, $shipped['manifest']['name_en'] ?? null]);
        $this->assertSame([['catalog:read', 'stats:read'], [], 'http://127.0.0.1:9302/hook'], [$shipped['manifest']['scopes'] ?? null, $shipped['manifest']['events'] ?? null, $shipped['manifest']['webhook_url'] ?? null]);
        $this->assertSame([['key' => 'reports', 'setting' => 'reports_enabled']], $shipped['manifest']['capabilities'] ?? null);
        $fields = array_column((array) ($shipped['manifest']['settings'] ?? []), null, 'key');
        $this->assertSame(['select', true], [$fields['invoice_type']['type'] ?? null, $fields['invoice_type']['options_from_module'] ?? null]);
        $this->assertSame([7, true, true], [$fields['days_ahead']['default'] ?? null, $fields['approvals_report']['default'] ?? null, $fields['reports_enabled']['default'] ?? null]);
        $this->assertNull($fields['timezone']['default'] ?? null, 'Empty = the time zone of the server.');
    }
}
