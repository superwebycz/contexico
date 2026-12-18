<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Enums\SuggestionStatus;
use App\Extraction\InboxTextProcessor;
use App\Inbox\InboxConfig;
use App\Inbox\InboxScanner;
use App\Inbox\InboxSources;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractInboxItemText;
use App\MailImport\MailboxHealth;
use App\Models\ArchiveCheckRun;
use App\Models\InboxItem;
use App\Models\InboxItemSuggestion;
use App\Models\MailAccount;
use App\Models\User;
use App\System\ArchiveCheck;
use App\System\Doctor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsMailFetch;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 30, part B (T15, refinements 10 and 14, R1): the inbox in operation with email only. Without INBOX_PATH the
 * items of a mailbox are taken over, their text is read and the rules suggest; the import status, the System status,
 * the doctor and the archive check show them. "Inbox in operation" is the folder or a switched-on mailbox; the row of
 * mailboxes in the doctor stands before Archiv and is ok or a warning, never an error; the list of failed items tells
 * the source and the message of an item from email.
 */
class MailImportOperationTest extends TestCase
{
    use BuildsClassification, BuildsFileTexts, BuildsMailFetch, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.inbox.enabled' => false, 'contexico.inbox.path' => '', 'contexico.thumbnails.enabled' => false]);
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    /**
     * The rows of the doctor in their order, and the row of the mailboxes translated in $locale.
     *
     * @return array{keys: list<string>, row: array{area: string, key: string, status: string, params: array<string, string|int>}, message: string, advice: string}
     */
    private function doctor(string $locale = 'cs'): array
    {
        app()->setLocale($locale);
        $checks = app(Doctor::class)->run();
        $row = collect($checks)->firstWhere('key', 'mailboxes');
        $this->assertIsArray($row);
        $message = __('dms.system.checks.mailboxes.'.($row['status'] === 'ok' ? 'ok' : 'problem'), $row['params']);
        $advice = __('dms.system.checks.mailboxes.advice', $row['params']);
        app()->setLocale('cs');

        return ['keys' => array_column($checks, 'key'), 'row' => $row, 'message' => $message, 'advice' => $advice];
    }

    public function test_an_installation_with_email_only_takes_items_over_reads_their_text_suggests_and_shows_them_everywhere(): void
    {
        $queue = Queue::fake();
        $this->fakeExtractor((new FakeTextExtractor)->returns("Faktura – daňový doklad\n"));
        $rule = $this->classificationRule('Faktury', [['text', 'contains_any', 'daňový doklad']]);
        $account = $this->mailbox(['name' => 'Faktury e-mailem']);
        $this->deliverPdfs(1, ['faktura.pdf'], $this->sender('invoices@acme.example', 'Faktura RUN listopad'));
        $this->deliver(2, [$this->body('1'), $this->attachment('2', 'podvrh.pdf')], ['2' => $this->fixture('program.exe')], $this->sender('dodavatel@example.test', 'Podvrh RUN', null, 'Dodavatel'));
        $this->assertFalse(app(InboxConfig::class)->enabled());
        $this->assertTrue(app(InboxSources::class)->active(), 'A switched-on mailbox puts the inbox in operation without INBOX_PATH (R1).');

        $this->assertSame(['ok', 2, 1, 1], array_values(array_intersect_key($this->fetchMail(), array_flip(['result', 'messages', 'items', 'failed']))));
        $this->assertSame('disabled', app(InboxScanner::class)->run()['result'], 'The scan of the folder stays off and never touches the items of the mailbox.');

        $item = InboxItem::query()->where('original_name', 'faktura.pdf')->sole();
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }
        foreach ($queue->pushed(ClassifyInboxItem::class) as $job) {
            $job->handle($this->app->make(InboxClassifier::class));
        }
        $this->assertSame([InboxItemStatus::New, 'done'], [$item->refresh()->status, $item->text?->status->value]);
        $suggestion = InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame([SuggestionStatus::Suggested, $rule->id], [$suggestion->status, $suggestion->rule_id], 'The rules suggest as for a file of the folder.');

        $status = $this->getJson('/api/admin/inbox/status')->assertOk()->json('data');
        $this->assertSame([false, '', true, []], [$status['enabled'], $status['path'], $status['active'], $status['problems']]);
        $this->assertSame(['importing' => 0, 'new' => 1, 'converted' => 0, 'discarded' => 0, 'failed' => 1], $status['counts']);
        $failed = InboxItem::query()->where('original_name', 'podvrh.pdf')->sole();
        $this->assertSame([[
            'id' => $failed->id, 'original_name' => 'podvrh.pdf', 'error_code' => 'unsupported_type', 'attempts' => 0, 'archive' => null,
            'source' => ['kind' => 'mail', 'from' => ['address' => 'dodavatel@example.test', 'name' => 'Dodavatel'], 'subject' => 'Podvrh RUN', 'mailbox' => ['id' => $account->id, 'name' => 'Faktury e-mailem']],
            'retryable' => false,
        ]], array_map(fn (array $row) => array_diff_key($row, ['updated_at' => true]), $status['failed']));

