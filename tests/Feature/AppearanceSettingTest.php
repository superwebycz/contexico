<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AppearanceSettingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create()->load('role');
    }

    /**
     * @return TestResponse<Response>
     */
    private function saveTheme(mixed $theme): TestResponse
    {
        Sanctum::actingAs($this->admin);

        return $this->putJson('/api/admin/settings', ['appearance' => ['theme' => $theme]]);
    }

    /**
     * The theme every page carries on <html>, on the login page (guest) and in the application (signed in).
     */
    private function assertPagesUse(string $theme): void
    {
        $this->app['auth']->forgetGuards();
        $this->get('/login')->assertOk()->assertSee('<html lang="cs" data-theme="'.$theme.'">', false);
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertSee('<html lang="cs" data-theme="'.$theme.'">', false);
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.appearance.theme', $theme);
        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.appearance.theme', $theme);
    }

    public function test_teal_is_the_default_everywhere(): void
    {
        $this->assertSame('teal', app(AppSettings::class)->theme());
        $this->assertPagesUse('teal');
    }

    public function test_the_admin_saves_each_theme_and_every_page_uses_it_after_a_reload(): void
    {
        foreach (['light', 'dark', 'teal'] as $theme) {
            $this->saveTheme($theme)->assertOk()->assertJsonPath('data.appearance.theme', $theme)->assertJsonPath('data.four_eyes', true);
            $this->assertPagesUse($theme);
        }
        $this->assertSame($this->admin->id, DB::table('settings')->where('key', AppSettings::THEME)->value('updated_by'));
    }

    public function test_the_theme_and_the_four_eyes_rule_are_saved_independently(): void
    {
        $this->saveTheme('dark')->assertOk();
        $this->putJson('/api/admin/settings', ['four_eyes' => false])->assertOk()->assertJsonPath('data.appearance.theme', 'dark')->assertJsonPath('data.four_eyes', false);
        $this->saveTheme('light')->assertOk()->assertJsonPath('data.four_eyes', false);
        $this->putJson('/api/admin/settings', ['four_eyes' => true, 'appearance' => ['theme' => 'teal']])->assertOk()
            ->assertExactJson(['data' => ['four_eyes' => true, 'appearance' => ['theme' => 'teal'], 'our_company' => [], 'default_locale' => null], 'meta' => ['install_locale' => 'cs']]);
    }

    public function test_an_unknown_theme_is_refused_and_nothing_changes(): void
    {
        foreach (['pink', 'Light', 'DARK', '', null, 1, true, ['light']] as $theme) {
            $this->saveTheme($theme)->assertStatus(422)->assertJsonValidationErrors('appearance.theme');
        }
        foreach ([['appearance' => 'light'], ['appearance' => ['theme' => 'light', 'accent' => '#fff']]] as $body) {
            $this->putJson('/api/admin/settings', $body)->assertStatus(422)->assertJsonValidationErrors('appearance');
        }
        $this->putJson('/api/admin/settings', ['appearance' => []])->assertStatus(422);
        foreach ([['four_eyes' => true, 'appearance' => []], ['four_eyes' => true, 'appearance' => null]] as $body) {
            $this->putJson('/api/admin/settings', $body)->assertStatus(422)->assertJsonValidationErrors('appearance');
        }
        $this->putJson('/api/admin/settings', [])->assertStatus(422)->assertJsonValidationErrors('four_eyes');

        $this->assertSame('teal', app(AppSettings::class)->theme());
        $this->assertSame(0, DB::table('settings')->where('key', AppSettings::THEME)->count());
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->count());
    }

    public function test_an_unknown_stored_value_is_read_as_teal(): void
    {
        foreach (['"pink"', '5', 'null', '["light"]', '{"theme":"dark"}'] as $stored) {
            DB::table('settings')->updateOrInsert(['key' => AppSettings::THEME], ['value' => $stored, 'updated_at' => now(), 'created_at' => now()]);
            $this->assertSame('teal', app(AppSettings::class)->theme(), "Stored value $stored");
        }
        $this->assertPagesUse('teal');
    }

    public function test_only_the_admin_reads_or_changes_the_theme(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->getJson('/api/admin/settings')->assertForbidden();
        $this->putJson('/api/admin/settings', ['appearance' => ['theme' => 'dark']])->assertForbidden();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.appearance.theme', 'teal');
        $this->actingAs($user)->get('/settings')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/admin/settings', ['appearance' => ['theme' => 'dark']])->assertUnauthorized();
        $this->assertSame('teal', app(AppSettings::class)->theme());
    }

    public function test_a_change_is_audited_once_with_the_old_and_new_value(): void
    {
        $this->saveTheme('light')->assertOk();
        $this->saveTheme('light')->assertOk();
        $this->saveTheme('dark')->assertOk();

        $events = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->orderBy('id')->get();
        $this->assertSame([
            ['key' => 'appearance.theme', 'previous' => 'teal', 'value' => 'light'],
            ['key' => 'appearance.theme', 'previous' => 'light', 'value' => 'dark'],
        ], $events->map(fn (AuditEvent $event) => $event->context)->all(), 'Saving the same theme again is not a change.');
        $this->assertSame([$this->admin->id, $this->admin->id], $events->pluck('actor_id')->all());
    }

    public function test_settings_page_offers_the_three_themes_with_a_preview_and_save_or_cancel(): void
    {
        $html = $this->actingAs($this->admin)->get('/settings')->assertOk()
            ->assertSee('id="setting-appearance"', false)
            ->assertSee('role="radiogroup"', false)
            ->assertSee(['Vzhled', 'Tyrkys', 'Světlý', 'Tmavý', 'Uložit', 'Zrušit'])
            ->assertSee('src="'.asset('js/appearance.js').'"', false)
            ->getContent();
        foreach (AppSettings::THEMES as $theme) {
            $this->assertStringContainsString('id="theme-'.$theme.'" data-theme-option="'.$theme.'"', (string) $html);
            $this->assertStringContainsString('<span class="theme-mockup" data-theme="'.$theme.'" aria-hidden="true">', (string) $html, 'The mockup is painted by the tokens of its own theme.');
            $this->assertStringContainsString('aria-describedby="theme-'.$theme.'-description"', (string) $html);
        }
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+" src="[^"]*js\/appearance\.js"><\/script>/', (string) $html, 'The preview script is a separate file allowed by the CSP nonce.');
        $this->assertStringContainsString('@keydown.arrow-right.prevent="moveTheme(1)"', (string) $html, 'Arrow keys move through the radio group; only the chosen card is a tab stop.');
        $this->assertStringContainsString(':tabindex="selected === ', (string) $html);
    }
}
