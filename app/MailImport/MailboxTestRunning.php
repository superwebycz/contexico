<?php

namespace App\MailImport;

use RuntimeException;

/**
 * The administrator already runs a test of a mailbox connection (milestone 30, T10): one administrator holds at most
 * one process of the web service with a test, a second one at the same time is refused with 429.
 */
final class MailboxTestRunning extends RuntimeException {}
