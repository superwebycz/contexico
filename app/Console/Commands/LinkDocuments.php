<?php

namespace App\Console\Commands;

use App\Documents\DocumentLinks;
use Illuminate\Console\Command;

/**
 * Recomputes the numbers and links of existing documents (milestone 18, part D) through the same service as the
 * detail and the queue: after the Propojení settings of a type changed, after an update, or as the safety net for a
 * lost queued run. A bulk change of data: on a real archive take a backup first and try --limit=3, compare with the
 * detail, then run the rest (docs/administrace.md, Propojení dokladů).
 */
class LinkDocuments extends Command
{
    protected $signature = 'contexico:link-documents
        {--missing : Only documents never recomputed (the default)}
        {--all : Every document again}
        {--type=* : Only documents of these document type ids}
        {--document=* : Only these document ids}
        {--limit=0 : At most this many documents (a trial run)}';

    protected $description = 'Recompute the document numbers and the links between documents';

    public function handle(DocumentLinks $links): int
    {
        $types = array_values(array_map('intval', (array) $this->option('type')));
        $documents = array_values(array_map('intval', (array) $this->option('document')));
        $missing = ! $this->option('all') && $documents === [];

        $done = $links->refreshMany($types, $documents, $missing, max(0, (int) $this->option('limit')));
        $this->info("Documents recomputed: $done.");

        return self::SUCCESS;
    }
}
