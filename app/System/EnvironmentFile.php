<?php

namespace App\System;

use RuntimeException;

/**
 * Writes APP_KEY into the application's .env file. An existing key is never overwritten.
 */
class EnvironmentFile
{
    public function path(): string
    {
        return app()->environmentFilePath();
    }

    /**
     * Returns the new key, or null when the file already contains one.
     */
    public function ensureAppKey(): ?string
    {
        $path = $this->path();

        if (! is_file($path) || ! is_writable($path)) {
            throw new RuntimeException('env_file_missing');
        }

        $content = (string) file_get_contents($path);

        if (preg_match('/^APP_KEY=(.+)$/m', $content, $match) === 1 && trim($match[1], " \t\"'") !== '') {
            return null;
        }

        $key = 'base64:'.base64_encode(random_bytes(32));
        $content = preg_match('/^APP_KEY=.*$/m', $content) === 1
            ? (string) preg_replace('/^APP_KEY=.*$/m', 'APP_KEY='.$key, $content, 1)
            : rtrim($content, "\n")."\nAPP_KEY=".$key."\n";
        file_put_contents($path, $content);

        return $key;
    }
}
