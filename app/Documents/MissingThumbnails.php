<?php

namespace App\Documents;

use App\Enums\InboxItemStatus;
use App\Jobs\GenerateThumbnail;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Missing thumbnails queued from System status (milestone 29, decision 5, T12): active attachments and incoming items
 * not filed yet of a type with a thumbnail that have none or whose image is gone from the disk, as contexico:thumbnails
 * --missing takes them, but rendered by GenerateThumbnail in the attachment queue instead of in the request. At most
 * $limit a call, by id; the button runs only while no attachment job waits, so the next call takes the next ones.
 * Right before a job is queued, the unique lock of exactly that job is released (refinement 9): a thumbnail has no
 * state, a second rendering only writes the image again.
 */
class MissingThumbnails
{
    public function __construct(private readonly Thumbnails $thumbnails) {}

    /**
     * @return array{queued: int, remaining: int} how many were queued and how many missing thumbnails are left
     */
    public function queue(int $limit): array
    {
        $queued = 0;
        $remaining = 0;
        $sources = [
            GenerateThumbnail::FILE => DB::table('document_files')->whereNull('removed_at')->whereIn('mime_type', Thumbnails::MIME_TYPES),
            GenerateThumbnail::INBOX => DB::table('inbox_items')->whereNotNull('storage_key')->whereIn('mime_type', Thumbnails::MIME_TYPES)->where('status', '!=', InboxItemStatus::Converted->value),
        ];

        foreach ($sources as $kind => $query) {
            foreach ($query->select(['id', 'thumbnail'])->lazyById() as $row) {
                if ($this->thumbnails->exists(is_string($row->thumbnail) ? $row->thumbnail : null)) {
                    continue;
                }
                if ($queued >= $limit) {
                    $remaining++;

                    continue;
                }

                Cache::lock(UniqueLock::getKey(new GenerateThumbnail($kind, (int) $row->id)))->forceRelease();
                GenerateThumbnail::dispatch($kind, (int) $row->id);
                $queued++;
            }
        }

        return ['queued' => $queued, 'remaining' => $remaining];
    }
}
