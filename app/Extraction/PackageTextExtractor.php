<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;

/**
 * Text of Office and OpenDocument packages (milestone 27): runs bin/package-text.php in a PHP subprocess through
 * ToolRunner under prlimit (address space), nice and its own time limit, with memory_limit of its own. The text
 * comes back in a file next to the input (in the random directory StoredFileExtraction removes); stdout and stderr
 * are only matched for the memory messages of PHP, never stored. Running out of memory or time is too_large: the
 * same file would take as long and as much again (refinement 19).
 */
final class PackageTextExtractor implements TextExtractor
{
    private const SCRIPT = 'bin/package-text.php';

    private const CHECK_SECONDS = 10;

    /** Whether $mimeType is one of the six package types. */
    public function supports(string $mimeType): bool
    {
        return isset(PackageText::FORMATS[$mimeType]);
    }

    /** Text of the package at $localPath, read by the subprocess with the limits of contexico.extraction.package. */
    public function extract(string $localPath, string $mimeType): ExtractionResult
    {
        if (! $this->supports($mimeType)) {
            throw new ExtractionException(ExtractionError::UnsupportedType);
        }
        $package = (array) config('contexico.extraction.package');
        $output = dirname($localPath).'/'.bin2hex(random_bytes(8)).'.txt';

        try {
            $result = $this->run([
                $localPath, $output, $mimeType,
                (string) $package['entries'], (string) $package['unpacked_bytes'], (string) $package['ratio_threshold_bytes'],
                (string) $package['ratio'], (string) $package['cells'], (string) (2 * (int) config('contexico.extraction.max_text_bytes')),
                (string) max(3, (int) config('contexico.classification.line_gap')),
            ], min((int) $package['timeout'], (int) config('contexico.extraction.timeout')));
            $text = in_array($result['exit'], [0, PackageText::EXIT_TRUNCATED], true) && is_file($output) ? file_get_contents($output) : false;
            if ($text === false) {
                throw new ExtractionException($this->error($result['exit'], $result['stderr']));
            }

            return new ExtractionResult($text, ExtractionMethod::Office, null, $result['exit'] === PackageText::EXIT_TRUNCATED);
        } finally {
            if (is_file($output)) {
                @unlink($output);
            }
        }
    }

    /**
     * Whether the reader runs with the command that reads: null when it does, 'extensions' without zip or xmlreader,
     * 'start' when PHP does not start under the limits (or is not found).
     */
    public function problem(): ?string
    {
        try {
            $exit = $this->run(['--check'], self::CHECK_SECONDS)['exit'];
        } catch (ExtractionException) {
            return 'start';
        }

        return match ($exit) {
            0 => null,
            PackageText::EXIT_CODES['binary_missing'] => 'extensions',
            default => 'start',
        };
    }

    /**
     * Runs the reader script with $arguments; a timeout is too_large.
     *
     * @param  list<string>  $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     *
     * @throws ExtractionException
     */
    private function run(array $arguments, int $seconds): array
    {
        $package = (array) config('contexico.extraction.package');
        $runner = new ToolRunner($seconds, (int) $package['address_space_mb'] * 1024 * 1024, (int) $package['nice']);
        $php = ['-d', 'memory_limit='.(int) $package['memory_mb'].'M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0'];

        try {
            return $runner->run((string) config('contexico.extraction.php'), [...$php, base_path(self::SCRIPT), ...$arguments]);
        } catch (ExtractionException $e) {
            throw $e->error === ExtractionError::Timeout ? new ExtractionException(ExtractionError::TooLarge) : $e;
        }
    }

    /** Error of a reader that wrote no text, by its exit code (T3); memory messages of PHP are too_large. */
    private function error(int $exit, string $stderr): ExtractionError
    {
        $codes = array_flip(PackageText::EXIT_CODES);

        return match (true) {
            isset($codes[$exit]) => ExtractionError::from($codes[$exit]),
            $exit === 255 && str_contains($stderr, 'Allowed memory size') => ExtractionError::TooLarge,
            $exit === 1 && (str_contains($stderr, 'mmap() failed') || str_contains($stderr, 'Out of memory')) => ExtractionError::TooLarge,
            default => ExtractionError::Unexpected,
        };
    }
}