        $system = $this->getJson('/api/admin/system-status')->assertOk()->json('data');
        $this->assertSame(['enabled' => 1, 'errors' => 0, 'warnings' => 0, 'last_run_at' => $account->refresh()->last_run_at?->toIso8601String()], $system['mail']);
        $this->assertSame(['documents', 'files', 'queued_jobs', 'failed_jobs', 'inbox_new', 'active_modules'], array_keys($system['counts']), 'The state of mailboxes is outside counts.');
        $checks = collect((array) $system['checks']);
        $this->assertSame(['mail', 'mailboxes', 'ok', 'Zapnuté e-mailové schránky: 1, poslední stažení bez chyby.', null], [$checks->get($checks->count() - 2)['area'], $checks->get($checks->count() - 2)['key'], $checks->get($checks->count() - 2)['status'], $checks->get($checks->count() - 2)['message'], $checks->get($checks->count() - 2)['advice']]);
        $this->assertSame('archive_check', $checks->last()['key'], 'Archiv stays last.');
        $this->actingAs($this->admin, 'web')->get('/system')->assertOk()->assertSee('Poslední stažení e-mailu')->assertSee('id="system-last-mail"', false);
        $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk()->assertSee('id="inbox-inactive"', false)->assertSee('data-action="fetch"', false);

        $check = app(ArchiveCheck::class);
        $run = $check->start(ArchiveCheckRun::FULL, 'terminal', null);
        $this->assertNotNull($run);
        $this->assertTrue($check->advance($run));
        $run->refresh();
        $this->assertSame([ArchiveCheckRun::DONE, []], [$run->status, (array) ($run->counts['kinds'] ?? [])], 'No finding of an original: an item from email has none (T15).');
        $this->assertContains(ArchiveCheck::SKIPPED_INBOX_OFF, (array) ($run->counts['skipped'] ?? []));
        $this->assertNotNull(DB::table('inbox_items')->where('id', $item->id)->value('verified_at'), 'Its stored file and its content are verified.');

