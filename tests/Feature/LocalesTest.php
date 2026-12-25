<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\Locales;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Milestone 21, part A1: the list of interface languages and the user's own language.
 */
class LocalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_languages_are_czech_and_english_as_two_letter_codes(): void
    {
        $this->assertSame(['cs', 'en'], Locales::codes());
        $this->assertSame('contexico_locale', Locales::COOKIE);
    }

    public function test_only_an_exact_supported_code_passes(): void
    {
        $this->assertSame('cs', Locales::supported('cs'));
        $this->assertSame('en', Locales::supported('en'));

        foreach (['EN', 'cs-CZ', 'en_US', 'de', ' en', '', null, 1, ['en']] as $code) {
            $this->assertNull(Locales::supported($code), var_export($code, true));
        }
    }

    public function test_every_language_is_named_in_itself(): void
    {
        app()->setLocale('cs');

        $this->assertSame('Čeština', Locales::name('cs'));
        $this->assertSame('English', Locales::name('en'));
    }

    public function test_formats_come_from_lang_in_the_language_of_the_request_or_the_given_one(): void
    {
        app()->setLocale('en');
        $this->assertSame([',', '.'], [Locales::format('csv_separator'), Locales::format('decimal')], 'Without a language the language of the request.');
        $this->assertSame([';', ',', ' ', 'j. n. Y'], [Locales::format('csv_separator', 'cs'), Locales::format('decimal', 'cs'), Locales::format('thousands', 'cs'), Locales::format('date', 'cs')]);
        $this->assertSame(['EUR', 'CZK'], [Locales::format('currency'), Locales::format('currency', 'cs')]);

        $this->assertSame(['10/15/2026', '15. 10. 2026', '1/5/2027'], [Locales::date('2026-10-15'), Locales::date('2026-10-15', 'cs'), Locales::date('2027-01-05')]);
        $this->assertSame(['12,345.50 CZK', '12 345,50 CZK', '-1,250.00 EUR', '0.40'], [Locales::amount(12345.5, 'CZK'), Locales::amount(12345.5, 'CZK', 'cs'), Locales::amount(-1250, 'EUR'), Locales::amount(0.4)]);

        foreach (['2026-02-30', '2026-1-5', '15. 10. 2026', ''] as $notADate) {
            $this->assertSame($notADate, Locales::date($notADate), 'A value that is not a valid date is shown as it is.');
        }
    }

    public function test_a_new_user_has_no_own_language_and_the_column_is_not_mass_assignable(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'locale'));
        $user = User::factory()->create();

        $this->assertNull($user->refresh()->locale);
        $this->assertNotContains('locale', $user->getFillable());
    }

    public function test_the_user_language_is_set_and_cleared_without_an_audit_record(): void
    {
        $user = User::factory()->create();
        $accounts = app(UserAccounts::class);
        $events = AuditEvent::query()->count();

        $this->assertSame('en', $accounts->setLocale($user, 'en')->refresh()->locale);
        $this->assertSame('cs', $accounts->setLocale($user, 'cs')->refresh()->locale);
        $this->assertNull($accounts->setLocale($user, null)->refresh()->locale);
        $this->assertNull($accounts->setLocale($user, 'de')->refresh()->locale);
        $this->assertSame($events, AuditEvent::query()->count());
    }
}
