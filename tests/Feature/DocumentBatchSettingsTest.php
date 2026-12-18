<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchSettings;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Milestone 31, part B (T14, R3, refinement 4, P0-L, P0-T3): the limit of the bulk changes is 500 without a row of
 * settings, 1 to 1 000 when set; the default deletes the row, a stored value out of range reads as the default, and
 * every real change is audited once as settings.updated with the key, the previous and the new value. Only the
 * administrator reads and changes it at /api/admin/document-batches/settings.
 */
class DocumentBatchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    /**
     * A fresh service of the limit.
     */
    private function settings(): DocumentBatchSettings
    {
        return app(DocumentBatchSettings::class);
    }

    /**
     * The audited changes as [previous, value].
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    private static function audited(): array
    {
        return array_values(AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->orderBy('id')->get()
            ->map(fn (AuditEvent $event) => [$event->context['key'] ?? null, $event->context['previous'] ?? null, $event->context['value'] ?? null])->all());
    }

    public function test_without_a_row_the_limit_is_500_and_a_stored_value_out_of_range_reads_as_the_default(): void
    {
        $this->assertSame(500, $this->settings()->limit());
        $this->assertSame(['limit' => 500, 'default' => 500, 'max' => 1000], $this->settings()->overview());

        foreach (['0', '1001', '"300"', '2.5', 'true', 'null'] as $stored) {
            DB::table('settings')->updateOrInsert(['key' => DocumentBatchSettings::LIMIT], ['value' => $stored]);
            $this->assertSame(500, $this->settings()->limit(), "A stored $stored reads as the default.");
        }
        DB::table('settings')->updateOrInsert(['key' => DocumentBatchSettings::LIMIT], ['value' => '1000']);
        $this->assertSame(1000, $this->settings()->limit());
    }

    public function test_a_change_is_stored_only_as_a_difference_from_the_default_and_audited_only_when_it_changes(): void
    {
        $request = Request::create('/');

        $this->settings()->setLimit($request, $this->admin, 120);
        $this->settings()->setLimit($request, $this->admin, 120);
        $this->assertSame(120, $this->settings()->limit());
        $this->assertSame(['120'], DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->pluck('value')->all());
        $this->assertSame($this->admin->id, (int) DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->value('updated_by'));

        $this->settings()->setLimit($request, $this->admin, 500);
        $this->settings()->setLimit($request, $this->admin, 500);
        $this->assertSame(0, DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->count(), 'The default leaves no row.');
        $this->assertSame([[DocumentBatchSettings::LIMIT, 500, 120], [DocumentBatchSettings::LIMIT, 120, 500]], self::audited());
    }

    public function test_values_out_of_range_are_refused_by_the_service(): void
    {
        foreach ([0, -1, 1001] as $limit) {
            try {
                $this->settings()->setLimit(Request::create('/'), $this->admin, $limit);
                $this->fail("The limit $limit was accepted.");
            } catch (InvalidArgumentException) {
            }
        }
        $this->settings()->setLimit(Request::create('/'), $this->admin, 1);
        $this->settings()->setLimit(Request::create('/'), $this->admin, 1000);
        $this->assertSame(1000, $this->settings()->limit());
        $this->assertCount(2, self::audited());
    }

    public function test_the_administrator_reads_and_changes_the_limit_and_every_real_change_is_audited_once(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/document-batches/settings')->assertOk()->assertExactJson(['data' => ['limit' => 500, 'default' => 500, 'max' => 1000]]);
        $this->putJson('/api/admin/document-batches/settings', ['limit' => 10])->assertOk()->assertExactJson(['data' => ['limit' => 10, 'default' => 500, 'max' => 1000]]);
        $this->putJson('/api/admin/document-batches/settings', ['limit' => 10])->assertOk();
        $this->getJson('/api/admin/document-batches/settings')->assertOk()->assertJsonPath('data.limit', 10);

        $this->assertSame([[DocumentBatchSettings::LIMIT, 500, 10]], self::audited());
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->firstOrFail();
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertStringContainsString('document_batches.limit z „500“ na „10“', implode('|', array_column((array) $this->getJson('/api/audit?event=settings.')->json('data'), 'sentence')));

        $this->putJson('/api/admin/document-batches/settings', ['limit' => 500])->assertOk()->assertJsonPath('data.limit', 500);
        $this->assertSame(0, DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->count());
        $this->assertCount(2, self::audited());
    }

    public function test_only_the_administrator_reads_or_changes_the_limit(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/document-batches/settings')->assertForbidden();
        $this->putJson('/api/admin/document-batches/settings', ['limit' => 10])->assertForbidden();

        $this->assertSame([0, 0], [DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->count(), AuditEvent::query()->count()]);
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/admin/document-batches/settings', ['limit' => 10])->assertUnauthorized();
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refusedLimits(): array
    {
        return [
            'missing' => [[]],
            'null' => [['limit' => null]],
            'zero' => [['limit' => 0]],
            'negative' => [['limit' => -5]],
            'over 1 000' => [['limit' => 1001]],
            'a number as text' => [['limit' => '300']],
            'a fraction' => [['limit' => 2.5]],
            'true' => [['limit' => true]],
            'a word' => [['limit' => 'auto']],
            'a list' => [['limit' => [300]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('refusedLimits')]
    public function test_a_limit_out_of_range_is_refused_with_one_explanation_and_changes_nothing(array $body): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/document-batches/settings', $body)->assertUnprocessable()
            ->assertJsonPath('errors.limit.0', 'Zadejte celé číslo od 1 do 1000.');

        $this->assertSame([0, 0], [DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->count(), AuditEvent::query()->count()]);
        $this->assertSame(500, $this->settings()->limit());
    }

    public function test_the_refusal_is_explained_in_english_too(): void
    {
        Sanctum::actingAs($this->admin);
        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');

        $this->putJson('/api/admin/document-batches/settings', ['limit' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.limit.0', 'Enter a whole number from 1 to 1000.');
    }
}
