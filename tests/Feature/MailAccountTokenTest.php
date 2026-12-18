<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailAccounts;
use App\MailImport\MailboxChanged;
use App\MailImport\MailboxException;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Closure;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

class MailAccountTokenTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private User $admin;

    private int $refreshes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        Http::fake([]);
        Http::preventStrayRequests();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Http::assertSentCount($this->refreshes);

        parent::tearDown();
    }

    private function request(): Request
    {
        $request = Request::create('/inbox/import/microsoft', 'POST');
        $request->setUserResolver(fn () => $this->admin);

        return $request;
    }

    private function accounts(): MailAccounts
    {
        return app(MailAccounts::class);
    }

    private static function decrypt(?string $raw): mixed
    {
        return $raw === null ? null : MailAccount::currentEncrypter()->decrypt($raw, false);
    }

    private static function raw(MailAccount $account): ?string
    {
        $raw = DB::table('mail_accounts')->where('id', $account->id)->value('secret');

        return is_string($raw) ? $raw : null;
    }

    private function afterBinding(MailAccount $account, Closure $change): void
    {
        $done = false;
        MailAccount::retrieved(function (MailAccount $loaded) use ($account, $change, &$done): void {
            if (! $done && $loaded->id === $account->id) {
                $done = true;
                $change();
            }
        });
    }

    public function test_a_sign_in_stores_the_token_encrypted_fills_an_empty_address_and_is_audited(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $account = MailAccount::factory()->microsoft()->withoutSecret()->create(['username' => '', 'ms_account' => null, 'ms_connected_at' => null,
            'last_error' => 'reconnect_required', 'last_error_at' => now()->subHour(), 'notice' => 'renumbered']);
        $expected = MailAccounts::signInState($account);
        AuditEvent::query()->delete();

        $stored = $this->accounts()->storeToken($this->request(), $account->id, $expected, 'Refresh-token-A1', 'jan@contoso.test');

        $raw = self::raw($account);
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('Refresh-token-A1', $raw, 'Stored encrypted with APP_KEY.');
        $this->assertSame('Refresh-token-A1', self::decrypt($raw));
        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame('Refresh-token-A1', $fresh->plainSecret());
        $this->assertSame(['jan@contoso.test', 'jan@contoso.test', 2, null, null, null, false], [$fresh->username, $fresh->ms_account, $fresh->epoch, $fresh->last_error, $fresh->last_error_at, $fresh->notice, $fresh->enabled]);
        $this->assertSame(['2026-12-05 10:00:00', '2026-12-05 10:00:00'], [$fresh->ms_connected_at?->toDateTimeString(), $fresh->fetch_requested_at?->toDateTimeString()]);
        $this->assertSame([MailAccount::CONNECTION_CONNECTED, $fresh->id], [$stored->connectionState(), $stored->id]);

        $audit = AuditEvent::query()->sole();
        $this->assertSame([AuditEventType::MailboxConnected->value, 'mailbox', $account->id, $this->admin->id], [$audit->event, $audit->subject_type, $audit->subject_id, $audit->actor_id]);
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => true, 'error' => null], $audit->context);
        foreach (['Refresh-token-A1', $raw, 'jan@contoso.test'] as $private) {
            $this->assertStringNotContainsString($private, AuditEvent::query()->get()->toJson());
        }
    }

    public function test_a_new_sign_in_of_a_shared_mailbox_keeps_its_address_its_epoch_and_its_switch(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create(['username' => 'faktury@contoso.test', 'last_error' => 'ms_access_denied', 'last_error_at' => now()]);

        $this->accounts()->storeToken($this->request(), $account->id, MailAccounts::signInState($account), 'Refresh-token-B1', 'eva@contoso.test');

        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame(['faktury@contoso.test', 'eva@contoso.test', 1, true, null, 'Refresh-token-B1'], [$fresh->username, $fresh->ms_account, $fresh->epoch, $fresh->enabled, $fresh->last_error, $fresh->plainSecret()]);
    }

    public function test_a_sign_in_is_never_stored_on_a_deleted_or_changed_mailbox(): void
    {
        $changes = [
            'deleted' => fn (MailAccount $account) => $this->accounts()->delete($this->request(), $account),
            'another directory' => fn (MailAccount $account) => DB::table('mail_accounts')->where('id', $account->id)->update(['ms_tenant' => 'firma.onmicrosoft.com']),
            'another application' => fn (MailAccount $account) => DB::table('mail_accounts')->where('id', $account->id)->update(['ms_client_id' => '2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e']),
            'another address' => fn (MailAccount $account) => DB::table('mail_accounts')->where('id', $account->id)->update(['username' => 'jina@contoso.test']),
            'a password now' => fn (MailAccount $account) => DB::table('mail_accounts')->where('id', $account->id)->update(['auth' => 'password']),
        ];
        foreach ($changes as $name => $change) {
            $account = MailAccount::factory()->microsoft()->create(['name' => $name]);
            $expected = MailAccounts::signInState($account);
            $change($account);
            $before = self::raw($account);
            AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->delete();

            try {
                $this->accounts()->storeToken($this->request(), $account->id, $expected, 'Refresh-token-C1', 'jan@contoso.test');
                $this->fail("$name: the sign-in is refused.");
            } catch (MailboxChanged $e) {
                $this->assertSame($name === 'deleted', $e->gone, $name);
            }
            $this->assertSame($before, self::raw($account), "$name: nothing was stored.");
            $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->count(), $name);
        }
    }

    public function test_an_empty_token_or_an_unusable_account_name_is_never_stored(): void
    {
        $account = MailAccount::factory()->microsoft()->withoutSecret()->create(['username' => '']);
        $expected = MailAccounts::signInState($account);

        foreach ([['', 'jan@contoso.test'], ['   ', 'jan@contoso.test'], ['Refresh-token-D1', ''], ['Refresh-token-D1', "jan@contoso.test\r\nA1 LOGOUT"], ['Refresh-token-D1', str_repeat('j', 250).'@x.test']] as [$token, $name]) {
            try {
                $this->accounts()->storeToken($this->request(), $account->id, $expected, $token, $name);
                $this->fail('An empty token or an unusable name is refused.');
            } catch (MailboxException $e) {
                $this->assertSame('ms_sign_in_failed', $e->error);
            }
        }
        $this->assertSame([null, ''], [self::raw($account), MailAccount::query()->findOrFail($account->id)->username]);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxConnected->value)->count());
    }

    public function test_a_rotation_writes_the_new_token_encrypted_like_the_cast(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $before = self::raw($account);
        $updated = DB::table('mail_accounts')->where('id', $account->id)->value('updated_at');
        AuditEvent::query()->delete();

        $this->assertTrue(MailAccounts::rotateToken($account, 'Rotated-token-E2'));

        $raw = self::raw($account);
        $this->assertNotNull($raw);
        $this->assertNotSame($before, $raw);
        $this->assertStringNotContainsString('Rotated-token-E2', $raw, 'Never stored readable.');
        $this->assertSame('Rotated-token-E2', self::decrypt($raw));
        $this->assertSame('Rotated-token-E2', MailAccount::query()->findOrFail($account->id)->plainSecret());
        $this->assertSame([$raw, 'Rotated-token-E2'], [$account->getRawOriginal('secret'), $account->plainSecret()], 'The model in memory holds what is stored.');
        $this->assertSame($updated, DB::table('mail_accounts')->where('id', $account->id)->value('updated_at'));
        $this->assertSame(0, AuditEvent::query()->count(), 'A rotation is not audited.');

        $this->assertFalse(MailAccounts::rotateToken($account, ''));
        $this->assertFalse(MailAccounts::rotateToken($account, '  '));
        $this->assertSame($raw, self::raw($account), 'An empty token is never stored.');
    }

    public function test_of_two_concurrent_rotations_only_the_first_one_writes(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $first = MailAccount::query()->findOrFail($account->id);
        $second = MailAccount::query()->findOrFail($account->id);

        $this->assertTrue(MailAccounts::rotateToken($first, 'Rotated-token-F1'));
        $this->assertFalse(MailAccounts::rotateToken($second, 'Rotated-token-F2'), 'The second run read the old token.');
        $this->assertFalse(MailAccounts::dropToken($second));

        $this->assertSame('Rotated-token-F1', MailAccount::query()->findOrFail($account->id)->plainSecret());
        $this->assertSame(MailAccountFactory::REFRESH_TOKEN, $second->plainSecret(), 'The losing run keeps what it read.');
    }

    public function test_a_rotation_or_a_drop_never_touches_a_deleted_mailbox(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $loaded = MailAccount::query()->findOrFail($account->id);
        $this->accounts()->delete($this->request(), MailAccount::query()->findOrFail($account->id));

        $this->assertFalse(MailAccounts::rotateToken($loaded, 'Rotated-token-G1'));
        $this->assertFalse(MailAccounts::dropToken($loaded));
        $this->assertNull(self::raw($account), 'A deleted mailbox never gets a token back.');

        $hidden = MailAccount::factory()->microsoft()->create();
        $kept = self::raw($hidden);
        DB::table('mail_accounts')->where('id', $hidden->id)->update(['deleted_at' => now()]);
        $this->assertFalse(MailAccounts::rotateToken($hidden, 'Rotated-token-G2'));
        $this->assertFalse(MailAccounts::dropToken($hidden));
        $this->assertSame($kept, self::raw($hidden));
    }

    public function test_a_rotation_after_a_new_sign_in_overwrites_nothing(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create();
        $running = MailAccount::query()->findOrFail($account->id);

        $this->accounts()->storeToken($this->request(), $account->id, MailAccounts::signInState($account), 'Refresh-token-H1', 'jan@contoso.test');

        $this->assertFalse(MailAccounts::rotateToken($running, 'Rotated-token-H2'));
        $this->assertFalse(MailAccounts::dropToken($running));
        $this->assertSame('Refresh-token-H1', MailAccount::query()->findOrFail($account->id)->plainSecret(), 'The newer sign-in wins.');
    }

    public function test_a_drop_removes_the_token_it_read_and_the_mailbox_needs_a_new_connection(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create();
        $password = MailAccount::factory()->enabled()->create();

        $this->assertTrue(MailAccounts::dropToken($account));
        $this->assertNull(self::raw($account));
        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame([MailAccount::CONNECTION_RECONNECT, MailAccount::RECONNECT_EXPIRED, true], [$fresh->connectionState(), $fresh->reconnectReason(), $fresh->enabled]);
        $this->assertFalse(MailAccounts::dropToken($account), 'Nothing is left to drop.');
        $this->assertFalse(MailAccounts::rotateToken($account, 'Rotated-token-I1'), 'A dropped token is never brought back by a rotation.');

        $this->assertFalse(MailAccounts::rotateToken($password, 'Rotated-token-I2'));
        $this->assertFalse(MailAccounts::dropToken($password));
        $this->assertSame(MailAccountFactory::SECRET, MailAccount::query()->findOrFail($password->id)->plainSecret(), 'The writers of the token never touch a password.');
    }

    public function test_saving_the_form_after_a_rotation_or_a_drop_answers_200_and_keeps_what_the_run_wrote(): void
    {
        $account = MailAccount::factory()->microsoft()->enabled()->create();
        $this->afterBinding($account, function () use ($account): void {
            MailAccounts::rotateToken(MailAccount::query()->findOrFail($account->id), 'Rotated-token-J1');
        });

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury M365', 'after_action' => 'seen'])->assertOk()->assertJsonPath('data.name', 'Faktury M365');
        $this->assertSame('Rotated-token-J1', MailAccount::query()->findOrFail($account->id)->plainSecret());

        $other = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'Druhá']);
        $this->afterBinding($other, function () use ($other): void {
            MailAccounts::dropToken(MailAccount::query()->findOrFail($other->id));
        });
        $this->putJson("/api/admin/mail-accounts/{$other->id}", ['name' => 'Druhá M365'])->assertOk()->assertJsonPath('data.connection', 'reconnect_required');
        $this->assertNull(self::raw($other), 'The save never brings the dropped token back.');
    }

    public function test_switching_on_is_refused_when_a_run_dropped_the_token_during_the_test(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['token_type' => 'Bearer', 'access_token' => 'Access-token-M33-K2', 'expires_in' => 3600])]);
        $this->refreshes = 1;
        $server = $this->fakeMailbox();
        $server->duringConnect = function () use ($account): void {
            MailAccounts::dropToken(MailAccount::query()->findOrFail($account->id));
        };

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'reconnect_required')->assertJsonValidationErrors(['enabled']);
        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame([false, null], [$fresh->enabled, self::raw($fresh)], 'A mailbox without a token is never switched on.');
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->count());
    }

    public function test_a_new_sign_in_during_a_save_answers_409(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        $this->afterBinding($account, function () use ($account): void {
            $this->accounts()->storeToken($this->request(), $account->id, MailAccounts::signInState($account), 'Refresh-token-K1', 'eva@contoso.test');
        });

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury M365'])->assertStatus(409)->assertJsonPath('error.code', 'mailbox_changed');
        $fresh = MailAccount::query()->findOrFail($account->id);
        $this->assertSame([$account->name, 'Refresh-token-K1', 'eva@contoso.test'], [$fresh->name, $fresh->plainSecret(), $fresh->ms_account]);
    }

    public function test_a_failed_sign_in_is_audited_with_its_code_only(): void
    {
        $account = MailAccount::factory()->microsoft()->create();
        AuditEvent::query()->delete();

        $this->accounts()->recordConnectFailure($this->request(), $account, 'ms_consent_required');
        $this->accounts()->recordConnectFailure($this->request(), $account, 'AADSTS65001 jan@contoso.test');
        $this->accounts()->recordConnectFailure($this->request(), null, 'ms_state_invalid');

        $events = AuditEvent::query()->orderBy('id')->get();
        $this->assertSame(array_fill(0, 3, AuditEventType::MailboxConnected->value), $events->pluck('event')->all());
        $this->assertSame([
            ['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_consent_required'],
            ['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_sign_in_failed'],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'ms_state_invalid'],
        ], $events->pluck('context')->all());
        $this->assertSame([$account->id, $account->id, 0], $events->pluck('subject_id')->all());
        $this->assertStringNotContainsString('AADSTS', $events->toJson(), 'Never a text of Microsoft.');
    }

    public function test_the_token_reaches_no_log_answer_page_or_audit(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $account = MailAccount::factory()->microsoft()->withoutSecret()->create(['username' => '']);

        $this->accounts()->storeToken($this->request(), $account->id, MailAccounts::signInState($account), 'Refresh-token-L1', 'jan@contoso.test');
        $stored = self::raw($account);
        MailAccounts::rotateToken(MailAccount::query()->findOrFail($account->id), 'Rotated-token-L2');
        $rotated = self::raw($account);
        $answers = [
            $this->getJson('/api/admin/mail-accounts')->assertOk()->getContent(),
            $this->getJson("/api/admin/mail-accounts/{$account->id}")->assertOk()->getContent(),
            $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury L'])->assertOk()->getContent(),
            $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk()->getContent(),
            json_encode(MailAccount::query()->findOrFail($account->id)->toArray()),
            print_r(MailAccount::query()->findOrFail($account->id), true),
        ];
        MailAccounts::dropToken(MailAccount::query()->findOrFail($account->id));

        foreach (['Refresh-token-L1', 'Rotated-token-L2', (string) $stored, (string) $rotated] as $secret) {
            foreach (array_slice($answers, 0, 5) as $answer) {
                $this->assertStringNotContainsString($secret, (string) $answer);
            }
            $this->assertStringNotContainsString($secret, implode("\n", $logged));
            $this->assertStringNotContainsString($secret, AuditEvent::query()->get()->toJson());
        }
        foreach (['Refresh-token-L1', 'Rotated-token-L2'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $answers[5], 'A dump of the model shows only the encrypted text.');
        }
    }
}
