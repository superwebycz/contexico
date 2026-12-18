<?php

namespace App\Inbox;

use Illuminate\Support\Carbon;

/**
 * Archive layout: <root>/YYYY/MM[/DD]/YYYYMMDDThhmmss_<8 random chars>_<cleaned original name>,
 * dated by the time of the take-over in the application time zone (never by the file mtime).
 */
class ArchiveNamer
{
    public const NAME_LIMIT = 100;

    private const FALLBACK = 'file';

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public static function directory(Carbon $at): string
    {
        $at = $at->copy()->setTimezone((string) config('app.timezone'));

        return config('contexico.inbox.archive_depth') === 'day' ? $at->format('Y/m/d') : $at->format('Y/m');
    }

    public static function fileName(Carbon $at, string $originalName): string
    {
        $at = $at->copy()->setTimezone((string) config('app.timezone'));

        return $at->format('Ymd\THis').'_'.self::random().'_'.self::clean($originalName);
    }

    public static function clean(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $name);
        $name = trim($name, " .\t");

        if ($name === '') {
            return self::FALLBACK;
        }

        if (mb_strlen($name) <= self::NAME_LIMIT) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && mb_strlen($extension) <= 16 ? '.'.$extension : '';

        return mb_substr($name, 0, self::NAME_LIMIT - mb_strlen($suffix)).$suffix;
    }

    private static function random(): string
    {
        $out = '';

        for ($i = 0; $i < 8; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }
}
