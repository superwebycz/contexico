<?php

namespace Reports\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class ModuleRulesTest extends TestCase
{
    /**
     * @return array<string, string> path relative to the module => code
     */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 2);
        $files = ['public/index.php' => (string) file_get_contents($root.'/public/index.php')];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }

    public function test_the_module_does_not_import_the_core(): void
    {
        foreach (self::sources() as $name => $code) {
            $this->assertDoesNotMatchRegularExpression('/\bApp\\\\|Illuminate\\\\|AiSuggest\\\\|\.\.\/\.\.\/app/', $code, "$name must not use the Contexico core or another module.");
        }
    }

    public function test_only_the_transport_opens_connections(): void
    {
        foreach (self::sources() as $name => $code) {
            if ($name === 'src/Http/CurlTransport.php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/curl_init|fsockopen|stream_socket_client|file_get_contents\s*\(\s*[\'"]https?:|GuzzleHttp|new\s+\\\\?SoapClient/', $code, "$name: every request goes through CurlTransport (only the Contexico address).");
        }
    }

    public function test_serve_has_no_way_to_ask_contexico(): void
    {
        foreach (self::sources() as $name => $code) {
            if ($name === 'public/index.php' || str_starts_with($name, 'src/Webhook/') || $name === 'src/Settings/SettingsEndpoint.php') {
                $this->assertDoesNotMatchRegularExpression('/ContexicoApi|Transport|Computer|Worker/', $code, "$name answers the core only from the stored results.");
            }
        }
    }

    public function test_the_manifest_asks_for_summaries_only(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame(['reports', 'Reporty', ['contexico' => '>=0.20.0'], ['catalog:read', 'stats:read'], [], 'http://127.0.0.1:9302/hook', [['key' => 'reports', 'setting' => 'reports_enabled']]],
            [$manifest['id'], $manifest['name'], $manifest['requires'], $manifest['scopes'], $manifest['events'], $manifest['webhook_url'], $manifest['capabilities']]);
        $settings = array_column($manifest['settings'], null, 'key');
        $this->assertSame(['reports_enabled', 'invoice_type', 'due_date_field', 'amount_field', 'timezone', 'days_ahead', 'approvals_report'], array_keys($settings));
        $this->assertSame([true, true, true], [$settings['invoice_type']['options_from_module'], $settings['due_date_field']['options_from_module'], $settings['amount_field']['options_from_module']]);
        $this->assertSame([7, true, true], [$settings['days_ahead']['default'], $settings['approvals_report']['default'], $settings['reports_enabled']['default']]);
        $this->assertArrayNotHasKey('default', $settings['timezone'], 'Empty = the zone of the server.');
        foreach ($settings as $field) {
            $this->assertArrayHasKey('label_en', $field);
            $this->assertNotSame('secret', $field['type']);
        }
        $this->assertFileDoesNotExist(dirname(__DIR__, 2).'/README.md', 'Documentation only in docs/administrace.md and docs/modules.md.');
        $this->assertDirectoryDoesNotExist(dirname(__DIR__, 2).'/deploy', 'Deployment only through Služby při startu.');
    }

    public function test_the_manifest_has_a_czech_and_an_english_name_and_description(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertSame(['Reporty', 'Reports'], [$manifest['name'], $manifest['name_en']]);
        $this->assertStringStartsWith('Přehledy pro správce', $manifest['description']);
        $this->assertDoesNotMatchRegularExpression('/\b(Reports for|Docs:|the administrator)/', $manifest['description'], 'The Czech description has no English sentence any more.');
        $this->assertStringStartsWith('Reports for the administrator', $manifest['description_en']);
        $english = [$manifest['name_en'], $manifest['description_en']];
        foreach ($manifest['settings'] as $field) {
            $this->assertSame(array_key_exists('help', $field), array_key_exists('help_en', $field), $field['key']);
            $english[] = $field['label_en'];
            $english[] = $field['help_en'] ?? '';
        }
        foreach ($english as $text) {
            $this->assertDoesNotMatchRegularExpression('/[ěščřžýáíéůúťďňó]/iu', $text);
        }
    }
}
