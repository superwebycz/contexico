<?php

namespace App\Extraction;

use App\Enums\ExtractionStatus;
use App\Jobs\ExtractFileText;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;

class FileTextQueue
{
    public function enqueue(DocumentFile $file): void
    {
        $text = DocumentFileText::query()->firstOrCreate(['document_file_id' => $file->id], ['status' => ExtractionStatus::Pending, 'attempts' => 0, 'content_truncated' => false]);

        if ($text->status === ExtractionStatus::Pending) {
            ExtractFileText::dispatch($file->id);
        }
    }
}
