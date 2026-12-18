<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Jobs\ScanModules;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\User;
use App\Modules\ManifestValidator;
use App\Modules\ModuleCapabilities;
use App\Modules\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModuleRegistryTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/contexico-modules-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->root);
        config(['contexico.modules.enabled' => true, 'contexico.modules.path' => $this->root]);
        $this->admin = User::factory()->admin()->create();
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->root));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function manifest(string $id = 'navrhy-demo', array $overrides = []): array
    {
        return [
            'manifest_version' => 1, 'id' => $id, 'name' => 'Ukázkový návrh', 'version' => '1.0.0', 'description' => 'Popis', 'author' => 'Autor',
            'homepage' => 'https://example.org/x', 'license' => 'MIT', 'requires' => ['contexico' => '>=0.9.0'],
            'scopes' => ['inbox:read', 'inbox:text', 'inbox:suggest', 'catalog:read'], 'events' => ['inbox.item_text_ready'], 'webhook_url' => 'http://localhost:9201/hook',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>|string  $manifest
     */
    private function putManifest(string $directory, array|string $manifest): void
    {
        File::ensureDirectoryExists($this->root.'/'.$directory);
        File::put($this->root.'/'.$directory.'/manifest.json', is_string($manifest) ? $manifest : (string) json_encode($manifest));
    }

    /**
     * @return array{result: string, discovered: int, invalid: int, changed: int, missing: int, removed: int}
     */
    private function scan(): array
    {
        return app(ModuleRegistry::class)->scan();
    }

    /**
     * @return array<string, mixed>
     */
    private function activate(string $slug = 'navrhy-demo'): array
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson("/api/admin/modules/$slug/activate")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    public function test_a_valid_manifest_becomes_an_inactive_module_with_unknown_fields_as_warnings(): void
    {
        $this->putManifest('navrhy-demo', self::manifest(overrides: ['future_field' => 1]));

        $summary = $this->scan();

        $module = Module::query()->sole();
        $this->assertSame(1, $summary['discovered']);
        $this->assertSame(ModuleStatus::Inactive, $module->status);
        $this->assertSame(['unknown_field:future_field'], $module->warnings);
        $this->assertSame(['module' => 'navrhy-demo', 'version' => '1.0.0'], AuditEvent::query()->where('event', AuditEventType::ModuleDiscovered->value)->sole()->context);
        $this->assertNull(AuditEvent::query()->where('event', AuditEventType::ModuleDiscovered->value)->sole()->actor_id);

        $this->scan();
        $this->assertSame(1, AuditEvent::query()->count(), 'An unchanged directory changes nothing.');
    }

    /**
     * @return array<string, array{0: array<string, mixed>|string, 1: string, 2?: string}>
     */
    public static function invalid(): array
    {
        return [
            'broken json' => ['{"id":', 'invalid_json'],
            'list instead of object' => ['[1,2]', 'invalid_json'],
            'manifest version' => [self::manifest(overrides: ['manifest_version' => 2]), 'unsupported_manifest_version'],
            'id pattern' => [self::manifest('Bad_ID'), 'invalid_id', 'Bad_ID'],
            'id differs from directory' => [self::manifest('jiny-modul'), 'id_mismatch'],
            'missing name' => [self::manifest(overrides: ['name' => '']), 'invalid_name'],
            'long name' => [self::manifest(overrides: ['name' => str_repeat('a', 81)]), 'invalid_name'],
            'empty english name' => [self::manifest(overrides: ['name_en' => '']), 'invalid_name'],
            'blank english name' => [self::manifest(overrides: ['name_en' => '   ']), 'invalid_name'],
            'long english name' => [self::manifest(overrides: ['name_en' => str_repeat('a', 81)]), 'invalid_name'],
            'english name not a text' => [self::manifest(overrides: ['name_en' => 5]), 'invalid_name'],
            'missing author' => [self::manifest(overrides: ['author' => null]), 'invalid_author'],
            'version not semver' => [self::manifest(overrides: ['version' => '1.0']), 'invalid_version'],
            'pre-release without label' => [self::manifest(overrides: ['version' => '1.0.0-']), 'invalid_version'],
            'build metadata' => [self::manifest(overrides: ['version' => '1.0.0+abc']), 'invalid_version'],
            'long description' => [self::manifest(overrides: ['description' => str_repeat('a', 501)]), 'invalid_description'],
            'long english description' => [self::manifest(overrides: ['description_en' => str_repeat('a', 501)]), 'invalid_description'],
            'english description not a text' => [self::manifest(overrides: ['description_en' => ['a']]), 'invalid_description'],
            'homepage scheme' => [self::manifest(overrides: ['homepage' => 'ftp://example.org']), 'invalid_homepage'],
            'requires format' => [self::manifest(overrides: ['requires' => ['contexico' => '^1.0']]), 'invalid_requires'],
            'incompatible version' => [self::manifest(overrides: ['requires' => ['contexico' => '>=9.0.0']]), 'incompatible_version'],
            'unknown scope' => [self::manifest(overrides: ['scopes' => ['admin:all']]), 'unknown_scope'],
            'unknown event' => [self::manifest(overrides: ['events' => ['user.created']]), 'unknown_event'],
            'event without its read scope' => [self::manifest(overrides: ['events' => ['document.created']]), 'event_without_scope'],
            'events without webhook' => [self::manifest(overrides: ['webhook_url' => null]), 'webhook_required'],
            'capability without webhook' => [self::manifest(overrides: ['events' => [], 'webhook_url' => null, 'capabilities' => [['key' => 'reports']]]), 'webhook_required'],
            'webhook with credentials' => [self::manifest(overrides: ['webhook_url' => 'http://user:pass@example.org/hook']), 'invalid_webhook_url'],
            'webhook scheme' => [self::manifest(overrides: ['webhook_url' => 'file:///etc/passwd']), 'invalid_webhook_url'],
            'not utf-8' => ["{\"id\":\"\xC3\x28\"}", 'not_utf8'],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $manifest
     */
    #[DataProvider('invalid')]
    public function test_an_invalid_manifest_is_reported_with_its_code(array|string $manifest, string $reason, string $directory = 'navrhy-demo'): void
    {
        $this->putManifest($directory, $manifest);

        $this->scan();

        $module = Module::query()->sole();
        $this->assertSame([ModuleStatus::Invalid, $reason], [$module->status, $module->status_reason]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/admin/modules/{$module->slug}/activate")->assertStatus(in_array($directory, ['navrhy-demo'], true) ? 409 : 404);
    }

    public function test_the_english_name_and_description_are_known_optional_fields_carried_by_the_manifest(): void
    {
        $this->putManifest('navrhy-demo', self::manifest(overrides: ['name_en' => '  Demo suggestion ', 'description_en' => ' '.str_repeat('d', 498).' ']));
        $this->putManifest('bez-prekladu', self::manifest('bez-prekladu', ['name_en' => null]));
        $this->putManifest('hranice-delky', self::manifest('hranice-delky', ['name_en' => str_repeat('n', 80), 'description_en' => str_repeat('d', 500)]));

        $this->scan();

        $module = Module::query()->where('slug', 'navrhy-demo')->sole();
        $this->assertSame([ModuleStatus::Inactive, []], [$module->status, $module->warnings], 'Known fields: no unknown_field warning.');
        $this->assertSame(['Demo suggestion', str_repeat('d', 498)], [$module->manifest['name_en'] ?? null, $module->manifest['description_en'] ?? null], 'Trimmed like name and description.');
        $this->assertSame(['Ukázkový návrh', 'Popis'], [$module->name, $module->description], 'The stored name and description stay the base texts.');
        $plain = (array) Module::query()->where('slug', 'bez-prekladu')->sole()->manifest;
        $this->assertSame([true, null, true, null], [array_key_exists('name_en', $plain), $plain['name_en'], array_key_exists('description_en', $plain), $plain['description_en']], 'Missing variants are null.');
        $this->assertSame([str_repeat('n', 80), str_repeat('d', 500)], [Module::query()->where('slug', 'hranice-delky')->sole()->manifest['name_en'] ?? null, Module::query()->where('slug', 'hranice-delky')->sole()->manifest['description_en'] ?? null]);

        $older = $module->manifest ?? [];
        unset($older['name_en'], $older['description_en']);
        $module->forceFill(['manifest' => $older])->save();
        $this->scan();
        $this->assertSame('Demo suggestion', $module->refresh()->manifest['name_en'] ?? null, 'A manifest stored by an older core is read again although the file did not change.');
    }

    public function test_size_links_and_other_files_are_never_followed(): void
    {
        config(['contexico.modules.manifest_max_bytes' => 1024]);
        $this->putManifest('velky-modul', self::manifest('velky-modul', ['description' => str_repeat('a', 2000)]));
        File::ensureDirectoryExists($this->root.'/bez-popisu');
        File::put($this->root.'/bez-popisu/run.sh', "#!/bin/sh\ntouch {$this->root}/pwned\n");
        File::ensureDirectoryExists($this->root.'/odkaz-popis');
        symlink('/etc/hostname', $this->root.'/odkaz-popis/manifest.json');
        $outside = sys_get_temp_dir().'/contexico-outside-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($outside);
        File::put($outside.'/manifest.json', (string) json_encode(self::manifest('odkaz-adresar')));
        symlink($outside, $this->root.'/odkaz-adresar');

        $this->scan();

        $this->assertSame(['bez-popisu' => 'manifest_missing', 'odkaz-popis' => 'manifest_is_link', 'velky-modul' => 'too_large'], Module::query()->orderBy('slug')->pluck('status_reason', 'slug')->all());
        $this->assertFileDoesNotExist($this->root.'/pwned');
        File::deleteDirectory($outside);
    }

    public function test_bad_configuration_does_nothing_and_is_reported(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        Sanctum::actingAs($this->admin);

        foreach ([[false, $this->root, 'disabled'], [true, '', 'path_missing'], [true, 'relativni', 'path_not_absolute'], [true, '/neexistuje/moduly', 'path_not_directory']] as [$enabled, $path, $problem]) {
            config(['contexico.modules.enabled' => $enabled, 'contexico.modules.path' => $path]);
            $this->assertSame('config_error', $this->scan()['result']);
            $this->assertSame([$problem], $this->getJson('/api/admin/modules/status')->assertOk()->json('data.problems'));
        }

        $this->assertSame(0, Module::query()->count());
    }

    public function test_activation_returns_the_token_and_secret_once_and_stores_only_a_hash(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();

        $response = $this->activate();

        $token = (string) $response['meta']['token'];
        $secret = (string) $response['meta']['webhook_secret'];
        $this->assertStringStartsWith('ctx_', $token);
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertSame('active', $response['data']['status']);
        $this->assertSame(['inbox:read', 'inbox:text', 'inbox:suggest', 'catalog:read'], $response['data']['granted_scopes']);
        $this->assertSame([['scope' => 'inbox:read', 'risk' => 'medium'], ['scope' => 'inbox:text', 'risk' => 'high'], ['scope' => 'inbox:suggest', 'risk' => 'medium'], ['scope' => 'catalog:read', 'risk' => 'low']], $response['data']['requested_scopes']);

        $client = ApiClient::query()->sole();
        $this->assertSame(hash('sha256', $token), $client->token_hash);
        $this->assertSame(substr($token, 0, 12), $client->token_prefix);
        $this->assertSame($secret, Module::query()->sole()->webhook_secret);
        $this->assertNotSame($secret, Module::query()->sole()->getRawOriginal('webhook_secret'), 'Encrypted at rest.');

        $reads = $this->getJson('/api/admin/modules')->getContent().$this->getJson('/api/admin/modules/navrhy-demo')->getContent().AuditEvent::query()->get()->toJson();
        foreach ([$token, $secret, $client->token_hash] as $value) {
            $this->assertStringNotContainsString($value, (string) $reads);
        }
        $this->assertSame(['module' => 'navrhy-demo', 'scopes' => ['inbox:read', 'inbox:text', 'inbox:suggest', 'catalog:read'], 'events' => ['inbox.item_text_ready']], AuditEvent::query()->where('event', AuditEventType::ModuleActivated->value)->sole()->context);
        $this->postJson('/api/admin/modules/navrhy-demo/activate')->assertStatus(409);
    }

    public function test_a_narrower_manifest_narrows_the_grant_and_a_wider_one_needs_review_keeping_the_token(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $this->activate();
        $hash = ApiClient::query()->sole()->token_hash;
        $activatedAt = Module::query()->sole()->activated_at?->toIso8601String();

        $this->putManifest('navrhy-demo', self::manifest(overrides: ['scopes' => ['inbox:read', 'catalog:read'], 'events' => ['inbox.item_text_ready'], 'version' => '1.1.0']));
        $this->scan();
        $module = Module::query()->sole();
        $this->assertSame([ModuleStatus::Active, ['inbox:read', 'catalog:read']], [$module->status, $module->granted_scopes]);
        $this->assertSame(['inbox:read', 'catalog:read'], ApiClient::query()->sole()->scopes);

        $this->putManifest('navrhy-demo', self::manifest(overrides: ['scopes' => ['inbox:read', 'catalog:read', 'documents:read']]));
        $this->scan();
        $module->refresh();
        $this->assertSame([ModuleStatus::NeedsReview, ['inbox:read', 'catalog:read']], [$module->status, $module->granted_scopes], 'New scopes are not granted until approved.');
        $this->assertSame(['scopes' => ['documents:read'], 'events' => []], AuditEvent::query()->where('event', AuditEventType::ModuleManifestChanged->value)->latest('id')->firstOrFail()->context['added']);

        $this->travel(1)->hours();
        $response = $this->activate();
        $this->assertNull($response['meta']['token'], 'Re-approval keeps the token.');
        $this->assertSame($hash, ApiClient::query()->sole()->token_hash);
        $this->assertSame(['inbox:read', 'catalog:read', 'documents:read'], ApiClient::query()->sole()->scopes);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::ModuleReapproved->value)->count());
        $this->assertSame($activatedAt, $module->refresh()->activated_at?->toIso8601String(), 'Re-approval keeps the place in the suggestion order.');
    }

    public function test_a_changed_webhook_url_needs_review_and_text_only_changes_do_not(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $this->activate();

        $this->putManifest('navrhy-demo', self::manifest(overrides: ['version' => '2.0.0', 'description' => 'Nový popis', 'homepage' => 'https://example.org/y']));
        $this->scan();
        $this->assertSame(ModuleStatus::Active, Module::query()->sole()->status);
        $this->assertSame('2.0.0', Module::query()->sole()->version);

        $this->putManifest('navrhy-demo', self::manifest(overrides: ['webhook_url' => 'http://localhost:9999/jinam']));
        $this->scan();
        $this->assertSame(ModuleStatus::NeedsReview, Module::query()->sole()->status);
        $this->assertSame('http://localhost:9201/hook', Module::query()->sole()->webhook_url, 'The approved address stays until approval.');
    }

    public function test_a_manifest_stored_by_an_older_core_is_read_again_although_the_file_is_unchanged(): void
    {
        $this->putManifest('navrhy-demo', self::manifest(overrides: [
            'settings' => [['key' => 'linking_words', 'label' => 'Návrh slov pro typ', 'type' => 'boolean', 'default' => true]],
            'capabilities' => [['key' => 'linking_words', 'setting' => 'linking_words']],
        ]));
        $this->scan();
        $this->activate();
        $module = Module::query()->sole();
        $older = $module->manifest;
        unset($older['capabilities']);
        $module->forceFill(['manifest' => $older, 'warnings' => ['unknown_field:capabilities']])->save();
        $hash = $module->manifest_hash;
        $audits = AuditEvent::query()->count();
        $this->assertFalse(ModuleCapabilities::enabled($module->refresh(), ModuleCapabilities::LINKING_WORDS), 'As the core 0.18 stored it.');

        $this->scan();

        $module->refresh();
        $this->assertSame($hash, $module->manifest_hash);
        $this->assertSame([['key' => 'linking_words', 'setting' => 'linking_words']], $module->manifest['capabilities'] ?? null);
        $this->assertSame([], $module->warnings, 'The warning of the older core is gone.');
        $this->assertSame(ModuleStatus::Active, $module->status);
        $this->assertTrue(ModuleCapabilities::enabled($module, ModuleCapabilities::LINKING_WORDS));
        $this->assertSame($audits, AuditEvent::query()->count(), 'Nothing the administrator approved changed.');

        $updated = $module->updated_at;
        $this->travel(5)->minutes();
        $this->scan();
        $this->assertEquals($updated, $module->refresh()->updated_at, 'Read again only once.');

        $this->putManifest('navrhy-demo', '{"broken"');
        $this->scan();
        $module->forceFill(['manifest' => $older])->save();
        $invalid = AuditEvent::query()->where('event', AuditEventType::ModuleInvalid->value)->count();
        $this->scan();
        $this->assertSame($invalid, AuditEvent::query()->where('event', AuditEventType::ModuleInvalid->value)->count(), 'An invalid file is not reported again on every scan.');
    }

    public function test_a_missing_directory_keeps_an_active_module_and_removes_an_inactive_one(): void
    {
        $this->putManifest('aktivni-modul', self::manifest('aktivni-modul'));
        $this->putManifest('neaktivni-modul', self::manifest('neaktivni-modul'));
        $this->scan();
        $this->activate('aktivni-modul');

        File::deleteDirectory($this->root.'/aktivni-modul');
        File::deleteDirectory($this->root.'/neaktivni-modul');
        $summary = $this->scan();

        $this->assertSame(['missing' => 1, 'removed' => 1], ['missing' => $summary['missing'], 'removed' => $summary['removed']]);
        $this->assertSame([ModuleStatus::Missing], Module::query()->pluck('status')->all());
        $this->assertNull(ApiClient::query()->sole()->revoked_at, 'A missing directory does not stop the running module.');

        $this->putManifest('aktivni-modul', self::manifest('aktivni-modul'));
        $this->scan();
        $this->assertSame(ModuleStatus::Active, Module::query()->sole()->status);
    }

    public function test_deactivation_revokes_the_client_and_forgets_the_secret_and_rotation_replaces_both(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $first = $this->activate();

        $rotated = $this->postJson('/api/admin/modules/navrhy-demo/rotate')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('meta');
        $this->assertNotSame($first['meta']['token'], $rotated['token']);
        $this->assertNotSame($first['meta']['webhook_secret'], $rotated['webhook_secret']);
        $this->assertSame(hash('sha256', (string) $rotated['token']), ApiClient::query()->sole()->token_hash);

        $this->postJson('/api/admin/modules/navrhy-demo/deactivate')->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.client.revoked', true);
        $module = Module::query()->sole();
        $this->assertNull($module->webhook_secret);
        $this->assertNull($module->granted_scopes);
        $this->assertNotNull(ApiClient::query()->sole()->revoked_at);
        $this->postJson('/api/admin/modules/navrhy-demo/deactivate')->assertStatus(409);
        $this->postJson('/api/admin/modules/navrhy-demo/rotate')->assertStatus(409);

        $again = $this->activate();
        $this->assertNotSame($rotated['token'], $again['meta']['token']);
        $this->assertNull(ApiClient::query()->sole()->revoked_at);
        $this->assertSame(['module.activated', 'module.token_rotated', 'module.deactivated', 'module.activated'], AuditEvent::query()->where('event', 'like', 'module.%')->where('event', '!=', 'module.discovered')->orderBy('id')->pluck('event')->all());
    }

    public function test_endpoints_are_admin_only_and_scan_runs_in_the_queue_with_a_lock(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $user = User::factory()->create();

        Sanctum::actingAs($user);
        foreach ([['getJson', '/api/admin/modules'], ['getJson', '/api/admin/modules/status'], ['getJson', '/api/admin/modules/navrhy-demo'], ['getJson', '/api/admin/modules/navrhy-demo/deliveries'], ['postJson', '/api/admin/modules/scan'], ['postJson', '/api/admin/modules/navrhy-demo/activate'], ['postJson', '/api/admin/modules/navrhy-demo/deactivate'], ['postJson', '/api/admin/modules/navrhy-demo/rotate']] as [$method, $uri]) {
            $this->{$method}($uri)->assertForbidden();
        }

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/modules/neexistuje')->assertNotFound();
        $this->deleteJson('/api/admin/modules/navrhy-demo')->assertStatus(405);
        Queue::fake();
        $this->postJson('/api/admin/modules/scan')->assertStatus(202)->assertJsonPath('data.result', 'started');
        Queue::assertPushed(ScanModules::class);
        $lock = ModuleRegistry::lock();
        $lock->get();
        $this->postJson('/api/admin/modules/scan')->assertOk()->assertJsonPath('data.result', 'already_running');
        $this->assertSame('locked', $this->scan()['result']);
        $lock->release();
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::ModuleScanRequested->value)->count());
    }

    public function test_the_command_scans_and_is_scheduled(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());

        $this->assertSame(0, Artisan::call('contexico:modules-scan'));
        $this->assertStringContainsString('New: 1', Artisan::output());
        $this->assertStringContainsString("Schedule::command('contexico:modules-scan')->everyFiveMinutes()", (string) file_get_contents(base_path('routes/console.php')));
    }

    public function test_the_modules_page_is_for_admins_and_never_contains_secrets(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $this->activate();
        $user = User::factory()->create();

        $this->actingAs($user, 'web')->get('/modules')->assertForbidden();
        $page = $this->actingAs($this->admin, 'web')->get('/modules')->assertOk()
            ->assertSee("'/admin/modules'", false)->assertSee('rel="noopener noreferrer"', false)->assertSee(__('dms.modules.reasons.id_mismatch'))->assertSee('id="module-activate-description"', false);
        $this->assertStringNotContainsString('ctx_', (string) preg_replace('/ctx_…/u', '', (string) $page->getContent()), 'The page never embeds a token.');
        $this->assertStringNotContainsString('whsec_', (string) $page->getContent());
        $this->get('/dashboard')->assertSee('id="nav-modules"', false);
    }

    public function test_a_deactivated_module_whose_directory_is_gone_is_removed_without_breaking_the_scan_or_the_audit(): void
    {
        $this->putManifest('navrhy-demo', self::manifest());
        $this->scan();
        $this->activate();
        $client = ApiClient::query()->sole();
        DB::table('audit_events')->where('event', AuditEventType::ModuleActivated->value)->update(['client_id' => $client->id]);
        $this->postJson('/api/admin/modules/navrhy-demo/deactivate')->assertOk();
        File::deleteDirectory($this->root.'/navrhy-demo');
        $this->putManifest('dalsi-modul', self::manifest(overrides: ['id' => 'dalsi-modul']));

        $summary = $this->scan();

        $this->assertSame([1, 1], [$summary['removed'], $summary['discovered']]);
        $this->assertSame(['dalsi-modul'], Module::query()->pluck('slug')->all());
        $this->assertNull($client->refresh()->module_id, 'The client stays for the audit history.');
        $this->getJson('/api/audit?client_id='.$client->id)->assertOk()->assertJsonPath('data.0.client.module', 'Ukázkový návrh');
    }

    public function test_a_module_offering_only_a_capability_gets_its_address_and_a_secret_and_rotation_renews_the_secret(): void
    {
        $reports = ['scopes' => ['catalog:read', 'stats:read'], 'events' => [], 'webhook_url' => 'http://127.0.0.1:9302/hook', 'capabilities' => [['key' => 'reports']]];
        $this->assertNull(app(ManifestValidator::class)->validate('reporty-demo', (string) json_encode(self::manifest('reporty-demo', [...$reports, 'capabilities' => [['key' => 'future_capability']], 'webhook_url' => null])))['reason'], 'Only a capability the core asks about needs the address.');
        $this->putManifest('reporty-demo', self::manifest('reporty-demo', $reports));
        $this->scan();

        $first = $this->activate('reporty-demo');
        $module = Module::query()->sole();
        $this->assertStringStartsWith('whsec_', (string) $first['meta']['webhook_secret'], 'The secret is shown once, as for a module with events.');
        $this->assertSame(['http://127.0.0.1:9302/hook', $first['meta']['webhook_secret']], [$module->webhook_url, $module->webhook_secret]);
        $this->assertTrue(ModuleCapabilities::enabled($module, ModuleCapabilities::REPORTS));

        $rotated = $this->postJson('/api/admin/modules/reporty-demo/rotate')->assertOk()->json('meta');
        $this->assertStringStartsWith('whsec_', (string) $rotated['webhook_secret']);
        $this->assertNotSame($first['meta']['webhook_secret'], $rotated['webhook_secret']);
        $this->assertSame($rotated['webhook_secret'], $module->refresh()->webhook_secret);

        $this->putManifest('reporty-demo', self::manifest('reporty-demo', [...$reports, 'webhook_url' => 'http://127.0.0.1:9312/hook']));
        $this->scan();
        $this->assertSame([ModuleStatus::NeedsReview, 'http://127.0.0.1:9302/hook'], [$module->refresh()->status, $module->webhook_url], 'A new address of a module with only capabilities needs approval.');
        $this->assertFalse(ModuleCapabilities::enabled($module, ModuleCapabilities::REPORTS), 'Not asked until approved.');
        $this->assertTrue(AuditEvent::query()->where('event', AuditEventType::ModuleManifestChanged->value)->latest('id')->firstOrFail()->context['webhook_url_changed']);

        $approved = $this->activate('reporty-demo');
        $this->assertNull($approved['meta']['webhook_secret'], 'Re-approval keeps the secret.');
        $this->assertSame(['http://127.0.0.1:9312/hook', $rotated['webhook_secret']], [$module->refresh()->webhook_url, $module->webhook_secret]);
        $this->assertTrue(ModuleCapabilities::enabled($module, ModuleCapabilities::REPORTS));
    }

    public function test_a_module_without_events_and_capabilities_still_gets_no_address_and_the_ai_module_is_unchanged(): void
    {
        $this->putManifest('jen-cteni', self::manifest('jen-cteni', ['scopes' => ['catalog:read'], 'events' => [], 'webhook_url' => 'http://127.0.0.1:9303/hook']));
        File::ensureDirectoryExists($this->root.'/ai-suggest');
        File::copy(base_path('modules/ai-suggest/manifest.json'), $this->root.'/ai-suggest/manifest.json');
        $this->scan();

        $plain = $this->activate('jen-cteni');
        $this->assertNull($plain['meta']['webhook_secret']);
        $this->assertSame([null, null], [Module::query()->where('slug', 'jen-cteni')->sole()->webhook_url, Module::query()->where('slug', 'jen-cteni')->sole()->webhook_secret]);
        $this->assertNull($this->postJson('/api/admin/modules/jen-cteni/rotate')->assertOk()->json('meta.webhook_secret'));

        $ai = $this->activate('ai-suggest');
        $module = Module::query()->where('slug', 'ai-suggest')->sole();
        $this->assertSame(['http://127.0.0.1:9301/webhook', $ai['meta']['webhook_secret']], [$module->webhook_url, $module->webhook_secret]);
        $manifest = (array) json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        File::put($this->root.'/ai-suggest/manifest.json', (string) json_encode([...$manifest, 'scopes' => [...$manifest['scopes'], 'approvals:read']]));
        $this->scan();
        $this->assertNull($this->activate('ai-suggest')['meta']['webhook_secret'], 'Re-approval of the AI module keeps its secret as before.');
        $this->assertSame([$ai['meta']['webhook_secret'], 'http://127.0.0.1:9301/webhook'], [$module->refresh()->webhook_secret, $module->webhook_url]);
    }

    public function test_pre_release_versions_are_accepted(): void
    {
        foreach (['1.0.0-dev', '2.1.0-rc.1', '0.1.0-alpha.2'] as $index => $version) {
            $id = 'predbezna-'.$index;
            $this->putManifest($id, self::manifest($id, ['version' => $version]));
        }

        $this->scan();

        $this->assertSame(['1.0.0-dev', '2.1.0-rc.1', '0.1.0-alpha.2'], Module::query()->orderBy('slug')->pluck('version')->all());
        $this->assertSame([ModuleStatus::Inactive], Module::query()->distinct()->pluck('status')->all());
    }

    public function test_the_shipped_ai_module_manifest_is_valid_and_asks_only_for_what_it_needs(): void
    {
        config(['contexico.version' => '0.13.0']);
        $raw = (string) file_get_contents(base_path('modules/ai-suggest/manifest.json'));

        $result = app(ManifestValidator::class)->validate('ai-suggest', $raw);

        $this->assertNull($result['reason']);
        $this->assertSame([], $result['warnings']);
        $manifest = (array) $result['manifest'];
        $this->assertSame(['catalog:read', 'inbox:read', 'inbox:text', 'inbox:suggest', 'usage:write'], $manifest['scopes']);
        $this->assertSame(['inbox.item_text_ready'], $manifest['events']);
        $this->assertStringContainsString('POZOR', (string) $manifest['description']);
        $this->assertStringContainsString('WARNING', (string) $manifest['description']);
        $this->assertSame('AI classification suggestions', $manifest['name_en']);
        $this->assertStringContainsString('WARNING', (string) $manifest['description_en']);
        $this->assertSame(['anthropic', 'openai', 'ollama'], array_column((array) $manifest['setting_groups'], 'key'));
        $fields = array_column((array) $manifest['settings'], null, 'key');
        $this->assertSame(['secret', 'secret', 'select', 'select', 'boolean'], [$fields['anthropic_api_key']['type'], $fields['openai_api_key']['type'], $fields['provider']['type'], $fields['model']['type'], $fields['cloud_ack']['type']]);
        $this->assertTrue($fields['model']['options_from_module']);

        config(['contexico.version' => '0.12.0']);
        $this->assertSame('incompatible_version', app(ManifestValidator::class)->validate('ai-suggest', $raw)['reason']);
    }
}
