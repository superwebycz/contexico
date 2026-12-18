<?php

namespace App\Inbox;

/**
 * Moves a file into an archive directory and is the only place that removes a source file (P-19).
 * A rename is tried first; when it is not possible (another filesystem, NAS) the file is copied under
 * a temporary name, size and SHA-256 are verified, the copy gets its final name and only then the source
 * is deleted. Nothing is ever overwritten.
 */
class InboxMover
{
    private const NAME_ATTEMPTS = 5;

    public function __construct(private readonly InboxFilesystem $files) {}

    /**
     * @param  callable(): string  $name  generates the target file name (called again on a collision)
     * @return string the final file name inside $directory
     *
     * @throws MoveFailed
     */
    public function move(string $source, string $directory, callable $name): string
    {
        $stat = $this->files->stat($source);

        if ($stat === null || $stat['type'] !== 'file' || ! $this->files->makeDirectory($directory)) {
            throw new MoveFailed;
        }

        $final = $this->freeName($directory, $name);

        if ($this->files->rename($source, $directory.'/'.$final)) {
            return $final;
        }

        $temporary = $directory.'/.'.bin2hex(random_bytes(8)).'.part';

        if (! $this->files->copy($source, $temporary)) {
            $this->files->delete($temporary);

            throw new MoveFailed;
        }

        $verified = $this->files->stat($temporary)['size'] ?? -1;
        $hash = $this->files->sha256($source);

        if ($verified !== $stat['size'] || $hash === null || $hash !== $this->files->sha256($temporary)) {
            $this->files->delete($temporary);

            throw new MoveFailed;
        }

        $final = $this->freeName($directory, $name);

        if (! $this->files->rename($temporary, $directory.'/'.$final)) {
            $this->files->delete($temporary);

            throw new MoveFailed;
        }

        if (! $this->files->delete($source)) {
            $this->files->delete($directory.'/'.$final);

            throw new MoveFailed;
        }

        return $final;
    }

    /**
     * @param  callable(): string  $name
     */
    private function freeName(string $directory, callable $name): string
    {
        for ($i = 0; $i < self::NAME_ATTEMPTS; $i++) {
            $candidate = $name();

            if ($this->files->stat($directory.'/'.$candidate) === null) {
                return $candidate;
            }
        }

        throw new MoveFailed;
    }
}
