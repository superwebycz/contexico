<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

/**
 * Milestone 21, part A4: the default language of the instance in Administrace → Nastavení and the single query of a
 * page for the appearance theme and the default language (P-1).
 */
class DefaultLocaleSettingTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create()->load('role');
    }

    /**
     * @return TestResponse<Response>
     */
    private function save(mixed $locale): TestResponse
    {
        Sanctum::actingAs($this->admin);

        return $this->putJson('/api/admin/settings', ['default_locale' => $locale]);
    }

    private function stored(): mixed
    {
        $value = DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->value('value');

        return $value === null ? null : json_decode((string) $value, true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function audits(): array
    {
        return AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->where('context->key', AppSettings::DEFAULT_LOCALE)->orderBy('id')->get()
            ->map(fn (AuditEvent $event) => $event->context)->values()->all();
    }

    private function meLocale(User $user): mixed
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/me')->assertOk()->json('meta.locale');
    }

    public function test_nothing_is_stored_by_default_and_the_language_of_the_installation_is_shown(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.default_locale', null)->assertJsonPath('meta.install_locale', 'cs');
        $this->assertNull(app(AppSettings::class)->all()[AppSettings::DEFAULT_LOCALE]);
        $this->assertSame('cs', app(AppSettings::class)->defaultLocale());
    }

    public function test_the_admin_stores_czech_english_or_the_language_of_the_installation(): void
    {
        foreach (['en', 'cs', null, 'en', ''] as $locale) {
            $expected = $locale === '' ? null : $locale;
            $this->save($locale)->assertOk()->assertJsonPath('data.default_locale', $expected)->assertJsonPath('meta.install_locale', 'cs')->assertJsonPath('data.four_eyes', true);
            $this->assertSame($expected, $this->stored());
            $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.default_locale', $expected);
            $this->assertSame($expected ?? 'cs', app(AppSettings::class)->defaultLocale());
        }
        $this->assertSame(0, DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->count(), 'Null (or an empty string) deletes the row.');
    }

    public function test_an_unsupported_language_is_refused_and_nothing_changes(): void
    {
        $this->save('en')->assertOk();

        foreach (['de', 'EN', 'cs-CZ', 1, true, ['en']] as $locale) {
            $this->save($locale)->assertUnprocessable()->assertJsonValidationErrors('default_locale');
        }
        $this->assertSame('en', $this->stored());
        $this->putJson('/api/admin/settings', [])->assertUnprocessable()->assertJsonValidationErrors('four_eyes');
    }

    public function test_the_language_alone_is_a_valid_change_even_when_it_is_null(): void
    {
        $this->save('en')->assertOk();

        $this->putJson('/api/admin/settings', ['default_locale' => null])->assertOk()->assertJsonMissingValidationErrors()->assertJsonPath('data.default_locale', null);
        $this->assertTrue(app(AppSettings::class)->fourEyes(), 'The four-eyes rule stays as it was.');
    }

    public function test_every_change_of_the_stored_value_is_audited_with_the_stored_values(): void
    {
        $this->save('cs')->assertOk();
        $this->save('cs')->assertOk();
        $this->save('en')->assertOk();
        $this->save(null)->assertOk();
        $this->save(null)->assertOk();
        $this->save('')->assertOk();

        $this->assertSame([
            ['key' => 'default_locale', 'previous' => null, 'value' => 'cs'],
            ['key' => 'default_locale', 'previous' => 'cs', 'value' => 'en'],
            ['key' => 'default_locale', 'previous' => 'en', 'value' => null],
        ], $this->audits(), 'Storing the language of the installation creates the row and is audited; saving the stored value again is not a change.');
        $this->assertSame([$this->admin->id], AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->distinct()->pluck('actor_id')->all());
    }

    public function test_saving_the_stored_value_again_writes_nothing(): void
    {
        $this->save('en')->assertOk();
        DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->update(['updated_at' => '2026-01-01 00:00:00', 'updated_by' => null]);

        $this->save('en')->assertOk();

        $row = DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->first();
        $this->assertNotNull($row);
        $this->assertSame(['2026-01-01 00:00:00', null], [(string) $row->updated_at, $row->updated_by]);
        $this->assertCount(1, $this->audits());
    }

    public function test_only_the_admin_reads_or_changes_the_default_language(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/settings')->assertForbidden();
        $this->putJson('/api/admin/settings', ['default_locale' => 'en'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/admin/settings', ['default_locale' => 'en'])->assertUnauthorized();
        $this->assertNull($this->stored());
        $this->assertSame([], $this->audits());
    }

    public function test_the_default_applies_to_users_without_an_own_choice_and_without_the_cookie(): void
    {
        $none = User::factory()->create();
        $czech = app(UserAccounts::class)->setLocale(User::factory()->create(), 'cs');

        $this->save('en')->assertOk();

        $this->assertSame('en', $this->meLocale($none));
        $this->assertSame('cs', $this->meLocale($czech));
        $this->app['auth']->forgetGuards();
        $this->get('/login')->assertOk()->assertSee('<html lang="en"', false);
        $this->withUnencryptedCookie(Locales::COOKIE, 'cs')->get('/login')->assertOk()->assertSee('<html lang="cs"', false);
    }

    public function test_an_admin_in_english_sees_the_language_of_the_installation_not_his_own(): void
    {
        app(UserAccounts::class)->setLocale($this->admin, 'en');
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('meta.install_locale', 'cs')->assertJsonPath('data.default_locale', null);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.locale', 'en');
        $this->assertSame('cs', $this->meLocale(User::factory()->create()));
    }

    public function test_an_invalid_stored_value_reads_as_the_language_of_the_installation(): void
    {
        $user = User::factory()->create();

        foreach (['"de"', '"EN"', '5', 'null', '["en"]'] as $stored) {
            DB::table('settings')->updateOrInsert(['key' => AppSettings::DEFAULT_LOCALE], ['value' => $stored, 'updated_at' => now(), 'created_at' => now()]);
            $this->assertSame('cs', app(AppSettings::class)->defaultLocale(), "Stored value $stored");
            $this->assertSame('cs', $this->meLocale($user), "Stored value $stored");
            Sanctum::actingAs($this->admin);
            $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.default_locale', null);
        }

        $this->save(null)->assertOk();
        $this->assertSame([['key' => 'default_locale', 'previous' => ['en'], 'value' => null]], $this->audits(), 'The audit names the stored value, valid or not.');
    }

    public function test_pages_make_one_query_for_the_theme_and_the_default_language(): void
    {
        $this->save('en')->assertOk();
        $none = User::factory()->create();
        $czech = app(UserAccounts::class)->setLocale(User::factory()->create(), 'cs');
        $this->app['auth']->forgetGuards();
        DB::enableQueryLog();

        $pages = [
            'guest' => fn () => $this->get('/login')->assertOk()->assertSee('<html lang="en" data-theme="teal">', false),
            'user without a choice' => fn () => $this->actingAs($none)->get('/dashboard')->assertOk()->assertSee('<html lang="en" data-theme="teal">', false),
            'user with a choice' => fn () => $this->actingAs($czech)->get('/dashboard')->assertOk()->assertSee('<html lang="cs" data-theme="teal">', false),
            'guest with the cookie' => function () {
                $this->app['auth']->forgetGuards();
                $this->withUnencryptedCookie(Locales::COOKIE, 'cs')->get('/login')->assertOk()->assertSee('<html lang="cs" data-theme="teal">', false);
            },
        ];
        foreach ($pages as $label => $page) {
            DB::flushQueryLog();
            $page();
            $this->assertSame(str_starts_with($label, 'guest') ? ['select exists(select * from `users`) as `exists`'] : [], array_column(self::queriesOtherThanTheme(), 'query'), "$label: pages get data through the API only (P-1); the sign-in page only asks whether anybody has an account.");
            $this->assertSame(1, self::themeQueryCount(), "$label: one query for the theme and the default language.");
        }
    }

    public function test_the_presentation_is_kept_only_for_the_request_and_forgotten_after_a_change(): void
    {
        $settings = app(AppSettings::class);
        $request = Request::create('/');
        app()->instance('request', $request);
        DB::enableQueryLog();

        $first = $settings->presentation($request);
        $again = $settings->presentation($request);
        $this->assertSame(['theme' => 'teal', 'default_locale' => null], $first);
        $this->assertSame($first, $again);
        $this->assertSame(1, self::themeQueryCount(), 'Read once per request.');

        $settings->set(Request::create('/'), $this->admin, AppSettings::DEFAULT_LOCALE, 'en');
        $settings->set(Request::create('/'), $this->admin, AppSettings::THEME, 'dark');
        $this->assertSame(['theme' => 'dark', 'default_locale' => 'en'], $settings->presentation($request), 'set() forgets the kept values of the current request.');
        $this->assertSame(['theme' => 'dark', 'default_locale' => 'en'], $settings->presentation(Request::create('/')), 'A new request reads again.');

        DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->update(['value' => '"cs"']);
        $this->assertSame('en', $settings->presentation($request)['default_locale'], 'Kept for the rest of the request.');
        $this->assertSame('cs', $settings->defaultLocale(), 'defaultLocale() reads the database itself.');
        $this->assertSame('cs', $settings->all()[AppSettings::DEFAULT_LOCALE]);
    }
}