        $this->deleteJson("/api/admin/mail-accounts/{$account->id}")->assertNoContent();
        $after = $this->getJson('/api/admin/inbox/status')->assertOk()->json('data');
        $this->assertFalse($after['active'], 'No folder and no switched-on mailbox: the inbox has no automatic source.');
        $this->assertSame(['id' => $account->id, 'name' => 'Faktury e-mailem'], $after['failed'][0]['source']['mailbox'], 'The name of a deleted mailbox stays on its items.');
    }

    public function test_the_row_of_mailboxes_is_ok_or_a_warning_never_an_error_and_stands_before_archiv(): void
    {
        $none = $this->doctor();
        $this->assertSame(['mail', 'mailboxes', 'ok', 'Žádná e-mailová schránka.'], [$none['row']['area'], $none['row']['key'], $none['row']['status'], $none['message']], 'A fresh installation: ok, install-check stays green (T15).');
        $this->assertSame('No mailbox.', $this->doctor('en')['message']);
        $this->assertSame(['mailboxes', 'archive_check'], array_slice($none['keys'], -2), 'Before Archiv, which stays last.');
        $this->assertSame(['E-mailové schránky', 'Mailboxes'], [__('dms.system.areas.mail'), __('dms.system.areas.mail', [], 'en')]);

        $off = $this->mailbox(['enabled' => false, 'last_error' => 'login_failed', 'last_error_at' => Carbon::now()]);
        $this->assertSame(['ok', 'Žádná e-mailová schránka není zapnutá (schránky: 1).'], [$this->doctor()['row']['status'], $this->doctor()['message']], 'A switched-off mailbox is not fetched: its old error does not warn.');

        $healthy = $this->mailbox(['notice' => 'renumbered']);
        $this->assertSame(['ok', 'Zapnuté e-mailové schránky: 1, poslední stažení bez chyby.'], [$this->doctor()['row']['status'], $this->doctor()['message']], 'renumbered is only information.');
        $this->assertSame('Mailboxes switched on: 1, the last fetch without an error.', $this->doctor('en')['message']);

        $failing = $this->mailbox(['last_error' => 'connect_failed', 'last_error_at' => Carbon::now(), 'notice' => 'action_failed']);
        $warned = $this->doctor();
        $this->assertSame(['warning', 'E-mailové schránky s chybou: 1, s varováním: 0 (zapnuté: 2).'], [$warned['row']['status'], $warned['message']], 'A mailbox counts once.');
        $this->assertSame('Chybu nebo varování každé schránky ukazuje Administrace → Import, E-mailové schránky; co dělat, popisuje příručka správce v kapitole Import z e-mailu.', $warned['advice']);
        $this->assertSame('Mailboxes with an error: 1, with a warning: 0 (switched on: 2).', $this->doctor('en')['message']);
        $this->assertFalse(Doctor::failed([$warned['row']]), 'Never an error: contexico:doctor never ends with 1 because of a mailbox.');

        foreach (['action_failed', 'move_unsupported'] as $notice) {
            $failing->forceFill(['last_error' => null, 'notice' => $notice])->save();
            $this->assertSame(['warning', 'E-mailové schránky s chybou: 0, s varováním: 1 (zapnuté: 2).'], [$this->doctor()['row']['status'], $this->doctor()['message']], $notice);
        }
        $failing->forceFill(['notice' => null])->save();
        $this->assertSame('ok', $this->doctor()['row']['status'], 'The warning disappears after the first successful run (refinement 10).');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $lost = $this->doctor();
        $this->assertSame(['warning', 'E-mailové schránky s chybou: 0, s varováním: 3 (zapnuté: 2).'], [$lost['row']['status'], $lost['message']], 'An unreadable secret warns for every mailbox, switched on or off (H10).');
        $this->assertSame(['enabled' => 2, 'errors' => 0, 'warnings' => 3], array_intersect_key($this->getJson('/api/admin/system-status')->assertOk()->json('data.mail'), ['enabled' => true, 'errors' => true, 'warnings' => true]), 'The System status answers instead of failing after the loss of APP_KEY.');
        $this->assertSame([$off->id, $healthy->id, $failing->id], MailAccount::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_before_the_migration_nothing_is_read_and_the_row_is_ok(): void
    {
        $this->mailbox(['last_error' => 'connect_failed']);
        Schema::shouldReceive('hasTable')->andReturn(false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertSame(['mailboxes' => 0, 'enabled' => 0, 'errors' => 0, 'warnings' => 0, 'last_run_at' => null], app(MailboxHealth::class)->summary());
        $this->assertSame(0, app(InboxSources::class)->enabledMailboxes());
        $this->assertFalse(app(InboxSources::class)->active());
        $this->assertSame([], $queries, 'contexico:install runs the doctor on an empty database.');
        $this->assertSame(['ok', 'Žádná e-mailová schránka.'], [$this->doctor()['row']['status'], $this->doctor()['message']]);
    }

    public function test_the_inbox_is_in_operation_with_the_folder_or_a_switched_on_mailbox_and_the_list_of_failures_tells_the_source(): void
    {
        $sources = app(InboxSources::class);
        $this->assertFalse($sources->active());
        config(['contexico.inbox.enabled' => true, 'contexico.inbox.path' => '/srv/prichozi']);
        $this->assertTrue($sources->active(), 'The folder alone.');
        config(['contexico.inbox.enabled' => false]);

        $off = $this->mailbox(['enabled' => false]);
        $this->assertFalse($sources->active(), 'A switched-off mailbox takes nothing in.');
        $on = $this->mailbox(['name' => 'Smlouvy']);
        $this->assertSame([true, 1], [$sources->active(), $sources->enabledMailboxes()]);
        $on->delete();
        $this->assertFalse($sources->active(), 'A deleted mailbox takes nothing in.');

        $folder = new InboxItem;
        $folder->forceFill(['status' => InboxItemStatus::Failed, 'original_name' => 'ze-slozky.pdf', 'source_name' => 'ze-slozky.pdf', 'source_fingerprint' => hash('sha256', 'f'), 'error_code' => InboxError::StorageFailed, 'attempts' => 1, 'archive_kind' => InboxItem::ARCHIVE_PROCESSED, 'archive_path' => '2026/11/ze-slozky.pdf'])->save();
        $mail = new InboxItem;
        $mail->forceFill(['status' => InboxItemStatus::Failed, 'original_name' => 'z-posty.pdf', 'source_name' => 'mail:'.$off->id.'/1/1/2', 'source_fingerprint' => hash('sha256', 'm'), 'error_code' => InboxError::StorageFailed, 'attempts' => 0,
            'source_kind' => InboxItem::SOURCE_MAIL, 'mail_account_id' => $off->id, 'mail_from_address' => null, 'mail_from_name' => 'Jen jméno', 'mail_subject' => null])->save();

        $rows = collect((array) $this->getJson('/api/admin/inbox/status')->assertOk()->json('data.failed'))->keyBy('original_name');
        $this->assertSame([['kind' => 'folder'], 'processed', true], [$rows['ze-slozky.pdf']['source'], $rows['ze-slozky.pdf']['archive'], $rows['ze-slozky.pdf']['retryable']]);
        $this->assertSame([['kind' => 'mail', 'from' => ['address' => null, 'name' => 'Jen jméno'], 'subject' => null, 'mailbox' => ['id' => $off->id, 'name' => $off->name]], false], [$rows['z-posty.pdf']['source'], $rows['z-posty.pdf']['retryable']], 'Never retried, whatever its code (T8).');
        $this->assertStringNotContainsString('2026/11/', (string) json_encode($rows->all()), 'Archive paths never leave the server.');

        $page = $this->actingAs($this->admin, 'web')->get('/inbox/import')->assertOk();
        $page->assertDontSee('dms.inbox.import.source');
        $page->assertSee('<th>Zdroj</th>', false)->assertSee('data-source', false)->assertSee('data-origin', false);
    }
}
