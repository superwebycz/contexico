<?php

namespace App\ExtApi;

/**
 * Opaque cursor of the external API pages (the last id of the previous page); a bad cursor is 422.
 */
final class Cursor
{
    public static function encode(int $id): string
    {
        return rtrim(strtr(base64_encode('v1:'.$id), '+/', '-_'), '=');
    }

    public static function decode(?string $cursor): ?int
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($raw === false || preg_match('/^v1:([1-9]\d{0,18})$/', $raw, $m) !== 1) {
            throw new ExtApiException(422, 'invalid_cursor', 'The cursor is not valid.');
        }

        return (int) $m[1];
    }
}
