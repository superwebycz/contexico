<?php

namespace Tests\Feature;

use App\Audit\AuditFeed;
use App\Audit\AuditPresenter;
use App\Enums\AuditEventType;
use App\MailImport\MailAccounts;
use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

/**
 * Milestone 30, part A (T13): the audit of mailboxes carries only the id of the mailbox, the names of changed fields,
 * codes and the class of an address, never the server, the user name or the secret. Its sentences name the mailbox in
 * Czech and in English, also after the mailbox is deleted, and only administrators see the category mailbox.
 */
class MailAccountAuditTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    public function test_sentences_name_the_mailbox_in_both_languages_even_after_it_is_deleted_and_carry_no_server_or_user_name(): void
    {
        config(['contexico.users.secrets_per_minute' => 1000]);
        $admin = User::factory()->admin()->create(['name' => 'Správce']);
        Sanctum::actingAs($admin);
        $server = $this->fakeMailbox();
        $server->addressClass = 'private';

        $id = (int) $this->postJson('/api/admin/mail-accounts', ['name' => 'Faktury', 'host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => MailAccountFactory::SECRET])->json('data.id');
        $this->putJson("/api/admin/mail-accounts/$id", ['enabled' => true, 'private_network' => true])->assertOk();
        $server->errors['connect'] = 'login_failed';
        $this->postJson('/api/admin/mail-accounts/test', ['host' => 'mail.firma.test', 'encryption' => 'ssl', 'username' => 'jiny@example.test', 'secret' => 'Jine-heslo'])->assertOk();
        $this->deleteJson("/api/admin/mail-accounts/$id")->assertNoContent();

        $events = AuditEvent::query()->orderBy('id')->get();
        $this->assertSame(['mailbox.created', 'mailbox.tested', 'mailbox.updated', 'mailbox.tested', 'mailbox.deleted'], $events->pluck('event')->all());
        $this->assertSame([
            ['mailbox_id' => $id],
            ['mailbox_id' => $id, 'ok' => true, 'error' => null, 'address_class' => 'private'],
            ['mailbox_id' => $id, 'fields' => ['private_network', 'enabled'], 'secret' => null],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'login_failed', 'address_class' => 'private'],
            ['mailbox_id' => $id],
        ], $events->pluck('context')->all());
        foreach (['imap.example.test', 'mail.firma.test', 'faktury@example.test', 'jiny@example.test', MailAccountFactory::SECRET, 'Jine-heslo'] as $private) {
            $this->assertStringNotContainsString($private, $events->toJson());
        }

        App::setLocale('cs');
        $this->assertSame([
            'Správce – přidání e-mailové schránky „Faktury“',
            'Správce – zkouška připojení e-mailové schránky „Faktury“: připojeno',
            'Správce – úprava e-mailové schránky „Faktury“',
            'Správce – zkouška připojení e-mailové schránky „neuložená schránka“: Server odmítl přihlašovací jméno nebo heslo.',
            'Správce – smazání e-mailové schránky „Faktury“',
        ], array_column(app(AuditPresenter::class)->present($events), 'sentence'));
        App::setLocale('en');
        $this->assertSame([
            'Správce – added the mailbox “Faktury”',
            'Správce – connection test of the mailbox “Faktury”: connected',
            'Správce – changed the mailbox “Faktury”',
            'Správce – connection test of the mailbox “unsaved mailbox”: The server refused the user name or the password.',
            'Správce – deleted the mailbox “Faktury”',
        ], array_column(app(AuditPresenter::class)->present($events), 'sentence'));

        MailAccount::withTrashed()->whereKey($id)->forceDelete();
        $this->assertSame('Správce – deleted the mailbox “deleted record”', app(AuditPresenter::class)->present($events->slice(4, 1))[0]['sentence']);
    }

    public function test_a_blocked_address_of_the_local_network_reads_as_such_in_the_audit(): void
    {
        $event = new AuditEvent;
        $event->forceFill(['id' => 1, 'actor_id' => null, 'event' => AuditEventType::MailboxTested->value, 'subject_type' => 'mailbox', 'subject_id' => 0,
            'context' => ['mailbox_id' => null, 'ok' => false, 'error' => 'blocked_address', 'address_class' => 'loopback']]);
        $sentence = app(AuditPresenter::class)->present(collect([$event]))[0]['sentence'];
        $this->assertStringContainsString(__('dms.inbox.import.mailboxes.errors.blocked_private'), $sentence);

        $event->forceFill(['context' => ['mailbox_id' => null, 'ok' => false, 'error' => 'blocked_address', 'address_class' => null]]);
        $this->assertStringContainsString(__('dms.inbox.import.mailboxes.errors.blocked_address'), app(AuditPresenter::class)->present(collect([$event]))[0]['sentence']);
    }

    public function test_a_connection_to_microsoft_365_is_audited_with_its_result_only_in_both_languages(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Správce']);
        $account = MailAccount::factory()->microsoft()->withoutSecret()->create(['name' => 'Faktury M365', 'username' => '']);
        $request = Request::create('/inbox/import/microsoft', 'POST');
        $request->setUserResolver(fn () => $admin);
        AuditEvent::query()->delete();

        app(MailAccounts::class)->recordConnectFailure($request, $account, 'ms_cancelled');
        app(MailAccounts::class)->storeToken($request, $account->id, MailAccounts::signInState($account), 'Refresh-token-audit-1', 'jan@contoso.test');
        app(MailAccounts::class)->recordConnectFailure($request, null, 'session_expired');

        $events = AuditEvent::query()->orderBy('id')->get();
        $this->assertSame(['mailbox.connected', 'mailbox.connected', 'mailbox.connected'], $events->pluck('event')->all());
        $this->assertSame([
            ['mailbox_id' => $account->id, 'ok' => false, 'error' => 'ms_cancelled'],
            ['mailbox_id' => $account->id, 'ok' => true, 'error' => null],
            ['mailbox_id' => null, 'ok' => false, 'error' => 'session_expired'],
        ], $events->pluck('context')->all());
        foreach (['Refresh-token-audit-1', 'jan@contoso.test', (string) $account->fresh()?->getRawOriginal('secret')] as $private) {
            $this->assertStringNotContainsString($private, $events->toJson());
        }

        App::setLocale('cs');
        $this->assertSame([
            'Správce – připojení e-mailové schránky „Faktury M365“ k Microsoft 365: Přihlášení u Microsoftu bylo zrušeno.',
            'Správce – připojení e-mailové schránky „Faktury M365“ k Microsoft 365: připojeno',
            'Správce – připojení e-mailové schránky „neuložená schránka“ k Microsoft 365: Přihlášení do Contexica mezitím vypršelo. Přihlaste se a připojte schránku znovu.',
        ], array_column(app(AuditPresenter::class)->present($events), 'sentence'));
        App::setLocale('en');
        $this->assertSame([
            'Správce – Microsoft 365 connection of the mailbox “Faktury M365”: The Microsoft 365 sign-in was cancelled.',
            'Správce – Microsoft 365 connection of the mailbox “Faktury M365”: connected',
            'Správce – Microsoft 365 connection of the mailbox “unsaved mailbox”: Your Contexico session expired in the meantime. Sign in and connect the mailbox again.',
        ], array_column(app(AuditPresenter::class)->present($events), 'sentence'));

        $event = new AuditEvent;
        $event->forceFill(['id' => 1, 'actor_id' => null, 'event' => AuditEventType::MailboxConnected->value, 'subject_type' => 'mailbox', 'subject_id' => 0, 'context' => ['mailbox_id' => null, 'ok' => false, 'error' => 'timeout']]);
        $this->assertStringEndsWith(': Microsoft 365 did not answer in time. Try again later.', app(AuditPresenter::class)->present(collect([$event]))[0]['sentence'], 'A failure of Microsoft 365 reads with the text of Microsoft 365.');
    }

    public function test_only_administrators_see_the_category_mailbox(): void
    {
        foreach (['mailbox.created', 'mailbox.updated', 'mailbox.deleted', 'mailbox.tested', 'mailbox.connected'] as $event) {
            $this->assertTrue(AuditFeed::isAdminOnly($event), $event);
        }
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        Sanctum::actingAs($admin);
        $this->fakeMailbox();
        $this->postJson('/api/admin/mail-accounts/test', ['host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => MailAccountFactory::SECRET])->assertOk();

        $this->getJson('/api/audit?event=mailbox.')->assertOk()->assertJsonPath('data.0.event', 'mailbox.tested');
        Sanctum::actingAs($user);
        $this->getJson('/api/audit?event=mailbox.')->assertForbidden();
        $this->assertNotContains('mailbox.tested', array_column($this->getJson('/api/activity')->assertOk()->json('data'), 'event'));
    }
}
