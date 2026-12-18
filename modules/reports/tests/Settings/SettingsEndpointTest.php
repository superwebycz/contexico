<?php

namespace Reports\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Reports\Report\CatalogCopy;
use Reports\Settings\Messages;
use Reports\Settings\SettingsEndpoint;
use Reports\Settings\SystemZone;
use Reports\Store\Store;
use Reports\Tests\Support\Fixtures;

final class SettingsEndpointTest extends TestCase
{
    private const NOW = Fixtures::NOW;

    private Store $store;

    private SettingsEndpoint $endpoint;

    protected function setUp(): void
    {
        $this->store = new Store(':memory:');
        $this->endpoint = new SettingsEndpoint($this->store, new SystemZone(null, '/nonexistent', '/nonexistent', 'Europe/Prague'));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function options(string $field, array $settings = []): array
    {
        return $this->endpoint->handle('/options', ['field' => $field, 'settings' => [...Fixtures::settings(), ...$settings]], self::NOW);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function check(array $settings = [], int $now = self::NOW): array
    {
        return $this->endpoint->handle('/check', ['group' => null, 'settings' => [...Fixtures::settings(), ...$settings]], $now);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return list<string>
     */
    private static function messages(array $answer, string $status): array
    {
        return array_column(array_values(array_filter($answer['checks'], fn (array $check) => $check['status'] === $status)), 'message');
    }

    public function test_an_empty_copy_of_the_catalogue_queues_its_refresh(): void
    {
        $this->assertSame(['options' => [], 'error' => SettingsEndpoint::LOADING], $this->options('invoice_type'));
        $this->options('due_date_field');
        $job = $this->store->claim(self::NOW);
        $this->assertSame([Store::CATALOG, Store::CATALOG], [$job?->kind, $job?->fingerprint], 'One refresh, deduplicated.');
        $this->assertNull($this->store->claim(self::NOW));
    }

    public function test_choices_come_from_the_copy_of_the_catalogue(): void
    {
        $this->store->saveCatalog(CatalogCopy::fromApi(Fixtures::catalog()['data']), self::NOW);

        $this->assertSame(['options' => [['value' => 'fa_sada_reportu', 'label' => 'Faktura sady reportů (fa_sada_reportu)'], ['value' => 'sml_sada_reportu', 'label' => 'Smlouva sady reportů (sml_sada_reportu)']]], $this->options('invoice_type'));
        $this->assertSame(['options' => [['value' => 'due_date', 'label' => 'Datum splatnosti (due_date)']]], $this->options('due_date_field'));
        $this->assertSame(['options' => [['value' => 'amount_due', 'label' => 'K úhradě (amount_due)']]], $this->options('amount_field'));
        $this->assertSame('Nejdřív vyberte typ faktury.', $this->options('due_date_field', ['invoice_type' => null])['error']);
        $this->assertStringContainsString('mezi aktivními typy dokladů není', (string) $this->options('amount_field', ['invoice_type' => 'gone'])['error']);
        $this->assertStringContainsString('nemá v aktuální verzi pole typu datum', (string) $this->options('due_date_field', ['invoice_type' => 'sml_sada_reportu'])['error']);
        $this->assertSame(['options' => [], 'error' => 'Toto pole nemá volby od modulu.'], $this->options('timezone'));
        $this->assertNull($this->store->claim(self::NOW), 'A fresh copy is not refreshed.');

        $this->options('invoice_type');
        $this->assertCount(2, $this->endpoint->handle('/options', ['field' => 'invoice_type', 'settings' => []], self::NOW + SettingsEndpoint::CATALOG_MAX_AGE + 1)['options'], 'An old copy still answers…');
        $this->assertSame(Store::CATALOG, $this->store->claim(self::NOW)?->kind, '…and is refreshed.');

        $this->store->saveCatalog([['id' => 9, 'code' => 'cisla', 'name' => 'Čísla', 'fields' => [['key' => 'castka', 'name' => 'Částka', 'data_type' => 'number']]]], self::NOW);
        $this->assertSame([['value' => 'castka', 'label' => 'Částka (castka, číslo bez měny)']], $this->options('amount_field', ['invoice_type' => 'cisla'])['options']);
    }

    public function test_the_check_tells_what_is_set_and_what_is_missing(): void
    {
        $this->store->saveCatalog(CatalogCopy::fromApi(Fixtures::catalog()['data']), self::NOW);
        $this->store->setState('worker_seen_at', (string) (self::NOW - 30));
        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => true, 'error' => null]));

        $connected = $this->check();
        $this->assertSame(['connected', []], [$connected['status'], $connected['overridden']]);
        $this->assertSame(['Časové pásmo: Europe/Prague.', 'Faktura: Faktura sady reportů, splatnost z pole due_date.', 'Částka z pole amount_due.', 'Poslední kontakt s Contexicem: 2026-11-09 09:59 UTC.', 'Služba worker běží.'], self::messages($connected, 'ok'));

        $server = $this->check(['timezone' => null, 'amount_field' => null, 'days_ahead' => 99]);
        $this->assertContains('Časové pásmo podle serveru: Europe/Prague.', self::messages($server, 'ok'));
        $this->assertContains('Bez pole částky: report ukáže jen počty.', self::messages($server, 'ok'));
        $this->assertContains('Dní dopředu musí být 1–60; používá se 60.', self::messages($server, 'warn'));

        $missing = $this->check(['invoice_type' => null], self::NOW + 600);
        $this->assertSame('not_configured', $missing['status']);
        $this->assertStringContainsString('není nastavený', self::messages($missing, 'warn')[0]);
        $this->assertContains('Služba worker neběží, reporty se nespočítají: zapněte ji v Nastavení → Služby při startu.', self::messages($missing, 'warn'));

        $wrong = $this->check(['timezone' => 'Mars/Olympus', 'due_date_field' => 'invoice_number', 'amount_field' => 'due_date']);
        $this->assertSame('error', $wrong['status']);
        $this->assertCount(3, self::messages($wrong, 'error'));
        $this->assertStringContainsString('„Mars/Olympus“ neexistuje', self::messages($wrong, 'error')[0]);
        $this->assertStringContainsString('mezi aktivními typy dokladů není', self::messages($this->check(['invoice_type' => 'gone']), 'error')[0]);

        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => false, 'error' => 'unauthenticated']));
        $this->assertStringContainsString('selhal (unauthenticated); token modulu neplatí', self::messages($this->check(), 'error')[0]);
        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => false, 'error' => 'timeout']));
        $this->assertStringEndsWith('selhal (timeout).', self::messages($this->check(), 'error')[0]);
    }

    public function test_the_questions_are_answered_in_the_language_of_the_administrator(): void
    {
        $ask = fn (string $route, array $payload, ?string $locale = 'en', int $now = self::NOW) => $this->endpoint->handle($route, [...$payload, 'locale' => $locale], $now);
        $settings = Fixtures::settings();

        $this->assertSame(['options' => [], 'error' => 'Document types are being loaded from Contexico right now (the worker service of the module); click Load again in a few seconds.'], $ask('/options', ['field' => 'invoice_type', 'settings' => $settings]));
        $this->store->saveCatalog([...CatalogCopy::fromApi(Fixtures::catalog()['data']), ['id' => 9, 'code' => 'cisla', 'name' => 'Čísla', 'fields' => [['key' => 'castka', 'name' => 'Částka', 'data_type' => 'number'], ['key' => 'k_uhrade', 'name' => 'K úhradě', 'data_type' => 'amount'], ['key' => 'den', 'name' => 'Den', 'data_type' => 'date']]]], self::NOW);

        $this->assertSame([['value' => 'castka', 'label' => 'Částka (castka, number without currency)'], ['value' => 'k_uhrade', 'label' => 'K úhradě (k_uhrade)']], $ask('/options', ['field' => 'amount_field', 'settings' => [...$settings, 'invoice_type' => 'cisla']])['options'], 'The names come from Contexico as they are; only the words of the module are translated.');
        $this->assertSame([['value' => 'castka', 'label' => 'Částka (castka, číslo bez měny)'], ['value' => 'k_uhrade', 'label' => 'K úhradě (k_uhrade)']], $ask('/options', ['field' => 'amount_field', 'settings' => [...$settings, 'invoice_type' => 'cisla']], null)['options'], 'Without a language (an older core) Czech.');
        $this->assertSame('Faktura sady reportů (fa_sada_reportu)', $ask('/options', ['field' => 'invoice_type', 'settings' => []])['options'][0]['label'], 'Choices of the invoice type are names and codes only.');
        $this->assertSame('This field has no options from the module.', $ask('/options', ['field' => 'timezone', 'settings' => $settings])['error']);
        $this->assertSame('Choose the invoice type first.', $ask('/options', ['field' => 'due_date_field', 'settings' => [...$settings, 'invoice_type' => null]])['error']);
        $this->assertSame('The invoice type gone is not among the active document types.', $ask('/options', ['field' => 'amount_field', 'settings' => [...$settings, 'invoice_type' => 'gone']])['error']);
        $this->assertSame('The current version of the type Smlouva sady reportů has no date field.', $ask('/options', ['field' => 'due_date_field', 'settings' => [...$settings, 'invoice_type' => 'sml_sada_reportu']])['error']);
        $this->assertSame('The current version of the type Smlouva sady reportů has no amount or number field.', $ask('/options', ['field' => 'amount_field', 'settings' => [...$settings, 'invoice_type' => 'sml_sada_reportu']])['error']);

        $this->assertSame(['Time zone: Europe/Prague.', 'Invoice: Faktura sady reportů, due date from the field due_date.', 'Amount from the field amount_due.'], self::messages($ask('/check', ['group' => null, 'settings' => $settings]), 'ok'));
        $this->assertSame(['The module has not contacted Contexico yet (the worker service does so with its first job).', 'The worker service is not running, so reports are not computed: switch it on in Settings → Services at startup.'], self::messages($ask('/check', ['group' => null, 'settings' => $settings]), 'warn'));
        $this->store->setState('worker_seen_at', (string) (self::NOW - 30));
        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => true, 'error' => null]));
        $server = $ask('/check', ['group' => null, 'settings' => [...$settings, 'timezone' => null, 'amount_field' => null, 'days_ahead' => 99]]);
        $this->assertSame(['Time zone of the server: Europe/Prague.', 'Invoice: Faktura sady reportů, due date from the field due_date.', 'No amount field: the report shows counts only.', 'Last contact with Contexico: 2026-11-09 09:59 UTC.', 'The worker service is running.'], self::messages($server, 'ok'));
        $this->assertSame(['Days ahead must be 1–60; 60 is used.'], self::messages($server, 'warn'));
        $this->assertSame(['Amount from the field castka (a number, summed without currency).'], array_values(array_filter(self::messages($ask('/check', ['group' => null, 'settings' => [...$settings, 'invoice_type' => 'cisla', 'due_date_field' => 'den', 'amount_field' => 'castka']]), 'ok'), fn (string $message) => str_starts_with($message, 'Amount'))));
        $this->assertSame(['The Unapproved overdue invoices report is not configured: choose the invoice type and the due date field. The other reports work.'], self::messages($ask('/check', ['group' => null, 'settings' => [...$settings, 'invoice_type' => null]]), 'warn'));

        $wrong = $ask('/check', ['group' => null, 'settings' => [...$settings, 'timezone' => 'Mars/Olympus', 'due_date_field' => 'invoice_number', 'amount_field' => 'due_date']]);
        $this->assertSame([
            'The time zone “Mars/Olympus” does not exist; enter an IANA name, e.g. Europe/Prague. Reports compute nothing until it is fixed.',
            'The field invoice_number is not a date in the current version of the type Faktura sady reportů; choose the due date field (Load).',
            'The field due_date is neither an amount nor a number in the current version of the type Faktura sady reportů; choose the amount field (Load).',
        ], self::messages($wrong, 'error'));
        $this->assertSame(['The invoice type gone is not among the active document types; choose another one (Load).'], self::messages($ask('/check', ['group' => null, 'settings' => [...$settings, 'invoice_type' => 'gone']]), 'error'));

        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => false, 'error' => 'unauthenticated']));
        $this->assertSame(['The last contact with Contexico at 2026-11-09 09:59 UTC failed (unauthenticated); the module token is not valid. Click Renew token on the Modules page and copy the new token into the module\'s .env file.'], self::messages($ask('/check', ['group' => null, 'settings' => $settings]), 'error'));
        $this->store->setState('last_contact', (string) json_encode(['at' => self::NOW - 60, 'ok' => false]));
        $this->assertSame(['The last contact with Contexico at 2026-11-09 09:59 UTC failed (error).'], self::messages($ask('/check', ['group' => null, 'settings' => $settings]), 'error'));
        $this->assertSame(['Poslední kontakt s Contexicem 2026-11-09 09:59 UTC selhal (chyba).'], self::messages($ask('/check', ['group' => null, 'settings' => $settings], 'de'), 'error'), 'An unknown language gets Czech.');

        $fallback = (new SettingsEndpoint($this->store, new SystemZone(null, '/nonexistent', '/nonexistent')))->handle('/check', ['settings' => [], 'locale' => 'en'], self::NOW);
        $this->assertSame('The server time zone could not be determined, so UTC is used; enter the time zone in the settings (e.g. Europe/Prague).', self::messages($fallback, 'warn')[0]);
        $this->assertSame(Messages::TEXTS['cs']['loading'], SettingsEndpoint::LOADING);
    }

    public function test_the_check_without_a_catalogue_or_a_contact_yet(): void
    {
        $answer = (new SettingsEndpoint($this->store, new SystemZone(null, '/nonexistent', '/nonexistent')))->handle('/check', ['settings' => Fixtures::settings()], self::NOW);
        $this->assertSame('connected', $answer['status']);
        $this->assertStringContainsString('modul zatím nemá', self::messages($answer, 'warn')[0]);
        $this->assertStringContainsString('zatím nespojil', self::messages($answer, 'warn')[1]);
        $fallback = (new SettingsEndpoint($this->store, new SystemZone(null, '/nonexistent', '/nonexistent')))->handle('/check', ['settings' => []], self::NOW);
        $this->assertStringContainsString('používá se UTC', self::messages($fallback, 'warn')[0]);
    }
}
