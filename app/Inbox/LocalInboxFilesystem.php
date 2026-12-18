<?php

namespace App\Inbox;

class LocalInboxFilesystem implements InboxFilesystem
{
    public function entries(string $directory): array
    {
        $names = @scandir($directory, SCANDIR_SORT_NONE);

        if ($names === false) {
            return [];
        }

        $entries = [];

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $stat = $this->stat($directory.'/'.$name);

            if ($stat !== null) {
                $entries[] = ['name' => $name, ...$stat];
            }
        }

        return $entries;
    }

    public function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        if ($stat === false) {
            return null;
        }

        $type = match ($stat['mode'] & 0170000) {
            0100000 => 'file',
            0040000 => 'dir',
            0120000 => 'link',
            default => 'other',
        };

        return ['type' => $type, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
    }

    public function realPath(string $path): ?string
    {
        $real = realpath($path);

        return $real === false ? null : $real;
    }

    public function isReadable(string $path): bool
    {
        return is_readable($path);
    }

    public function isWritable(string $path): bool
    {
        return is_writable($path);
    }

    public function device(string $path): ?int
    {
        $stat = @stat($path);

        return $stat === false ? null : (int) $stat['dev'];
    }

    public function makeDirectory(string $path): bool
    {
        return is_dir($path) || @mkdir($path, 0775, true) || is_dir($path);
    }

    public function rename(string $from, string $to): bool
    {
        if ($this->stat($to) !== null) {
            return false;
        }

        return @rename($from, $to);
    }

    public function copy(string $from, string $to): bool
    {
        $source = @fopen($from, 'rb');

        if ($source === false) {
            return false;
        }

        $target = @fopen($to, 'xb');

        if ($target === false) {
            fclose($source);

            return false;
        }

        $copied = stream_copy_to_stream($source, $target);
        $flushed = fflush($target);
        fclose($source);
        fclose($target);

        return $copied !== false && $flushed;
    }

    public function sha256(string $path): ?string
    {
        $hash = @hash_file('sha256', $path);

        return $hash === false ? null : $hash;
    }

    public function delete(string $path): bool
    {
        return @unlink($path);
    }
}
