<?php

namespace App\Inbox;

use RuntimeException;

/**
 * The final transaction of a take-over failed (milestone 30, T9): InboxImporter::intake() discarded the stored copy and
 * left the item as it was. The import from the watched folder records it as unexpected; the import from email lets it
 * end the run of the mailbox, so the item stays "importing" and the next run finishes it. The exception carries no
 * previous one: only its class reaches the log.
 */
final class IntakeFailed extends RuntimeException
{
    /**
     * An exception without a message of its own and without the exception of the transaction.
     */
    public function __construct()
    {
        parent::__construct('The take-over of an item could not be committed.');
    }
}
