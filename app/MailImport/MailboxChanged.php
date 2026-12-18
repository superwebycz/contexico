<?php

namespace App\MailImport;

use RuntimeException;

/**
 * Another administrator deleted or changed the mailbox while a change, a deletion or a request to fetch now of it ran
 * (milestone 30, T3, refinements 1 and 11): the request decided on the mailbox as it read it at its start, maybe
 * before a test of the connection that took seconds, so nothing is saved. Deleted answers 404 mailbox_gone, changed
 * answers 409 mailbox_changed. A running fetch that finds its mailbox deleted or pointed at another account
 * (MailboxFetch::locked()), or the token of Microsoft 365 it could not refresh replaced meanwhile
 * (MicrosoftSignIn::target(), milestone 33), ends with it, and the step that found it writes nothing.
 */
final class MailboxChanged extends RuntimeException
{
    /**
     * @param  bool  $gone  true when the mailbox was deleted, false when its settings or its secret changed
     */
    public function __construct(public readonly bool $gone)
    {
        parent::__construct($gone ? 'mailbox_gone' : 'mailbox_changed');
    }

    /**
     * The own code of the answer: mailbox_gone or mailbox_changed.
     */
    public function code(): string
    {
        return $this->gone ? 'mailbox_gone' : 'mailbox_changed';
    }
}
