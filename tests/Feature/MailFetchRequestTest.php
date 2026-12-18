<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailFetcher;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use App\System\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

/**
 * Milestone 30, part B (T10, T13, refinement 5, H6): Fetch now is only a stamp on the switched-on mailbox with its
 * audit, never a job of the queue; the next run of the scheduler takes the mailbox because it was asked after its last
 * run, and the page sees the run in the list. A switched-off or deleted mailbox is not stamped, the route never shares
 * the limit of the folder scan, and the list tells whether the scheduler runs.
 */
class MailFetchRequestTest extends TestCase
{
    use BuildsMailFetch, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        Sanctum::actingAs($this->admin);
    }

    public function test_fetch_now_is_only_a_stamp_with_its_audit_and_the_next_run_takes_the_mailbox(): void
    {
        Queue::fake();
        $this->travelTo('2026-11-26 10:00:00');
        $account = $this->mailbox(['name' => 'Faktury', 'last_run_at' => Carbon::now()->subMinute()]);
        $this->assertNotContains($account->id, MailFetcher::due()->modelKeys(), 'Fetched a minute ago: not due on its own.');

        $this->postJson("/api/admin/mail-accounts/{$account->id}/fetch")->assertStatus(202)
            ->assertJsonPath('data.id', $account->id)->assertJsonPath('data.fetch_requested_at', '2026-11-26T10:00:00.000000Z')
            ->assertJsonPath('data.last_run_at', '2026-11-26T09:59:00.000000Z')->assertJsonMissingPath('data.secret');

        Queue::assertNothingPushed();
        $this->assertSame([], $this->server->calls, 'Nothing connects in the request (refinement 5).');
        $event = AuditEvent::query()->sole();
        $this->assertSame([AuditEventType::MailboxFetchRequested->value, 'mailbox', $account->id, $this->admin->id, ['mailbox_id' => $account->id]], [$event->event, $event->subject_type, $event->subject_id, $event->actor_id, $event->context]);
        $this->assertSame('Správce – žádost o stažení e-mailové schránky „Faktury“', $this->getJson('/api/audit?event=mailbox.fetch_requested')->assertOk()->json('data.0.sentence'));
        $this->assertSame([$account->id], MailFetcher::due()->modelKeys(), 'Asked after its last run: due at the next run of the scheduler.');

        $this->travel(20)->seconds();
        $this->assertSame('ok', $this->fetchMail()['result']);

        $listed = $this->getJson('/api/admin/mail-accounts')->assertOk()->json('data.0');
        $this->assertSame(['2026-11-26T10:00:00.000000Z', '2026-11-26T10:00:20.000000Z'], [$listed['fetch_requested_at'], $listed['last_run_at']], 'The page sees a run after the request and stops waiting.');
        $this->assertSame([], MailFetcher::due()->modelKeys());

        $this->postJson("/api/admin/mail-accounts/{$account->id}/fetch")->assertStatus(202)->assertJsonPath('data.fetch_requested_at', '2026-11-26T10:00:20.000000Z');
        $this->assertSame([], MailFetcher::due()->modelKeys(), 'A request in the same second as the start of a run is served by that run.');
    }

    public function test_a_switched_off_or_deleted_mailbox_is_not_stamped(): void
    {
        $off = $this->mailbox(['enabled' => false]);
        $this->postJson("/api/admin/mail-accounts/{$off->id}/fetch")->assertStatus(409)
            ->assertJsonPath('error.code', 'mailbox_disabled')->assertJsonPath('error.message', 'Vypnutá schránka se nestahuje. Nejdřív ji zapněte.');
        $this->assertNull($off->refresh()->fetch_requested_at);

        $deleted = $this->mailbox();
        $deleted->delete();
        $this->postJson("/api/admin/mail-accounts/{$deleted->id}/fetch")->assertNotFound();

        $racing = $this->mailbox();
        $done = false;
        MailAccount::retrieved(function (MailAccount $loaded) use ($racing, &$done): void {
            if (! $done && $loaded->id === $racing->id) {
                $done = true;
                MailAccount::query()->whereKey($racing->id)->delete();
            }
        });
        $this->postJson("/api/admin/mail-accounts/{$racing->id}/fetch")->assertNotFound()->assertJsonPath('error.code', 'mailbox_gone');
        $this->assertNull(MailAccount::withTrashed()->findOrFail($racing->id)->fetch_requested_at);

        $this->postJson('/api/admin/mail-accounts/999999/fetch')->assertNotFound();
        $this->assertSame(0, AuditEvent::query()->count(), 'Only a stamped request is audited.');
    }

    public function test_fetch_now_passes_after_the_limit_of_the_folder_scan_is_used_up(): void
    {
        config(['contexico.inbox.admin_per_minute' => 30]);
        $account = $this->mailbox();

        for ($i = 1; $i <= 30; $i++) {
            $this->getJson('/api/admin/inbox/status')->assertOk();
        }
        $this->getJson('/api/admin/inbox/status')->assertStatus(429);

        $this->postJson("/api/admin/mail-accounts/{$account->id}/fetch")->assertStatus(202);
        $this->getJson('/api/admin/mail-accounts')->assertOk();
    }

    public function test_the_list_tells_whether_the_scheduler_runs(): void
    {
        $this->mailbox();

        $this->getJson('/api/admin/mail-accounts')->assertOk()->assertJsonPath('meta.scheduler', 'error');
        app(Heartbeat::class)->stamp(Heartbeat::SCHEDULE);
        $this->getJson('/api/admin/mail-accounts')->assertOk()->assertJsonPath('meta.scheduler', 'ok');
        $this->travel(5)->minutes();
        $this->getJson('/api/admin/mail-accounts')->assertOk()->assertJsonPath('meta.scheduler', 'warning');
    }
}
