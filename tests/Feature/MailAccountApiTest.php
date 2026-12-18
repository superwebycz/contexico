<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\User;
use Closure;
use Database\Factories\MailAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMailImport;
use Tests\TestCase;

/**
 * Milestone 30, part A (T2, T3, T13, refinements 1, 4 and 11): the administrator adds, changes and deletes mailboxes
 * through /api/admin/mail-accounts. A new mailbox is saved switched off, the secret never leaves the server, the
 * settings are checked (port, encryption, host, folders, control characters), no encryption only to this machine, a
 * new target needs the secret again, and a deleted mailbox keeps its items, its name and its records.
 */
class MailAccountApiTest extends TestCase
{
    use BuildsMailImport, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.users.secrets_per_minute' => 1000]);
        $this->admin = User::factory()->admin()->create();
        $this->mailDns = ['imap.example.test' => ['93.184.216.34'], 'jinde.example.test' => ['93.184.216.35'], 'mail.firma.test' => ['10.0.0.5'], 'local.example.test' => ['127.0.0.1', '::1']];
        Sanctum::actingAs($this->admin);
    }

    /**
     * Runs $change once, right after the route loaded the mailbox: what another administrator saves between the moment
     * a request reads the mailbox and the moment it writes.
     */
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

    /**
     * The form of a new mailbox with the test password.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function form(array $changes = []): array
    {
        return [...['name' => 'Faktury', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@example.test', 'secret' => MailAccountFactory::SECRET], ...$changes];
    }

    public function test_an_administrator_adds_a_mailbox_switched_off_and_never_sees_the_secret_again(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $response = $this->postJson('/api/admin/mail-accounts', self::form(['enabled' => true]))->assertCreated()
            ->assertJsonPath('data.name', 'Faktury')->assertJsonPath('data.enabled', false)->assertJsonPath('data.auth', 'password')
            ->assertJsonPath('data.port', 993)->assertJsonPath('data.private_network', false)->assertJsonPath('data.folder', 'INBOX')
            ->assertJsonPath('data.after_action', 'move')->assertJsonPath('data.processed_folder', null)->assertJsonPath('data.fetch_from', '2026-11-19')
            ->assertJsonPath('data.secret_set', true)->assertJsonPath('data.secret_state', 'set')->assertJsonPath('data.importing', 0)
            ->assertJsonMissingPath('data.secret');
        $this->assertStringNotContainsString(MailAccountFactory::SECRET, (string) $response->getContent());

        $account = MailAccount::query()->sole();
        $this->assertSame($this->admin->id, $account->created_by);
        $this->assertNotSame(MailAccountFactory::SECRET, $account->getRawOriginal('secret'), 'Stored encrypted with APP_KEY.');
        $this->assertSame(MailAccountFactory::SECRET, $account->plainSecret());
        $audit = AuditEvent::query()->where('event', AuditEventType::MailboxCreated->value)->sole();
        $this->assertSame(['mailbox_id' => $account->id], $audit->context);
        $this->assertSame([$this->admin->id, 'mailbox', $account->id], [$audit->actor_id, $audit->subject_type, $audit->subject_id]);

        foreach (['/api/admin/mail-accounts', "/api/admin/mail-accounts/{$account->id}"] as $uri) {
            $read = $this->getJson($uri)->assertOk();
            $this->assertStringNotContainsString(MailAccountFactory::SECRET, (string) $read->getContent());
            $this->assertStringNotContainsString((string) $account->getRawOriginal('secret'), (string) $read->getContent());
        }
        $this->assertStringNotContainsString(MailAccountFactory::SECRET, (string) $this->get('/inbox/import')->assertOk()->getContent());
    }

    public function test_the_list_has_the_state_the_limits_and_the_items_in_progress(): void
    {
        $second = MailAccount::factory()->enabled()->create(['name' => 'B Smlouvy', 'last_error' => 'login_failed', 'last_error_at' => now(), 'last_summary' => ['messages' => 1, 'no_attachment' => 2, 'items' => 3, 'failed' => 0]]);
        $first = MailAccount::factory()->create(['name' => 'A Faktury']);
        $this->mailItem($first, InboxItemStatus::Importing);
        $this->mailItem($first, InboxItemStatus::New);

        $this->getJson('/api/admin/mail-accounts')->assertOk()
            ->assertJsonPath('data.*.name', ['A Faktury', 'B Smlouvy'])
            ->assertJsonPath('data.0.importing', 1)->assertJsonPath('data.1.importing', 0)
            ->assertJsonPath('data.1.enabled', true)->assertJsonPath('data.1.last_error', 'login_failed')->assertJsonPath('data.1.last_summary', ['messages' => 1, 'no_attachment' => 2, 'items' => 3, 'failed' => 0])
            ->assertJsonPath('meta.limits', ['fetch_minutes' => 5, 'messages_per_run' => 50, 'attachments_per_message' => 20, 'mime_depth' => 10, 'attachment_mb' => 20, 'message_mb' => 30]);
        $this->getJson("/api/admin/mail-accounts/{$second->id}")->assertOk()->assertJsonPath('data.name', 'B Smlouvy')->assertJsonPath('data.secret_set', true);
        $this->getJson('/api/admin/mail-accounts/999999')->assertNotFound();
    }

    public function test_the_row_of_a_refused_login_gets_the_hint_only_for_a_password_outside_ascii(): void
    {
        $accented = MailAccount::factory()->enabled()->create(['name' => 'A', 'secret' => 'Heslo-čšř', 'last_error' => 'login_failed', 'last_error_at' => now()]);
        MailAccount::factory()->enabled()->create(['name' => 'B', 'last_error' => 'login_failed', 'last_error_at' => now()]);
        MailAccount::factory()->enabled()->create(['name' => 'C', 'secret' => 'Heslo-čšř', 'last_error' => 'timeout', 'last_error_at' => now()]);
        MailAccount::factory()->create(['name' => 'D', 'secret' => 'Heslo-čšř']);

        $answers = [
            $this->getJson('/api/admin/mail-accounts')->assertOk()->assertJsonPath('data.*.last_error_hint', ['non_ascii_secret', null, null, null])->getContent(),
            $this->getJson("/api/admin/mail-accounts/{$accented->id}")->assertOk()->assertJsonPath('data.last_error', 'login_failed')->assertJsonPath('data.last_error_hint', 'non_ascii_secret')->getContent(),
            $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk()->assertSee('non_ascii_secret', false)->getContent(),
        ];
        foreach ($answers as $answer) {
            foreach (['Heslo-čšř', json_encode('Heslo-čšř'), 'Heslo-č'] as $secret) {
                $this->assertStringNotContainsString(trim((string) $secret, '"'), (string) $answer, 'Only yes or no about the password leaves the model (P0-R4).');
            }
        }
    }

    public function test_the_port_follows_the_encryption_unless_it_is_given(): void
    {
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'A', 'port' => null, 'encryption' => 'starttls']))->assertCreated()->assertJsonPath('data.port', 143);
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'B', 'port' => null]))->assertCreated()->assertJsonPath('data.port', 993);
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'C', 'port' => 1993]))->assertCreated()->assertJsonPath('data.port', 1993);
    }

    public function test_a_change_of_the_encryption_or_an_empty_port_takes_the_default_port_unless_a_port_is_given(): void
    {
        $account = MailAccount::factory()->create(['encryption' => 'ssl', 'port' => 993]);
        $url = "/api/admin/mail-accounts/{$account->id}";
        $secret = ['secret' => 'Nove-heslo-1'];

        $this->putJson($url, ['encryption' => 'starttls', ...$secret])->assertOk()->assertJsonPath('data.encryption', 'starttls')->assertJsonPath('data.port', 143);
        $this->putJson($url, ['encryption' => 'ssl', 'port' => null, ...$secret])->assertOk()->assertJsonPath('data.port', 993);
        $this->putJson($url, ['port' => 1993, ...$secret])->assertOk()->assertJsonPath('data.port', 1993);
        $this->putJson($url, ['name' => 'Doklady'])->assertOk()->assertJsonPath('data.port', 1993);
        $this->putJson($url, ['encryption' => 'ssl'])->assertOk()->assertJsonPath('data.port', 1993);
        $this->putJson($url, ['port' => null, ...$secret])->assertOk()->assertJsonPath('data.port', 993);
        $this->putJson($url, ['encryption' => 'starttls', 'port' => 1143, ...$secret])->assertOk()->assertJsonPath('data.port', 1143);
        $this->assertSame([1143, 'starttls'], [$account->refresh()->port, $account->encryption]);

        $server = $this->fakeMailbox();
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, 'encryption' => 'ssl', 'secret' => 'Jine-heslo-2'])->assertOk();
        $this->postJson('/api/admin/mail-accounts/test', ['id' => $account->id, 'port' => null, 'secret' => 'Jine-heslo-2'])->assertOk();
        $this->assertSame([['imap.example.test', 993, 'ssl'], ['imap.example.test', 143, 'starttls']], array_map(fn (array $call): array => array_slice($call['arguments'], 0, 3), array_values(array_filter($server->calls, fn (array $call): bool => $call['method'] === 'connect'))));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string|null}>
     */
    public static function invalidForms(): array
    {
        return [
            'no name' => [['name' => null], 'name', null],
            'a long name' => [['name' => str_repeat('a', 121)], 'name', null],
            'port 0' => [['port' => 0], 'port', null],
            'port 65536' => [['port' => 65536], 'port', null],
            'port as a word' => [['port' => 'imap'], 'port', null],
            'an unknown encryption' => [['encryption' => 'tls'], 'encryption', null],
            'the former sign-in type of Microsoft 365' => [['auth' => 'm365'], 'auth', null],
            'a host with a scheme' => [['host' => 'https://imap.example.test'], 'host', null],
            'a host with a port' => [['host' => 'imap.example.test:993'], 'host', null],
            'a host with a path' => [['host' => 'imap.example.test/inbox'], 'host', null],
            'a host with a user' => [['host' => 'user@imap.example.test'], 'host', null],
            'a host with a space' => [['host' => 'imap example.test'], 'host', null],
            'a line break in the user name' => [['username' => "faktury@example.test\r\nA1 DELETE INBOX"], 'username', null],
            'a control character in the user name' => [['username' => "faktury\x01@example.test"], 'username', null],
            'a line break in the secret' => [['secret' => "Tajne\r\nheslo"], 'secret', null],
            'a NUL in the secret' => [['secret' => "Tajne\0heslo"], 'secret', null],
            'a line break in the folder' => [['folder' => "a\r\nb"], 'folder', 'invalid_folder'],
            'a folder of 256 characters' => [['folder' => str_repeat('ř', 256)], 'folder', null],
            'an empty folder' => [['folder' => null], 'folder', null],
            'a line break in the folder to move to' => [['processed_folder' => "Hotovo\nX"], 'processed_folder', 'invalid_folder'],
            'a folder to move to of 256 characters' => [['processed_folder' => str_repeat('x', 256)], 'processed_folder', null],
            'the folder to move to is the watched folder' => [['folder' => 'Faktury', 'processed_folder' => 'Faktury'], 'processed_folder', 'invalid_folder'],
            'INBOX in another case' => [['processed_folder' => 'inbox'], 'processed_folder', 'invalid_folder'],
            'the watched folder is the default folder to move to' => [['folder' => 'Contexico/Processed'], 'processed_folder', 'invalid_folder'],
            'an unknown action' => [['after_action' => 'delete'], 'after_action', null],
            'no secret' => [['secret' => null], 'secret', 'secret_required'],
            'a non-boolean option' => [['private_network' => 'yes'], 'private_network', null],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('invalidForms')]
    public function test_invalid_settings_are_refused_with_the_field_and_the_code(array $changes, string $field, ?string $code): void
    {
        $response = $this->postJson('/api/admin/mail-accounts', self::form($changes))->assertUnprocessable()->assertJsonValidationErrors([$field]);
        $this->assertSame($code, $response->json('error.code'));
        $this->assertSame(0, MailAccount::query()->count());
    }

    public function test_the_former_sign_in_of_microsoft_365_is_refused_like_any_unknown_type_and_writes_nothing(): void
    {
        $account = MailAccount::factory()->create();
        AuditEvent::query()->delete();
        $stored = MailAccount::query()->findOrFail($account->id)->getAttributes();
        $server = $this->fakeMailbox();
        $microsoft = ['auth' => 'm365', 'tenant_id' => '00000000-0000-4000-8000-000000000001', 'client_id' => '00000000-0000-4000-8000-000000000002', 'secret_expires_on' => '2027-01-31'];

        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'Microsoft 365', ...$microsoft]))->assertUnprocessable()->assertJsonValidationErrors(['auth']);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", [...$microsoft, 'secret' => 'Fake-client-secret-1'])->assertUnprocessable()->assertJsonValidationErrors(['auth']);
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'm365', 'enabled' => true])->assertUnprocessable()->assertJsonValidationErrors(['auth']);
        $this->postJson('/api/admin/mail-accounts/test', [...self::form($microsoft), 'id' => $account->id])->assertUnprocessable()->assertJsonValidationErrors(['auth']);

        $this->assertSame(1, MailAccount::withTrashed()->count(), 'No mailbox was added.');
        $this->assertSame($stored, MailAccount::query()->findOrFail($account->id)->getAttributes(), 'The stored mailbox is unchanged.');
        $this->assertSame(0, AuditEvent::query()->count(), 'Nothing was audited.');
        $this->assertSame([], $server->calls, 'Nothing connected anywhere.');

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['auth' => 'password', 'name' => 'Doklady'])->assertOk()->assertJsonPath('data.auth', 'password')
            ->assertJsonMissingPath('data.tenant_id')->assertJsonMissingPath('data.client_id')->assertJsonMissingPath('data.secret_expires_on')->assertJsonMissingPath('data.secret_expiry');
    }

    public function test_folders_that_differ_or_are_not_moved_to_are_fine(): void
    {
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'A', 'folder' => 'Faktury', 'processed_folder' => 'faktury']))->assertCreated();
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'B', 'folder' => 'Contexico/Processed', 'after_action' => 'seen']))->assertCreated();
        $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'C', 'folder' => 'Doklady/Přijaté 2026', 'processed_folder' => 'Doklady/Hotovo', 'host' => '[2001:db8::1]']))->assertCreated()
            ->assertJsonPath('data.folder', 'Doklady/Přijaté 2026')->assertJsonPath('data.host', '[2001:db8::1]');
    }

    public function test_no_encryption_only_to_this_machine(): void
    {
        foreach (['127.0.0.1', '::1', 'local.example.test'] as $i => $host) {
            $this->postJson('/api/admin/mail-accounts', self::form(['name' => "Místní $i", 'host' => $host, 'port' => 1143, 'encryption' => 'none', 'private_network' => true]))->assertCreated()
                ->assertJsonPath('data.encryption', 'none');
        }
        foreach (['imap.example.test', 'mail.firma.test', 'neznamy.example.test', '93.184.216.34', '169.254.169.254'] as $host) {
            $this->postJson('/api/admin/mail-accounts', self::form(['name' => "Vzdálená $host", 'host' => $host, 'encryption' => 'none', 'private_network' => true]))
                ->assertUnprocessable()->assertJsonValidationErrors(['encryption'])->assertJsonPath('error.code', 'insecure_remote');
        }
        $account = MailAccount::query()->where('host', '127.0.0.1')->sole();
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['host' => 'imap.example.test', 'secret' => 'Nove-heslo-1'])->assertUnprocessable()->assertJsonPath('error.code', 'insecure_remote');
        $this->assertSame('127.0.0.1', $account->fresh()?->host);
    }

    public function test_a_name_is_unique_among_mailboxes_that_are_not_deleted_and_comes_back_as_a_new_mailbox(): void
    {
        $this->travelTo('2026-11-01 09:00:00');
        $first = (int) $this->postJson('/api/admin/mail-accounts', self::form())->assertCreated()->json('data.id');
        $this->postJson('/api/admin/mail-accounts', self::form())->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $other = (int) $this->postJson('/api/admin/mail-accounts', self::form(['name' => 'Smlouvy']))->assertCreated()->json('data.id');
        $this->putJson("/api/admin/mail-accounts/$other", ['name' => 'Faktury'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->putJson("/api/admin/mail-accounts/$first", ['name' => 'Faktury'])->assertOk();

        $this->deleteJson("/api/admin/mail-accounts/$first")->assertNoContent();
        $this->travelTo('2026-11-26 09:00:00');
        $again = $this->postJson('/api/admin/mail-accounts', self::form())->assertCreated();
        $this->assertNotSame($first, $again->json('data.id'));
        $again->assertJsonPath('data.fetch_from', '2026-11-19');
        $this->assertSame('2026-10-25', MailAccount::withTrashed()->findOrFail($first)->fetch_from->toDateString(), 'The deleted mailbox keeps its own bound.');
        $this->getJson('/api/admin/mail-accounts')->assertJsonPath('data.*.name', ['Faktury', 'Smlouvy']);
    }

    public function test_a_change_sends_only_its_fields_and_never_moves_the_lower_bound(): void
    {
        $account = MailAccount::factory()->create(['name' => 'Faktury', 'fetch_from' => '2026-11-01']);
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Doklady', 'after_action' => 'seen', 'processed_folder' => null, 'fetch_from' => '2020-01-01'])->assertOk()
            ->assertJsonPath('data.name', 'Doklady')->assertJsonPath('data.after_action', 'seen')->assertJsonPath('data.host', 'imap.example.test')
            ->assertJsonPath('data.fetch_from', '2026-11-01')->assertJsonPath('data.enabled', false)->assertJsonPath('data.secret_set', true);
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['name', 'after_action'], 'secret' => null], AuditEvent::query()->sole()->context);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Doklady'])->assertOk();
        $this->assertSame(1, AuditEvent::query()->count(), 'Nothing changed, nothing audited.');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['private_network' => true])->assertOk()->assertJsonPath('data.private_network', true);
    }

    public function test_a_new_target_needs_the_secret_typed_again(): void
    {
        $account = MailAccount::factory()->create();
        AuditEvent::query()->delete();

        foreach (['host' => 'jinde.example.test', 'port' => 1993, 'encryption' => 'starttls', 'username' => 'jiny@example.test'] as $field => $value) {
            $this->putJson("/api/admin/mail-accounts/{$account->id}", [$field => $value])->assertUnprocessable()
                ->assertJsonValidationErrors(['secret'])->assertJsonPath('error.code', 'secret_required');
            $this->putJson("/api/admin/mail-accounts/{$account->id}", [$field => $value, 'secret' => ''])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        }
        $this->assertSame('imap.example.test', $account->fresh()?->host);
        $this->assertSame(0, AuditEvent::query()->count());

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['host' => 'jinde.example.test', 'secret' => 'Nove-heslo-1'])->assertOk()->assertJsonPath('data.host', 'jinde.example.test');
        $this->assertSame('Nove-heslo-1', $account->refresh()->plainSecret());
        $this->assertSame(['mailbox_id' => $account->id, 'fields' => ['host'], 'secret' => 'changed'], AuditEvent::query()->sole()->context);

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['secret' => '  heslo s mezerami  '])->assertOk();
        $this->assertSame('  heslo s mezerami  ', $account->refresh()->plainSecret(), 'A secret is stored exactly as typed.');
    }

    public function test_a_secret_of_only_spaces_counts_as_no_secret(): void
    {
        $this->postJson('/api/admin/mail-accounts', self::form(['secret' => '   ']))->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->postJson('/api/admin/mail-accounts/test', self::form(['secret' => " \t "]))->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $account = MailAccount::factory()->create();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['host' => 'jinde.example.test', 'secret' => '   '])->assertUnprocessable()->assertJsonPath('error.code', 'secret_required');
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Jiný název', 'secret' => '   '])->assertOk()->assertJsonPath('data.secret_set', true);
        $this->assertSame(MailAccountFactory::SECRET, $account->refresh()->plainSecret(), 'Spaces alone keep the stored secret, like an empty field.');
        $this->assertSame(0, MailAccount::query()->where('name', 'Faktury')->count());
    }

    public function test_a_change_decided_on_an_older_state_of_the_mailbox_saves_nothing(): void
    {
        $account = MailAccount::factory()->create();
        $this->afterBinding($account, function () use ($account): void {
            MailAccount::query()->whereKey($account->id)->update(['enabled' => true]);
        });
        AuditEvent::query()->delete();

        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['host' => 'jinde.example.test', 'secret' => 'Nove-heslo-1'])->assertStatus(409)
            ->assertJsonPath('error.code', 'mailbox_changed')->assertJsonPath('message', __('dms.inbox.import.mailboxes.mailbox_changed'));
        $current = MailAccount::query()->findOrFail($account->id);
        $this->assertSame(['imap.example.test', true, MailAccountFactory::SECRET], [$current->host, $current->enabled, $current->plainSecret()], 'A switched-on mailbox never gets an untested server.');
        $this->assertSame(0, AuditEvent::query()->count());

        $other = MailAccount::factory()->create(['name' => 'Smazaná mezitím']);
        $this->afterBinding($other, function () use ($other): void {
            MailAccount::query()->whereKey($other->id)->update(['secret' => null, 'enabled' => false, 'deleted_at' => now()]);
        });
        $this->deleteJson("/api/admin/mail-accounts/{$other->id}")->assertNotFound()
            ->assertJsonPath('error.code', 'mailbox_gone')->assertJsonPath('message', __('dms.inbox.import.mailboxes.mailbox_gone'));
        $this->assertSame(0, AuditEvent::query()->count(), 'Deleted once, audited by whoever deleted it.');
    }

    public function test_deleting_a_mailbox_keeps_its_items_name_and_records_and_closes_what_was_in_progress(): void
    {
        $account = MailAccount::factory()->enabled()->create(['name' => 'Faktury']);
        $processing = MailMessage::factory()->create(['mail_account_id' => $account->id]);
        $imported = MailMessage::factory()->done()->create(['mail_account_id' => $account->id]);
        $importing = $this->mailItem($account, InboxItemStatus::Importing, $processing);
        $new = $this->mailItem($account, InboxItemStatus::New, $imported);
        $other = MailAccount::factory()->create(['name' => 'Jiná']);
        $foreign = $this->mailItem($other, InboxItemStatus::Importing);
        AuditEvent::query()->delete();

        $this->deleteJson("/api/admin/mail-accounts/{$account->id}")->assertNoContent();

        $deleted = MailAccount::withTrashed()->findOrFail($account->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertNull($deleted->getRawOriginal('secret'));
        $this->assertSame(MailAccount::SECRET_NONE, $deleted->secretState());
        $this->assertFalse($deleted->enabled);
        $this->assertSame([InboxItemStatus::Failed, InboxError::MessageGone], [$importing->fresh()?->status, $importing->fresh()?->error_code]);
        $this->assertSame([InboxItemStatus::New, null], [$new->fresh()?->status, $new->fresh()?->error_code]);
        $this->assertSame(InboxItemStatus::Importing, $foreign->fresh()?->status);
        $this->assertSame('Faktury', $new->fresh()?->mailAccount?->name);
        $this->assertSame([MailMessage::OUTCOME_GONE, MailMessage::ACTION_SKIPPED], [$processing->fresh()?->outcome, $processing->fresh()?->action]);
        $this->assertSame([MailMessage::OUTCOME_IMPORTED, MailMessage::ACTION_DONE], [$imported->fresh()?->outcome, $imported->fresh()?->action]);
        $this->assertSame(2, InboxItem::query()->where('mail_account_id', $account->id)->count());

        $this->assertSame([AuditEventType::InboxItemFailed->value, AuditEventType::MailboxDeleted->value], AuditEvent::query()->orderBy('id')->pluck('event')->all());
        $this->assertSame(['item_id' => $importing->id, 'error_code' => 'message_gone'], AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->sole()->context);
        $this->assertSame(['mailbox_id' => $account->id], AuditEvent::query()->where('event', AuditEventType::MailboxDeleted->value)->sole()->context);

        $this->getJson('/api/admin/mail-accounts')->assertJsonPath('data.*.name', ['Jiná']);
        $this->getJson("/api/admin/mail-accounts/{$account->id}")->assertNotFound();
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'Znovu'])->assertNotFound();
        $this->deleteJson("/api/admin/mail-accounts/{$account->id}")->assertNotFound();
    }

    public function test_deleting_runs_in_one_transaction(): void
    {
        $account = MailAccount::factory()->create();
        $item = $this->mailItem($account, InboxItemStatus::Importing);
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'update `mail_messages`')) {
                throw new \RuntimeException('The database fails in the middle of the delete.');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->deleteJson("/api/admin/mail-accounts/{$account->id}");
            $this->fail('The failure of the database reaches the caller.');
        } catch (\RuntimeException) {
        }

        $this->assertNull($account->fresh()?->deleted_at);
        $this->assertSame(MailAccount::SECRET_SET, $account->fresh()?->secretState());
        $this->assertSame(InboxItemStatus::Importing, $item->fresh()?->status);
    }

    public function test_a_user_who_is_not_an_administrator_gets_403_everywhere(): void
    {
        $account = MailAccount::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/mail-accounts')->assertForbidden();
        $this->getJson("/api/admin/mail-accounts/{$account->id}")->assertForbidden();
        $this->postJson('/api/admin/mail-accounts', self::form())->assertForbidden();
        $this->putJson("/api/admin/mail-accounts/{$account->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/admin/mail-accounts/{$account->id}")->assertForbidden();
        $this->postJson('/api/admin/mail-accounts/test', self::form())->assertForbidden();
        $this->postJson("/api/admin/mail-accounts/{$account->id}/fetch")->assertForbidden();
        $this->getJson('/api/admin/mail-accounts/999999')->assertForbidden();
        $this->actingAs(User::factory()->create(), 'web')->get('/inbox/import')->assertForbidden();
        $this->assertSame(1, MailAccount::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'mailbox.%')->count());
    }

    /**
     * An item that came by email from the mailbox.
     */
    private function mailItem(MailAccount $account, InboxItemStatus $status, ?MailMessage $message = null): InboxItem
    {
        $part = (string) random_int(1, 999999);
        $item = (new InboxItem)->forceFill([
            'status' => $status, 'original_name' => "faktura-$part.pdf", 'source_name' => "mail:{$account->id}/1/1/$part",
            'source_fingerprint' => hash('sha256', "mail\0{$account->id}\0INBOX\0".'1'."\0".'1'."\0".$part), 'attempts' => 0,
            'source_kind' => InboxItem::SOURCE_MAIL, 'mail_account_id' => $account->id, 'mail_message_id' => $message?->id,
            'mail_from_address' => 'invoices@acme.example', 'mail_from_name' => 'Acme', 'mail_subject' => 'Invoice INV-2026-001',
        ]);
        $item->save();

        return $item;
    }
}
