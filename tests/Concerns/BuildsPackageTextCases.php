<?php

namespace Tests\Concerns;

use App\Enums\ExtractionStatus;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Jobs\ExtractInboxItemText;
use App\Models\InboxItemText;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;

/**
 * The verification set of milestone 27 (part 0 of the brief, refinement 13, T12) in the test database, built through
 * the helpers of the earlier milestones: one document with an attachment for every case of
 * PackageTextCases::ATTACHMENTS and an incoming item for every case of PackageTextCases::ITEMS, taken over from the
 * watched folder of BuildsInbox.
 *
 * Text rows are written directly in the claimed state, never by the extraction, so the set means the same after
 * milestone 27 reads the Office formats. Some rows no version of the application produces and the set writes them
 * directly: attachments and items of the types pptx, odt, ods, odp and the old Word format (FileTypes rejects them by
 * the extension before the content; their stored bytes are a placeholder, the items are taken over as docx and get
 * the MIME type afterwards) and the text rows of items that are not new (filing and discarding mark the text removed).
 * The unique locks of the text jobs the take-over dispatched are released, as on an instance whose worker ran them.
 */
trait BuildsPackageTextCases
{
    use BuildsDocuments, BuildsFileTexts, BuildsInbox;

    /** Builds the whole verification set and returns its records by case name. */
    protected function buildPackageTextCases(): PackageTextCases
    {
        $admin = User::factory()->admin()->create();
        $assignee = User::factory()->create();
        $document = $this->makeDocument($admin);

        $attachments = [];
        foreach (PackageTextCases::ATTACHMENTS as $name => $case) {
            $file = $this->storedFile($document, self::packageCaseContent($case['mime']), $case['mime'], $name.'.'.self::packageCaseExtension($case['mime']));

            if ($case['status'] !== null) {
                $this->textFor($file, self::packageCaseText($case['status']) + ['error_code' => $case['error']]);
            }

            if (! $case['active']) {
                $file->forceFill(['removed_at' => now()])->save();
            }

            $attachments[$name] = $file;
        }

        $items = [];
        foreach (PackageTextCases::ITEMS as $name => $case) {
            $extension = self::packageCaseExtension($case['mime']);
            $takenAs = in_array($extension, ['docx', 'xlsx', 'pdf'], true) ? $extension : 'docx';
            $item = $this->newItem($name.'.'.$takenAs, 'sample.'.$takenAs);
            (new UniqueLock(Cache::driver()))->release(new ExtractInboxItemText($item->id));

            if ($takenAs !== $extension) {
                $item->forceFill(['mime_type' => $case['mime'], 'original_name' => $name.'.'.$extension])->save();
            }

            InboxItemText::query()->where('inbox_item_id', $item->id)->sole()->forceFill(self::packageCaseText($case['status']) + ['error_code' => $case['error']])->save();

            if ($case['assigned']) {
                $item->forceFill(['assigned_to' => $assignee->id, 'assigned_by' => $admin->id, 'assigned_at' => now()])->save();
            }

            $item->forceFill(match ($case['state']) {
                InboxItemStatus::Converted => ['status' => $case['state'], 'document_id' => $document->id, 'converted_by' => $admin->id, 'converted_at' => now()],
                InboxItemStatus::Failed => ['status' => $case['state'], 'error_code' => InboxError::Unexpected],
                default => ['status' => $case['state']],
            })->save();

            $items[$name] = $item;
        }

        return new PackageTextCases($admin, $assignee, $document, $attachments, $items);
    }

    /**
     * Columns of a text row in the given status, as the extraction leaves them (the error code comes from the case).
     *
     * @return array<string, mixed>
     */
    private static function packageCaseText(ExtractionStatus $status): array
    {
        return match ($status) {
            ExtractionStatus::Done => ['status' => $status, 'content' => 'Smlouva o dílo 2026', 'content_truncated' => false, 'attempts' => 1, 'finished_at' => now()],
            ExtractionStatus::Failed => ['status' => $status, 'content' => null, 'attempts' => 3, 'finished_at' => now()],
            ExtractionStatus::Pending => ['status' => $status, 'content' => null, 'attempts' => 0, 'finished_at' => null],
            default => ['status' => $status, 'content' => null, 'attempts' => 1, 'finished_at' => now()],
        };
    }

    /** File extension of a case's MIME type: one of the package formats, pdf, or doc for the old Word format. */
    private static function packageCaseExtension(string $mime): string
    {
        $extension = array_search($mime, PackageTextCases::OFFICE_MIME_TYPES, true);

        return match (true) {
            is_string($extension) => $extension,
            $mime === PackageTextCases::PDF => 'pdf',
            default => 'doc',
        };
    }

    /**
     * Bytes of the stored attachment: the fixture of the type where one exists, otherwise a placeholder.
     */
    private static function packageCaseContent(string $mime): string
    {
        $extension = self::packageCaseExtension($mime);

        return in_array($extension, ['docx', 'xlsx', 'pdf'], true) ? (string) file_get_contents(self::fixture('sample.'.$extension)) : 'placeholder '.$extension;
    }
}
