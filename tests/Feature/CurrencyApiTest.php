<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\User;
use App\Settings\Locales;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

class CurrencyApiTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    private const CODES = ['CZK', 'EUR', 'USD', 'GBP', 'JPY', 'CNY', 'AUD', 'CAD', 'CHF', 'HKD', 'SGD', 'SEK', 'KRW', 'NOK', 'NZD', 'INR', 'MXN', 'TWD', 'ZAR', 'BRL', 'DKK'];

    private const EURO_FIRST = ['EUR', 'CZK', 'USD', 'GBP', 'JPY', 'CNY', 'AUD', 'CAD', 'CHF', 'HKD', 'SGD', 'SEK', 'KRW', 'NOK', 'NZD', 'INR', 'MXN', 'TWD', 'ZAR', 'BRL', 'DKK'];

    public function test_catalog_exists_after_migrations_without_seeding(): void
    {
        $this->assertSame(21, Currency::query()->count());
    }

    public function test_catalog_contains_czech_koruna_and_the_twenty_major_currencies(): void
    {
        $codes = Currency::query()->pluck('code')->all();

        $this->assertEqualsCanonicalizing(self::CODES, $codes);
        $this->assertCount(21, array_unique($codes));
    }

    public function test_codes_are_three_uppercase_letters(): void
    {
        foreach (Currency::query()->pluck('code') as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $code);
        }
    }

    public function test_czech_koruna_is_first_and_order_follows_position(): void
    {
        $this->assertSame(self::CODES, Currency::query()->orderBy('position')->pluck('code')->all());
    }

    public function test_api_requires_authentication(): void
    {
        $this->getJson('/api/currencies')->assertUnauthorized();
        $this->getJson('/api/currencies', ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
    }

    public function test_regular_users_and_admins_can_read_the_catalog(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/currencies')->assertOk()->assertJsonCount(21, 'data');
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/currencies')->assertOk()->assertJsonCount(21, 'data');
    }

    public function test_bearer_token_clients_can_read_the_catalog(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = (string) $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'])->json('token');

        $this->getJson('/api/currencies', ['Authorization' => "Bearer $token"])->assertOk()->assertJsonPath('data.0.code', 'CZK');
    }

    public function test_item_shape_is_exactly_code_name_symbol(): void
    {
        $response = $this->actingAs(User::factory()->create())->getJson('/api/currencies')->assertOk();

        foreach ($response->json('data') as $item) {
            $this->assertSame(['code', 'name', 'symbol'], array_keys($item));
        }
    }

    public function test_czech_locale_shows_kc_for_the_koruna_and_czech_names(): void
    {
        app()->setLocale('cs');

        /** @var list<array{code: string, name: string, symbol: string}> $data */
        $data = $this->actingAs(User::factory()->create())->getJson('/api/currencies')->json('data');

        $this->assertSame(['code' => 'CZK', 'name' => 'Česká koruna', 'symbol' => 'Kč'], $data[0]);
        $this->assertSame('EUR', $data[1]['code']);
        $this->assertSame('Euro', $data[1]['name']);
        $this->assertSame('USD', $data[2]['code']);
        $this->assertSame('Americký dolar', $data[2]['name']);
    }

    public function test_english_locale_shows_czk_for_the_koruna_and_english_names(): void
    {
        app()->setLocale('en');

        /** @var list<array{code: string, name: string, symbol: string}> $data */
        $data = $this->actingAs(User::factory()->create())->getJson('/api/currencies')->json('data');

        $this->assertSame(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR'], $data[0]);
        $this->assertSame(['code' => 'CZK', 'name' => 'Czech koruna', 'symbol' => 'CZK'], $data[1]);
        $this->assertSame('USD', $data[2]['code']);
        $this->assertSame('US dollar', $data[2]['name']);
    }

    public function test_only_the_czech_koruna_has_a_localized_symbol_different_from_its_code(): void
    {
        app()->setLocale('cs');
        /** @var list<array{code: string, name: string, symbol: string}> $items */
        $items = $this->actingAs(User::factory()->create())->getJson('/api/currencies')->json('data');
        $data = collect($items);

        $this->assertSame(['CZK'], $data->filter(fn (array $c) => $c['symbol'] !== $c['code'])->pluck('code')->values()->all());
    }

    public function test_the_codes_and_their_order_do_not_depend_on_the_language_of_the_user(): void
    {
        foreach (['cs' => 'Česká koruna', 'en' => 'Czech koruna'] as $locale => $name) {
            $data = $this->actingAs(User::factory()->create(['locale' => $locale]))->getJson('/api/currencies')->assertOk();

            $data->assertJsonPath('data.0.name', $name);
            $this->assertSame(self::CODES, $data->json('data.*.code'), "An account in $locale");
        }
    }

    public function test_the_currency_of_the_installation_language_comes_first_and_the_others_keep_their_order(): void
    {
        config(['app.locale' => 'en']);

        $this->assertSame(self::EURO_FIRST, $this->actingAs(User::factory()->create())->getJson('/api/currencies')->assertOk()->json('data.*.code'));
        $this->assertSame(self::EURO_FIRST, $this->actingAs(User::factory()->create(['locale' => 'cs']))->getJson('/api/currencies')->assertOk()->json('data.*.code'), 'An account in Czech');
    }

    public function test_the_default_language_of_the_instance_decides_over_the_language_of_the_installation(): void
    {
        $admin = User::factory()->admin()->create(['locale' => 'cs']);

        foreach (['en' => self::EURO_FIRST, 'cs' => self::CODES] as $locale => $codes) {
            $this->actingAs($admin)->putJson('/api/admin/settings', ['default_locale' => $locale])->assertOk();
            $this->assertSame($codes, $this->actingAs($admin)->getJson('/api/currencies')->assertOk()->json('data.*.code'), "The default language $locale");
        }
    }

    public function test_an_inactive_currency_of_the_default_language_leaves_the_first_place_to_the_next_one(): void
    {
        Currency::query()->whereKey('CZK')->update(['active' => false]);

        $this->assertSame(array_slice(self::CODES, 1), $this->actingAs(User::factory()->create())->getJson('/api/currencies')->assertOk()->json('data.*.code'));
    }

    public function test_the_default_currency_of_every_language_is_in_the_catalog(): void
    {
        foreach (Locales::codes() as $locale) {
            $this->assertContains(Locales::format('currency', $locale), self::CODES, "dms.locale.format.currency of $locale");
        }
    }

    public function test_inactive_currencies_are_hidden(): void
    {
        Currency::query()->whereKey('JPY')->update(['active' => false]);

        $codes = $this->actingAs(User::factory()->create())->getJson('/api/currencies')->json('data.*.code');

        $this->assertNotContains('JPY', $codes);
        $this->assertCount(20, $codes);
    }

    public function test_response_does_not_leak_internal_columns(): void
    {
        $content = (string) $this->actingAs(User::factory()->create())->getJson('/api/currencies')->getContent();

        foreach (['position', 'active', 'created_at', 'updated_at'] as $column) {
            $this->assertStringNotContainsString($column, $content);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function writeMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    #[DataProvider('writeMethods')]
    public function test_catalog_is_read_only_over_http(string $method): void
    {
        $this->actingAs(User::factory()->admin()->create())->json($method, '/api/currencies', ['code' => 'XXX'])->assertStatus(405);
        $this->assertDatabaseMissing('currencies', ['code' => 'XXX']);
    }

    public function test_item_urls_do_not_exist(): void
    {
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/currencies/CZK')->assertNotFound();
    }

    public function test_listing_uses_a_single_query(): void
    {
        $user = User::factory()->create();
        DB::enableQueryLog();

        $this->actingAs($user)->getJson('/api/currencies')->assertOk();

        $this->assertCount(1, self::queriesOtherThanTheme());
        $this->assertSame(1, self::themeQueryCount(), 'A user without an own language and without the cookie gets the default language of the instance (milestone 21).');

        $withLanguage = User::factory()->create(['locale' => 'en']);
        DB::flushQueryLog();
        $this->actingAs($withLanguage)->getJson('/api/currencies')->assertOk();

        $this->assertCount(1, self::queriesOtherThanTheme());
        $this->assertSame(1, self::themeQueryCount(), 'The default language of the instance puts its currency first.');
    }

    public function test_every_currency_has_name_and_symbol_in_every_locale(): void
    {
        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);

            foreach (Currency::query()->get() as $currency) {
                $this->assertNotSame('currencies.'.$currency->code.'.name', $currency->label(), "{$currency->code} name missing in $locale");
                $this->assertNotSame('currencies.'.$currency->code.'.symbol', $currency->symbol(), "{$currency->code} symbol missing in $locale");
                $this->assertNotSame('', $currency->label());
                $this->assertNotSame('', $currency->symbol());
            }
        }
    }

    public function test_symbols_are_unique_within_a_locale(): void
    {
        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);
            $symbols = Currency::query()->get()->map(fn (Currency $c) => $c->symbol())->all();

            $this->assertSame($symbols, array_values(array_unique($symbols)));
        }
    }

    public function test_table_schema_is_code_position_active_and_timestamps(): void
    {
        $columns = Schema::getColumnListing('currencies');
        sort($columns);

        $this->assertSame(['active', 'code', 'created_at', 'position', 'updated_at'], $columns);
        $this->assertSame(['code'], collect(Schema::getIndexes('currencies'))->firstWhere('primary', true)['columns']);
        $this->assertTrue(collect(Schema::getIndexes('currencies'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['position']));
    }

    public function test_code_primary_key_rejects_duplicates(): void
    {
        $this->expectException(QueryException::class);
        DB::table('currencies')->insert(['code' => 'CZK', 'position' => 99, 'active' => true]);
    }

    public function test_currencies_have_no_relation_to_document_type_fields_yet(): void
    {
        $this->assertFalse(Schema::hasColumn('document_type_fields', 'currency'));
        $this->assertSame([], Schema::getForeignKeys('currencies'));
    }
}
