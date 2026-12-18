<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\DocumentTypeLinkTarget;
use App\Models\Module;
use App\Models\User;
use App\Modules\SettingsSchema;
use App\Webhooks\AddressGuard;
use App\Webhooks\ModuleClient;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 19, part B1: proposals of search words and labels for the Propojení of a document type from a module,
 * over a real socket. Only an active module that offers the capability with the switch on is asked, the question is
 * signed and carries only the type description (never documents), its own limit of 30 s and the size the module
 * accepts; the answer is checked against the limits of the form and nothing is saved until the administrator saves.
 */
class TypeWordsTest extends TestCase
{
    use BuildsLinks, RefreshDatabase;

    private const SECRET = 'whsec_slova-typu';

    private string $directory;

    private int $port;

    /**
     * @var resource
     */
    private $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->admin = User::factory()->admin()->create();
        $this->directory = sys_get_temp_dir().'/contexico-type-words-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->directory);
        File::put($this->directory.'/answer', '{"status":"ok","search_words":[],"own_labels":[],"targets":[]}');
        File::put($this->directory.'/status', '200');
        File::put($this->directory.'/router.php', '<?php
            file_put_contents(__DIR__."/requests.jsonl", json_encode(["path" => $_SERVER["REQUEST_URI"], "signature" => $_SERVER["HTTP_X_CONTEXICO_SIGNATURE"] ?? "", "body" => file_get_contents("php://input")])."\n", FILE_APPEND);
            if (is_file(__DIR__."/delay")) { sleep((int) file_get_contents(__DIR__."/delay")); }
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

    /**
     * @param  array<string, mixed>  $answer
     */
    private function answer(array $answer): void
    {
        File::put($this->directory.'/answer', (string) json_encode($answer));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $capabilities
     */
    private function module(string $slug, array $attributes = [], ?array $capabilities = [['key' => 'linking_words', 'setting' => 'linking_words']]): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'anthropic_api_key', 'label' => 'API klíč', 'type' => 'secret'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'default' => 'model-a'],
            ['key' => 'linking_words', 'label' => 'Návrh slov pro typ', 'type' => 'boolean', 'default' => true],
        ])['fields'];
        $origin = 'http://127.0.0.1:'.$this->port;
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active,
            'manifest' => ['settings' => $fields, 'setting_groups' => [], ...($capabilities === null ? [] : ['capabilities' => $capabilities])],
            'webhook_url' => $origin.'/webhook', 'webhook_secret' => self::SECRET, 'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic'], 'secrets_ack_origin' => $origin, ...$attributes]);
        $module->save();

        return $module;
    }

    /**
     * @return array{0: DocumentType, 1: DocumentType, 2: DocumentType}
     */
    private function types(): array
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $contract = $this->linkType('Smlouva', 'sml');
        DocumentTypeLinking::query()->create(['document_type_id' => $invoice->id, 'own_fields' => ['number'], 'own_labels' => ['Číslo faktury'], 'own_from_name' => true, 'search_words' => ['faktura']]);
        DocumentTypeLinkTarget::query()->create(['document_type_id' => $invoice->id, 'target_type_id' => $order->id, 'fields' => ['order_number'], 'labels' => ['Číslo objednávky']]);

        return [$invoice, $order, $contract];
    }

    public function test_only_active_modules_offering_the_capability_with_the_switch_on_are_offered(): void
    {
        $this->module('slova-a');
        $this->module('slova-b', ['settings' => ['linking_words' => false]]);
        $this->module('slova-c', ['status' => ModuleStatus::Inactive]);
        $this->module('slova-d', [], null);
        $this->module('slova-e', ['settings' => ['linking_words' => false], 'settings_overridden' => ['linking_words']]);
        $this->module('slova-f', [], [['key' => 'linking_words']]);
        $this->module('slova-g', ['status' => ModuleStatus::NeedsReview]);
        $this->module('slova-h', [], [['key' => 'future_thing']]);
        $this->module('slova-i', ['webhook_url' => null, 'webhook_secret' => null]);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/linking/word-modules')->assertOk()->assertExactJson(['data' => [
            ['slug' => 'slova-a', 'name' => 'Modul slova-a'], ['slug' => 'slova-e', 'name' => 'Modul slova-e'], ['slug' => 'slova-f', 'name' => 'Modul slova-f'],
        ]]);
        config(['contexico.modules.enabled' => false]);
        $this->getJson('/api/admin/linking/word-modules')->assertOk()->assertExactJson(['data' => []]);
        [$invoice] = $this->types();
        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a'])->assertStatus(422)->assertJsonPath('error.code', 'unsupported');
        config(['contexico.modules.enabled' => true]);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/linking/word-modules')->assertForbidden();
        $this->assertSame([], $this->requests(), 'Listing asks no module.');
    }

    public function test_the_administrator_gets_checked_proposals_from_the_type_description_only_and_nothing_is_saved(): void
    {
        [$invoice, $order, $contract] = $this->types();
        $module = $this->module('slova-a');
        $this->module('slova-b', ['webhook_url' => 'http://127.0.0.1:9/webhook', 'secrets_ack_origin' => 'http://127.0.0.1:9']);
        $this->answer(['status' => 'ok',
            'search_words' => ['faktury', 'FAKTURA', 'x', '<b>invoice</b>', str_repeat('y', 41), 'Faktury', 7, 'faktúry', "bi\u{202E}di"],
            'own_labels' => ['Invoice No.', 'číslo faktury', str_repeat('č', 81)],
            'targets' => [['code' => 'obj', 'labels' => ['Číslo objednávky', 'PO number']], ['code' => 'sml', 'labels' => ['Číslo smlouvy']], ['code' => 'neznamy', 'labels' => ['Cizí č.', 'Jiné č.']], 'x'],
            'documents' => [['id' => 1]]]);
        $before = DocumentTypeLinking::query()->with('targets')->findOrFail($invoice->id)->toArray();
        $audits = AuditEvent::query()->count();
        Sanctum::actingAs($this->admin);

        $form = ['search_words' => ['faktura', 'x', null], 'own_labels' => ['Číslo faktury'], 'own_fields' => ['number'], 'targets' => [['target_type_id' => $order->id, 'labels' => ['Číslo objednávky']], ['target_type_id' => $contract->id, 'labels' => []], ['target_type_id' => null, 'labels' => ['Bez typu č.']]]];
        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a', 'linking' => $form])->assertOk()->assertExactJson(['data' => [
            'module' => ['slug' => 'slova-a', 'name' => 'Modul slova-a'],
            'search_words' => ['faktury', 'invoice', 'bi di'],
            'own_labels' => ['Invoice No.'],
            'targets' => [['target_type_id' => $order->id, 'labels' => ['PO number']], ['target_type_id' => $contract->id, 'labels' => ['Číslo smlouvy']]],
            'dropped' => 12,
        ]]);

        $requests = $this->requests();
        $this->assertCount(1, $requests, 'Only the chosen module is asked.');
        $this->assertSame('/linking-words', $requests[0]['path']);
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $requests[0]['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $requests[0]['body']), $requests[0]['signature']);
        $this->assertSame([
            'document_type' => ['name' => 'Faktura', 'code' => 'fa', 'fields' => [
                ['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text'], ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text'], ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text'],
            ]],
            'search_words' => ['faktura'],
            'own_labels' => ['Číslo faktury'],
            'targets' => [['name' => 'Objednávka', 'code' => 'obj', 'labels' => ['Číslo objednávky']], ['name' => 'Smlouva', 'code' => 'sml', 'labels' => []]],
            'limits' => ['seconds' => 30, 'bytes' => 65536],
            'settings' => ['anthropic_api_key' => 'sk-ulozeny-klic', 'model' => 'model-a', 'linking_words' => true],
        ], json_decode($requests[0]['body'], true), 'Only the type description and the module settings, like /check; never documents.');

        $this->assertSame($before, DocumentTypeLinking::query()->with('targets')->findOrFail($invoice->id)->toArray(), 'Nothing is saved.');
        $this->assertSame($audits, AuditEvent::query()->count(), 'Nothing is audited: nothing changed.');
        $this->assertSame(1, $invoice->refresh()->version);

        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a'])->assertOk();
        $saved = json_decode($this->requests()[1]['body'], true);
        $this->assertSame([['faktura'], [['name' => 'Objednávka', 'code' => 'obj', 'labels' => ['Číslo objednávky']]]], [$saved['search_words'], $saved['targets']], 'Without the form the saved settings are described.');

        $this->putJson("/api/document-types/{$invoice->id}", ['name' => 'Faktura', 'linking' => ['own_fields' => ['number'], 'own_labels' => ['Číslo faktury', 'Invoice No.'], 'own_from_name' => true, 'search_words' => ['faktura', 'faktury', 'invoice', 'bi di'],
            'targets' => [['target_type_id' => $order->id, 'fields' => ['order_number'], 'labels' => ['Číslo objednávky', 'PO number']], ['target_type_id' => $contract->id, 'labels' => ['Číslo smlouvy']]]]])->assertOk();
        $this->assertSame(['faktura', 'faktury', 'invoice', 'bi di'], DocumentTypeLinking::query()->findOrFail($invoice->id)->search_words, 'Saved only by the administrator.');
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::DocumentTypeUpdated->value)->where('subject_id', $invoice->id)->count(), 'Saving is audited as usual (milestone 22, part A4: a type that first becomes a target has its own event of the switch).');
        $this->assertSame($module->id, Module::query()->where('slug', 'slova-a')->value('id'));
    }

    public function test_proposals_are_limited_so_that_the_form_can_save_them(): void
    {
        [$invoice, $order] = $this->types();
        $this->module('slova-a');
        $words = array_map(fn (int $i) => 'slovo'.$i, range(1, 38));
        $labels = array_map(fn (int $i) => 'Štítek '.$i, range(1, 20));
        $this->answer(['status' => 'ok', 'search_words' => ['nove1', 'nove2', 'nove3', 'nove4'], 'own_labels' => ['Nový štítek'], 'targets' => [['code' => 'obj', 'labels' => ['Nový č.']]]]);
        Sanctum::actingAs($this->admin);

        $answer = $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a', 'linking' => ['search_words' => $words, 'own_labels' => $labels, 'targets' => [['target_type_id' => $order->id, 'labels' => $labels]]]])->assertOk();
        $this->assertSame([['nove1', 'nove2'], [], [], 4], [$answer->json('data.search_words'), $answer->json('data.own_labels'), $answer->json('data.targets'), $answer->json('data.dropped')]);

        $this->putJson("/api/document-types/{$invoice->id}", ['name' => 'Faktura', 'linking' => ['search_words' => [...$words, ...$answer->json('data.search_words')], 'own_labels' => $labels,
            'targets' => [['target_type_id' => $order->id, 'labels' => $labels]]]])->assertOk();
    }

    public function test_errors_of_the_module_and_of_the_connection_are_explained(): void
    {
        [$invoice] = $this->types();
        $this->module('slova-a');
        $this->module('slova-b', ['settings' => ['linking_words' => false]]);
        $uri = "/api/document-types/{$invoice->id}/linking/words";
        Sanctum::actingAs($this->admin);

        $this->postJson($uri, ['module' => 'slova-b'])->assertStatus(422)->assertExactJson(['error' => ['code' => 'unsupported', 'message' => __('dms.document_types.linking.words_errors.unsupported')]]);
        $this->postJson($uri, ['module' => 'neexistuje'])->assertStatus(422)->assertJsonPath('error.code', 'unsupported');
        $this->assertSame([], $this->requests(), 'A module without the capability switched on is not asked.');
        $this->postJson($uri, [])->assertStatus(422)->assertJsonValidationErrors('module');
        $this->postJson('/api/document-types/999999/linking/words', ['module' => 'slova-a'])->assertNotFound();

        $this->assertStringContainsString('30 s', __('dms.document_types.linking.words_errors.timeout', ['seconds' => 30]));
        foreach ([
            [['status' => 'error', 'error' => 'disabled', 'message' => 'Vypnuto.'], 422, 'unsupported', __('dms.document_types.linking.words_errors.unsupported')],
            [['status' => 'error', 'error' => 'timeout', 'message' => 'Model neodpověděl do 25 s.'], 502, 'timeout', __('dms.document_types.linking.words_errors.timeout', ['seconds' => 30])],
            [['status' => 'error', 'error' => 'limit_reached', 'message' => 'Limit je vyčerpaný do 10:00 UTC.'], 502, 'limit_reached', __('dms.document_types.linking.words_errors.limit_reached')],
            [['status' => 'error', 'error' => 'provider_error', 'message' => '<b>Poskytovatel</b> má výpadek.'], 502, 'module_error', __('dms.document_types.linking.words_errors.module_error').' Poskytovatel má výpadek.'],
            [['error' => 'not_configured'], 502, 'module_error', __('dms.document_types.linking.words_errors.module_error')],
        ] as [$answer, $status, $code, $message]) {
            $this->answer($answer);
            $this->postJson($uri, ['module' => 'slova-a'])->assertStatus($status)->assertExactJson(['error' => ['code' => $code, 'message' => $message]]);
        }
        $this->app->setLocale('en');
        $this->answer(['status' => 'error', 'error' => 'timeout', 'message' => 'Model neodpověděl do 25 s.']);
        $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertExactJson(['error' => ['code' => 'timeout', 'message' => 'The module did not answer in time (limit 30 s). Try again or choose a faster model.']]);
        $this->app->setLocale('cs');

        File::put($this->directory.'/status', '500');
        $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertJsonPath('error.code', 'module_error');
        File::put($this->directory.'/status', '401');
        $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertJsonPath('error.message', __('dms.modules.client_errors.module_rejected_signature'));
        File::put($this->directory.'/status', '200');
        File::put($this->directory.'/answer', 'not json');
        $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertJsonPath('error.code', 'invalid_answer');
        File::put($this->directory.'/large', '1');
        $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertJsonPath('error.message', __('dms.modules.client_errors.response_too_large'));
        File::delete($this->directory.'/large');

        $this->answer(['status' => 'ok', 'search_words' => ['faktury'], 'own_labels' => [], 'targets' => []]);
        $this->assertSame(30, config('contexico.modules.linking_words_timeout_seconds'), 'Longer than the 15 s of the settings questions: a model answers.');
        config(['contexico.modules.linking_words_timeout_seconds' => 1]);
        File::put($this->directory.'/delay', '3');
        $started = microtime(true);
        $timeout = $this->postJson($uri, ['module' => 'slova-a'])->assertStatus(502)->assertJsonPath('error.code', 'timeout');
        $this->assertLessThan(2.5, microtime(true) - $started, 'Contexico stops waiting at its own limit.');
        $this->assertStringContainsString('(limit 1 s)', (string) $timeout->json('error.message'), 'The message names the limit in force.');
        $this->assertSame(['seconds' => 1, 'bytes' => ModuleClient::MAX_RESPONSE_BYTES], json_decode(array_slice($this->requests(), -1)[0]['body'], true)['limits'], 'The limit travels with the question.');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson($uri, ['module' => 'slova-a'])->assertForbidden();
    }

    public function test_the_module_choice_decides_where_the_question_goes(): void
    {
        [$invoice] = $this->types();
        $this->module('slova-a');
        $this->module('slova-b', ['webhook_url' => 'http://127.0.0.1:9/webhook', 'secrets_ack_origin' => 'http://127.0.0.1:9']);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-b'])->assertStatus(502)->assertJsonPath('error.code', 'module_unreachable');
        $this->assertSame([], $this->requests());
        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a'])->assertOk()->assertJsonPath('data.module.slug', 'slova-a');
        $this->assertCount(1, $this->requests());
    }

    public function test_a_key_for_an_unconfirmed_address_is_not_handed_out_and_a_large_question_is_not_sent(): void
    {
        [$invoice] = $this->types();
        $module = $this->module('slova-a', ['secrets_ack_origin' => null]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a'])->assertOk();
        $this->assertNull(json_decode($this->requests()[0]['body'], true)['settings']['anthropic_api_key'], 'Like /check: a key for an unconfirmed address is not handed out.');

        $tooLarge = app(ModuleClient::class)->linkingWords($module, ['document_type' => ['name' => str_repeat('č', 40000)]], []);
        $this->assertSame(['ok' => false, 'error' => 'request_too_large'], $tooLarge);
        $this->assertNotSame('dms.modules.client_errors.request_too_large', __('dms.modules.client_errors.request_too_large'));
        $this->assertCount(1, $this->requests(), 'Nothing larger than the module accepts is sent.');

        $order = DocumentType::query()->where('code', 'obj')->sole();
        $rows = array_map(fn (int $row) => ['target_type_id' => $order->id, 'labels' => array_map(fn (int $i) => str_repeat('č', 75).'-'.$row.'-'.$i, range(1, 100))], range(1, 5));
        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a', 'linking' => ['targets' => $rows]])->assertStatus(422)
            ->assertExactJson(['error' => ['code' => 'request_too_large', 'message' => __('dms.document_types.linking.words_errors.request_too_large')]]);
        $this->assertCount(1, $this->requests(), 'The form is too large: the administrator shortens it, the module is not at fault.');
    }

    public function test_a_key_never_goes_to_a_public_address_over_http(): void
    {
        $this->app->instance(AddressGuard::class, new AddressGuard(fn (string $host) => $host === 'modul.contexico.invalid' ? ['93.184.216.34'] : []));
        [$invoice] = $this->types();
        $this->module('slova-a', ['webhook_url' => 'http://modul.contexico.invalid:'.$this->port.'/webhook', 'secrets_ack_origin' => 'http://modul.contexico.invalid:'.$this->port]);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/document-types/{$invoice->id}/linking/words", ['module' => 'slova-a'])->assertStatus(422)->assertExactJson(['error' => ['code' => 'insecure_remote', 'message' => __('dms.modules.insecure_remote')]]);
        $this->assertSame([], $this->requests());
    }
}
