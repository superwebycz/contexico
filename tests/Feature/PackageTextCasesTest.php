<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\BuildsPackageTextCases;
use Tests\Concerns\PackageTextCases;
use Tests\TestCase;

/**
 * The verification set of milestone 27 for contexico:index-files --skipped: every case is what it claims, the cases
 * marked for --skipped are exactly those refinement 13 describes, and the run without options keeps today's behaviour.
 */
class PackageTextCasesTest extends TestCase
{
    use BuildsPackageTextCases, RefreshDatabase;

    public function test_every_attachment_case_is_in_the_state_it_claims(): void
    {
        $cases = $this->buildPackageTextCases();

        $this->assertSame(array_keys(PackageTextCases::ATTACHMENTS), array_keys($cases->attachments));
        foreach (PackageTextCases::ATTACHMENTS as $name => $case) {
            $file = DocumentFile::query()->findOrFail($cases->attachments[$name]->id);
            $text = DocumentFileText::query()->where('document_file_id', $file->id)->first();

            $this->assertSame($cases->document->id, $file->document_id, $name);
            $this->assertSame($case['mime'], $file->mime_type, $name);
            $this->assertSame($case['active'], $file->removed_at === null, $name);
            $this->assertSame($case['status'], $text?->status, $name);
            $this->assertSame($case['error'], $text?->error_code, $name);
        }
        $selectedTypes = array_values(array_unique(array_map(fn (DocumentFile $file) => $file->mime_type, DocumentFile::query()->whereIn('id', $cases->selectedAttachmentIds())->get()->all())));
        $this->assertEqualsCanonicalizing(array_values(PackageTextCases::OFFICE_MIME_TYPES), $selectedTypes, 'Every format of decision 1 has an attachment --skipped takes.');
    }

    public function test_every_incoming_item_case_is_in_the_state_it_claims(): void
    {
        $cases = $this->buildPackageTextCases();

        $this->assertSame(array_keys(PackageTextCases::ITEMS), array_keys($cases->items));
        foreach (PackageTextCases::ITEMS as $name => $case) {
            $item = InboxItem::query()->findOrFail($cases->items[$name]->id);
            $text = InboxItemText::query()->where('inbox_item_id', $item->id)->sole();

            $this->assertSame($case['state'], $item->status, $name);
            $this->assertSame($case['mime'], $item->mime_type, $name);
            $this->assertNotNull($item->storage_key, $name);
            $this->assertSame($case['assigned'] ? $cases->assignee->id : null, $item->assigned_to, $name);
            $this->assertSame($case['status'], $text->status, $name);
            $this->assertSame($case['error'], $text->error_code, $name);
        }
        foreach (InboxItemStatus::cases() as $state) {
            $this->assertNotSame([], array_filter(PackageTextCases::ITEMS, fn (array $case) => $case['state'] === $state), "The set has an item in the state {$state->value}.");
        }
        foreach ($cases->selectedItemIds() as $id) {
            $this->assertTrue((new UniqueLock(Cache::driver()))->acquire(new ExtractInboxItemText($id, false)), 'No lock of the take-over keeps a new text job of the item from being queued.');
        }
    }

    public function test_the_cases_for_the_skipped_option_are_exactly_those_of_refinement_13(): void
    {
        $cases = $this->buildPackageTextCases();

        $attachments = DB::table('document_files')
            ->join('document_file_texts', 'document_file_texts.document_file_id', '=', 'document_files.id')
            ->whereNull('document_files.removed_at')
            ->whereIn('document_files.mime_type', array_values(PackageTextCases::OFFICE_MIME_TYPES))
            ->where('document_file_texts.status', ExtractionStatus::Skipped->value)
            ->where('document_file_texts.error_code', ExtractionError::UnsupportedType->value)
            ->orderBy('document_files.id')->pluck('document_files.id')->map(fn ($id) => (int) $id)->all();
        $items = DB::table('inbox_items')
            ->join('inbox_item_texts', 'inbox_item_texts.inbox_item_id', '=', 'inbox_items.id')
            ->where('inbox_items.status', InboxItemStatus::New->value)
            ->whereIn('inbox_items.mime_type', array_values(PackageTextCases::OFFICE_MIME_TYPES))
            ->where(fn ($query) => $query
                ->where(fn ($skipped) => $skipped->where('inbox_item_texts.status', ExtractionStatus::Skipped->value)->where('inbox_item_texts.error_code', ExtractionError::UnsupportedType->value))
                ->orWhere(fn ($failed) => $failed->where('inbox_item_texts.status', ExtractionStatus::Failed->value)->where('inbox_item_texts.error_code', ExtractionError::BinaryMissing->value)))
            ->orderBy('inbox_items.id')->pluck('inbox_items.id')->map(fn ($id) => (int) $id)->all();

        $this->assertSame($cases->selectedAttachmentIds(), $attachments);
        $this->assertSame($cases->selectedItemIds(), $items);
        $this->assertSame([], array_intersect($cases->selectedAttachmentIds(), $cases->ignoredAttachmentIds()));
        $this->assertSame([], array_intersect($cases->selectedItemIds(), $cases->ignoredItemIds()));
        $this->assertCount(DocumentFile::query()->count(), [...$cases->selectedAttachmentIds(), ...$cases->ignoredAttachmentIds()]);
        $this->assertCount(InboxItem::query()->count(), [...$cases->selectedItemIds(), ...$cases->ignoredItemIds()]);
    }

    public function test_the_run_without_options_queues_attachments_without_text_or_failed_and_leaves_incoming_items_alone(): void
    {
        $cases = $this->buildPackageTextCases();
        $queuedIds = $cases->queuedByDefaultIds();
        $otherTexts = DB::table('document_file_texts')->whereNotIn('document_file_id', $queuedIds)->orderBy('id')->get()->all();
        $items = DB::table('inbox_items')->orderBy('id')->get()->all();
        $itemTexts = DB::table('inbox_item_texts')->orderBy('id')->get()->all();
        $queue = Queue::fake();

        $command = $this->artisan('contexico:index-files');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput('Queued 2 attachment(s), recalculated search text of 1 document(s).')->assertSuccessful()->run();

        $pushed = $queue->pushed(ExtractFileText::class)->map(fn (ExtractFileText $job) => $job->fileId)->sort()->values()->all();
        $this->assertSame($queuedIds, $pushed);
        Queue::assertNotPushed(ExtractInboxItemText::class);
        foreach ($queuedIds as $id) {
            $text = DocumentFileText::query()->where('document_file_id', $id)->sole();
            $this->assertSame(ExtractionStatus::Pending, $text->status);
            $this->assertSame(0, $text->attempts);
            $this->assertNull($text->error_code);
        }
        $this->assertEquals($otherTexts, DB::table('document_file_texts')->whereNotIn('document_file_id', $queuedIds)->orderBy('id')->get()->all(), 'Skipped, done, pending and removed attachments stay as they are.');
        $this->assertEquals($items, DB::table('inbox_items')->orderBy('id')->get()->all(), 'The command never touches incoming items.');
        $this->assertEquals($itemTexts, DB::table('inbox_item_texts')->orderBy('id')->get()->all());
    }
}
