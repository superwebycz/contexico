<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use App\Modules\SettingsSchema;
use App\Reports\Reports;
use App\Settings\Locales;
use App\Users\UserAccounts;
use App\Webhooks\AddressGuard;
use App\Webhooks\ModuleClient;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Settings questions to a module over a real socket (milestone 12): options of a field and the check of a
 * connector, signed like webhooks, and GET /api/ext/v1/settings for the module itself.
 */
class ModuleClientTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_nastaveni-modulu';

    private string $directory;

    private int $port;

    /**
     * @var resource
     */
    private $server;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->directory = sys_get_temp_dir().'/contexico-module-client-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->directory);
        File::put($this->directory.'/answer', '{"options":[{"value":"model-a","label":"Model A"},{"value":"model-b","label":"<b>Model B</b>"},{"value":""}]}');
        File::put($this->directory.'/status', '200');
        File::put($this->directory.'/router.php', '<?php
            file_put_contents(__DIR__."/requests.jsonl", json_encode(["path" => $_SERVER["REQUEST_URI"], "signature" => $_SERVER["HTTP_X_CONTEXICO_SIGNATURE"] ?? "", "body" => file_get_contents("php://input")])."\n", FILE_APPEND);
            http_response_code((int) file_get_contents(__DIR__."/status"));
            header("Content-Type: application/json");
            echo is_file(__DIR__."/large") ? str_repeat("x", 70000) : file_get_contents(__DIR__."/answer");');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$this->port, $this->directory.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $this->port) === false; $i++) {
            usleep(100_000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /**
     * @return list<array{path: string, signature: string, body: string}>
     */
    private function requests(): array
    {
        $file = $this->directory.'/requests.jsonl';

        return is_file($file) ? array_values(array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($file))))) : [];
    }

    private function module(): Module
    {
        $groups = SettingsSchema::parseGroups([['key' => 'anthropic', 'label' => 'Anthropic', 'connection' => true]])['groups'];
        $fields = SettingsSchema::parse([
            ['key' => 'provider', 'label' => 'Poskytovatel', 'type' => 'select', 'options' => [['value' => 'anthropic', 'label' => 'Anthropic']], 'default' => 'anthropic'],
            ['key' => 'anthropic_api_key', 'label' => 'API klíč', 'type' => 'secret', 'group' => 'anthropic'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'select', 'options_from_module' => true],
        ], ['anthropic'])['fields'];
        $module = (new Module)->forceFill(['slug' => 'ai-klient', 'name' => 'AI', 'status' => ModuleStatus::Active, 'manifest' => ['settings' => $fields, 'setting_groups' => $groups],
            'webhook_url' => 'http://127.0.0.1:'.$this->port.'/webhook', 'webhook_secret' => self::SECRET, 'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic'], 'secrets_ack_origin' => 'http://127.0.0.1:'.$this->port]);
        $module->save();

        return $module;
    }

    public function test_the_base_address_drops_the_last_path_segment(): void
    {
        $this->assertSame('http://127.0.0.1:9301', ModuleClient::base('http://127.0.0.1:9301/webhook'));
        $this->assertSame('https://ai.example.org/modul', ModuleClient::base('https://ai.example.org/modul/hook'));
        $this->assertSame('https://ai.example.org', ModuleClient::base('https://ai.example.org'));
    }

    public function test_the_administrator_loads_options_from_the_module_with_the_unsaved_key_and_nothing_is_saved(): void
    {
        $module = $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->postJson('/api/admin/modules/ai-klient/settings/options', ['field' => 'model', 'values' => ['anthropic_api_key' => 'sk-novy-neulozeny']])->assertOk()
            ->assertExactJson(['data' => ['options' => [['value' => 'model-a', 'label' => 'Model A'], ['value' => 'model-b', 'label' => 'Model B']], 'message' => null]]);

        $request = $this->requests()[0];
        $this->assertSame('/options', $request['path']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $request['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $request['body']), $request['signature']);
        $this->assertSame(['field' => 'model', 'settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-novy-neulozeny', 'model' => null], 'locale' => 'cs'], json_decode($request['body'], true));
        $this->assertSame('sk-ulozeny-klic', $module->fresh()?->settings['anthropic_api_key'] ?? null, 'Asking is not saving.');

        $this->postJson('/api/admin/modules/ai-klient/settings/options', ['field' => 'model'])->assertOk();
        $this->assertSame('sk-ulozeny-klic', json_decode($this->requests()[1]['body'], true)['settings']['anthropic_api_key'], 'Without a new key the stored one is used.');
        $this->postJson('/api/admin/modules/ai-klient/settings/options', ['field' => 'provider'])->assertStatus(422);
    }

    public function test_the_check_of_a_connector_returns_only_a_known_status_and_plain_messages(): void
    {
        $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        File::put($this->directory.'/answer', '{"status":"connected","checks":[{"status":"ok","message":"<i>Klíč platí</i>"},{"status":"weird","message":"x"},{"message":5}]}');

        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'anthropic'])->assertOk()
            ->assertExactJson(['data' => ['status' => 'connected', 'checks' => [['status' => 'ok', 'message' => 'Klíč platí'], ['status' => 'error', 'message' => 'x']], 'overridden' => []]]);
        $this->assertSame(['group' => 'anthropic', 'locale' => 'cs'], array_intersect_key(json_decode($this->requests()[0]['body'], true), ['group' => 1, 'locale' => 1]));
        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'nic'])->assertStatus(422);

        File::put($this->directory.'/answer', '{"status":"hacked"}');
        $this->postJson('/api/admin/modules/ai-klient/settings/check', [])->assertOk()->assertJsonPath('data.status', 'error');
    }

    public function test_the_questions_about_options_and_the_check_carry_the_language_of_the_asking_administrator(): void
    {
        $this->module();
        $english = app(UserAccounts::class)->setLocale(User::factory()->admin()->create(), 'en');
        $this->actingAs($english, 'sanctum');
        File::put($this->directory.'/answer', '{"options":[],"status":"connected","checks":[]}');

        $this->postJson('/api/admin/modules/ai-klient/settings/options', ['field' => 'model'])->assertOk();
        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'anthropic'])->assertOk();
        $this->postJson('/api/admin/modules/ai-klient/settings/check', [])->assertOk();

        $bodies = array_map(fn (array $request) => json_decode($request['body'], true), $this->requests());
        $this->assertSame([['/options', 'en'], ['/check', 'en'], ['/check', 'en']], array_map(fn (array $request, array $body) => [$request['path'], $body['locale'] ?? null], $this->requests(), $bodies));
        $this->assertSame(['field' => 'model', 'settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-ulozeny-klic', 'model' => null], 'locale' => 'en'], $bodies[0]);
        $this->assertSame(['group' => null, 'settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-ulozeny-klic', 'model' => null], 'locale' => 'en'], $bodies[2], 'Only the code of the language, nothing about the user.');
        foreach ($this->requests() as $request) {
            $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $request['signature'], $match));
            $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $request['body']), $request['signature'], 'Signed as before, the language included.');
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs(app(UserAccounts::class)->setLocale($english, null), 'sanctum');
        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'anthropic'])->assertOk();
        $this->assertSame('en', json_decode($this->requests()[3]['body'], true)['locale'] ?? null, 'The language of the administrator, also from the cookie of the browser.');
    }

    public function test_failures_of_the_module_are_explained_and_private_targets_need_the_switch(): void
    {
        $this->module();
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $uri = '/api/admin/modules/ai-klient/settings/check';

        File::put($this->directory.'/status', '401');
        $this->postJson($uri, [])->assertOk()->assertJsonPath('data.checks.0.message', __('dms.modules.client_errors.module_rejected_signature'));
        File::put($this->directory.'/status', '200');
        File::put($this->directory.'/answer', 'not json');
        $this->postJson($uri, [])->assertOk()->assertJsonPath('data.checks.0.message', __('dms.modules.client_errors.invalid_answer'));
        File::put($this->directory.'/large', '1');
        $this->postJson($uri, [])->assertOk()->assertJsonPath('data.checks.0.message', __('dms.modules.client_errors.response_too_large'));
        $this->postJson('/api/admin/modules/ai-klient/settings/options', ['field' => 'model'])->assertStatus(502)->assertJsonPath('error.code', 'response_too_large');

        config(['contexico.modules.allow_private_network' => false]);
        $before = count($this->requests());
        $this->postJson($uri, [])->assertOk()->assertJsonPath('data.checks.0.message', __('dms.modules.client_errors.blocked_address'));
        $this->assertCount($before, $this->requests(), 'Nothing was sent.');

        config(['contexico.modules.allow_private_network' => true]);
        Module::query()->where('slug', 'ai-klient')->update(['webhook_url' => 'http://127.0.0.1:9/webhook']);
        $this->postJson($uri, [])->assertOk()->assertJsonPath('data.checks.0.message', __('dms.modules.client_errors.module_unreachable'));
        foreach (['module_not_active', 'module_unreachable', 'timeout', 'module_rejected_signature', 'module_error', 'invalid_answer', 'response_too_large', 'blocked_address', 'connect_failed', 'unexpected'] as $code) {
            $this->assertNotSame('dms.modules.client_errors.'.$code, __('dms.modules.client_errors.'.$code));
        }
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson($uri, [])->assertForbidden();
    }

    public function test_settings_questions_keep_their_short_limit_and_nothing_larger_than_the_module_accepts_is_sent(): void
    {
        $module = $this->module();
        $client = app(ModuleClient::class);

        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $client->check($module, null, ['model' => str_repeat('x', ModuleClient::MAX_REQUEST_BYTES)]));
        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $client->options($module, 'model', ['model' => str_repeat('x', ModuleClient::MAX_REQUEST_BYTES)]));
        $this->assertSame([], $this->requests(), 'Nothing was sent.');
        $this->assertSame('Dotaz pro modul je příliš velký (nad 64 KB).', __('dms.modules.client_errors.request_too_large'), 'The settings screen gets no advice about words and labels.');

        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[parse_url((string) $request->url(), PHP_URL_PATH)] = $options['timeout'] ?? null;

            return Http::response(['options' => [], 'status' => 'connected', 'checks' => []]);
        });
        $client->options($module, 'model', []);
        $client->check($module, null, []);
        $client->linkingWords($module, ['document_type' => ['name' => 'Faktura', 'code' => 'fa']], []);
        $this->assertSame(['/options' => ModuleClient::TIMEOUT_SECONDS, '/check' => ModuleClient::TIMEOUT_SECONDS, '/linking-words' => 30], $timeouts, 'Only the question about words waits longer.');
        $this->assertSame(15, ModuleClient::TIMEOUT_SECONDS);
    }

    public function test_the_filter_assistant_question_is_signed_carries_the_catalog_its_limits_and_waits_twenty_seconds(): void
    {
        $module = $this->module();
        File::put($this->directory.'/answer', '{"status":"ok","filters":{},"dropped":0}');
        $client = app(ModuleClient::class);
        $question = ['question' => 'faktury po splatnosti', 'today' => '2026-11-18', 'catalog' => ['document_types' => [['id' => 3, 'name' => 'Faktura', 'partners' => true, 'fields' => []]], 'departments' => [], 'statuses' => [], 'periods' => ['this_year'], 'currencies' => ['CZK']]];

        $this->assertSame(['ok' => true, 'data' => ['status' => 'ok', 'filters' => [], 'dropped' => 0]], $client->filterAssistant($module, $question, ['model' => 'model-a']));
        $request = $this->requests()[0];
        $this->assertSame('/filter-assistant', $request['path']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $request['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $request['body']), $request['signature']);
        $this->assertSame('{"question":"faktury po splatnosti","locale":"cs","today":"2026-11-18","catalog":{"document_types":[{"id":3,"name":"Faktura","partners":true,"fields":[]}],"departments":[],"statuses":[],"periods":["this_year"],"currencies":["CZK"]},"limits":{"seconds":20,"bytes":65536},"settings":{"model":"model-a"}}', $request['body'], 'Exactly the question, the language, today, the catalog, the limits and the settings.');

        $large = $question;
        $large['catalog']['departments'] = array_fill(0, 2000, ['id' => 1, 'name' => str_repeat('x', 40)]);
        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $client->filterAssistant($module, $large, []));
        $this->assertCount(1, $this->requests(), 'A question over 64 KB is not sent.');

        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response([]);
        });
        $client->filterAssistant($module, $question, []);
        $this->assertSame([20], $timeouts);
        $this->assertSame(20, config('contexico.modules.filter_assistant_timeout_seconds'));
    }

    public function test_the_document_assistant_request_is_sent_as_measured_up_to_its_own_cap_and_waits_sixty_seconds(): void
    {
        $module = $this->module();
        File::put($this->directory.'/answer', '{"status":"ok","summary":"Souhrn.","complete":true,"leaves":"fake"}');
        $client = app(ModuleClient::class);
        $this->freezeTime();
        $envelope = $client->documentAssistantEnvelope(['model' => 'model-a']);
        $this->assertSame(['limits' => ['seconds' => 60, 'bytes' => 65536, 'deadline' => round(Carbon::now()->getTimestampMs() / 1000 + 60, 3)], 'settings' => ['model' => 'model-a']], $envelope, 'The absolute deadline is now + 60 s.');

        $body = ['task' => 'summary', 'locale' => 'cs', 'question' => '', 'history' => [], 'document' => ['department' => 'Správa/domů', 'type_code' => 'faktura', 'data' => "Název: Faktura \xC3\x28 č. 1"], 'files' => [['id' => 7, 'name' => 'a.pdf', 'text' => str_repeat('ž', 50000)]], 'complete' => true, ...$envelope];
        $this->assertSame(['ok' => true, 'data' => ['status' => 'ok', 'summary' => 'Souhrn.', 'complete' => true, 'leaves' => 'fake']], $client->documentAssistant($module, $body));
        $request = $this->requests()[0];
        $this->assertSame('/document-assistant', $request['path']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $request['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $request['body']), $request['signature']);
        $this->assertSame(json_encode($body, ModuleClient::JSON_FLAGS), $request['body'], 'Exactly the body that was measured.');
        $this->assertGreaterThan(ModuleClient::MAX_REQUEST_BYTES, strlen($request['body']), 'The route has a cap of its own above 64 KB.');
        $this->assertStringContainsString("Faktura \u{FFFD}( č. 1", $request['body'], 'Invalid UTF-8 is replaced, never an empty body.');
        $this->assertStringContainsString('"department":"Správa/domů"', $request['body']);

        $empty = $body;
        $empty['files'][0]['text'] = '';
        $exact = $empty;
        $exact['files'][0]['text'] = str_repeat('a', ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES - strlen((string) json_encode($empty, ModuleClient::JSON_FLAGS)));
        File::put($this->directory.'/large', '1');
        $this->assertSame(['ok' => false, 'error' => 'response_too_large'], $client->documentAssistant($module, $exact), 'The answer stays within 64 KB.');
        $this->assertCount(2, $this->requests());
        $this->assertSame(262144, strlen($this->requests()[1]['body']), 'A body of exactly the cap is sent.');
        $exact['files'][0]['text'] .= 'a';
        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $client->documentAssistant($module, $exact));
        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $client->check($module, null, ['model' => str_repeat('x', ModuleClient::MAX_REQUEST_BYTES)]), 'Other questions keep 64 KB.');
        $this->assertCount(2, $this->requests(), 'Nothing over the cap is sent.');

        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[] = [parse_url((string) $request->url(), PHP_URL_PATH), $options['timeout'] ?? null];

            return Http::response([]);
        });
        $client->documentAssistant($module, $body);
        $this->assertSame([['/document-assistant', 60]], $timeouts);
        $this->assertSame(60, config('contexico.modules.document_assistant_timeout_seconds'));
        $this->assertSame(262144, ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES);
    }

    public function test_the_text_of_a_document_goes_to_a_public_address_only_over_https_even_without_a_key(): void
    {
        $this->app->instance(AddressGuard::class, new AddressGuard(fn (string $host) => match ($host) {
            'verejny.contexico.invalid' => ['93.184.216.34'],
            'mistni.contexico.invalid' => ['127.0.0.1'],
            'firemni.contexico.invalid' => ['10.0.0.5'],
            default => [],
        }));
        $module = $this->module();
        $module->forceFill(['settings' => [], 'webhook_url' => 'http://verejny.contexico.invalid:9311/webhook'])->save();
        $client = app(ModuleClient::class);
        $body = ['task' => 'summary', 'document' => ['data' => 'Název: Faktura'], 'files' => [['id' => 7, 'name' => 'a.pdf', 'text' => 'Text dokladu']], ...$client->documentAssistantEnvelope([])];
        $sent = [];
        Http::fake(function ($request, array $options) use (&$sent) {
            $sent[] = $request->url();
            $options['sink']->write('{"status":"ok"}');

            return Http::response(['status' => 'ok']);
        });

        $this->assertSame(['ok' => false, 'error' => 'insecure_remote'], $client->documentAssistant($module, $body));
        $this->assertSame([], $sent, 'No key, but the text of a document: nothing sent over http to a public address.');
        Http::assertNothingSent();
        $client->reports($module, []);
        $this->assertSame(['http://verejny.contexico.invalid:9311/reports'], $sent, 'A question without a key and without a document keeps the rule of milestone 13.');

        foreach (['https://verejny.contexico.invalid', 'http://mistni.contexico.invalid:9311', 'http://firemni.contexico.invalid:9311'] as $origin) {
            $module->forceFill(['webhook_url' => $origin.'/webhook'])->save();
            $this->assertSame(['ok' => true, 'data' => ['status' => 'ok']], $client->documentAssistant($module, $body), $origin);
            $this->assertSame($origin.'/document-assistant', array_slice($sent, -1)[0], $origin);
        }
        $this->assertCount(4, $sent);
    }

    public function test_a_module_reads_only_its_own_settings_with_secrets_and_defaults(): void
    {
        $module = $this->module();
        $token = 'ctx_ai-klient-0123456789abcdefghijklmnopqrstuvwxyz';
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'ai', 'token_prefix' => 'ctx_ai-klien', 'token_hash' => hash('sha256', $token), 'scopes' => []])->save();
        $other = (new Module)->forceFill(['slug' => 'jiny-modul', 'name' => 'J', 'status' => ModuleStatus::Active, 'manifest' => [], 'settings' => ['tajne' => 'cizi-klic']]);
        $other->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/ext/v1/settings')->assertOk()
            ->assertExactJson(['data' => ['values' => ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-ulozeny-klic', 'model' => null], 'updated_at' => null, 'secrets_blocked' => false]]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('cizi-klic', (string) $response->getContent());
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/ext/v1/settings')->assertUnauthorized();
    }

    public function test_the_address_is_resolved_once_and_the_https_rule_decides_on_the_address_that_is_connected(): void
    {
        $lookups = 0;
        $answers = ['127.0.0.1'];
        $this->app->instance(AddressGuard::class, new AddressGuard(function (string $host) use (&$lookups, &$answers) {
            $lookups++;

            return $host === 'modul.contexico.invalid' ? [$lookups === 1 ? $answers[0] : '93.184.216.34'] : [];
        }));
        $module = $this->module();
        $module->forceFill(['webhook_url' => 'http://modul.contexico.invalid:'.$this->port.'/webhook', 'secrets_ack_origin' => 'http://modul.contexico.invalid:'.$this->port])->save();
        File::put($this->directory.'/answer', '{"status":"connected","checks":[]}');
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');

        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'anthropic'])->assertOk()->assertJsonPath('data.status', 'connected');
        $this->assertSame(1, $lookups, 'One resolution per question; a later answer of the DNS (here public) is never used.');
        $this->assertCount(1, $this->requests(), 'The key went to the address that was checked (127.0.0.1, private).');

        $lookups = 0;
        $answers = ['93.184.216.34'];
        $this->postJson('/api/admin/modules/ai-klient/settings/check', ['group' => 'anthropic'])->assertStatus(422)->assertJsonPath('error.code', 'insecure_remote');
        $this->assertSame(1, $lookups);
        $this->assertCount(1, $this->requests(), 'Public address over http with a key: nothing sent.');

    }

    public function test_report_questions_are_signed_carry_the_settings_without_secrets_and_wait_at_most_ten_seconds(): void
    {
        $module = $this->module();
        File::put($this->directory.'/answer', '{"reports":[{"key":"overdue_invoices","configured":true}]}');

        $this->assertSame(['ok' => true, 'reports' => [['key' => 'overdue_invoices', 'configured' => true]]], app(Reports::class)->offered($module));
        $request = $this->requests()[0];
        $this->assertSame('/reports', $request['path']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $request['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $request['body']), $request['signature']);
        $this->assertSame(['settings' => ['provider' => 'anthropic', 'model' => null]], json_decode($request['body'], true), 'The stored settings without the secret.');

        File::put($this->directory.'/answer', '{"state":"computing","computed_at":null,"as_of":null,"data":null}');
        $page = app(Reports::class)->page($module, 'documents_created', [], 2, true);
        $this->assertSame(['ok' => true, 'answer' => ['state' => 'computing', 'error' => null, 'computed_at' => null, 'as_of' => null, 'data' => null]], $page);
        $this->assertSame('/reports/result', $this->requests()[1]['path']);
        $this->assertSame('{"report":"documents_created","params":{},"page":2,"page_size":100,"refresh":true,"settings":{"provider":"anthropic","model":null}}', $this->requests()[1]['body']);
        $this->assertStringNotContainsString('sk-ulozeny-klic', implode('', array_column($this->requests(), 'body')));

        File::put($this->directory.'/answer', '<html><body>Chyba</body></html>');
        $this->assertSame(['ok' => false, 'error' => 'invalid_result'], app(Reports::class)->page($module, 'documents_created', [], 1, false));
        File::put($this->directory.'/large', '1');
        $this->assertSame(['ok' => false, 'error' => 'response_too_large'], app(ModuleClient::class)->reportResult($module, ['report' => 'overdue_invoices', 'params' => (object) [], 'page' => 1, 'page_size' => 100, 'refresh' => false], []));

        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[] = [parse_url((string) $request->url(), PHP_URL_PATH), $options['timeout'] ?? null];

            return Http::response(['reports' => []]);
        });
        app(ModuleClient::class)->reports($module, []);
        app(ModuleClient::class)->reportResult($module, ['report' => 'overdue_invoices', 'params' => (object) [], 'page' => 1, 'page_size' => 100, 'refresh' => false], []);
        app(ModuleClient::class)->reportResult($module, ['report' => 'overdue_invoices', 'params' => (object) [], 'page' => 1, 'page_size' => 100, 'refresh' => false], [], 3);
        app(ModuleClient::class)->reportResult($module, ['report' => 'overdue_invoices', 'params' => (object) [], 'page' => 1, 'page_size' => 100, 'refresh' => false], [], 40);
        app(ModuleClient::class)->reportResult($module, ['report' => 'overdue_invoices', 'params' => (object) [], 'page' => 1, 'page_size' => 100, 'refresh' => false], [], 2.5);
        $this->assertSame([['/reports', 10], ['/reports/result', 10], ['/reports/result', 3], ['/reports/result', 10], ['/reports/result', 2.5]], $timeouts, 'Ten seconds at most; the CSV may ask for less of what remains of its 30 s, not rounded up.');
        $this->assertSame(['ok' => false, 'error' => 'timeout'], app(Reports::class)->page($module, 'documents_created', [], 1, false, 0.9));
        $this->assertCount(5, $timeouts, 'Less than a second left: not asked.');
        $this->assertSame(10, config('contexico.modules.reports_timeout_seconds'));
    }
}
