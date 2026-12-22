<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Documents\DocumentLinks;
use App\Enums\AuditEventType;
use App\Jobs\ClassifyInboxItem;
use App\Models\Department;
use App\Models\DocumentReference;
use App\Models\DocumentRelationHint;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleActivation;
use App\Modules\ModuleRegistry;
use App\Settings\AppSettings;
use App\Settings\Locales;
use App\Users\UserAccounts;
use App\Webhooks\ModuleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Fakes\FakeReportsModuleClient;
use Tests\TestCase;

/**
 * Milestone 21, part C1: the texts of a module in the language of the reader. A manifest may carry name_en and
 * description_en (and description_en of a setting card beside label_en and help_en); a reader with English sees them
 * wherever the core names the module, any other reader the base text. The external API of modules answers in the
 * default language of the instance; the stored copy of the name at the token stays as it was.
 */
class ModuleTextsTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, BuildsLinks, RefreshDatabase;

    private const NAME = 'Návrhy a přehledy';

    private const NAME_EN = 'Suggestions and reports';

    private const DESCRIPTION = 'Navrhuje zatřídění a počítá reporty. POZOR: text dokladů odchází poskytovateli.';

    private const DESCRIPTION_EN = 'Suggests the classification and computes reports. WARNING: document text goes to the provider.';

    private string $modules;

    private User $czech;

    private User $english;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->modules = sys_get_temp_dir().'/contexico-module-texts-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->modules);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->modules));
        config(['contexico.modules.enabled' => true, 'contexico.modules.path' => $this->modules, 'contexico.classification.enabled' => true]);
        $this->czech = $this->admin('cs');
        $this->english = $this->admin('en');
    }

    private function admin(?string $locale): User
    {
        return app(UserAccounts::class)->setLocale(User::factory()->admin()->create(), $locale);
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs($user);
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(string $id, bool $english = true): array
    {
        return [
            'manifest_version' => 1, 'id' => $id, 'name' => $english ? self::NAME : 'Jen česky', 'version' => '1.0.0', 'author' => 'Autor', 'description' => self::DESCRIPTION,
            ...($english ? ['name_en' => self::NAME_EN, 'description_en' => self::DESCRIPTION_EN] : []),
            'scopes' => ['inbox:suggest', 'catalog:read', 'stats:read'], 'events' => [], 'webhook_url' => 'http://127.0.0.1:9311/webhook',
            'capabilities' => [['key' => 'reports'], ['key' => 'linking_words']],
            'setting_groups' => [
                ['key' => 'cloud', 'label' => 'Cloudový model', 'label_en' => 'Cloud model', 'description' => 'Text odchází poskytovateli.', 'description_en' => 'Text goes to the provider.', 'icon' => 'cloud', 'connection' => true],
                ['key' => 'local', 'label' => 'Lokální model', 'description' => 'Text zůstává ve vaší síti.', 'icon' => 'server'],
            ],
            'settings' => [
                ['key' => 'api_key', 'label' => 'API klíč', 'label_en' => 'API key', 'type' => 'secret', 'help' => 'Uloží se šifrovaně.', 'help_en' => 'Stored encrypted.', 'group' => 'cloud'],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'help' => 'Název modelu.', 'group' => 'local'],
                ['key' => 'provider', 'label' => 'Konektor', 'label_en' => 'Connector', 'type' => 'select', 'default' => 'local', 'options' => [['value' => 'local', 'label' => 'Lokálně', 'label_en' => 'Local'], ['value' => 'cloud', 'label' => 'Cloud (Anthropic)']]],
                ['key' => 'limit', 'label' => 'Limit dotazů', 'label_en' => 'Request limit', 'type' => 'number', 'help_en' => 'Requests per hour.'],
            ],
        ];
    }

    private function discover(string $id, bool $english = true): Module
    {
        File::ensureDirectoryExists($this->modules.'/'.$id);
        File::put($this->modules.'/'.$id.'/manifest.json', (string) json_encode(self::manifest($id, $english)));
        app(ModuleRegistry::class)->scan();

        return Module::query()->where('slug', $id)->sole();
    }

    /**
     * @return array{0: Module, 1: string} the active module and its token
     */
    private function activeModule(string $id = 'navrhy', bool $english = true): array
    {
        $result = app(ModuleActivation::class)->activate(Request::create('/'), $this->discover($id, $english), $this->czech);

        return [$result['module'], (string) $result['token']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function ext(string $token, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $response = $this->withHeader('Authorization', 'Bearer '.$token)->json($method, $uri, $data);
        $this->flushHeaders();

        return $response;
    }

    private function storeDefault(?string $locale): void
    {
        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::DEFAULT_LOCALE, $locale);
    }

    public function test_the_module_list_the_activation_dialog_and_the_system_status_name_the_module_in_the_language_of_the_reader(): void
    {
        $this->discover('navrhy');
        $this->discover('jen-cesky', false);

        $this->signIn($this->english);
        $list = array_column((array) $this->getJson('/api/admin/modules')->assertOk()->json('data'), null, 'slug');
        $this->assertSame([self::NAME_EN, self::DESCRIPTION_EN], [$list['navrhy']['name'], $list['navrhy']['description']]);
        $this->assertSame(['Jen česky', self::DESCRIPTION], [$list['jen-cesky']['name'], $list['jen-cesky']['description']], 'Without the English variants the base texts.');
        $this->getJson('/api/admin/modules/navrhy')->assertOk()->assertJsonPath('data.name', self::NAME_EN)->assertJsonPath('data.description', self::DESCRIPTION_EN);
        $activated = $this->postJson('/api/admin/modules/navrhy/activate')->assertOk()->assertJsonPath('data.name', self::NAME_EN)->assertJsonPath('data.description', self::DESCRIPTION_EN);
        $this->assertStringStartsWith(ModuleActivation::TOKEN_PREFIX, (string) $activated->json('meta.token'));
        $this->assertSame([self::NAME_EN], array_column((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.modules'), 'name'));

        $this->signIn($this->czech);
        $list = array_column((array) $this->getJson('/api/admin/modules')->assertOk()->json('data'), null, 'slug');
        $this->assertSame([self::NAME, self::DESCRIPTION], [$list['navrhy']['name'], $list['navrhy']['description']]);
        $this->assertSame([self::NAME], array_column((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.modules'), 'name'));
        $this->assertSame(self::NAME, Module::query()->where('slug', 'navrhy')->sole()->client?->name, 'The copy of the name at the token is stored as it was.');

        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->assertSame(self::NAME, $this->getJson('/api/admin/modules/navrhy')->assertOk()->json('data.name'), 'The own choice of the reader wins over the cookie.');
        $this->signIn(app(UserAccounts::class)->setLocale($this->czech, null));
        $this->assertSame(self::NAME_EN, $this->getJson('/api/admin/modules/navrhy')->assertOk()->json('data.name'), 'Without an own choice the cookie decides.');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->english, 'web')->get('/modules')->assertOk()->assertSee('x-text="module.name"', false)->assertSee('x-text="confirming.module.description"', false)->assertDontSee('x-html', false);
    }

    public function test_settings_show_labels_helps_and_cards_in_the_language_of_the_reader_and_keep_the_english_variants(): void
    {
        $this->activeModule();

        $this->signIn($this->english);
        $settings = (array) $this->getJson('/api/admin/modules/navrhy/settings')->assertOk()->json('data');
        $groups = array_column((array) $settings['groups'], null, 'key');
        $fields = array_column((array) $settings['fields'], null, 'key');
        $this->assertSame(['Cloud model', 'Text goes to the provider.', 'Cloud model', 'Text goes to the provider.'], [$groups['cloud']['label'], $groups['cloud']['description'], $groups['cloud']['label_en'], $groups['cloud']['description_en']]);
        $this->assertSame(['Lokální model', 'Text zůstává ve vaší síti.', null, null], [$groups['local']['label'], $groups['local']['description'], $groups['local']['label_en'], $groups['local']['description_en']], 'A card without variants keeps its base texts.');
        $this->assertSame(['API key', 'Stored encrypted.', 'API key', 'Stored encrypted.'], [$fields['api_key']['label'], $fields['api_key']['help'], $fields['api_key']['label_en'], $fields['api_key']['help_en']]);
        $this->assertSame(['Model', 'Název modelu.'], [$fields['model']['label'], $fields['model']['help']]);
        $this->assertSame(['Request limit', 'Requests per hour.'], [$fields['limit']['label'], $fields['limit']['help']], 'An English help without a base help.');
        $this->assertSame([['value' => 'local', 'label' => 'Local', 'label_en' => 'Local'], ['value' => 'cloud', 'label' => 'Cloud (Anthropic)', 'label_en' => null]], $fields['provider']['options'], 'An option in English, one without a variant keeps its base text.');
        $this->assertSame(self::NAME_EN, $settings['target']['name']);
        $this->putJson('/api/admin/modules/navrhy/settings', ['values' => ['api_key' => 'sk-novy-klic']])->assertUnprocessable()
            ->assertJsonPath('errors.acknowledge.0', trans('dms.modules.secret_acknowledge_required', ['name' => self::NAME_EN, 'host' => '127.0.0.1:9311'], 'en'));

        $this->signIn($this->czech);
        $settings = (array) $this->getJson('/api/admin/modules/navrhy/settings')->assertOk()->json('data');
        $groups = array_column((array) $settings['groups'], null, 'key');
        $fields = array_column((array) $settings['fields'], null, 'key');
        $this->assertSame(['Cloudový model', 'Text odchází poskytovateli.', 'Cloud model', 'Text goes to the provider.'], [$groups['cloud']['label'], $groups['cloud']['description'], $groups['cloud']['label_en'], $groups['cloud']['description_en']], 'The variants stay in the answer.');
        $this->assertSame(['API klíč', 'Uloží se šifrovaně.', 'API key', 'Stored encrypted.'], [$fields['api_key']['label'], $fields['api_key']['help'], $fields['api_key']['label_en'], $fields['api_key']['help_en']]);
        $this->assertSame(['Limit dotazů', null], [$fields['limit']['label'], $fields['limit']['help']]);
        $this->assertSame(['Lokálně', 'Local'], [$fields['provider']['options'][0]['label'], $fields['provider']['options'][0]['label_en']], 'The variant of an option stays in the answer.');
        $this->assertSame(self::NAME, $settings['target']['name']);
    }

    public function test_reports_and_linking_offer_the_module_by_the_name_in_the_language_of_the_reader(): void
    {
        $client = new class extends FakeReportsModuleClient
        {
            /**
             * @var array{ok: true, data: array<mixed>}|array{ok: false, error: string}
             */
            public array $words = ['ok' => true, 'data' => ['search_words' => ['faktura'], 'own_labels' => [], 'targets' => []]];

            public function linkingWords(Module $module, array $question, array $settings, bool $carriesSecret = false): array
            {
                return $this->words;
            }
        };
        $client->result = fn () => ['ok' => true, 'data' => ['state' => 'computing', 'computed_at' => null, 'as_of' => null, 'data' => null]];
        $this->app->instance(ModuleClient::class, $client);
        $this->activeModule();
        $type = $this->linkType('Faktura', 'fa');

        foreach ([[$this->english, self::NAME_EN], [$this->czech, self::NAME]] as [$reader, $name]) {
            $this->signIn($reader);
            $this->getJson('/api/admin/reports')->assertOk()->assertJsonPath('data.modules', [['slug' => 'navrhy', 'name' => $name]]);
            $this->getJson('/api/admin/reports/navrhy/overdue_invoices')->assertOk()->assertJsonPath('data.module', ['slug' => 'navrhy', 'name' => $name])->assertJsonPath('data.state', 'computing');
            $this->getJson('/api/admin/linking/word-modules')->assertOk()->assertExactJson(['data' => [['slug' => 'navrhy', 'name' => $name]]]);
            $this->postJson("/api/document-types/{$type->id}/linking/words", ['module' => 'navrhy'])->assertOk()->assertJsonPath('data.module', ['slug' => 'navrhy', 'name' => $name])->assertJsonPath('data.search_words', ['faktura']);
        }
    }

    public function test_incoming_items_and_the_audit_name_the_module_in_the_language_of_the_reader(): void
    {
        [, $token] = $this->activeModule();
        $type = $this->makeType();
        $department = Department::factory()->create();
        $item = $this->newItem('faktura.pdf');
        $this->ext($token, 'PUT', "/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $type->id, 'department_id' => $department->id, 'summary' => 'Dodávka granulí.'])->assertOk();
        (new ClassifyInboxItem($item->id, false))->handle(app(InboxClassifier::class));

        foreach ([[$this->english, self::NAME_EN, 'Module '.self::NAME_EN], [$this->czech, self::NAME, 'Modul '.self::NAME]] as [$reader, $name, $actor]) {
            $this->signIn($reader);
            $this->getJson("/api/inbox/{$item->id}")->assertOk()->assertJsonPath('data.suggestion.module_name', $name)
                ->assertJsonPath('data.suggestion.summary', ['text' => 'Dodávka granulí.', 'module_name' => $name]);
            $rows = array_values(array_filter((array) $this->getJson('/api/audit')->assertOk()->json('data'), fn (array $row) => $row['event'] === AuditEventType::InboxModuleSuggestionSet->value));
            $this->assertCount(1, $rows);
            $this->assertSame($name, $rows[0]['client']['module'] ?? null);
            $this->assertStringStartsWith($actor.' ', (string) $rows[0]['sentence']);
        }
    }

    public function test_the_related_documents_panel_its_hints_and_the_history_name_the_module_in_the_language_of_the_reader(): void
    {
        [$module] = $this->activeModule();
        $client = $module->client;
        $this->assertNotNull($client);
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $contract = $this->linkType('Smlouva', 'sml');
        $this->configureLinking($invoice, [$order->id => ['labels' => ['Číslo objednávky']], $contract->id => ['labels' => ['smlouvy č.']]]);
        $this->configureLinking($order);
        $this->configureLinking($contract);
        $links = app(DocumentLinks::class);
        $target = $this->linkDocument($this->czech, $order, 'Objednávka', ['number' => 'OBJ-3201']);
        $links->refresh($target);
        $citing = $this->linkDocument($this->czech, $invoice, 'Faktura');
        $this->cites($citing, $order, 'OBJ-3201', DocumentReference::FROM_MODULE, $client->id);
        $links->refresh($citing);
        DocumentRelationHint::query()->create(['document_id' => $citing->id, 'type_id' => $contract->id, 'quote' => 'dle rámcové smlouvy o dodávkách', 'dates' => [], 'client_id' => $client->id]);

        $queries = [];
        $reader = $this->admin(null);
        foreach ([['cs', self::NAME, 'Modul '.self::NAME], ['en', self::NAME_EN, 'Module '.self::NAME_EN], ['cs', self::NAME, 'Modul '.self::NAME]] as [$locale, $name, $actor]) {
            $this->signIn(app(UserAccounts::class)->setLocale($reader, $locale));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $related = (array) $this->getJson("/api/documents/{$citing->id}/related")->assertOk()->json('data');
            DB::disableQueryLog();
            $queries[] = count(DB::getQueryLog());
            $this->assertSame([$name], array_column((array) $related['links'], 'module'), 'The link made in the name of the module.');
            $this->assertSame([[$contract->id, $name]], array_map(fn (array $hint) => [$hint['document_type']['id'], $hint['module']], (array) $related['hints']), 'The hint of the module.');
            $history = array_values(array_filter((array) $this->getJson("/api/documents/{$citing->id}/history")->assertOk()->json('data'), fn (array $row) => $row['client'] !== null));
            $this->assertNotSame([], $history);
            $this->assertSame([$name], array_values(array_unique(array_map(fn (array $row) => $row['client']['module'], $history))));
            $this->assertStringStartsWith($actor.' ', (string) $history[0]['sentence']);
        }
        $this->assertSame($queries[1], $queries[2], 'The same reader in English and in Czech: the manifest comes with the module in the same query, no query more.');
    }

    public function test_the_external_api_names_the_module_in_the_default_language_of_the_instance(): void
    {
        [, $token] = $this->activeModule();
        [, $plain] = $this->activeModule('jen-cesky', false);
        $me = fn (string $token) => $this->ext($token, 'GET', '/api/ext/v1/me')->assertOk()->json('data.module.name');

        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->assertSame([self::NAME, 'Jen česky'], [$me($token), $me($plain)], 'Neither the cookie of a browser nor a user decides the language of a module.');

        $this->storeDefault('en');
        $this->withUnencryptedCookie(Locales::COOKIE, 'cs');
        $this->assertSame([self::NAME_EN, 'Jen česky'], [$me($token), $me($plain)], 'The default language of the instance; without the variant the base name.');

        $this->storeDefault(null);
        $this->assertSame(self::NAME, $me($token));
    }

    public function test_only_a_language_with_a_variant_reads_it_and_an_empty_variant_reads_the_base_text(): void
    {
        $module = (new Module)->forceFill(['slug' => 'pameti', 'name' => 'Základ', 'description' => 'Základní popis', 'manifest' => ['name_en' => 'English', 'description_en' => '  ', 'name_sk' => 'Slovensky']]);

        App::setLocale('en');
        $this->assertSame(['English', 'Základní popis'], [$module->displayName(), $module->displayDescription()], 'An empty variant is not filled.');
        App::setLocale('sk');
        $this->assertSame('Základ', $module->displayName(), 'A language without a variant in the module protocol reads the base text.');
        App::setLocale('en');
        $partial = Module::query()->select(['id', 'name'])->find($this->activeModule()[0]->id);
        $this->assertSame(self::NAME, $partial?->displayName(), 'Without the manifest column the base name: the callers load it.');
        $this->assertSame(['en'], Module::TEXT_VARIANTS);
        $this->assertSame(['Cloud model', null], [Module::textVariant(['label' => 'Cloudový model', 'label_en' => 'Cloud model'], 'label'), Module::textVariant(null, 'label')]);
        App::setLocale('cs');
        $this->assertNull(Module::textVariant(['label' => 'Cloudový model', 'label_en' => 'Cloud model'], 'label'));
    }

    public function test_texts_of_a_module_are_never_stored_in_another_language_by_reading(): void
    {
        $this->activeModule();
        $this->signIn($this->english);
        $this->getJson('/api/admin/modules')->assertOk();
        $this->getJson('/api/admin/modules/navrhy/settings')->assertOk();

        $module = Module::query()->where('slug', 'navrhy')->sole();
        $this->assertSame([self::NAME, self::DESCRIPTION, self::NAME_EN, self::DESCRIPTION_EN], [$module->name, $module->description, $module->manifest['name_en'] ?? null, $module->manifest['description_en'] ?? null]);
    }
}
