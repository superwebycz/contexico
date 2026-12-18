<?php

namespace App\Documents;

class FileName
{
    public const MAX_LENGTH = 255;

    private const FALLBACK = 'file';

    public static function sanitize(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = str_replace('\\', '/', $name);
        $name = substr((string) strrchr('/'.$name, '/'), 1);
        $name = trim($name, " .\t");

        if ($name === '') {
            return self::FALLBACK;
        }

        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && mb_strlen($extension) <= 16 ? '.'.$extension : '';

        return mb_substr($name, 0, self::MAX_LENGTH - mb_strlen($suffix)).$suffix;
    }
}
