<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxImporter;
use App\Inbox\InboxScanner;
use App\Jobs\RetryInboxItem;
use App\MailImport\MailboxFetch;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use LogicException;
use RuntimeException;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsMailFetch;
use Tests\TestCase;

/**
 * Milestone 30, part B (T9, H1): items from email and files of the watched folder share only the end of the take-over
 * (InboxImporter::intake() and markFailed()). The import from the folder never takes an item from email: the recovery,
 * the take-over by fingerprint, resume and the manual retry leave it alone, so an item from email can never take a
 * file out of the watched folder; a mail item is never retryable.
 */
class MailImportSeparationTest extends TestCase
{
    use BuildsInbox, BuildsMailFetch, RefreshDatabase;

    public function test_h1_a_mail_item_never_takes_a_file_of_the_watched_folder_through_the_recovery(): void
    {
        config(['contexico.inbox.settle_seconds' => 30]);
        $account = MailAccount::factory()->create();
        $item = $this->mailItem($account, ['source_name' => 'faktura.pdf']);
        $this->travel(11)->minutes();
        $this->drop('faktura.pdf', $this->fixture('sample.pdf'), 0);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });

        $summary = app(InboxScanner::class)->run();

        $this->assertSame(['faktura.pdf'], $this->rootFiles(), 'The file stays in the watched folder (a fresh file is no candidate of the scan yet).');
        $item->refresh();
        $this->assertSame([InboxItemStatus::Importing, null, null, null], [$item->status, $item->archive_kind, $item->archive_path, $item->storage_key]);
        $this->assertSame([0, 0, 0], [$summary['recovered'], $summary['failed'], $summary['imported']], 'The recovery of the folder never looks at an item from email.');
        $this->assertSame([], $logged);
        $this->assertSame(1, InboxItem::query()->count());
    }

    public function test_h1_the_take_over_by_fingerprint_never_finds_a_mail_item(): void
    {
        $account = MailAccount::factory()->create();
        $path = $this->drop('faktura.pdf', $this->fixture('sample.pdf'));
        $mtime = (int) filemtime($path);
        $item = $this->mailItem($account, ['source_name' => 'faktura.pdf', 'source_fingerprint' => InboxImporter::fingerprint('faktura.pdf', (int) filesize($path), $mtime)]);

        $summary = $this->scan();

        $this->assertSame(1, $summary['imported']);
        $folder = InboxItem::query()->where('source_kind', InboxItem::SOURCE_FOLDER)->sole();
        $this->assertSame([InboxItemStatus::New, 'faktura.pdf'], [$folder->status, $folder->original_name], 'The file goes to a new item of the folder.');
        $item->refresh();
        $this->assertSame([InboxItemStatus::Importing, null, null, InboxItem::SOURCE_MAIL], [$item->status, $item->archive_path, $item->storage_key, $item->source_kind], 'The item from email is untouched.');
    }

    public function test_resume_refuses_a_mail_item_and_moves_nothing(): void
    {
        $item = $this->mailItem(MailAccount::factory()->create(), ['source_name' => 'faktura.pdf']);
        $this->drop('faktura.pdf', $this->fixture('sample.pdf'));

        try {
            app(InboxImporter::class)->resume($item);
            $this->fail('resume() must refuse an item from email.');
        } catch (LogicException $e) {
            $this->assertSame('An item from email is finished only by the fetch of its mailbox (milestone 30, T9).', $e->getMessage());
        }

        $this->assertSame(['faktura.pdf'], $this->rootFiles());
        $this->assertSame(InboxItemStatus::Importing, $item->refresh()->status);
    }

    public function test_a_mail_item_is_never_retried_and_never_offered_for_a_retry(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $mail = $this->mailItem(MailAccount::factory()->create(), ['status' => InboxItemStatus::Failed, 'error_code' => InboxError::StorageFailed, 'source_name' => 'faktura.pdf']);
        $folder = $this->mailItem(null, ['source_kind' => InboxItem::SOURCE_FOLDER, 'status' => InboxItemStatus::Failed, 'error_code' => InboxError::StorageFailed, 'source_fingerprint' => hash('sha256', 'folder')]);
        Sanctum::actingAs($admin);

        $this->assertFalse($this->getJson("/api/inbox/$mail->id")->assertOk()->json('data.permissions.retry'), 'T8: never, whatever the code.');
        $this->assertTrue($this->getJson("/api/inbox/$folder->id")->assertOk()->json('data.permissions.retry'));
        $failed = $this->getJson('/api/admin/inbox/status')->assertOk()->json('data.failed');
        $retryable = is_array($failed) ? array_column($failed, 'retryable', 'id') : [];
        $this->assertSame([false, true], [$retryable[$mail->id] ?? null, $retryable[$folder->id] ?? null]);

        $this->postJson("/api/inbox/$mail->id/retry")->assertStatus(409);
        $this->assertSame([InboxItemStatus::Failed, 0], [$mail->refresh()->status, AuditEvent::query()->where('event', AuditEventType::InboxItemRetryRequested->value)->count()]);
        Queue::assertNothingPushed();
        $this->postJson("/api/inbox/$folder->id/retry")->assertStatus(202);

        $mail->forceFill(['status' => InboxItemStatus::Importing, 'error_code' => null])->save();
        $this->drop('faktura.pdf', $this->fixture('sample.pdf'));
        (new RetryInboxItem($mail->id))->handle(app(InboxImporter::class));
        $this->assertSame([InboxItemStatus::Importing, null], [$mail->refresh()->status, $mail->archive_path], 'The job of the folder skips an item from email.');
        $this->assertSame(['faktura.pdf'], $this->rootFiles());
    }

    public function test_a_failed_final_transaction_keeps_the_item_and_the_storage_clean_on_both_paths(): void
    {
        AuditEvent::creating(function (AuditEvent $event): void {
            if ($event->event === AuditEventType::InboxItemImported->value) {
                throw new RuntimeException('the database refused the commit');
            }
        });
        $this->drop('faktura.pdf', $this->fixture('sample.pdf'));
        $this->scan();
        $folder = InboxItem::query()->sole();
        $this->assertSame([InboxItemStatus::Failed, InboxError::Unexpected, null], [$folder->status, $folder->error_code, $folder->storage_key], 'The folder records the failed commit as unexpected, as before (T9).');
        $this->assertFileExists($this->processed($folder), 'Its file stays in the archive for a retry.');
        $this->assertSame([], Storage::disk('documents')->allFiles(), 'The stored copy is discarded.');

        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->fetchMail();

        $mail = InboxItem::query()->where('source_kind', InboxItem::SOURCE_MAIL)->sole();
        $this->assertSame([InboxItemStatus::Importing, null, 'server_error'], [$mail->status, $mail->storage_key, $account->refresh()->last_error], 'Email lets the failure end the run; the next run finishes the item.');
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_the_audit_of_a_folder_item_keeps_its_exact_context_and_a_mail_item_adds_only_the_id_of_its_mailbox(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->drop('faktura.pdf', $this->fixture('sample.pdf'));
        $this->scan();
        $folder = InboxItem::query()->sole();
        $account = $this->mailbox();
        $this->deliverPdfs(1, ['a.pdf']);
        $this->fetchMail();
        $mail = InboxItem::query()->where('source_kind', InboxItem::SOURCE_MAIL)->sole();

        $contexts = AuditEvent::query()->where('event', AuditEventType::InboxItemImported->value)->orderBy('id')->pluck('context')->all();
        $this->assertSame([['item_id' => $folder->id, 'size' => $folder->size_bytes, 'mime_type' => 'application/pdf'], ['item_id' => $mail->id, 'size' => $mail->size_bytes, 'mime_type' => 'application/pdf', 'mail_account_id' => $account->id]], $contexts);
        $this->assertSame([InboxItem::SOURCE_FOLDER, InboxItem::SOURCE_MAIL], [$folder->source_kind, $mail->source_kind]);
        $this->assertSame(MailboxFetch::fingerprint($account->id, 1, 'INBOX', 1, 1, '2'), $mail->source_fingerprint);
        $this->assertNotSame(InboxImporter::fingerprint('a.pdf', (int) $mail->size_bytes, Carbon::now()->getTimestamp()), $mail->source_fingerprint);
    }

    /**
     * An item from email being taken over, created directly; $attributes override the defaults.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function mailItem(?MailAccount $account, array $attributes = []): InboxItem
    {
        $item = new InboxItem;
        $item->forceFill([
            'status' => InboxItemStatus::Importing,
            'original_name' => 'faktura.pdf',
            'source_name' => 'mail:'.($account->id ?? 0).'/1/1/7/2',
            'source_fingerprint' => MailboxFetch::fingerprint($account->id ?? 0, 1, 'INBOX', 1, 7, '2'),
            'source_kind' => InboxItem::SOURCE_MAIL,
            'mail_account_id' => $account?->id,
            'attempts' => 0,
            ...$attributes,
        ])->save();

        return $item;
    }
}
