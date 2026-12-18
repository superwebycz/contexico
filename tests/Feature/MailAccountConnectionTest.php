<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\MailImport\MailAccounts;
use App\MailImport\MailboxChanged;
use App\MailImport\MailboxConnectionCheck;
use App\MailImport\MailboxErrors;
use App\MailImport\MailboxException;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use App\Webhooks\AddressGuard;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

/**
 * Milestone 30, part A (T10, T13, refinements 1, 4 and 5, H6): Test connection answers at once with the folders or an
 * own code, never the text of a server; it works for unsaved form data and for a stored mailbox while the target stays;
 * every test is audited with the class of the address only; one administrator runs one test at a time. A mailbox is
 * switched on only after a successful test with the target it will use. The section of mailboxes never shares the
 * limit of the folder scan.
 */
class MailAccountConnectionTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    /**
     * The data of the form of a new mailbox.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function form(array $changes = []): array
    {
        return [...['host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => MailAccountFactory::SECRET], ...$changes];
    }

    public function test_a_test_of_unsaved_data_lists_the_folders_saves_nothing_and_is_audited(): void
    {
        $server = $this->fakeMailbox();
        $server->folders = ['INBOX', 'Archiv', 'Doklady/Přijaté'];
        $server->statuses['Archiv'] = ['uidvalidity' => 7, 'uidnext' => 1];
        $before = microtime(true);

        $this->postJson('/api/admin/mail-accounts/test', self::form(['folder' => 'Archiv', 'private_network' => true]))->assertOk()
            ->assertExactJson(['data' => ['ok' => true, 'folders' => ['INBOX', 'Archiv', 'Doklady/Přijaté']]]);

        $this->assertSame(['connect', 'folders', 'status', 'close'], $server->methods());
        [$host, $port, $encryption, $allowPrivate, $connectTimeout, $deadline] = $server->calls[0]['arguments'];
        $this->assertSame(['imap.example.test', 993, 'ssl', true, 10], [$host, $port, $encryption, $allowPrivate, $connectTimeout]);
        $this->assertIsFloat($deadline);
        $this->assertGreaterThanOrEqual($before + 20, $deadline);
        $this->assertLessThanOrEqual(microtime(true) + 20, $deadline, 'The absolute deadline is test_total_seconds from the start.');
        $this->assertSame(['Archiv'], $server->calls[2]['arguments']);
        $this->assertSame(['faktury@example.test', MailAccountFactory::SECRET], [$server->target?->username, $server->target?->secret()]);
        $this->assertSame(0, MailAccount::query()->count());

        $audit = AuditEvent::query()->sole();
        $this->assertSame([AuditEventType::MailboxTested->value, 'mailbox', 0, $this->admin->id], [$audit->event, $audit->subject_type, $audit->subject_id, $audit->actor_id]);
        $this->assertSame(['mailbox_id' => null, 'ok' => true, 'error' => null, 'address_class' => 'public'], $audit->context);
    }

    public function test_the_list_of_folders_is_capped(): void
    {
        config(['contexico.mail.folders_max' => 2]);
        $server = $this->fakeMailbox();
        $server->folders = ['INBOX', 'A', 'B', 'C'];

        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()->assertJsonPath('data.folders', ['INBOX', 'A']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function failures(): array
    {
        return [
            'the server cannot be reached' => ['connect', 'connect_failed', 'public'],
            'the certificate does not match' => ['connect', 'tls_failed', 'public'],
            'the password is wrong' => ['connect', 'login_failed', 'public'],
            'the server is too slow' => ['connect', 'timeout', 'public'],
            'a local address without the option' => ['connect', 'blocked_address', 'private'],
            'this computer without the option' => ['connect', 'blocked_address', 'loopback'],
            'plain text to a remote address' => ['connect', 'insecure_remote', 'public'],
            'a broken answer to the list of folders' => ['folders', 'server_error', 'public'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_answers_200_with_an_own_code_and_its_text_and_is_audited(string $method, string $code, string $class): void
    {
        $server = $this->fakeMailbox();
        $server->errors[$method] = $code;
        $server->addressClass = $class;

        $response = $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()
            ->assertExactJson(['data' => ['ok' => false, 'error' => $code, 'message' => MailboxErrors::message($code, $class)]]);
        $this->assertContains('close', $server->methods(), 'The connection is always closed.');
        if ($code === 'blocked_address') {
            $this->assertStringContainsString('Server je v místní síti nebo na tomto počítači', (string) $response->json('data.message'));
        }
        $this->assertSame(['mailbox_id' => null, 'ok' => false, 'error' => $code, 'address_class' => $class], AuditEvent::query()->sole()->context);
    }

    public function test_a_refused_login_with_a_password_outside_ascii_gets_the_hint_and_the_password_goes_nowhere(): void
    {
        $server = $this->fakeMailbox();
        $server->errors['connect'] = 'login_failed';
        $hint = __('dms.inbox.import.mailboxes.hints.non_ascii_secret');
        $this->assertSame('Heslo obsahuje znaky s diakritikou, které některé servery nepřijmou. Použijte heslo aplikace nebo heslo bez diakritiky.', $hint);

        $answer = $this->postJson('/api/admin/mail-accounts/test', self::form(['secret' => 'Heslo-čšř']))->assertOk()
            ->assertExactJson(['data' => ['ok' => false, 'error' => 'login_failed', 'message' => __('dms.inbox.import.mailboxes.errors.login_failed'), 'hint' => 'non_ascii_secret', 'hint_message' => $hint]]);
        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()
            ->assertExactJson(['data' => ['ok' => false, 'error' => 'login_failed', 'message' => __('dms.inbox.import.mailboxes.errors.login_failed')]]);
        $this->assertSame(['mailbox_id' => null, 'ok' => false, 'error' => 'login_failed', 'address_class' => 'public'], AuditEvent::query()->latest('id')->firstOrFail()->context, 'The audit stays without the hint.');

        foreach (['connect_failed', 'tls_failed', 'timeout', 'blocked_address', 'server_error'] as $code) {
            $server->errors['connect'] = $code;
            $this->postJson('/api/admin/mail-accounts/test', self::form(['secret' => 'Heslo-čšř']))->assertOk()->assertJsonPath('data.error', $code)->assertJsonMissingPath('data.hint');
        }
        unset($server->errors['connect']);
        $this->postJson('/api/admin/mail-accounts/test', self::form(['secret' => 'Heslo-čšř', 'folder' => 'Doklady']))->assertOk()->assertJsonPath('data.error', 'folder_missing')->assertJsonMissingPath('data.hint');

        $stored = MailAccount::factory()->create(['secret' => 'Heslo-čšř']);
        $plain = MailAccount::factory()->create(['name' => 'Bez diakritiky']);
        $server->errors['connect'] = 'login_failed';
        $answers = [(string) $answer->getContent()];
        $answers[] = (string) $this->postJson('/api/admin/mail-accounts/test', ['id' => $stored->id])->assertOk()->assertJsonPath('data.hint', 'non_ascii_secret')->getContent();
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $stored->id, 'secret' => 'Jine-heslo-2'])->assertOk()->assertJsonMissingPath('data.hint');
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $plain->id])->assertOk()->assertJsonMissingPath('data.hint');
        $answers[] = (string) $this->postJson('/api/admin/mail-accounts/test', ['id' => $plain->id, 'secret' => 'Jiné-heslo'])->assertOk()->assertJsonPath('data.hint', 'non_ascii_secret')->getContent();

        $answers[] = (string) $this->putJson("/api/admin/mail-accounts/{$stored->id}", ['enabled' => true])->assertUnprocessable()
            ->assertJsonPath('error.code', 'login_failed')->assertJsonPath('error.hint', 'non_ascii_secret')->assertJsonPath('error.hint_message', $hint)->getContent();
        $this->putJson("/api/admin/mail-accounts/{$plain->id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'login_failed')->assertJsonMissingPath('error.hint');
        $server->errors['connect'] = 'timeout';
        $this->putJson("/api/admin/mail-accounts/{$stored->id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'timeout')->assertJsonMissingPath('error.hint');

        foreach ($answers as $content) {
            foreach (['Heslo-čšř', 'Jiné-heslo', json_encode('Heslo-čšř'), json_encode('Jiné-heslo'), 'čšř'] as $secret) {
                $this->assertStringNotContainsString(trim((string) $secret, '"'), $content, 'Only yes or no about the password leaves the model.');
            }
        }
    }

    public function test_an_address_that_is_never_allowed_does_not_mention_the_option(): void
    {
        $server = $this->fakeMailbox();
        $server->errors['connect'] = 'blocked_address';
        $server->addressClass = 'public';

        $message = (string) $this->postJson('/api/admin/mail-accounts/test', self::form(['host' => '169.254.169.254', 'private_network' => true]))->assertOk()->json('data.message');
        $this->assertSame(__('dms.inbox.import.mailboxes.errors.blocked_address'), $message);
    }

    public function test_a_missing_watched_folder_still_lists_the_folders_to_choose_from(): void
    {
        $server = $this->fakeMailbox();
        $server->folders = ['INBOX', 'Faktury'];

        $this->postJson('/api/admin/mail-accounts/test', self::form(['folder' => 'Doklady']))->assertOk()
            ->assertExactJson(['data' => ['ok' => false, 'error' => 'folder_missing', 'message' => __('dms.inbox.import.mailboxes.errors.folder_missing'), 'folders' => ['INBOX', 'Faktury']]]);
    }

    public function test_an_unexpected_failure_is_server_error_without_its_text_and_only_its_class_is_logged(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $server = $this->fakeMailbox();
        $server->crashes['connect'] = new RuntimeException('NO [AUTHENTICATIONFAILED] imap.example.test 93.184.216.34 '.MailAccountFactory::SECRET);

        $response = $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()->assertJsonPath('data.error', 'server_error');

        foreach ([MailAccountFactory::SECRET, 'AUTHENTICATIONFAILED', '93.184.216.34', 'imap.example.test'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) $response->getContent());
            $this->assertStringNotContainsString($leak, implode("\n", $logged));
            $this->assertStringNotContainsString($leak, AuditEvent::query()->get()->toJson());
        }
        $this->assertStringContainsString('RuntimeException', implode("\n", $logged));
    }

    public function test_a_stored_mailbox_is_tested_with_its_secret_only_while_the_target_stays(): void
    {
        $account = MailAccount::factory()->create(['folder' => 'INBOX', 'private_network' => true]);
        $server = $this->fakeMailbox();

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()->assertJsonPath('data.ok', true);
        $this->assertSame(['imap.example.test', 993, 'ssl', true], array_slice($server->calls[0]['arguments'], 0, 4));
        $this->assertSame(MailAccountFactory::SECRET, $server->target?->secret());
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => true, 'error' => null, 'address_class' => 'public'], AuditEvent::query()->sole()->context);
        $this->assertSame($account->id, AuditEvent::query()->sole()->subject_id);

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, 'private_network' => false, 'folder' => 'Archiv'])->assertOk()->assertJsonPath('data.error', 'folder_missing');
        $this->assertSame(MailAccountFactory::SECRET, $server->target->secret(), 'The option and the folder are not the target.');

        $calls = count($server->calls);
        foreach (['host' => 'jinde.example.test', 'port' => 1993, 'encryption' => 'starttls', 'username' => 'jiny@example.test'] as $field => $value) {
            $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, $field => $value])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        }
        $this->assertCount($calls, $server->calls, 'The stored password never goes to another server.');

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, 'host' => 'jinde.example.test', 'secret' => 'Jine-heslo-2'])->assertOk();
        $this->assertSame(['jinde.example.test', 'Jine-heslo-2'], [$server->target->host, $server->target->secret()]);
        $this->assertSame(MailAccountFactory::SECRET, $account->refresh()->plainSecret(), 'A test saves nothing.');
    }

    public function test_a_test_refuses_invalid_data_and_deleted_mailboxes_before_connecting(): void
    {
        $deleted = MailAccount::factory()->create();
        $deleted->delete();

        $this->postJson('/api/admin/mail-accounts/test', self::form(['secret' => null]))->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->postJson('/api/admin/mail-accounts/test', self::form(['folder' => "INBOX\r\nA1 LOGOUT"]))->assertUnprocessable()->assertJsonPath('error.code', 'invalid_folder');
        $this->postJson('/api/admin/mail-accounts/test', self::form(['processed_folder' => 'INBOX']))->assertUnprocessable()->assertJsonPath('error.code', 'invalid_folder');
        $this->postJson('/api/admin/mail-accounts/test', self::form(['encryption' => 'none']))->assertUnprocessable()->assertJsonPath('error.code', 'insecure_remote');
        $this->postJson('/api/admin/mail-accounts/test', self::form(['host' => 'imaps://imap.example.test']))->assertUnprocessable()->assertJsonValidationErrors(['host']);
        $this->postJson('/api/admin/mail-accounts/test', self::form(['username' => "a\nb"]))->assertUnprocessable()->assertJsonValidationErrors(['username']);
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $deleted->id])->assertUnprocessable()->assertJsonValidationErrors(['id']);
        $this->postJson('/api/admin/mail-accounts/test', ['host' => 'imap.example.test'])->assertUnprocessable()->assertJsonValidationErrors(['encryption', 'username']);
        $this->assertSame(0, AuditEvent::query()->count(), 'Nothing connected, nothing to audit.');
    }

    public function test_one_administrator_runs_one_test_at_a_time(): void
    {
        $server = $this->fakeMailbox();
        $running = Cache::lock(MailboxConnectionCheck::LOCK.$this->admin->id, 20);
        $this->assertTrue($running->get());

        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertStatus(429)->assertJsonPath('error.code', 'test_running')
            ->assertJsonPath('error.message', __('dms.inbox.import.mailboxes.test_running'));
        $account = MailAccount::factory()->create();
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertStatus(429)->assertJsonPath('error.code', 'test_running');
        $this->assertSame([], $server->calls);
        $this->assertFalse($account->fresh()?->enabled);

        $other = User::factory()->admin()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()->assertJsonPath('data.ok', true);

        $running->release();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk()->assertJsonPath('data.ok', true);
        $this->assertTrue(Cache::lock(MailboxConnectionCheck::LOCK.$this->admin->id, 20)->get(), 'The lock is released after the test.');
    }

    public function test_a_mailbox_is_switched_on_only_after_a_successful_test(): void
    {
        $account = MailAccount::factory()->create();
        $server = $this->fakeMailbox();
        $server->errors['connect'] = 'login_failed';
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertUnprocessable()
            ->assertJsonPath('error.code', 'login_failed')->assertJsonPath('error.message', __('dms.inbox.import.mailboxes.errors.login_failed'))
            ->assertJsonValidationErrors(['enabled']);
        $this->assertFalse($account->fresh()?->enabled);
        $this->assertSame([AuditEventType::MailboxTested->value], AuditEvent::query()->pluck('event')->all());
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => false, 'error' => 'login_failed', 'address_class' => 'public'], AuditEvent::query()->sole()->context);

        unset($server->errors['connect']);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertSame(MailAccountFactory::SECRET, $server->target?->secret());
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['enabled'], 'secret' => null], AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->sole()->context);

        $calls = count($server->calls);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Přejmenovaná', 'after_action' => 'seen'])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertCount($calls, $server->calls, 'A change of the name or the action needs no test.');

        $server->statuses = ['INBOX' => ['uidvalidity' => 1, 'uidnext' => 1]];
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['folder' => 'Faktury'])->assertUnprocessable()->assertJsonPath('error.code', 'folder_missing');
        $this->assertSame('INBOX', $account->refresh()->folder, 'A switched-on mailbox gets a new folder only after a test.');

        $server->errors['connect'] = 'login_failed';
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['secret' => 'Spatne-heslo'])->assertUnprocessable()->assertJsonPath('error.code', 'login_failed');
        $this->assertSame(MailAccountFactory::SECRET, $account->refresh()->plainSecret(), 'A wrong new password of a switched-on mailbox is not saved.');

        $calls = count($server->calls);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertCount($calls, $server->calls, 'Switching off needs no test.');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => 'true'])->assertUnprocessable()->assertJsonValidationErrors(['enabled']);
    }

    public function test_switching_on_with_a_new_target_tests_the_new_target_with_the_new_secret(): void
    {
        $account = MailAccount::factory()->create();
        $server = $this->fakeMailbox();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true, 'host' => 'jinde.example.test'])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->assertSame([], $server->calls);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true, 'host' => 'jinde.example.test', 'port' => 1993, 'secret' => 'Nove-heslo-1'])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertSame(['jinde.example.test', 1993, 'Nove-heslo-1'], [$server->target?->host, $server->target?->port, $server->target?->secret()]);
        $this->assertSame('Nove-heslo-1', $account->refresh()->plainSecret());
    }

    public function test_a_mailbox_deleted_during_the_test_of_switching_on_stays_deleted_without_its_secret(): void
    {
        $account = MailAccount::factory()->create();
        $server = $this->fakeMailbox();
        $server->duringConnect = function () use ($account): void {
            app(MailAccounts::class)->delete(request(), MailAccount::query()->findOrFail($account->id));
        };
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true, 'secret' => 'Nove-heslo-9'])->assertNotFound()
            ->assertExactJson(['message' => __('dms.inbox.import.mailboxes.mailbox_gone'), 'error' => ['code' => 'mailbox_gone', 'message' => __('dms.inbox.import.mailboxes.mailbox_gone')]]);

        $deleted = MailAccount::withTrashed()->findOrFail($account->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertFalse($deleted->enabled);
        $this->assertNull($deleted->getRawOriginal('secret'), 'The secret removed by the deletion never comes back.');
        $this->assertSame([AuditEventType::MailboxDeleted->value, AuditEventType::MailboxTested->value], AuditEvent::query()->orderBy('id')->pluck('event')->all(), 'No change follows the deletion.');

        $other = MailAccount::factory()->create(['name' => 'Druhá']);
        $stale = MailAccount::query()->findOrFail($other->id);
        $this->deleteJson("/api/admin/mail-accounts/{$other->id}")->assertNoContent();
        try {
            app(MailAccounts::class)->delete(request(), $stale);
            $this->fail('A second deletion of the same mailbox is refused.');
        } catch (MailboxChanged $e) {
            $this->assertTrue($e->gone);
        }
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::MailboxDeleted->value)->where('subject_id', $other->id)->count());
    }

    public function test_a_mailbox_changed_by_another_administrator_during_the_test_is_never_switched_on_untested(): void
    {
        $changes = [
            'Server a heslo' => function (MailAccount $other): void {
                $other->forceFill(['host' => 'evil.example.test']);
                $other->secret = 'Cizi-heslo-1';
            },
            'Jen heslo' => function (MailAccount $other): void {
                $other->secret = 'Cizi-heslo-2';
            },
            'Složka' => fn (MailAccount $other) => $other->forceFill(['folder' => 'Faktury']),
            'Místní síť' => fn (MailAccount $other) => $other->forceFill(['private_network' => true]),
        ];
        $server = $this->fakeMailbox();
        foreach ($changes as $name => $change) {
            $account = MailAccount::factory()->create(['name' => $name]);
            $server->duringConnect = function () use ($account, $change): void {
                $other = MailAccount::query()->findOrFail($account->id);
                $change($other);
                $other->save();
            };

            $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertStatus(409)
                ->assertExactJson(['message' => __('dms.inbox.import.mailboxes.mailbox_changed'), 'error' => ['code' => 'mailbox_changed', 'message' => __('dms.inbox.import.mailboxes.mailbox_changed')]]);
            $this->assertFalse($account->fresh()?->enabled, "$name: a test of the old settings never switches on the new ones.");
            $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::MailboxUpdated->value)->where('subject_id', $account->id)->count(), $name);
        }

        $server->duringConnect = null;
        $first = MailAccount::query()->where('name', 'Server a heslo')->firstOrFail();
        $this->assertSame(['evil.example.test', 'Cizi-heslo-1'], [$first->host, $first->plainSecret()], 'The change of the other administrator stays.');
        $this->putJson("/api/admin/mail-accounts/{$first->id}", ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertSame(['evil.example.test', 'Cizi-heslo-1'], [$server->target?->host, $server->target?->secret()], 'Switching on again tests the current target.');
    }

    public function test_every_code_and_hint_has_a_text_in_both_languages(): void
    {
        $this->assertSame([], array_diff(MailboxException::CODES, MailboxErrors::CODES), 'The adapter throws only codes an answer can carry.');
        $this->assertSame([], array_diff(['reconnect_required', 'ms_access_denied', 'ms_sign_in_failed', 'ms_consent_required', 'ms_redirect_mismatch', 'ms_app_not_found', 'ms_wrong_platform'], MailboxException::CODES), 'The adapter, the run and the sign-in with Microsoft 365 throw the codes of milestone 33.');
        $this->assertSame([], array_intersect(['ms_cancelled', 'ms_state_invalid', 'session_expired'], MailboxException::CODES), 'The codes of the return page are never thrown by a connection.');
        $this->assertSame([], array_diff(['ms_cancelled', 'ms_state_invalid', 'session_expired'], MailboxErrors::CODES));
        $this->assertSame([], array_filter(MailboxErrors::CODES, fn (string $code): bool => strlen($code) > 32), 'Every code fits last_error varchar(32).');
        $keys = [
            ...array_map(fn (string $code): string => 'errors.'.$code, [...MailboxErrors::CODES, 'blocked_private']),
            'hints.'.MailboxErrors::HINT_NON_ASCII_SECRET, 'mailbox_changed', 'mailbox_gone', 'test_running',
        ];
        foreach (['cs', 'en'] as $locale) {
            foreach ($keys as $key) {
                $this->assertTrue(Lang::has('dms.inbox.import.mailboxes.'.$key, $locale, false), "$locale: $key");
            }
            app()->setLocale($locale);
            foreach (MailboxErrors::CODES as $code) {
                $this->assertNotSame($code, MailboxErrors::message($code), "$locale: $code never shows as the bare code.");
            }
        }
    }

    public function test_a_mailbox_of_microsoft_365_gets_texts_that_never_ask_for_a_password(): void
    {
        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);
            $password = $locale === 'cs' ? 'heslo' : 'password';
            foreach (['connect_failed', 'timeout', 'login_failed', 'secret_required', 'secret_unreadable', 'server_error'] as $code) {
                $this->assertTrue(Lang::has('dms.inbox.import.mailboxes.errors_microsoft.'.$code, $locale, false), "$locale: $code");
                $this->assertNotSame(MailboxErrors::message($code), MailboxErrors::message($code, null, MailAccount::AUTH_MICROSOFT), "$locale: $code has its own text for Microsoft 365.");
            }
            foreach ([...MailboxErrors::CODES, 'blocked_address'] as $code) {
                $this->assertStringNotContainsStringIgnoringCase($password, MailboxErrors::message($code, null, MailAccount::AUTH_MICROSOFT), "$locale: $code never asks a mailbox of Microsoft 365 for a password.");
                $this->assertSame(MailboxErrors::message($code), MailboxErrors::message($code, null, MailAccount::AUTH_PASSWORD), "$locale: $code reads as before for a password.");
            }
            $option = (string) __('dms.inbox.import.mailboxes.fields.private_network');
            foreach ([AddressGuard::CLASS_PRIVATE, AddressGuard::CLASS_LOOPBACK] as $class) {
                $this->assertSame(__('dms.inbox.import.mailboxes.errors.blocked_private'), MailboxErrors::message('blocked_address', $class));
                $this->assertStringContainsString($option, MailboxErrors::message('blocked_address', $class, MailAccount::AUTH_PASSWORD), "$locale: a mailbox with a password has the option.");
                $this->assertSame(__('dms.inbox.import.mailboxes.errors_microsoft.blocked_private'), MailboxErrors::message('blocked_address', $class, MailAccount::AUTH_MICROSOFT));
                $this->assertStringNotContainsString($option, MailboxErrors::message('blocked_address', $class, MailAccount::AUTH_MICROSOFT), "$locale: a mailbox of Microsoft 365 has no option of the local network.");
            }
            $this->assertSame(__('dms.inbox.import.mailboxes.errors.blocked_address'), MailboxErrors::message('blocked_address', AddressGuard::CLASS_PUBLIC, MailAccount::AUTH_MICROSOFT));
        }
        $this->assertSame([], array_values(array_diff(array_keys((array) __('dms.inbox.import.mailboxes.errors_microsoft', [], 'cs')), [...MailboxErrors::CODES, 'blocked_private'])), 'Only known codes get a text for Microsoft 365.');
    }

    public function test_the_section_of_mailboxes_never_shares_the_limit_of_the_folder_scan(): void
    {
        config(['contexico.inbox.admin_per_minute' => 30]);
        $this->fakeMailbox();

        for ($i = 1; $i <= 30; $i++) {
            $this->getJson('/api/admin/inbox/status')->assertOk();
        }
        $this->getJson('/api/admin/inbox/status')->assertStatus(429);
        $this->getJson('/api/admin/mail-accounts')->assertOk();
        $this->postJson('/api/admin/mail-accounts', [...self::form(), 'name' => 'Faktury'])->assertCreated();
        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertOk();
    }
}
