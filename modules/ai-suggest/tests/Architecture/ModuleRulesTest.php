<?php

namespace AiSuggest\Tests\Architecture;

use AiSuggest\Config\Config;
use AiSuggest\Settings\Messages;
use PHPUnit\Framework\TestCase;

final class ModuleRulesTest extends TestCase
{
    /**
     * @return array<string, string> file => code
     */
    private static function sources(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[$file->getFilename()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }

    public function test_no_model_name_is_hard_coded(): void
    {
        foreach (self::sources() as $name => $code) {
            $this->assertDoesNotMatchRegularExpression('/claude-|gpt-|llama[0-9]|qwen|mistral|gemma|phi-?[0-9]/i', $code, "$name: model names belong only in the configuration and the documentation.");
        }
    }

    public function test_the_module_does_not_import_the_core(): void
    {
        foreach (self::sources() as $name => $code) {
            $this->assertDoesNotMatchRegularExpression('/\bApp\\\\|Illuminate\\\\|\.\.\/\.\.\/app/', $code, "$name must not use the Contexico core.");
        }
    }

    public function test_the_manifest_has_english_texts_and_keeps_the_warning_for_older_cores(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame(['AI návrhy zatřídění', 'AI classification suggestions'], [$manifest['name'], $manifest['name_en']]);
        $this->assertSame([['contexico' => '>=0.13.0'], ['catalog:read', 'inbox:read', 'inbox:text', 'inbox:suggest', 'usage:write'], ['inbox.item_text_ready'], 'http://127.0.0.1:9301/webhook'], [$manifest['requires'], $manifest['scopes'], $manifest['events'], $manifest['webhook_url']], 'Texts only: no new approval.');
        $this->assertStringContainsString('POZOR', $manifest['description']);
        $this->assertStringContainsString('WARNING: document text is sent', $manifest['description'], 'Cores 0.13–0.20 ignore description_en; the English warning stays until requires is >=0.21.0.');
        $this->assertStringContainsString('WARNING', $manifest['description_en']);
        $this->assertStringNotContainsString('POZOR', $manifest['description_en']);

        $english = [$manifest['name_en'], $manifest['description_en']];
        foreach ($manifest['setting_groups'] as $group) {
            $this->assertArrayHasKey('description_en', $group, $group['key']);
            $english[] = $group['label_en'];
            $english[] = $group['description_en'];
        }
        foreach ($manifest['settings'] as $field) {
            $this->assertArrayHasKey('label_en', $field, $field['key']);
            $this->assertSame(array_key_exists('help', $field), array_key_exists('help_en', $field), $field['key'].': every help has its English variant.');
            $english[] = $field['label_en'];
            $english[] = $field['help_en'] ?? '';
            foreach ($field['options'] ?? [] as $option) {
                $this->assertSame(['value', 'label', 'label_en'], array_keys($option), 'Every choice has its English variant.');
                $english[] = $option['label_en'];
            }
        }
        foreach ($english as $text) {
            $this->assertDoesNotMatchRegularExpression('/[ěščřžýáíéůúťďňó]/iu', $text);
        }
    }

    public function test_the_manifest_declares_the_filter_assistant_off_by_default_without_a_new_approval(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame('1.0.0-dev', $manifest['version'], 'The version of the module stays; README names the Contexico version.');
        $this->assertContains(['key' => 'filter_assistant', 'setting' => 'filter_assistant'], $manifest['capabilities']);
        $this->assertSame(['catalog:read', 'inbox:read', 'inbox:text', 'inbox:suggest', 'usage:write'], $manifest['scopes'], 'No new scope.');
        $field = array_column($manifest['settings'], null, 'key')['filter_assistant'];
        $this->assertSame(['Asistent filtrů', 'Filter assistant', 'boolean', false], [$field['label'], $field['label_en'], $field['type'], $field['default']], 'Off by default.');
        foreach (['help' => ['otázku a katalog (názvy typů, polí, voleb, oddělení a stavy)', 'Obsah dokladů ani registr obchodních partnerů se neposílá; jméno, které uživatel napíše do otázky, ano.', 'limitech modulu', 'kliknutí'],
            'help_en' => ['question and the catalogue (names of types, fields, options, departments and statuses)', 'not document content or the partner register; a name typed into the question is sent', 'module limits', 'click']] as $key => $parts) {
            foreach ($parts as $part) {
                $this->assertStringContainsString($part, $field[$key], $key);
            }
        }
    }

    public function test_the_manifest_declares_the_document_assistant_off_by_default_without_a_new_approval(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertContains(['key' => 'document_assistant', 'setting' => 'document_assistant'], $manifest['capabilities']);
        $this->assertSame([['contexico' => '>=0.13.0'], ['catalog:read', 'inbox:read', 'inbox:text', 'inbox:suggest', 'usage:write'], ['inbox.item_text_ready']], [$manifest['requires'], $manifest['scopes'], $manifest['events']], 'No new scope or event; an older core only reports the unknown capability.');
        $field = array_column($manifest['settings'], null, 'key')['document_assistant'];
        $this->assertSame(['AI u dokladu', 'AI in the document detail', 'boolean', false], [$field['label'], $field['label_en'], $field['type'], $field['default']], 'Off by default.');
        foreach (['help' => ['text a údaje otevřeného dokladu', 's modelem v cloudu opustí vaši síť', 'Shrnout smí jen autor nebo správce', 'ptát se každý, kdo doklad vidí', 'výchozím stavu vypnuto', 'limitech modulu', 'kliknutí'],
            'help_en' => ["the document's text and data", 'with a cloud model they leave your network', 'Only the author or an administrator may summarize', 'anyone who sees it may ask', 'Off by default', 'module limits', 'click']] as $key => $parts) {
            foreach ($parts as $part) {
                $this->assertStringContainsString($part, $field[$key], $key);
            }
        }
    }

    public function test_the_manifest_says_contexico_keeps_back_the_text_of_excluded_and_unplaced_items_and_what_the_cloud_receives(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $fields = array_column($manifest['settings'], null, 'key');
        $own = [
            'exclude_departments' => ['kterou pravidla zatřídí do vyloučeného oddělení nebo které oddělení nepřidělí', 'that the rules file under an excluded department or leave without a department'],
            'exclude_types' => ['kterou pravidla zařadí k vyloučenému typu nebo kterou nezatřídí', 'that the rules file under an excluded type or leave unclassified'],
        ];
        foreach ($own as $key => [$czech, $english]) {
            foreach (['Contexico modulu nevydá text položky Příchozích', $czech, 'zůstane bez návrhu AI', 'AI u dokladu: doklady těchto', 'nemají tlačítka AI a nic se nepošle'] as $part) {
                $this->assertStringContainsString($part, $fields[$key]['help'], $key);
            }
            foreach (['Contexico does not give the module the text of an Inbox item', $english, 'it gets no AI suggestion', 'AI in the document detail: documents of these', 'have no AI buttons, nothing is sent'] as $part) {
                $this->assertStringContainsString($part, $fields[$key]['help_en'], $key);
            }
            $this->assertStringNotContainsString('filtr před odesláním', $fields[$key]['help'], $key);
            $this->assertStringNotContainsString('filter before sending', $fields[$key]['help_en'], $key);
        }

        $ack = $fields['cloud_ack'];
        $this->assertSame(['Rozumím, že text příchozích položek i dokladů jde poskytovateli mimo moji síť', 'I understand that Inbox and document text goes to a provider outside my network'], [$ack['label'], $ack['label_en']]);
        $this->assertStringContainsString('také text a údaje založeného dokladu', $ack['help']);
        $this->assertStringContainsString('also the text and data of a saved document', $ack['help_en']);
        $this->assertStringContainsString('„'.$ack['label'].'“', Messages::text('cloud_ack', 'cs'), 'The check quotes the checkbox as the administrator sees it.');
        $this->assertStringContainsString('“'.$ack['label_en'].'”', Messages::text('cloud_ack', 'en'));

        $this->assertStringContainsString('Volitelně (ve výchozím stavu vypnuto) i AI u dokladu: souhrn a otázky nad jedním otevřeným dokladem.', $manifest['description']);
        $this->assertStringContainsString('Optionally (off by default) also AI in the document detail: a summary of one opened document and questions about it.', $manifest['description_en']);
    }

    public function test_the_field_for_the_text_has_no_default_and_the_range_and_numbers_of_the_module(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $field = array_column($manifest['settings'], null, 'key')['max_input_chars'];
        $this->assertSame(['Nejvýše znaků textu pro model', 'Maximum characters of text for the model', 'number'], [$field['label'], $field['label_en'], $field['type']]);
        $this->assertArrayNotHasKey('default', $field, 'Empty = the default of the connector (Config::maxInputChars).');
        $this->assertSame([Config::INPUT_CHARS_MIN, Config::INPUT_CHARS_MAX], [$field['min'], $field['max']]);
        $this->assertSame(['key', 'label', 'label_en', 'type', 'min', 'max', 'help', 'help_en'], array_keys($field));

        foreach (['help' => 'cs', 'help_en' => 'en'] as $key => $locale) {
            $number = fn (int $value) => Messages::number($value, $locale);
            $parts = $locale === 'cs'
                ? ['Prázdné = podle konektoru: Anthropic '.$number(Config::CLOUD_INPUT_CHARS), 'Ollama a OpenAI '.$number(Config::INPUT_CHARS_DEFAULT), '(AI u dokladu 12 000)', 'Příchozí i AI u dokladu', 'rozsah '.$number(Config::INPUT_CHARS_MIN).'–'.$number(Config::INPUT_CHARS_MAX), 'začátek a konec']
                : ['Empty = by connector: Anthropic '.$number(Config::CLOUD_INPUT_CHARS), 'Ollama and OpenAI '.$number(Config::INPUT_CHARS_DEFAULT), '(AI in the document detail 12,000)', 'the Inbox and to AI in the document detail', $number(Config::INPUT_CHARS_MIN).'–'.$number(Config::INPUT_CHARS_MAX), 'its start and end'];
            foreach ($parts as $part) {
                $this->assertStringContainsString($part, $field[$key], $key);
            }
        }
    }

    public function test_the_texts_of_the_manifest_fit_the_limits_of_the_core(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        foreach ($manifest['setting_groups'] as $group) {
            $this->assertLessThanOrEqual(80, mb_strlen($group['label_en']), $group['key']);
            $this->assertLessThanOrEqual(300, mb_strlen($group['description_en']), $group['key']);
            $this->assertLessThanOrEqual(300, mb_strlen($group['description']), $group['key']);
        }
        foreach ($manifest['settings'] as $field) {
            $this->assertLessThanOrEqual(80, mb_strlen($field['label']), $field['key'].': SettingsSchema refuses the whole manifest otherwise.');
            $this->assertLessThanOrEqual(80, mb_strlen($field['label_en']), $field['key']);
            $this->assertLessThanOrEqual(300, mb_strlen($field['help'] ?? ''), $field['key'].': SettingsSchema refuses the whole manifest otherwise.');
            $this->assertLessThanOrEqual(300, mb_strlen($field['help_en'] ?? ''), $field['key']);
            foreach ($field['options'] ?? [] as $option) {
                $this->assertLessThanOrEqual(80, mb_strlen($option['label']), $field['key'].': SettingsSchema refuses the whole manifest otherwise.');
                $this->assertLessThanOrEqual(80, mb_strlen($option['label_en']), $field['key']);
            }
        }
    }

    public function test_only_the_transport_opens_connections(): void
    {
        foreach (self::sources() as $name => $code) {
            if ($name === 'CurlTransport.php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/curl_init|fsockopen|stream_socket_client|file_get_contents\s*\(\s*[\'"]https?:|GuzzleHttp|new\s+\\\\?SoapClient/', $code, "$name: every request goes through CurlTransport (only AI_BASE_URL and Contexico).");
        }
    }
}
