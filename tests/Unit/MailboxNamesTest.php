<?php

namespace Tests\Unit;

use App\MailImport\MailboxNames;
use PHPUnit\Framework\TestCase;

/**
 * Folder names, user names and secrets before they go into an IMAP command (milestone 30, T4).
 */
class MailboxNamesTest extends TestCase
{
    public function test_folder_names_are_valid_utf8_without_control_characters_and_at_most_255_characters(): void
    {
        foreach (['INBOX', 'Faktury/Přijaté', 'Contexico.Processed', 'A&B', 'Ünïcödé 📄', str_repeat('ř', 255), ' space '] as $valid) {
            $this->assertTrue(MailboxNames::validFolder($valid), $valid);
        }
        foreach (['', "a\r\nb", "a\nb", "a\0b", "tab\tname", "del\x7F", "\x1B[31m", str_repeat('ř', 256), "\xC3\x28", "\xFF"] as $invalid) {
            $this->assertFalse(MailboxNames::validFolder($invalid), bin2hex($invalid));
        }
    }

    public function test_user_names_and_secrets_have_no_control_characters(): void
    {
        foreach (['probe@example.test', 'Tajne-heslo-123', 'heslo s mezerou "a" \\ b', 'Příliš žluťoučký kůň', ''] as $valid) {
            $this->assertTrue(MailboxNames::validCredential($valid), $valid);
        }
        foreach (["probe\r\n@example.test", "user\1auth", "heslo\0", "heslo\x7F", "\xC3\x28"] as $invalid) {
            $this->assertFalse(MailboxNames::validCredential($invalid), bin2hex($invalid));
        }
    }
}
