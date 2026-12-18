<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 30, part E (T16): scripts/scenario-cleanup.php removes the mailboxes with the run code of a scenario file
 * that passed, also the deleted (soft-deleted) ones, with the records of their messages and all their incoming items,
 * also items without the run code in the name of the attachment; the items go first, then the records, then the
 * mailboxes, so no foreign key stops it. A mailbox of a person and its items stay, and so does the mailbox of a file
 * that failed. A mailbox with the run code that is older than the run stops the whole cleanup. The script runs after
 * the visible scenarios of the user tests (UT-4 of scripts/user-tests.sh); here it runs only on the test database
 * (committed data).
 */
class ScenarioCleanupMailTest extends TestCase
{
    use CommitsFulltextData;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function item(MailAccount $account, MailMessage $message, string $name, ?string $key = null): int
    {
        return (int) DB::table('inbox_items')->insertGetId([
            'status' => $key === null ? InboxItemStatus::Failed->value : InboxItemStatus::New->value, 'error_code' => $key === null ? 'unsupported_type' : null,
            'original_name' => $name, 'source_name' => "mail:{$account->id}/1/1/{$message->uid}/2", 'source_fingerprint' => hash('sha256', "mail:{$account->id}:{$message->uid}:$name"),
            'source_kind' => 'mail', 'mail_account_id' => $account->id, 'mail_message_id' => $message->id, 'mail_from_address' => 'invoices@acme.example', 'mail_subject' => 'Faktura',
            'storage_key' => $key, 'size_bytes' => $key === null ? null : 4, 'sha256' => $key === null ? null : hash('sha256', 'data'), 'attempts' => 0,
            'imported_at' => $key === null ? null : Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    private function stored(string $key): string
    {
        $file = "{$this->directory}/documents/$key";
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'data');

        return $file;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function cleanup(Carbon $since, string $token, array $files = ['41-mail-import.spec.ts' => 'passed', '42-other.spec.ts' => 'failed']): Process
    {
        file_put_contents("{$this->directory}/runs.txt", $token."\n");
        file_put_contents("{$this->directory}/report.json", (string) json_encode(['suites' => array_map(fn (string $file, string $status): array => ['file' => $file, 'specs' => [['file' => $file, 'tests' => [['results' => [['status' => $status]]]]]]], array_keys($files), $files)]));
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "{$this->directory}/runs.txt", "{$this->directory}/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "{$this->directory}/documents", 'THUMBNAILS_STORAGE_ROOT' => "{$this->directory}/thumbnails",
        ]);
        $process->run();

        return $process;
    }

    /**
     * @return array<int, int>
     */
    private static function ids(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_the_cleanup_removes_the_mailboxes_of_the_run_with_their_records_and_items_and_keeps_the_others(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);

        $deleted = MailAccount::factory()->loopback()->create(['name' => "Faktury e-mail {$token}411", 'enabled' => true]);
        $first = MailMessage::factory()->done()->create(['mail_account_id' => $deleted->id]);
        $second = MailMessage::factory()->done(MailMessage::OUTCOME_FAILED)->create(['mail_account_id' => $deleted->id]);
        MailMessage::factory()->done(MailMessage::OUTCOME_NO_ATTACHMENT, MailMessage::ACTION_NONE)->create(['mail_account_id' => $deleted->id]);
        $invoice = $this->item($deleted, $first, "mail_{$token}412-faktura-1.pdf", 'aa/run41-invoice');
        $invoiceFile = $this->stored('aa/run41-invoice');
        $zip = $this->item($deleted, $second, 'archiv.zip');
        $deleted->delete();
        $this->assertSoftDeleted($deleted);

        $second41 = MailAccount::factory()->create(['name' => "Faktury heslo {$token}413"]);
        MailMessage::factory()->create(['mail_account_id' => $second41->id]);

        $person = MailAccount::factory()->create(['name' => 'Faktury dodavatelů']);
        $personMessage = MailMessage::factory()->done()->create(['mail_account_id' => $person->id]);
        $personItem = $this->item($person, $personMessage, 'faktura_01_2026.pdf', 'bb/person-invoice');
        $personFile = $this->stored('bb/person-invoice');

        $failedFile = MailAccount::factory()->loopback()->create(['name' => "Schránka {$token}421"]);
        $failedMessage = MailMessage::factory()->done()->create(['mail_account_id' => $failedFile->id]);
        $failedItem = $this->item($failedFile, $failedMessage, 'a.txt');

        $cleanup = $this->cleanup($since, $token);
        $output = $cleanup->getOutput();

        $this->assertSame(0, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('keeping data of failed scenario file 42-*.spec.ts', $output);
        $this->assertStringContainsString('Scenario data to remove: documents 0, document types 0, departments 0, incoming items 2, rules 0, roles 0, document groups 0, remembered names 0, counterparties 0, document filters 0, mailboxes 2', $output);
        $this->assertStringContainsString('mailboxes 2, mail records 4, modules 0,', $output, 'The records do not count towards the limit, they are only reported.');
        $this->assertStringContainsString('stored files 1,', $output);

        $this->assertSame([$person->id, $failedFile->id], self::ids('mail_accounts'), 'The mailboxes of the run go, also the deleted one; the mailbox of a person and of the failed file stay.');
        $this->assertSame([$personMessage->id, $failedMessage->id], self::ids('mail_messages'));
        $this->assertSame([$personItem, $failedItem], self::ids('inbox_items'), 'The items of the mailboxes of the run go, also the one without the run code in its name.');
        $this->assertFalse(DB::table('inbox_items')->whereIn('id', [$invoice, $zip])->exists());
        $this->assertFileDoesNotExist($invoiceFile);
        $this->assertFileExists($personFile, 'The attachment of the item of a person stays.');
        $this->assertNotNull(MailAccount::query()->find($person->id)?->plainSecret(), 'The mailbox of a person keeps its password.');
    }

    public function test_the_cleanup_removes_the_microsoft_365_mailboxes_of_the_run_with_their_stored_sign_in_and_keeps_those_of_people(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $tokens = ["Refresh-token-RUN{$token}-connected", "Refresh-token-RUN{$token}-deleted", "Refresh-token-RUN{$token}-person", "Refresh-token-RUN{$token}-failed"];

        $connected = MailAccount::factory()->microsoft()->enabled()->create(['name' => "Faktury Microsoft 365 {$token}441", 'ms_tenant' => 'scenario.test', 'secret' => $tokens[0], 'ms_account' => 'faktury@scenario.test']);
        $message = MailMessage::factory()->done()->create(['mail_account_id' => $connected->id]);
        $invoice = $this->item($connected, $message, "ms_{$token}442-invoice.pdf", 'dd/run44-invoice');
        $invoiceFile = $this->stored('dd/run44-invoice');
        $deleted = MailAccount::factory()->microsoft()->create(['name' => "Zrušené přihlášení {$token}443", 'ms_tenant' => 'scenario.test', 'secret' => $tokens[1]]);
        $deleted->delete();
        $notConnected = MailAccount::factory()->microsoft()->withoutSecret()->create(['name' => "Vzor Microsoft 365 {$token}444", 'ms_tenant' => 'scenario.test', 'ms_account' => null, 'ms_connected_at' => null]);

        $person = MailAccount::factory()->microsoft()->enabled()->create(['name' => 'Faktury Microsoft 365', 'secret' => $tokens[2]]);
        $personMessage = MailMessage::factory()->done()->create(['mail_account_id' => $person->id]);
        $failedFile = MailAccount::factory()->microsoft()->create(['name' => "Sdílená schránka {$token}421", 'ms_tenant' => 'scenario.test', 'secret' => $tokens[3]]);

        $cleanup = $this->cleanup($since, $token, ['44-microsoft-365.spec.ts' => 'passed', '42-other.spec.ts' => 'failed']);
        $output = $cleanup->getOutput();

        $this->assertSame(0, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('incoming items 1,', $output);
        $this->assertStringContainsString('mailboxes 3, mail records 1,', $output);
        $this->assertSame([$person->id, $failedFile->id], self::ids('mail_accounts'), 'The mailboxes of Microsoft 365 of the run go, also the deleted and the not connected one; those of a person and of the failed file stay.');
        $this->assertFalse(DB::table('mail_accounts')->whereIn('id', [$connected->id, $deleted->id, $notConnected->id])->exists(), 'No row stays, a soft-deleted one neither.');
        $this->assertSame([$personMessage->id], self::ids('mail_messages'));
        $this->assertFalse(DB::table('inbox_items')->where('id', $invoice)->exists());
        $this->assertFileDoesNotExist($invoiceFile);

        $left = DB::table('mail_accounts')->pluck('secret')->filter()->map(fn (mixed $raw): string => (string) MailAccount::currentEncrypter()->decrypt((string) $raw, false))->sort()->values()->all();
        $this->assertSame([$tokens[3], $tokens[2]], $left, 'No stored sign-in of a mailbox of the run is left; the person and the failed file keep theirs.');
        $this->assertSame('jan@contoso.test', MailAccount::query()->findOrFail($person->id)->ms_account);
    }

    public function test_a_mailbox_with_the_run_code_older_than_the_run_stops_the_cleanup(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $older = MailAccount::factory()->create(['name' => "Faktury e-mail {$token}411"]);
        DB::table('mail_accounts')->where('id', $older->id)->update(['created_at' => $since->copy()->subDay()]);
        $message = MailMessage::factory()->done()->create(['mail_account_id' => $older->id]);
        $item = $this->item($older, $message, "mail_{$token}412-faktura-1.pdf", 'cc/older-invoice');
        $file = $this->stored('cc/older-invoice');
        $run = MailAccount::factory()->create(['name' => "Druhá schránka {$token}413"]);

        $cleanup = $this->cleanup($since, $token);
        $output = $cleanup->getOutput();

        $this->assertSame(1, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('mailboxes 2', $output);
        $this->assertStringContainsString('Scenario cleanup stopped, nothing removed: refusing to remove mail_accounts created before the run started', $output);
        $this->assertSame([$older->id, $run->id], self::ids('mail_accounts'), 'A refused cleanup removes nothing.');
        $this->assertSame([$message->id], self::ids('mail_messages'));
        $this->assertSame([$item], self::ids('inbox_items'));
        $this->assertFileExists($file);
    }
}
