<?php

/*
 * Reads the text of an Office or OpenDocument package in a subprocess (milestone 27), started by
 * App\Extraction\PackageTextExtractor through ToolRunner under prlimit and nice. Loads only the autoloader, never
 * Laravel, and writes the text to the output file, never to stdout.
 *
 *   php bin/package-text.php <input> <output> <mime type> <entries> <unpacked bytes> <ratio threshold bytes> <ratio>
 *       <cells> <text bytes> <separator length>
 *   php bin/package-text.php --check
 *
 * Exit codes: 0 text, 3 text cut at its limit, 4 too large (also memory_limit), 5 corrupt, 6 password protected,
 * 7 zip or xmlreader missing (also --check), 8 unexpected failure, 2 invalid arguments; never 1 or 255.
 */

use App\Extraction\ExtractionException;
use App\Extraction\PackageText;

require dirname(__DIR__).'/vendor/autoload.php';

class_exists(PackageText::class);

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && str_contains($error['message'], 'Allowed memory size')) {
        exit(PackageText::EXIT_CODES['too_large']);
    }
});

$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? array_slice($_SERVER['argv'], 1) : [], 'is_string'));

if ($arguments === ['--check']) {
    exit(PackageText::available() ? 0 : PackageText::EXIT_CODES['binary_missing']);
}

[$input, $output, $mimeType] = array_pad(array_slice($arguments, 0, 3), 3, '');
$limits = array_slice($arguments, 3);
$valid = count($arguments) === 10
    && is_file($input) && is_readable($input)
    && $output !== '' && is_dir(dirname($output)) && ! file_exists($output)
    && isset(PackageText::FORMATS[$mimeType])
    && array_filter($limits, fn (string $limit) => preg_match('/^[1-9][0-9]{0,17}$/', $limit) === 1) === $limits;

if (! $valid) {
    fwrite(STDERR, "Invalid arguments\n");
    exit(2);
}

if (! PackageText::available()) {
    exit(PackageText::EXIT_CODES['binary_missing']);
}

[$entries, $unpacked, $threshold, $ratio, $cells, $textBytes, $separator] = array_map('intval', $limits);

try {
    $result = (new PackageText($entries, $unpacked, $threshold, $ratio, $cells, $textBytes, $separator))->read($input, $mimeType);
    if (file_put_contents($output, $result->text) === false) {
        exit(PackageText::EXIT_FAILED);
    }
    exit($result->truncated ? PackageText::EXIT_TRUNCATED : 0);
} catch (ExtractionException $e) {
    exit(PackageText::EXIT_CODES[$e->error->value] ?? PackageText::EXIT_FAILED);
} catch (Throwable) {
    exit(PackageText::EXIT_FAILED);
}
