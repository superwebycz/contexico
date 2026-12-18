<?php

namespace App\Inbox;

/**
 * Configuration of the folder import, checked on every run. A broken configuration stops the run
 * without doing anything and is shown in the administration; it never breaks the application.
 */
class InboxConfig
{
    public function __construct(private readonly InboxFilesystem $files) {}

    public function enabled(): bool
    {
        return (bool) config('contexico.inbox.enabled') && $this->inboxPath() !== '';
    }

    public function inboxPath(): string
    {
        return rtrim((string) config('contexico.inbox.path'), '/');
    }

    public function processedPath(): string
    {
        return $this->archivePath('processed_path', 'processed_dir');
    }

    public function rejectedPath(): string
    {
        return $this->archivePath('rejected_path', 'rejected_dir');
    }

    /**
     * Archive directories are created when missing and their parent exists (the default lives in the watched folder).
     */
    public function prepareArchives(): void
    {
        foreach ([$this->processedPath(), $this->rejectedPath()] as $path) {
            if ($this->isAbsolute($path) && $this->files->stat($path) === null && ($this->files->stat(dirname($path))['type'] ?? null) === 'dir') {
                $this->files->makeDirectory($path);
            }
        }
    }

    /**
     * Blocking problems; the run does nothing while any is present.
     *
     * @return list<array{target: string, code: string}>
     */
    public function problems(): array
    {
        $problems = [];
        $paths = ['inbox' => $this->inboxPath(), 'processed' => $this->processedPath(), 'rejected' => $this->rejectedPath()];

        foreach ($paths as $target => $path) {
            $code = match (true) {
                ! $this->isAbsolute($path) => 'not_absolute',
                ($this->files->stat($path)['type'] ?? null) !== 'dir' => 'missing',
                ! $this->files->isReadable($path) => 'not_readable',
                ! $this->files->isWritable($path) => 'not_writable',
                default => null,
            };

            if ($code !== null) {
                $problems[] = ['target' => $target, 'code' => $code];
            }
        }

        $real = array_map(fn (string $path) => $this->files->realPath($path) ?? $path, $paths);

        if ($real['processed'] === $real['rejected']) {
            $problems[] = ['target' => 'rejected', 'code' => 'same_as_processed'];
        }

        foreach (['processed', 'rejected'] as $target) {
            if ($real[$target] === $real['inbox']) {
                $problems[] = ['target' => $target, 'code' => 'same_as_inbox'];
            }
        }

        if (! in_array(config('contexico.inbox.archive_depth'), ['month', 'day'], true)) {
            $problems[] = ['target' => 'archive_depth', 'code' => 'invalid'];
        }

        return $problems;
    }

    /**
     * Non-blocking notes: archives on another filesystem are moved by a verified copy instead of a rename.
     *
     * @return list<array{target: string, code: string}>
     */
    public function warnings(): array
    {
        $inbox = $this->files->device($this->inboxPath());
        $warnings = [];

        foreach (['processed' => $this->processedPath(), 'rejected' => $this->rejectedPath()] as $target => $path) {
            $device = $this->files->device($path);

            if ($inbox !== null && $device !== null && $device !== $inbox) {
                $warnings[] = ['target' => $target, 'code' => 'other_filesystem'];
            }
        }

        return $warnings;
    }

    private function archivePath(string $key, string $directory): string
    {
        $configured = rtrim((string) config('contexico.inbox.'.$key), '/');

        return $configured !== '' ? $configured : $this->inboxPath().'/'.config('contexico.inbox.'.$directory);
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') && ! str_contains('/'.$path.'/', '/../');
    }
}
