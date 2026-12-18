<?php

namespace Reports\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Reports\Settings\ReportSettings;
use Reports\Settings\SystemZone;

final class SettingsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/reports-zone-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    public function test_the_zone_of_the_server_in_the_order_of_its_sources(): void
    {
        file_put_contents($this->directory.'/timezone', "europe/prague\n");
        symlink('/usr/share/zoneinfo/America/New_York', $this->directory.'/localtime');
        $none = $this->directory.'/none';

        $this->assertSame('Asia/Tokyo', (new SystemZone(':Asia/Tokyo', $this->directory.'/timezone', $this->directory.'/localtime', 'UTC'))->detect(), 'TZ first.');
        $this->assertSame('Europe/Prague', (new SystemZone('nonsense', $this->directory.'/timezone', $this->directory.'/localtime', 'UTC'))->detect(), 'Then /etc/timezone, in its exact spelling.');
        $this->assertSame('America/New_York', (new SystemZone(null, $none, $this->directory.'/localtime', 'UTC'))->detect(), 'Then the link /etc/localtime.');
        $this->assertSame('UTC', (new SystemZone(null, $none, $none, 'UTC'))->detect(), 'Then date.timezone of PHP.');
        $this->assertNull((new SystemZone(null, $none, $none, null))->detect());
        $detected = SystemZone::fromSystem()->detect();
        $this->assertSame($detected, $detected === null ? null : SystemZone::canonical($detected), 'The zone of this machine, if any, is an exact IANA name.');
        $this->assertSame('America/Montreal', SystemZone::canonical('AMERICA/MONTREAL'), 'Older names the core accepts too.');
        $this->assertNull(SystemZone::canonical('Mars/Olympus'));
    }

    public function test_settings_are_read_with_their_defaults(): void
    {
        $server = new SystemZone(null, $this->directory.'/none', $this->directory.'/none', 'Europe/Prague');
        $defaults = ReportSettings::fromPayload([], $server);
        $this->assertSame([true, null, null, null, 'Europe/Prague', 'server', 7, null, true, false], [$defaults->enabled, $defaults->invoiceType, $defaults->dateField, $defaults->valueField, $defaults->zone, $defaults->zoneSource, $defaults->daysAhead, $defaults->daysGiven, $defaults->approvals, $defaults->overdueConfigured()]);

        $set = ReportSettings::fromPayload(['reports_enabled' => false, 'invoice_type' => ' fa ', 'due_date_field' => 'due_date', 'amount_field' => 'Not A Key', 'timezone' => 'utc', 'days_ahead' => '90', 'approvals_report' => false], $server);
        $this->assertSame([false, 'fa', 'due_date', null, 'UTC', 'setting', 60, 90, false, true], [$set->enabled, $set->invoiceType, $set->dateField, $set->valueField, $set->zone, $set->zoneSource, $set->daysAhead, $set->daysGiven, $set->approvals, $set->overdueConfigured()]);
        $this->assertSame(['invoice_type' => 'fa', 'date_field' => 'due_date', 'value_field' => null, 'days_ahead' => 60, 'timezone' => 'UTC'], $set->relevant('overdue_invoices'));
        $this->assertSame(['timezone' => 'UTC'], $set->relevant('documents_created'));

        $this->assertSame([null, 'invalid', 'Mars/Olympus'], [ReportSettings::fromPayload(['timezone' => 'Mars/Olympus'], $server)->zone, ReportSettings::fromPayload(['timezone' => 'Mars/Olympus'], $server)->zoneSource, ReportSettings::fromPayload(['timezone' => 'Mars/Olympus'], $server)->zoneGiven]);
        $unknown = ReportSettings::fromPayload(['days_ahead' => 0], new SystemZone(null, $this->directory.'/none', $this->directory.'/none'));
        $this->assertSame(['UTC', 'fallback', 1, 0], [$unknown->zone, $unknown->zoneSource, $unknown->daysAhead, $unknown->daysGiven]);
    }
}
