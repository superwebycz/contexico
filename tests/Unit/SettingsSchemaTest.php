<?php

namespace Tests\Unit;

use App\Modules\ManifestValidator;
use App\Modules\SettingsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsSchemaTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private static function aiSettings(): array
    {
        return [
            ['key' => 'provider', 'label' => 'Poskytovatel', 'type' => 'select', 'required' => true, 'default' => 'ollama', 'options' => [['value' => 'anthropic', 'label' => 'Anthropic (cloud)'], ['value' => 'ollama', 'label' => 'Ollama (lokálně)', 'label_en' => ' Ollama (local) ']]],
            ['key' => 'api_key', 'label' => 'API klíč', 'label_en' => 'API key', 'type' => 'secret', 'default' => 'ignored', 'show_if' => ['key' => 'provider', 'equals' => 'anthropic']],
            ['key' => 'model', 'label' => 'Model', 'type' => 'select', 'options_from_module' => true, 'help' => 'Načte se od modulu.'],
            ['key' => 'cloud_ack', 'label' => 'Rozumím, že text odchází poskytovateli', 'type' => 'boolean', 'show_if' => ['key' => 'provider', 'equals' => 'anthropic']],
            ['key' => 'max_input_chars', 'label' => 'Délka textu', 'type' => 'number', 'default' => 12000],
        ];
    }

    public function test_a_valid_schema_is_normalized_and_a_secret_never_has_a_default(): void
    {
        $this->assertNull(SettingsSchema::parse([['key' => 'url_text', 'label' => 'Adresa serveru', 'type' => 'url', 'help' => 'např. https://api.example.org'], ['key' => 'key_1', 'label' => 'API klíč', 'type' => 'secret', 'help' => 'Klíč verze 2.5 začíná sk-']])['reason'], 'A web address is fine outside secret fields.');
        $parsed = SettingsSchema::parse(self::aiSettings());

        $this->assertNull($parsed['reason']);
        $fields = (array) $parsed['fields'];
        $this->assertSame(['provider', 'api_key', 'model', 'cloud_ack', 'max_input_chars'], array_column($fields, 'key'));
        $this->assertNull($fields[1]['default']);
        $this->assertSame(['key' => 'provider', 'equals' => 'anthropic'], $fields[1]['show_if']);
        $this->assertSame([true, false, true], [$fields[0]['required'], $fields[1]['required'], $fields[2]['options_from_module']]);
        $this->assertSame('API key', $fields[1]['label_en']);
        $this->assertSame([['value' => 'anthropic', 'label' => 'Anthropic (cloud)', 'label_en' => null], ['value' => 'ollama', 'label' => 'Ollama (lokálně)', 'label_en' => 'Ollama (local)']], $fields[0]['options'], 'An option may have an English variant.');
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalid(): array
    {
        $field = ['key' => 'model', 'label' => 'Model', 'type' => 'text'];

        return [
            'not a list' => [['model' => $field], 'settings_invalid'],
            'too many' => [array_map(fn (int $i) => [...$field, 'key' => 'f'.$i], range(1, 31)), 'settings_too_many'],
            'bad key' => [[[...$field, 'key' => 'Model']], 'settings_invalid_key'],
            'duplicate' => [[$field, $field], 'settings_duplicate_key'],
            'unknown type' => [[[...$field, 'type' => 'password']], 'settings_unknown_type'],
            'no label' => [[[...$field, 'label' => ' ']], 'settings_invalid_text'],
            'long help' => [[[...$field, 'help' => str_repeat('x', 301)]], 'settings_invalid_text'],
            'select without options' => [[[...$field, 'type' => 'select']], 'settings_invalid_options'],
            'bad option' => [[[...$field, 'type' => 'select', 'options' => [['value' => '', 'label' => 'x']]]], 'settings_invalid_options'],
            'long English option' => [[[...$field, 'type' => 'select', 'options' => [['value' => 'x', 'label' => 'x', 'label_en' => str_repeat('x', 81)]]]], 'settings_invalid_options'],
            'English option not a text' => [[[...$field, 'type' => 'select', 'options' => [['value' => 'x', 'label' => 'x', 'label_en' => ['x']]]]], 'settings_invalid_options'],
            'array default' => [[[...$field, 'default' => ['x']]], 'settings_invalid_default'],
            'show_if unknown' => [[[...$field, 'show_if' => ['key' => 'provider', 'equals' => 'x']]], 'settings_invalid_show_if'],
            'show_if itself' => [[[...$field, 'show_if' => ['key' => 'model', 'equals' => 'x']]], 'settings_invalid_show_if'],
            'secret with url in help' => [[[...$field, 'type' => 'secret', 'help' => 'Klíč vložte na https://klice.example.org']], 'settings_secret_with_url'],
            'secret with domain in label' => [[[...$field, 'type' => 'secret', 'label' => 'Klíč z console.example.com']], 'settings_secret_with_url'],
            'secret with www in english help' => [[[...$field, 'type' => 'secret', 'help_en' => 'see www.example']], 'settings_secret_with_url'],
            'range as text' => [[[...$field, 'type' => 'number', 'min' => '2000']], 'settings_invalid_range'],
            'range with a fraction' => [[[...$field, 'type' => 'number', 'max' => 2.5]], 'settings_invalid_range'],
            'range as a flag' => [[[...$field, 'type' => 'number', 'min' => true]], 'settings_invalid_range'],
            'range beyond the number limit' => [[[...$field, 'type' => 'number', 'max' => 1000000000000]], 'settings_invalid_range'],
            'range below the number limit' => [[[...$field, 'type' => 'number', 'min' => -1000000000000]], 'settings_invalid_range'],
            'min above max' => [[[...$field, 'type' => 'number', 'min' => 10, 'max' => 9]], 'settings_invalid_range'],
            'default below min' => [[[...$field, 'type' => 'number', 'min' => 2000, 'default' => 1999]], 'settings_invalid_range'],
            'default above max' => [[[...$field, 'type' => 'number', 'max' => 100000, 'default' => '100001']], 'settings_invalid_range'],
            'default not a number with a range' => [[[...$field, 'type' => 'number', 'min' => 1, 'default' => true]], 'settings_invalid_range'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_an_invalid_schema_is_refused_with_a_clear_code(mixed $settings, string $reason): void
    {
        $this->assertSame(['fields' => null, 'reason' => $reason], SettingsSchema::parse($settings));
        $this->assertNotSame('dms.modules.reasons.'.$reason, __('dms.modules.reasons.'.$reason), 'Every code has a message.');
    }

    public function test_a_number_may_carry_a_whole_range_which_other_types_ignore(): void
    {
        $settings = [
            ['key' => 'max_chars', 'label' => 'Délka textu', 'type' => 'number', 'min' => 2000, 'max' => 100000],
            ['key' => 'limit', 'label' => 'Limit', 'type' => 'number', 'min' => -999999999999, 'default' => '-999999999999'],
            ['key' => 'exact', 'label' => 'Přesně', 'type' => 'number', 'min' => 5, 'max' => 5, 'default' => 5],
            ['key' => 'plain', 'label' => 'Číslo', 'type' => 'number', 'default' => 'cokoli'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'min' => 'x', 'max' => [1]],
            ['key' => 'flag', 'label' => 'Zapnuto', 'type' => 'boolean', 'min' => 1, 'max' => 0],
        ];
        $parsed = SettingsSchema::parse($settings);

        $this->assertNull($parsed['reason']);
        $fields = (array) $parsed['fields'];
        $this->assertSame([[2000, 100000], [-999999999999, null], [5, 5], [null, null], [null, null], [null, null]], array_map(fn (array $field) => [$field['min'], $field['max']], $fields), 'Bounds inclusive; other types ignore even invalid keys.');
        $this->assertSame($fields, SettingsSchema::parse($fields)['fields'], 'The stored schema parses to itself.');

        $manifest = ['manifest_version' => 1, 'id' => 'meze', 'name' => 'M', 'version' => '1.0.0', 'author' => 'A', 'settings' => $settings];
        $result = app(ManifestValidator::class)->validate('meze', (string) json_encode($manifest));
        $this->assertSame([null, []], [$result['reason'], $result['warnings']]);
        $this->assertSame([2000, 100000], [$result['manifest']['settings'][0]['min'] ?? null, $result['manifest']['settings'][0]['max'] ?? null]);
        $this->assertSame('settings_invalid_range', app(ManifestValidator::class)->validate('meze', (string) json_encode([...$manifest, 'settings' => [[...$settings[0], 'default' => 12]]]))['reason']);
    }

    public function test_the_manifest_carries_the_settings_and_old_manifests_stay_valid(): void
    {
        $manifest = ['manifest_version' => 1, 'id' => 'nastaveni', 'name' => 'N', 'version' => '1.0.0', 'author' => 'A'];
        $validator = app(ManifestValidator::class);

        $old = $validator->validate('nastaveni', (string) json_encode($manifest));
        $this->assertSame([null, [], []], [$old['reason'], $old['warnings'], $old['manifest']['settings'] ?? null]);

        $new = $validator->validate('nastaveni', (string) json_encode([...$manifest, 'settings' => self::aiSettings()]));
        $this->assertSame([null, []], [$new['reason'], $new['warnings']]);
        $this->assertCount(5, (array) ($new['manifest']['settings'] ?? []));

        $this->assertSame('settings_unknown_type', $validator->validate('nastaveni', (string) json_encode([...$manifest, 'settings' => [['key' => 'x1', 'label' => 'X', 'type' => 'file']]]))['reason']);
    }

    public function test_connector_groups_are_validated_and_fields_may_only_join_existing_groups(): void
    {
        $groups = [['key' => 'anthropic', 'label' => 'Anthropic', 'icon' => 'cloud', 'connection' => true, 'description' => 'Cloud'], ['key' => 'ollama', 'label' => 'Ollama', 'icon' => 'server']];
        $parsed = SettingsSchema::parseGroups($groups);
        $this->assertNull($parsed['reason']);
        $this->assertSame([true, false], array_column((array) $parsed['groups'], 'connection'));

        foreach ([['x'], [['key' => 'A', 'label' => 'x']], [['key' => 'aa', 'label' => '']], [['key' => 'aa', 'label' => 'x', 'icon' => 'logo.png']], [$groups[0], $groups[0]], 'x', array_fill(0, 11, $groups[1])] as $invalid) {
            $this->assertSame('settings_invalid_groups', SettingsSchema::parseGroups($invalid)['reason']);
        }

        $field = ['key' => 'api_key', 'label' => 'API klíč', 'type' => 'secret', 'group' => 'anthropic'];
        $this->assertSame('anthropic', SettingsSchema::parse([$field], ['anthropic'])['fields'][0]['group'] ?? null);
        $this->assertSame('settings_unknown_group', SettingsSchema::parse([$field], ['ollama'])['reason']);
        $this->assertSame('settings_unknown_group', SettingsSchema::parse([[...$field, 'group' => 3]], ['anthropic'])['reason']);

        $manifest = ['manifest_version' => 1, 'id' => 'konektory', 'name' => 'K', 'version' => '1.0.0', 'author' => 'A', 'setting_groups' => $groups, 'settings' => [$field]];
        $result = app(ManifestValidator::class)->validate('konektory', (string) json_encode($manifest));
        $this->assertSame([null, []], [$result['reason'], $result['warnings']]);
        $this->assertCount(2, (array) ($result['manifest']['setting_groups'] ?? []));
        $this->assertSame('settings_invalid_groups', app(ManifestValidator::class)->validate('konektory', (string) json_encode([...$manifest, 'setting_groups' => 'x']))['reason']);
        $this->assertSame('settings_unknown_group', app(ManifestValidator::class)->validate('konektory', (string) json_encode([...$manifest, 'setting_groups' => []]))['reason']);
        foreach (['settings_invalid_groups', 'settings_unknown_group'] as $code) {
            $this->assertNotSame('dms.modules.reasons.'.$code, __('dms.modules.reasons.'.$code));
        }
    }

    public function test_a_card_may_carry_an_english_description_of_at_most_300_characters(): void
    {
        $card = ['key' => 'anthropic', 'label' => 'Anthropic', 'label_en' => 'Anthropic', 'description' => 'Text dokladů odchází do cloudu.', 'description_en' => ' Document text goes to the cloud. '];
        $parsed = SettingsSchema::parseGroups([$card, ['key' => 'ollama', 'label' => 'Ollama']]);

        $this->assertNull($parsed['reason']);
        $groups = (array) $parsed['groups'];
        $this->assertSame(['Text dokladů odchází do cloudu.', 'Document text goes to the cloud.'], [$groups[0]['description'], $groups[0]['description_en']], 'Trimmed like the description.');
        $this->assertSame([null, null], [$groups[1]['description'], $groups[1]['description_en']], 'A missing variant is null.');
        $this->assertNull(SettingsSchema::parseGroups([[...$card, 'description_en' => str_repeat('x', 300)]])['reason']);
        $this->assertNull(SettingsSchema::parseGroups([[...$card, 'description_en' => null]])['reason']);
        foreach ([str_repeat('x', 301), 5, ['x']] as $invalid) {
            $this->assertSame('settings_invalid_groups', SettingsSchema::parseGroups([[...$card, 'description_en' => $invalid]])['reason']);
        }

        $manifest = ['manifest_version' => 1, 'id' => 'karty', 'name' => 'Karty', 'name_en' => 'Cards', 'version' => '1.0.0', 'author' => 'A', 'description' => 'Popis', 'description_en' => 'Description', 'setting_groups' => [$card]];
        $result = app(ManifestValidator::class)->validate('karty', (string) json_encode($manifest));
        $this->assertSame([null, []], [$result['reason'], $result['warnings']], 'English texts of the module and of a card are known fields.');
        $this->assertSame(['Cards', 'Description', 'Document text goes to the cloud.'], [$result['manifest']['name_en'] ?? null, $result['manifest']['description_en'] ?? null, $result['manifest']['setting_groups'][0]['description_en'] ?? null]);
        $this->assertSame('settings_invalid_groups', app(ManifestValidator::class)->validate('karty', (string) json_encode([...$manifest, 'setting_groups' => [[...$card, 'description_en' => str_repeat('x', 301)]]]))['reason']);
    }
}
