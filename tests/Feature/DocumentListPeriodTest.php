<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Documents\ListPeriod;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsListFilters;
use Tests\TestCase;

/**
 * Milestone 23, part A2: the date of creation of the Dokumenty list by a period (this_month, last_month, this_quarter,
 * this_year) or a from–to range, both ends included, in local days of the time zone of the browser (tz; UTC without
 * it). A period is never mixed with a range, a range does not run backwards and an unknown zone answers 422.
 * created_after (Přehled) stays as it was.
 */
class DocumentListPeriodTest extends TestCase
{
    use BuildsListFilters, RefreshDatabase;

    private const PRAGUE = 'Europe/Prague';

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->filterInvoiceType();
        Sanctum::actingAs($this->admin);
    }

    private function createdAt(string $utc, string $name): Document
    {
        return $this->filterDocument($this->invoice, $this->admin, [], name: $name, createdAt: CarbonImmutable::parse($utc, 'UTC'));
    }

    /**
     * @param  array<string, string>  $params
     * @return list<string>
     */
    private function names(array $params): array
    {
        $names = array_map('strval', $this->getJson('/api/documents?'.http_build_query([...$params, 'per_page' => 100]))->assertOk()->json('data.*.name'));
        sort($names);

        return $names;
    }

    public function test_the_periods_are_local_days_around_today_in_the_zone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-15 00:30', self::PRAGUE));
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-31'], ListPeriod::dates('this_month', self::PRAGUE));
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31'], ListPeriod::dates('last_month', self::PRAGUE));
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-03-31'], ListPeriod::dates('this_quarter', self::PRAGUE));
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-12-31'], ListPeriod::dates('this_year', self::PRAGUE));

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:30', self::PRAGUE));
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-31'], ListPeriod::dates('this_month', self::PRAGUE), 'Half past midnight of New Year in Prague is already January.');
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31'], ListPeriod::dates('this_month', 'UTC'), 'In UTC it is still December.');
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], ListPeriod::dates('last_month', 'UTC'));
        $this->assertSame(['from' => '2026-01-01', 'to' => '2026-12-31'], ListPeriod::dates('this_year', 'UTC'));

        $this->travelTo(CarbonImmutable::parse('2026-09-30 23:30', self::PRAGUE));
        $this->assertSame(['from' => '2026-07-01', 'to' => '2026-09-30'], ListPeriod::dates('this_quarter', self::PRAGUE), 'The last day of a quarter.');
        $this->travelTo(CarbonImmutable::parse('2026-03-31 12:00', self::PRAGUE));
        $this->assertSame(['from' => '2026-02-01', 'to' => '2026-02-28'], ListPeriod::dates('last_month', self::PRAGUE), 'March 31: the last month is February, not March 3.');
        $this->assertSame('2027-01-01', ListPeriod::dayAfter('2026-12-31'));
    }

    public function test_the_list_filters_the_date_of_creation_by_local_days(): void
    {
        $this->createdAt('2026-12-31 22:30', 'C prosinec 23:30');
        $this->createdAt('2026-12-31 23:30', 'A leden 00:30');
        $this->createdAt('2027-01-01 23:30', 'B 2. ledna 00:30');
        $this->travelTo(CarbonImmutable::parse('2027-01-15 00:30', self::PRAGUE));

        $this->assertSame(['A leden 00:30'], $this->names(['created_from' => '2027-01-01', 'created_to' => '2027-01-01', 'tz' => self::PRAGUE]), 'Both ends included, the day of Prague.');
        $this->assertSame(['B 2. ledna 00:30'], $this->names(['created_from' => '2027-01-01', 'created_to' => '2027-01-01']), 'Without tz the day of UTC.');
        $this->assertSame(['C prosinec 23:30'], $this->names(['created_period' => 'last_month', 'tz' => self::PRAGUE]));
        $this->assertSame(['A leden 00:30', 'C prosinec 23:30'], $this->names(['created_period' => 'last_month']));
        $this->assertSame(['A leden 00:30', 'B 2. ledna 00:30'], $this->names(['created_period' => 'this_month', 'tz' => self::PRAGUE]));
        $this->assertSame(['B 2. ledna 00:30'], $this->names(['created_from' => '2027-01-02', 'tz' => self::PRAGUE]), 'One end may be missing.');
        $this->assertSame(['A leden 00:30', 'C prosinec 23:30'], $this->names(['created_to' => '2027-01-01', 'tz' => self::PRAGUE]));
        $this->assertSame(['B 2. ledna 00:30'], $this->names(['created_period' => 'this_month', 'created_after' => '2027-01-01T12:00:00Z', 'tz' => self::PRAGUE]), 'created_after combines with a period.');

        $criteria = DocumentListCriteria::fromParams(['created_period' => 'last_month'], $this->admin, self::PRAGUE);
        $this->assertSame($criteria->toParams(), DocumentListCriteria::fromParams($criteria->toParams(), $this->admin, self::PRAGUE)->toParams());
    }

    public function test_a_wrong_period_range_or_zone_answers_422(): void
    {
        $this->getJson('/api/documents?created_period=last_month&created_from=2026-12-01')->assertUnprocessable()
            ->assertJsonPath('errors.created_period.0', 'Zvolte buď období, nebo rozsah od–do.');
        $this->getJson('/api/documents?created_from=2026-12-02&created_to=2026-12-01')->assertUnprocessable()
            ->assertJsonPath('errors.created_to.0', 'Datum od musí být stejné jako datum do, nebo dřívější.');
        $this->getJson('/api/documents?tz=Mars/Olympus')->assertUnprocessable()->assertJsonPath('errors.tz.0', 'Neznámé časové pásmo.');
        $this->getJson('/api/documents?created_period=last_week')->assertUnprocessable()->assertJsonValidationErrors('created_period');
        $this->getJson('/api/documents?created_from=2026-02-30')->assertUnprocessable()->assertJsonValidationErrors('created_from');
        $this->getJson('/api/documents?created_to=31.12.2026')->assertUnprocessable()->assertJsonValidationErrors('created_to');
        $this->getJson('/api/documents?created_from=2026-12-01&created_to=2026-12-01&tz=Europe/Prague')->assertOk();

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->getJson('/api/documents?created_period=this_year&created_to=2026-12-01')->assertUnprocessable()
            ->assertJsonPath('errors.created_period.0', 'Choose either a period or a from–to range.');
        $this->getJson('/api/documents?created_from=2026-12-02&created_to=2026-12-01')->assertUnprocessable()
            ->assertJsonPath('errors.created_to.0', 'The from date must be the same as the to date or earlier.');
    }
}
