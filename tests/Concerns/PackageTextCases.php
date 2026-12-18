<?php

namespace Tests\Concerns;

use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Models\User;

/**
 * The verification set of milestone 27 (part 0 of the brief) as BuildsPackageTextCases::buildPackageTextCases()
 * creates it: attachments and incoming items by their case name, the state every case claims, whether
 * contexico:index-files --skipped (refinement 13) must take it and whether the run without options queues it today.
 */
final readonly class PackageTextCases
{
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

    public const ODT = 'application/vnd.oasis.opendocument.text';

    public const ODS = 'application/vnd.oasis.opendocument.spreadsheet';

    public const ODP = 'application/vnd.oasis.opendocument.presentation';

    public const PDF = 'application/pdf';

    /**
     * The old Word format, outside the six formats of decision 1.
     */
    public const LEGACY_WORD = 'application/msword';

    /**
     * The six package formats of decision 1 by their extension.
     */
    public const OFFICE_MIME_TYPES = ['docx' => self::DOCX, 'xlsx' => self::XLSX, 'pptx' => self::PPTX, 'odt' => self::ODT, 'ods' => self::ODS, 'odp' => self::ODP];

    /**
     * Attachment cases: MIME type, text status (null = no text row), error code, active (not removed), taken by
     * --skipped, queued by the run without options.
     *
     * @var array<string, array{mime: string, status: ExtractionStatus|null, error: ExtractionError|null, active: bool, skipped: bool, default: bool}>
     */
    public const ATTACHMENTS = [
        'docx_unsupported' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'xlsx_unsupported' => ['mime' => self::XLSX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'pptx_unsupported' => ['mime' => self::PPTX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'odt_unsupported' => ['mime' => self::ODT, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'ods_unsupported' => ['mime' => self::ODS, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'odp_unsupported' => ['mime' => self::ODP, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => true, 'default' => false],
        'pdf_ocr_disabled' => ['mime' => self::PDF, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::OcrDisabled, 'active' => true, 'skipped' => false, 'default' => false],
        'docx_extraction_disabled' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::ExtractionDisabled, 'active' => true, 'skipped' => false, 'default' => false],
        'legacy_word_unsupported' => ['mime' => self::LEGACY_WORD, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => true, 'skipped' => false, 'default' => false],
        'docx_binary_missing' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'active' => true, 'skipped' => false, 'default' => true],
        'docx_done' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Done, 'error' => null, 'active' => true, 'skipped' => false, 'default' => false],
        'docx_pending' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Pending, 'error' => null, 'active' => true, 'skipped' => false, 'default' => false],
        'docx_without_text' => ['mime' => self::DOCX, 'status' => null, 'error' => null, 'active' => true, 'skipped' => false, 'default' => true],
        'removed_docx_unsupported' => ['mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'active' => false, 'skipped' => false, 'default' => false],
    ];

    /**
     * Incoming item cases: item state, MIME type, text status, error code, assigned by hand, taken by --skipped.
     *
     * @var array<string, array{state: InboxItemStatus, mime: string, status: ExtractionStatus, error: ExtractionError|null, assigned: bool, skipped: bool}>
     */
    public const ITEMS = [
        'new_docx_unsupported' => ['state' => InboxItemStatus::New, 'mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => false, 'skipped' => true],
        'new_assigned_xlsx_unsupported' => ['state' => InboxItemStatus::New, 'mime' => self::XLSX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => true, 'skipped' => true],
        'new_odp_unsupported' => ['state' => InboxItemStatus::New, 'mime' => self::ODP, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => false, 'skipped' => true],
        'new_xlsx_binary_missing' => ['state' => InboxItemStatus::New, 'mime' => self::XLSX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'assigned' => false, 'skipped' => true],
        'new_pdf_ocr_disabled' => ['state' => InboxItemStatus::New, 'mime' => self::PDF, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::OcrDisabled, 'assigned' => false, 'skipped' => false],
        'new_pdf_binary_missing' => ['state' => InboxItemStatus::New, 'mime' => self::PDF, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'assigned' => false, 'skipped' => false],
        'new_docx_failed_timeout' => ['state' => InboxItemStatus::New, 'mime' => self::DOCX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::Timeout, 'assigned' => false, 'skipped' => false],
        'new_docx_extraction_disabled' => ['state' => InboxItemStatus::New, 'mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::ExtractionDisabled, 'assigned' => false, 'skipped' => false],
        'new_docx_done' => ['state' => InboxItemStatus::New, 'mime' => self::DOCX, 'status' => ExtractionStatus::Done, 'error' => null, 'assigned' => false, 'skipped' => false],
        'new_docx_pending' => ['state' => InboxItemStatus::New, 'mime' => self::DOCX, 'status' => ExtractionStatus::Pending, 'error' => null, 'assigned' => false, 'skipped' => false],
        'new_legacy_word_unsupported' => ['state' => InboxItemStatus::New, 'mime' => self::LEGACY_WORD, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => false, 'skipped' => false],
        'converted_docx_unsupported' => ['state' => InboxItemStatus::Converted, 'mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => true, 'skipped' => false],
        'converted_xlsx_binary_missing' => ['state' => InboxItemStatus::Converted, 'mime' => self::XLSX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'assigned' => false, 'skipped' => false],
        'discarded_docx_unsupported' => ['state' => InboxItemStatus::Discarded, 'mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => false, 'skipped' => false],
        'discarded_xlsx_binary_missing' => ['state' => InboxItemStatus::Discarded, 'mime' => self::XLSX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'assigned' => false, 'skipped' => false],
        'importing_docx_unsupported' => ['state' => InboxItemStatus::Importing, 'mime' => self::DOCX, 'status' => ExtractionStatus::Skipped, 'error' => ExtractionError::UnsupportedType, 'assigned' => false, 'skipped' => false],
        'failed_xlsx_binary_missing' => ['state' => InboxItemStatus::Failed, 'mime' => self::XLSX, 'status' => ExtractionStatus::Failed, 'error' => ExtractionError::BinaryMissing, 'assigned' => false, 'skipped' => false],
    ];

    /**
     * @param  array<string, DocumentFile>  $attachments  by the keys of ATTACHMENTS
     * @param  array<string, InboxItem>  $items  by the keys of ITEMS
     */
    public function __construct(
        public User $admin,
        public User $assignee,
        public Document $document,
        public array $attachments,
        public array $items,
    ) {}

    /**
     * Ids of the attachments --skipped must take.
     *
     * @return list<int>
     */
    public function selectedAttachmentIds(): array
    {
        return $this->attachmentIdsWhere(fn (array $case) => $case['skipped']);
    }

    /**
     * Ids of the attachments --skipped must leave as they are.
     *
     * @return list<int>
     */
    public function ignoredAttachmentIds(): array
    {
        return $this->attachmentIdsWhere(fn (array $case) => ! $case['skipped']);
    }

    /**
     * Ids of the attachments the run without options queues today (no text row or failed).
     *
     * @return list<int>
     */
    public function queuedByDefaultIds(): array
    {
        return $this->attachmentIdsWhere(fn (array $case) => $case['default']);
    }

    /**
     * Ids of the incoming items --skipped must take.
     *
     * @return list<int>
     */
    public function selectedItemIds(): array
    {
        return $this->itemIdsWhere(fn (array $case) => $case['skipped']);
    }

    /**
     * Ids of the incoming items --skipped must leave as they are.
     *
     * @return list<int>
     */
    public function ignoredItemIds(): array
    {
        return $this->itemIdsWhere(fn (array $case) => ! $case['skipped']);
    }

    /**
     * @param  callable(array{mime: string, status: ExtractionStatus|null, error: ExtractionError|null, active: bool, skipped: bool, default: bool}): bool  $filter
     * @return list<int>
     */
    private function attachmentIdsWhere(callable $filter): array
    {
        $ids = [];

        foreach (self::ATTACHMENTS as $name => $case) {
            if ($filter($case)) {
                $ids[] = $this->attachments[$name]->id;
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @param  callable(array{state: InboxItemStatus, mime: string, status: ExtractionStatus, error: ExtractionError|null, assigned: bool, skipped: bool}): bool  $filter
     * @return list<int>
     */
    private function itemIdsWhere(callable $filter): array
    {
        $ids = [];

        foreach (self::ITEMS as $name => $case) {
            if ($filter($case)) {
                $ids[] = $this->items[$name]->id;
            }
        }
        sort($ids);

        return $ids;
    }
}
