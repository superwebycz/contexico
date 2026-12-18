<?php

namespace App\Extraction;

/**
 * Stream wrapper that counts the bytes read from a source stream and ends the stream once they exceed a cap.
 * The XML reader of the stream then sees a plain end of input, so the cap is reported only by the own
 * flag of the wrapper (capped()), never by the reader. A failed read of the source sets failed().
 * No Laravel: it runs in the package text subprocess too.
 */
final class CountingStream
{
    private const SCHEME = 'contexico-counting';

    private const CHUNK = 8192;

    /** @var array<int, resource> */
    private static array $sources = [];

    /** @var array<int, array{cap: int, bytes: int, capped: bool, failed: bool}> */
    private static array $meters = [];

    private static int $next = 0;

    /** @var resource|null set by PHP for every stream wrapper */
    public $context;

    private int $meter = 0;

    /**
     * Registers $source and returns the URI that reads it through the wrapper with at most $cap bytes.
     *
     * @param  resource  $source
     */
    public static function open($source, int $cap): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $id = ++self::$next;
        self::$sources[$id] = $source;
        self::$meters[$id] = ['cap' => $cap, 'bytes' => 0, 'capped' => false, 'failed' => false];

        return self::SCHEME.'://'.$id;
    }

    /** Bytes read from the source of $uri so far. */
    public static function bytes(string $uri): int
    {
        return self::meter($uri)['bytes'];
    }

    /** Whether the source of $uri had more bytes than its cap. */
    public static function capped(string $uri): bool
    {
        return self::meter($uri)['capped'];
    }

    /** Whether reading the source of $uri failed (for example a CRC error of a ZIP entry). */
    public static function failed(string $uri): bool
    {
        return self::meter($uri)['failed'];
    }

    /** Reads the rest of the source of $uri up to the cap, so its full size is counted. */
    public static function drain(string $uri): void
    {
        $id = self::id($uri);
        while (! in_array(self::take($id, self::CHUNK), [false, ''], true)) {
            continue;
        }
    }

    /** Closes the source of $uri and forgets it. */
    public static function close(string $uri): void
    {
        $id = self::id($uri);
        if (isset(self::$sources[$id])) {
            fclose(self::$sources[$id]);
        }
        unset(self::$sources[$id], self::$meters[$id]);
    }

    /** Opens a registered source for reading (called by PHP). */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->meter = self::id($path);

        return isset(self::$sources[$this->meter]) && str_starts_with($mode, 'r');
    }

    /** Next bytes of the source, or false once the source ended, failed or exceeded the cap (called by PHP). */
    public function stream_read(int $count): string|false
    {
        return self::take($this->meter, $count);
    }

    /** End of the source or of the cap (called by PHP). */
    public function stream_eof(): bool
    {
        return ! self::usable($this->meter) || feof(self::$sources[$this->meter]);
    }

    /**
     * Status of the open stream (called by PHP).
     *
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['mode' => 0100444, 'size' => 0];
    }

    /**
     * Status of a URI; the XML reader asks before it opens the stream (called by PHP).
     *
     * @return array<string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        return isset(self::$sources[self::id($path)]) ? ['mode' => 0100444, 'size' => 0] : false;
    }

    /**
     * Next bytes of meter $id counted against its cap: '' at the end of the source, false after a failure or over
     * the cap (the XML reader then ends without an error of its own).
     */
    private static function take(int $id, int $count): string|false
    {
        if (! self::usable($id)) {
            return false;
        }
        if (feof(self::$sources[$id])) {
            return '';
        }
        $chunk = @fread(self::$sources[$id], max(1, $count));
        if ($chunk === false) {
            self::$meters[$id]['failed'] = true;

            return false;
        }
        $meter = self::$meters[$id];
        $meter['bytes'] += strlen($chunk);
        $meter['capped'] = $meter['bytes'] > $meter['cap'];
        self::$meters[$id] = $meter;

        return $meter['capped'] ? false : $chunk;
    }

    /** Whether meter $id is registered and its source has neither failed nor exceeded the cap. */
    private static function usable(int $id): bool
    {
        return isset(self::$sources[$id], self::$meters[$id]) && ! self::$meters[$id]['capped'] && ! self::$meters[$id]['failed'];
    }

    /**
     * State of the meter of $uri; an unknown URI reads as failed.
     *
     * @return array{cap: int, bytes: int, capped: bool, failed: bool}
     */
    private static function meter(string $uri): array
    {
        return self::$meters[self::id($uri)] ?? ['cap' => 0, 'bytes' => 0, 'capped' => false, 'failed' => true];
    }

    /** Number of the meter in a URI of the wrapper. */
    private static function id(string $uri): int
    {
        return str_starts_with($uri, self::SCHEME.'://') ? (int) substr($uri, strlen(self::SCHEME) + 3) : 0;
    }
}
