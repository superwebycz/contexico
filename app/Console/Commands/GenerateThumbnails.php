<?php

namespace App\Console\Commands;

use App\Documents\Thumbnails;
use App\Enums\InboxItemStatus;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use Illuminate\Console\Command;

/**
 * Renders missing first-page thumbnails (milestone 17, part F), e.g. after an update for the attachments uploaded
 * before 0.17, after installing ImageMagick or after the thumbnails disk was lost. Idempotent: by default only files
 * without a thumbnail or whose image is gone from the disk.
 */
class GenerateThumbnails extends Command
{
    protected $signature = 'contexico:thumbnails
        {--missing : Only attachments and incoming items without a thumbnail or with a lost image (the default)}
        {--all : Render every thumbnail again}
        {--limit=0 : At most this many files (a trial run)}';

    protected $description = 'Render the first-page thumbnails of attachments and incoming items';

    public function handle(Thumbnails $thumbnails): int
    {
        if (! Thumbnails::enabled()) {
            $this->warn('Thumbnails are switched off (THUMBNAILS_ENABLED=false); nothing to do.');

            return self::SUCCESS;
        }

        $all = (bool) $this->option('all');
        $limit = max(0, (int) $this->option('limit'));
        $created = 0;
        $without = 0;

        $files = DocumentFile::query()->whereNull('removed_at')->whereIn('mime_type', Thumbnails::MIME_TYPES);
        foreach ($files->lazyById() as $file) {
            if ($limit > 0 && $created + $without >= $limit) {
                break;
            }
            if (! $all && $thumbnails->exists($file->thumbnail)) {
                continue;
            }
            $thumbnails->forFile($file) ? $created++ : $without++;
        }

        $items = InboxItem::query()->whereNotNull('storage_key')->whereIn('mime_type', Thumbnails::MIME_TYPES)->where('status', '!=', InboxItemStatus::Converted->value);
        foreach ($items->lazyById() as $item) {
            if ($limit > 0 && $created + $without >= $limit) {
                break;
            }
            if (! $all && $thumbnails->exists($item->thumbnail)) {
                continue;
            }
            $thumbnails->forInboxItem($item) ? $created++ : $without++;
        }

        $this->info("Thumbnails created: $created; files left without a thumbnail (a failure or a missing tool): $without.");

        return self::SUCCESS;
    }
}
