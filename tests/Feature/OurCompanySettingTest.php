<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 19, part A3: the setting Naše firma — up to five rows of IČO and DIČ, administrator only, normalized and
 * checked by the same function as the reader of documents, audited with the key and the numbers of rows only.
 */
class OurCompanySettingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->author = User::factory()->create();
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function saveRows(mixed $rows): TestResponse
    {
        Sanctum::actingAs($this->admin);

        return $this->putJson('/api/admin/settings', ['our_company' => $rows]);
    }

    public function test_only_the_administrator_reads_and_changes_our_company(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.our_company', []);

        Sanctum::actingAs($this->author);
        $this->getJson('/api/admin/settings')->assertForbidden();
        $this->putJson('/api/admin/settings', ['our_company' => [['ico' => '12345678', 'dic' => null]]])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/admin/settings', ['our_company' => [['ico' => '12345678']]])->assertUnauthorized();
        $this->assertSame([], app(AppSettings::class)->ourCompany());
        $this->assertSame(0, DB::table('settings')->where('key', AppSettings::OUR_COMPANY)->count());
    }

    public function test_rows_are_normalized_by_the_function_of_the_reader_and_repeated_rows_are_left_out(): void
    {
        $this->saveRows([['ico' => '1234567', 'dic' => 'cz 8765 4321'], ['ico' => ' 61 83 52 97 ', 'dic' => null], ['ico' => '01234567', 'dic' => 'CZ87654321'], ['dic' => 'GB294173658']])
            ->assertOk()
            ->assertJsonPath('data.our_company', [['ico' => '01234567', 'dic' => 'CZ87654321'], ['ico' => '61835297', 'dic' => null], ['ico' => null, 'dic' => 'GB294173658']])
            ->assertJsonPath('data.four_eyes', true);

        $settings = app(AppSettings::class);
        $this->assertSame([['ico' => '01234567', 'dic' => 'CZ87654321'], ['ico' => '61835297', 'dic' => null], ['ico' => null, 'dic' => 'GB294173658']], $settings->ourCompany());
        $this->assertSame([['kind' => 'company', 'value' => '01234567'], ['kind' => 'vat', 'value' => 'CZ87654321'], ['kind' => 'company', 'value' => '61835297'], ['kind' => 'vat', 'value' => 'GB294173658']], $settings->ourIdentifiers());
        $this->assertSame($this->admin->id, DB::table('settings')->where('key', AppSettings::OUR_COMPANY)->value('updated_by'));

        $this->saveRows([])->assertOk()->assertJsonPath('data.our_company', []);
        $this->assertSame([], $settings->ourIdentifiers(), 'An empty list clears Naše firma.');
    }

    public function test_invalid_rows_are_refused_and_nothing_changes(): void
    {
        $this->saveRows([['ico' => '12345678', 'dic' => null]])->assertOk();
        $rows = fn (int $count) => array_fill(0, $count, ['ico' => '12345678', 'dic' => null]);

        foreach ([
            'our_company' => [$rows(6), 'x', ['first' => ['ico' => '12345678']]],
            'our_company.0' => [[['ico' => '12345678', 'name' => 'Firma']], ['12345678']],
            'our_company.0.ico' => [[['ico' => null, 'dic' => null]], [[]], [['ico' => '', 'dic' => '']], [['ico' => 'abc']], [['ico' => '1234']], [['ico' => 'CZ12345678']], [['ico' => 12345678]], [['ico' => str_repeat('1', 41)]]],
            'our_company.0.dic' => [[['ico' => '12345678', 'dic' => '12345678']], [['dic' => 'CZ00000000']], [['dic' => ['CZ12345678']]]],
            'our_company.1.ico' => [[['ico' => '12345678'], ['ico' => 'IČO 12345678']]],
        ] as $field => $bodies) {
            foreach ($bodies as $body) {
                $this->saveRows($body)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->putJson('/api/admin/settings', [])->assertStatus(422)->assertJsonValidationErrors('four_eyes');

        $this->assertSame([['ico' => '12345678', 'dic' => null]], app(AppSettings::class)->ourCompany());
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::SettingsOurCompanyUpdated->value)->count());
        $this->assertSame('Toto není DIČ: zadejte kód země a číslo, např. CZ12345678.', $this->saveRows([['dic' => '12345678']])->json('errors')['our_company.0.dic'][0]);
    }

    public function test_the_audit_names_the_setting_and_counts_rows_but_never_holds_an_ico_or_dic(): void
    {
        $this->saveRows([['ico' => '87654321', 'dic' => 'CZ87654321'], ['ico' => '61835297', 'dic' => null]])->assertOk();
        $this->saveRows([['ico' => '87654321', 'dic' => 'CZ87654321'], ['ico' => '61835297']])->assertOk();
        $this->saveRows([['ico' => '87654321', 'dic' => 'CZ87654321']])->assertOk();

        $events = AuditEvent::query()->where('subject_type', 'settings')->orderBy('id')->get();
        $this->assertSame([AuditEventType::SettingsOurCompanyUpdated->value, AuditEventType::SettingsOurCompanyUpdated->value], $events->pluck('event')->all(), 'Saving the same rows again is not a change.');
        $this->assertSame([['key' => 'our_company', 'previous_count' => 0, 'count' => 2], ['key' => 'our_company', 'previous_count' => 2, 'count' => 1]], $events->pluck('context')->all());
        $this->assertDoesNotMatchRegularExpression('/87654321|61835297/', (string) json_encode(DB::table('audit_events')->get()), 'No IČO or DIČ anywhere in the audit.');

        $this->assertSame('Správce – změna nastavení Naše firma (řádků: 1)', $this->getJson('/api/activity')->json('data.0.sentence'));
        $this->assertSame('Správce – změna nastavení Naše firma (řádků: 1)', $this->getJson('/api/audit?event=settings.')->json('data.0.sentence'));
        Sanctum::actingAs($this->author);
        $this->assertSame([], array_values(array_filter(array_column($this->getJson('/api/activity')->assertOk()->json('data'), 'event'), fn (string $event) => str_starts_with($event, 'settings.'))), 'Settings events are for administrators only.');
    }

    public function test_the_other_settings_stay_as_they_were(): void
    {
        $this->saveRows([['ico' => '87654321']])->assertOk();
        $this->putJson('/api/admin/settings', ['four_eyes' => false])->assertOk()->assertJsonPath('data.our_company', [['ico' => '87654321', 'dic' => null]]);
        $this->putJson('/api/admin/settings', ['appearance' => ['theme' => 'dark'], 'our_company' => []])->assertOk()
            ->assertExactJson(['data' => ['four_eyes' => false, 'appearance' => ['theme' => 'dark'], 'our_company' => [], 'default_locale' => null], 'meta' => ['install_locale' => 'cs']]);
        $this->assertSame(['key' => 'four_eyes', 'previous' => true, 'value' => false], AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->where('context->key', 'four_eyes')->sole()->context, 'The other settings keep their audit with values.');
    }

    public function test_the_settings_page_has_the_panel_as_a_client_of_the_api(): void
    {
        $this->actingAs($this->admin, 'web')->get('/settings')->assertOk()
            ->assertSee('Naše firma')->assertSee('id="setting-our-company"', false)->assertSee('id="our-company-save"', false)
            ->assertSee("'/admin/settings', {our_company:", false)->assertSee('maxCompanyRows: 5', false);
        $this->actingAs($this->author, 'web')->get('/settings')->assertForbidden();
    }
}
