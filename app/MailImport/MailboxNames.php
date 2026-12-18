<?php

namespace App\MailImport;

/**
 * The checks of everything that goes into an IMAP command as text (milestone 30, T4): folder names, the user name and
 * the secret. They protect against command injection through CR/LF (GHSA-hx93-g529-299f) even if the pin of the
 * library failed, and against the library silently dropping control characters from a LOGIN.
 */
final class MailboxNames
{
    /**
     * The longest folder name in characters (the column folder of mail_accounts).
     */
    public const FOLDER_MAX_LENGTH = 255;

    public const GENERIC_TENANTS = ['common', 'organizations', 'consumers'];

    private const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const DOMAIN = '/^(?=[a-z0-9.-]{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/iD';

    /**
     * A folder name is valid UTF-8 without control characters (0x00–0x1F, 0x7F), not empty and at most 255 characters
     * long. Names the server lists are checked the same way and the invalid ones are left out of the list.
     */
    public static function validFolder(string $name): bool
    {
        return $name !== '' && self::validText($name) && mb_strlen($name, 'UTF-8') <= self::FOLDER_MAX_LENGTH;
    }

    /**
     * The user name and the secret are valid UTF-8 without control characters.
     */
    public static function validCredential(string $value): bool
    {
        return self::validText($value);
    }

    public static function validClientId(string $value): bool
    {
        return preg_match(self::GUID, $value) === 1;
    }

    public static function validTenant(string $value): bool
    {
        return ! in_array(strtolower($value), self::GENERIC_TENANTS, true) && (preg_match(self::GUID, $value) === 1 || preg_match(self::DOMAIN, $value) === 1);
    }

    /**
     * Valid UTF-8 without the control characters 0x00–0x1F and 0x7F.
     */
    private static function validText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }
}
