<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Extraction\InboxTextProcessor;
use App\Extraction\RetryExtraction;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractInboxItemText;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

class InboxTextExtractionTest extends TestCase
{
    use BuildsFileTexts, BuildsInbox, RefreshDatabase;

    private function processor(): InboxTextProcessor
    {
        return $this->app->make(InboxTextProcessor::class);
    }

    private function textOfItem(InboxItem $item): InboxItemText
    {
        return InboxItemText::query()->where('inbox_item_id', $item->id)->sole();
    }

    public function test_take_over_queues_the_extraction_and_the_classification_follows(): void
    {
        Queue::fake();

        $item = $this->newItem();

        Queue::assertPushed(ExtractInboxItemText::class, fn (ExtractInboxItemText $job) => $job->itemId === $item->id && $job->allowAssign);
        $this->assertSame(ExtractionStatus::Pending, $this->textOfItem($item)->status);

        $this->fakeExtractor((new FakeTextExtractor)->returns("Faktura\x00 – daňový  doklad"));
        (new ExtractInboxItemText($item->id, true))->handle($this->processor());

        $text = $this->textOfItem($item);
        $this->assertSame(ExtractionStatus::Done, $text->status);
        $this->assertSame(ExtractionMethod::TextLayer, $text->method);
        $this->assertSame('Faktura – daňový doklad', $this->processor()->text($item), 'Same normalization as attachments.');
        Queue::assertPushed(ClassifyInboxItem::class, fn (ClassifyInboxItem $job) => $job->itemId === $item->id && $job->allowAssign);
        $event = AuditEvent::query()->where('event', AuditEventType::InboxTextExtracted->value)->sole();
        $this->assertNull($event->actor_id);
        $this->assertStringNotContainsString('Faktura', (string) json_encode($event->context));
    }

    public function test_take_over_never_depends_on_the_extraction(): void
    {
        $this->mock(InboxTextProcessor::class, fn ($mock) => $mock->shouldReceive('enqueue')->andThrow(new \RuntimeException('queue down')));

        $item = $this->newItem();

        $this->assertSame(InboxItemStatus::New, $item->status);
    }

    public function test_failures_retry_transient_errors_and_end_permanent_ones(): void
    {
        Queue::fake();
        $item = $this->newItem();
        $fake = $this->fakeExtractor((new FakeTextExtractor)->fails(ExtractionError::Timeout)->fails(ExtractionError::Timeout)->fails(ExtractionError::Timeout));

        foreach ([1, 2] as $attempt) {
            try {
                $this->processor()->process($item->id);
                $this->fail('Expected a retry');
            } catch (RetryExtraction) {
                $this->assertSame(ExtractionStatus::Pending, $this->textOfItem($item)->status);
            }
        }
        $this->assertTrue($this->processor()->process($item->id));
        $this->assertSame(ExtractionStatus::Failed, $this->textOfItem($item)->status);
        $this->assertSame(ExtractionError::Timeout, $this->textOfItem($item)->error_code);
        $this->assertSame(3, count($fake->calls));
        $this->assertSame(['item_id' => $item->id, 'error_code' => 'timeout'], AuditEvent::query()->where('event', AuditEventType::InboxTextExtractionFailed->value)->sole()->context);

        $corrupt = $this->newItem('b.pdf');
        $this->fakeExtractor((new FakeTextExtractor)->fails(ExtractionError::CorruptFile));
        $this->assertTrue($this->processor()->process($corrupt->id));
        $this->assertSame(ExtractionStatus::Failed, $this->textOfItem($corrupt)->status);
    }

    public function test_a_deleted_file_of_an_item_fails_at_once_as_file_missing_and_the_classification_follows(): void
    {
        Queue::fake();
        $item = $this->newItem();
        Storage::disk('documents')->delete((string) $item->storage_key);
        $fake = $this->fakeExtractor();

        (new ExtractInboxItemText($item->id, false))->handle($this->processor());

        $text = $this->textOfItem($item);
        $this->assertSame([ExtractionStatus::Failed, ExtractionError::FileMissing, 1], [$text->status, $text->error_code, $text->attempts]);
        $this->assertSame([], $fake->calls);
        $this->assertSame(['item_id' => $item->id, 'error_code' => 'file_missing'], AuditEvent::query()->where('event', AuditEventType::InboxTextExtractionFailed->value)->sole()->context);
        Queue::assertPushed(ClassifyInboxItem::class, fn (ClassifyInboxItem $job) => $job->itemId === $item->id && ! $job->allowAssign);
    }

    public function test_a_type_the_extractor_does_not_read_and_disabled_extraction_are_skipped(): void
    {
        Queue::fake();
        $this->dropFixture('sample.docx', 'smlouva.docx');
        $this->scan();
        $docx = InboxItem::query()->sole();
        $this->fakeExtractor();

        $this->assertTrue($this->processor()->process($docx->id));
        $this->assertSame(ExtractionStatus::Skipped, $this->textOfItem($docx)->status);
        $this->assertSame(ExtractionError::UnsupportedType, $this->textOfItem($docx)->error_code);

        config(['contexico.extraction.enabled' => false]);
        $pdf = $this->newItem();
        $this->assertTrue($this->processor()->process($pdf->id));
        $this->assertSame(ExtractionError::ExtractionDisabled, $this->textOfItem($pdf)->error_code);
    }

    public function test_limits_of_milestone_5_apply_and_temporary_files_are_removed(): void
    {
        Queue::fake();
        config(['contexico.extraction.max_text_bytes' => 10, 'contexico.extraction.temp_dir' => storage_path('framework/testing/inbox-tmp-'.getmypid())]);
        $item = $this->newItem();
        $this->fakeExtractor((new FakeTextExtractor)->returns('0123456789abcdef'));

        $this->processor()->process($item->id);

        $this->assertSame('0123456789', $this->processor()->text($item));
        $this->assertTrue($this->textOfItem($item)->content_truncated);
        $this->assertSame([], File::directories(storage_path('framework/testing/inbox-tmp-'.getmypid())));
        File::deleteDirectory(storage_path('framework/testing/inbox-tmp-'.getmypid()));
    }

    public function test_text_of_a_discarded_or_filed_item_is_never_written(): void
    {
        Queue::fake();
        $item = $this->newItem();
        $this->fakeExtractor((new FakeTextExtractor)->returns('tajný text')->during(function () use ($item): void {
            InboxItem::query()->whereKey($item->id)->update(['status' => InboxItemStatus::Discarded->value]);
        }));

        $this->processor()->process($item->id);

        $this->assertSame(ExtractionStatus::Removed, $this->textOfItem($item)->status);
        $this->assertNull($this->processor()->text($item));
    }

    public function test_remove_clears_the_text(): void
    {
        Queue::fake();
        $item = $this->newItem();
        $this->fakeExtractor((new FakeTextExtractor)->returns('obsah'));
        $this->processor()->process($item->id);

        $this->processor()->remove($item);

        $this->assertSame(ExtractionStatus::Removed, $this->textOfItem($item)->status);
        $this->assertNull(InboxItemText::query()->where('inbox_item_id', $item->id)->value('content'));
    }

    public function test_failed_job_marks_the_text_and_still_classifies(): void
    {
        Queue::fake();
        $item = $this->newItem();
        $this->textOfItem($item)->forceFill(['status' => ExtractionStatus::Processing])->save();

        (new ExtractInboxItemText($item->id, true))->failed();

        $this->assertSame(ExtractionStatus::Failed, $this->textOfItem($item)->status);
        Queue::assertPushed(ClassifyInboxItem::class);
    }
}
