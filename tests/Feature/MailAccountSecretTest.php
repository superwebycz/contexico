<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\MailAccount;
use App\Models\User;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

/**
 * Milestone 30, part A (T3, H10, H11): the password of a mailbox never reaches an answer, the page, the log, the audit
 * or the state of the mailbox, also when the login fails or the library breaks with the password in its text. After
 * APP_KEY is lost the list, the detail, the page and Test connection answer with secret_unreadable instead of 500;
 * switching on refuses with 422 secret_unreadable, other changes still save, and typing the password again repairs it.
 */
class MailAccountSecretTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private const SECRET = MailAccountFactory::SECRET;

    private User $admin;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        $this->log = sys_get_temp_dir().'/contexico-mailbox-secret-'.bin2hex(random_bytes(6)).'.log';
        config(['logging.default' => 'mailbox_secret', 'logging.channels.mailbox_secret' => ['driver' => 'single', 'path' => $this->log, 'level' => 'debug']]);
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        parent::tearDown();
    }

    /**
     * Forgets APP_KEY: a new key and a new encrypter, as after a restore without the old .env (H10).
     */
    private function loseAppKey(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    public function test_after_app_key_is_lost_everything_answers_with_secret_unreadable_and_a_new_password_repairs_it(): void
    {
        $account = MailAccount::factory()->create(['name' => 'Faktury']);
        $healthy = MailAccount::factory()->withoutSecret()->create(['name' => 'Bez hesla']);
        $server = $this->fakeMailbox();
        $this->loseAppKey();

        $this->getJson('/api/admin/mail-accounts')->assertOk()
            ->assertJsonPath('data.0.name', 'Bez hesla')->assertJsonPath('data.0.secret_state', 'none')->assertJsonPath('data.0.secret_set', false)
            ->assertJsonPath('data.1.name', 'Faktury')->assertJsonPath('data.1.secret_state', 'unreadable')->assertJsonPath('data.1.secret_set', false);
        $this->getJson("/api/admin/mail-accounts/{$account->id}")->assertOk()->assertJsonPath('data.secret_state', 'unreadable');
        $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk();

        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id])->assertOk()
            ->assertExactJson(['data' => ['ok' => false, 'error' => 'secret_unreadable', 'message' => __('dms.inbox.import.mailboxes.errors.secret_unreadable')]]);
        $this->assertSame([], $server->calls, 'Nothing connects without a readable secret.');
        $this->assertSame(['mailbox_id' => $account->id, 'ok' => false, 'error' => 'secret_unreadable', 'address_class' => null], AuditEvent::query()->where('event', 'mailbox.tested')->sole()->context);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true])->assertUnprocessable()
            ->assertJsonPath('error.code', 'secret_unreadable')->assertJsonValidationErrors(['secret']);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Faktury 2026', 'after_action' => 'seen'])->assertOk()->assertJsonPath('data.name', 'Faktury 2026');
        $this->putJson("/api/admin/mail-accounts/{$healthy->id}", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->assertSame([], $server->calls);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['enabled' => true, 'secret' => 'Nove-heslo-1'])->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.secret_state', 'set');
        $this->assertSame('Nove-heslo-1', $server->target?->secret());
        $this->assertSame('Nove-heslo-1', $account->fresh()?->plainSecret());
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['enabled'], 'secret' => 'changed'], AuditEvent::query()->where('event', 'mailbox.updated')->latest('id')->firstOrFail()->context);
        $this->deleteJson("/api/admin/mail-accounts/{$healthy->id}")->assertNoContent();
    }

    public function test_a_refused_login_leaks_the_password_nowhere(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $server = $this->fakeMailbox();
        $server->errors['connect'] = 'login_failed';

        $answers = [];
        $answers[] = $this->postJson('/api/admin/mail-accounts/test', ['host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => self::SECRET])
            ->assertOk()->assertJsonPath('data.error', 'login_failed')->getContent();
        $created = $this->postJson('/api/admin/mail-accounts', ['name' => 'Faktury', 'host' => 'imap.example.test', 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => self::SECRET])->assertCreated();
        $answers[] = $created->getContent();
        $id = (int) $created->json('data.id');
        $answers[] = $this->putJson("/api/admin/mail-accounts/$id", ['enabled' => true])->assertUnprocessable()->assertJsonPath('error.code', 'login_failed')->getContent();
        $answers[] = $this->putJson("/api/admin/mail-accounts/$id", ['enabled' => true, 'secret' => self::SECRET.'-2'])->assertUnprocessable()->getContent();
        $answers[] = $this->postJson('/api/admin/mail-accounts/test', ['id' => $id])->assertOk()->getContent();
        $server->crashes['connect'] = new RuntimeException('LOGIN faktury@example.test "'.self::SECRET.'" failed');
        unset($server->errors['connect']);
        $answers[] = $this->postJson('/api/admin/mail-accounts/test', ['id' => $id])->assertOk()->assertJsonPath('data.error', 'server_error')->getContent();
        $answers[] = $this->getJson('/api/admin/mail-accounts')->getContent();
        $answers[] = $this->getJson("/api/admin/mail-accounts/$id")->getContent();
        $answers[] = $this->actingAs($this->admin, 'web')->get('/inbox/import')->getContent();

        $account = MailAccount::query()->findOrFail($id);
        $stored = json_encode(DB::table('mail_accounts')->where('id', $id)->first(['name', 'host', 'username', 'last_error', 'last_summary', 'notice']));
        $audit = AuditEvent::query()->get()->toJson();
        $file = is_file($this->log) ? (string) file_get_contents($this->log) : '';
        foreach ([self::SECRET, substr(self::SECRET, 0, 15), (string) $account->getRawOriginal('secret')] as $secret) {
            foreach ($answers as $answer) {
                $this->assertStringNotContainsString($secret, (string) $answer);
            }
            $this->assertStringNotContainsString($secret, implode("\n", $logged));
            $this->assertStringNotContainsString($secret, $file);
            $this->assertStringNotContainsString($secret, $audit);
            $this->assertStringNotContainsString($secret, (string) $stored);
        }
        $this->assertNull($account->last_error);
        $this->assertNull($account->last_summary);
        $this->assertSame(5, AuditEvent::query()->where('event', 'mailbox.tested')->count(), 'Every test and every attempt to switch on is audited.');
        $this->assertFalse($account->enabled);
        $this->assertSame(self::SECRET, $account->plainSecret(), 'A password that failed to switch the mailbox on is not saved.');
    }
}
