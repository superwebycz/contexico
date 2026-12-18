<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Extraction\ExtractionException;
use App\Extraction\ExtractionResult;
use App\Extraction\PackageText;
use App\Extraction\PackageTextExtractor;
use App\Extraction\StoredFileExtraction;
use App\Extraction\TextNormalizer;
use App\Extraction\ToolRunner;
use App\Storage\DocumentStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsPackages;
use Tests\TestCase;

/**
 * The package reader in its subprocess through the real ToolRunner (milestone 27, T3, Kvalita / Podproces): the
 * command and its limits, the exit codes, memory and time limits, a missing zip, --check and the temporary files.
 * Fake PHP programs (PHP_CLI_BIN) stand for the cases a real file cannot produce reliably.
 */
#[Group('extraction-binaries')]
class PackageTextExtractorTest extends TestCase
{
    use BuildsPackages;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
        $this->dir = storage_path('framework/testing/package-text-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
        config(['contexico.extraction.timeout' => 300, 'contexico.extraction.max_text_bytes' => 2097152, 'contexico.classification.line_gap' => 3]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function fixtures(): array
    {
        return [
            'docx' => ['package-text.docx', ['šafránovka', 'marmalith', 'ivorystrand', 'notabelka', 'heronvale', 'pelicanor', 'boxelwind', 'IČO:   12345670']],
            'xlsx' => ['package-sheet.xlsx', ['Přehled', 'Česky jalovcovka English quillfeather', 'jantarek', 'skrytovka', '2026-10-17   14:30   26:30']],
            'pptx' => ['package-slides.pptx', ['slajdovka', 'quorvantine', 'Purchase order notarin', 'tabulon', 'skrytoslajd']],
            'odt' => ['package-text.odt', ['šafránovka', 'notabelka', 'heronvale', 'boxelwind']],
            'ods' => ['package-sheet.ods', ['Sklad vlnovka', 'jantarek', '2026-10-17 14:30']],
            'odp' => ['package-slides.odp', ['slajdovka', 'Purchase order notarin', 'skrytoslajd']],
        ];
    }

    /**
     * @param  list<string>  $words
     */
    #[DataProvider('fixtures')]
    public function test_every_format_is_read_in_the_subprocess_and_its_output_file_removed(string $name, array $words): void
    {
        $input = $this->input(base_path('tests/Fixtures/files/'.$name));

        $result = $this->extract($input);

        foreach ($words as $word) {
            $this->assertStringContainsString($word, $result->text);
        }
        $this->assertSame(ExtractionMethod::Office, $result->method);
        $this->assertNull($result->pages);
        $this->assertFalse($result->truncated);
        $this->assertSame([basename($input)], $this->files());
    }

    public function test_the_command_has_the_limits_of_the_brief_under_prlimit_and_nice(): void
    {
        $this->requirePackageReader(true);
        $this->fake('printf "%s\n" "$@" > '.$this->dir.'/args.txt; nice > '.$this->dir.'/nice.txt; ulimit -v > '.$this->dir.'/limit.txt; exit 0');
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));
        config(['contexico.extraction.max_text_bytes' => 1000, 'contexico.classification.line_gap' => 5]);
        $base = (int) trim((new ToolRunner(10))->run('nice', [])['stdout']);

        $this->expectErrorCode(ExtractionError::Unexpected, fn () => $this->extract($input));

        $arguments = explode("\n", trim((string) file_get_contents($this->dir.'/args.txt')));
        $this->assertSame(['-d', 'memory_limit=256M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0', base_path('bin/package-text.php'), $input], array_slice($arguments, 0, 10));
        $this->assertMatchesRegularExpression('#^'.preg_quote($this->dir, '#').'/[0-9a-f]{16}\.txt$#', $arguments[10], 'The text goes to a file next to the input.');
        $this->assertSame([$this->packageMimeType('docx'), '10000', '104857600', '10485760', '100', '1000000', '2000', '5'], array_slice($arguments, 11));
        $this->assertNotContains('-n', $arguments, 'PHP keeps its php.ini (xmlreader).');
        $this->assertSame((string) min(19, $base + 10), trim((string) file_get_contents($this->dir.'/nice.txt')));
        $this->assertSame((string) (512 * 1024), trim((string) file_get_contents($this->dir.'/limit.txt')));

        config(['contexico.classification.line_gap' => 2]);
        $this->expectErrorCode(ExtractionError::Unexpected, fn () => $this->extract($input));
        $this->assertStringEndsWith("\n3", trim((string) file_get_contents($this->dir.'/args.txt')), 'The separator is at least 3 spaces.');

    }

    /**
     * @return array<string, array{string, ExtractionError|bool}>
     */
    public static function exits(): array
    {
        return [
            '0 with text' => ['printf "fake text" > "${11}"; exit 0', false],
            '3 with text is truncated' => ['printf "fake text" > "${11}"; exit 3', true],
            '0 without the output file' => ['exit 0', ExtractionError::Unexpected],
            '3 without the output file' => ['exit 3', ExtractionError::Unexpected],
            '4 too large' => ['exit 4', ExtractionError::TooLarge],
            '5 corrupt' => ['exit 5', ExtractionError::CorruptFile],
            '6 password protected' => ['exit 6', ExtractionError::PasswordProtected],
            '7 zip or xmlreader missing' => ['exit 7', ExtractionError::BinaryMissing],
            '8 exception in the script' => ['exit 8', ExtractionError::Unexpected],
            '2 invalid arguments' => ['exit 2', ExtractionError::Unexpected],
            '4 after writing part of the text' => ['printf "partial" > "${11}"; exit 4', ExtractionError::TooLarge],
            '255 with the memory message' => ['echo "PHP Fatal error:  Allowed memory size of 268435456 bytes exhausted" >&2; exit 255', ExtractionError::TooLarge],
            '255 without a message' => ['exit 255', ExtractionError::Unexpected],
            '255 with the message only on stdout' => ['echo "Allowed memory size of 268435456 bytes exhausted"; exit 255', ExtractionError::Unexpected],
            '1 with mmap failed' => ['echo "mmap() failed: [12] Cannot allocate memory" >&2; exit 1', ExtractionError::TooLarge],
            '1 with out of memory' => ['echo "Out of memory" >&2; exit 1', ExtractionError::TooLarge],
            '1 without a message' => ['exit 1', ExtractionError::Unexpected],
            'any other code' => ['exit 42', ExtractionError::Unexpected],
        ];
    }

    #[DataProvider('exits')]
    public function test_exit_codes_of_the_reader(string $program, ExtractionError|bool $expected): void
    {
        $this->fake($program);
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));

        if ($expected instanceof ExtractionError) {
            $this->expectErrorCode($expected, fn () => $this->extract($input));
        } else {
            $result = $this->extract($input);
            $this->assertSame('fake text', $result->text);
            $this->assertSame($expected, $result->truncated);
        }
        $expected = [basename($input), 'php'];
        sort($expected);
        $this->assertSame($expected, $this->files(), 'The output file is removed in every case.');
    }

    public function test_a_signal_is_a_transient_unexpected_failure(): void
    {
        $this->fake('kill -SEGV $$');

        $error = $this->expectErrorCode(ExtractionError::Unexpected, fn () => $this->extract($this->input(base_path('tests/Fixtures/files/package-text.docx'))));

        $this->assertTrue($error->isTransient(), 'A worker killed by the system tries again.');
    }

    public function test_the_time_limit_of_the_reader_is_too_large_and_never_retried(): void
    {
        $this->fake('exec sleep 5');
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));

        foreach ([['contexico.extraction.package.timeout' => 1], ['contexico.extraction.package.timeout' => 120, 'contexico.extraction.timeout' => 1]] as $limits) {
            config($limits);
            $started = microtime(true);

            $error = $this->expectErrorCode(ExtractionError::TooLarge, fn () => $this->extract($input));

            $this->assertLessThan(4, microtime(true) - $started);
            $this->assertFalse($error->isTransient(), 'The same file takes as long again (refinement 19).');
        }
    }

    public function test_a_php_without_zip_is_binary_missing_and_the_check_names_the_extensions(): void
    {
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));
        $this->assertSame(7, (new ToolRunner(30))->run(PHP_BINARY, ['-n', base_path('bin/package-text.php'), '--check'])['exit'], 'php -n has neither zip nor xmlreader.');

        foreach (['exit 7', 'exec '.escapeshellarg(PHP_BINARY).' -n "$@"'] as $program) {
            $this->fake($program);

            $this->expectErrorCode(ExtractionError::BinaryMissing, fn () => $this->extract($input));
            $this->assertSame('extensions', (new PackageTextExtractor)->problem(), $program);
        }
    }

    public function test_the_check_runs_the_command_of_the_reader(): void
    {
        $this->assertNull((new PackageTextExtractor)->problem(), 'The PHP of the tests has zip and xmlreader.');

        $this->fake('printf "%s\n" "$@" > '.$this->dir.'/args.txt; exit 0');
        $this->assertNull((new PackageTextExtractor)->problem());
        $this->assertSame(['-d', 'memory_limit=256M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0', base_path('bin/package-text.php'), '--check'], explode("\n", trim((string) file_get_contents($this->dir.'/args.txt'))));

        foreach (['exit 1', 'exit 127', 'exit 254', 'kill -SEGV $$'] as $program) {
            $this->fake($program);
            $this->assertSame('start', (new PackageTextExtractor)->problem(), $program);
        }
        config(['contexico.extraction.php' => $this->dir.'/missing-php']);
        $this->assertSame('start', (new PackageTextExtractor)->problem());
        $this->expectErrorCode(ExtractionError::BinaryMissing, fn () => $this->extract($this->input(base_path('tests/Fixtures/files/package-text.docx'))));
    }

    public function test_long_text_is_cut_by_the_reader_and_flagged(): void
    {
        config(['contexico.extraction.max_text_bytes' => 40]);

        $result = $this->extract($this->input(base_path('tests/Fixtures/files/package-text.docx')));

        $this->assertTrue($result->truncated);
        $this->assertLessThanOrEqual(80, strlen($result->text), 'The reader stops at twice the limit; the normalizer cuts the rest.');
        $this->assertStringStartsWith('Objednávka a smlouva', $result->text);
    }

    public function test_a_memory_limit_overflow_ends_with_code_4_also_without_any_message(): void
    {
        $input = $this->input($this->manyStringsWorkbook(200000));
        $output = $this->dir.'/out.txt';
        $arguments = [base_path('bin/package-text.php'), $input, $output, $this->packageMimeType('xlsx'), '10000', '104857600', '10485760', '100', '1000000', '4194304', '3'];

        $silent = (new ToolRunner(60))->run(PHP_BINARY, ['-d', 'memory_limit=16M', '-d', 'display_errors=0', '-d', 'log_errors=0', ...$arguments]);
        $this->assertSame([4, ''], [$silent['exit'], $silent['stderr']]);
        $this->assertSame(0, (new ToolRunner(60))->run(PHP_BINARY, ['-d', 'memory_limit=256M', ...$arguments])['exit'], 'The same file fits into the memory of the reader.');

        config(['contexico.extraction.package.memory_mb' => 16]);
        $this->expectErrorCode(ExtractionError::TooLarge, fn () => $this->extract($input));
    }

    public function test_the_address_space_limit_and_the_memory_message_of_php_are_too_large(): void
    {
        $this->requirePackageReader(true);
        $greedy = escapeshellarg('echo strlen(str_repeat("x", 700 * 1024 * 1024));');
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));

        $this->fake('exec '.escapeshellarg(PHP_BINARY).' -d memory_limit=-1 -d display_errors=stderr -d log_errors=0 -r '.$greedy);
        $this->expectErrorCode(ExtractionError::TooLarge, fn () => $this->extract($input));

        $this->fake('exec '.escapeshellarg(PHP_BINARY).' -d memory_limit=16M -d display_errors=stderr -d log_errors=0 -r '.$greedy);
        $this->expectErrorCode(ExtractionError::TooLarge, fn () => $this->extract($input));
    }

    public function test_invalid_arguments_end_with_code_2_and_check_with_0(): void
    {
        $runner = new ToolRunner(30);
        $script = base_path('bin/package-text.php');
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));
        $valid = [$input, $this->dir.'/out.txt', $this->packageMimeType('docx'), '10000', '104857600', '10485760', '100', '1000000', '4194304', '3'];

        $this->assertSame(0, $runner->run(PHP_BINARY, [$script, '--check'])['exit']);
        foreach ([
            [],
            array_slice($valid, 0, 9),
            array_replace($valid, [0 => $this->dir.'/missing.docx']),
            array_replace($valid, [1 => $this->dir.'/no-dir/out.txt']),
            array_replace($valid, [1 => $input]),
            array_replace($valid, [2 => 'application/pdf']),
            array_replace($valid, [3 => '0']),
            array_replace($valid, [8 => '1e9']),
            [...$valid, 'extra'],
        ] as $arguments) {
            $this->assertSame(2, $runner->run(PHP_BINARY, [$script, ...$arguments])['exit'], implode(' ', $arguments));
        }
        $this->assertFileDoesNotExist($this->dir.'/out.txt');
        $this->assertSame(0, $runner->run(PHP_BINARY, [$script, ...$valid])['exit']);
        $this->assertStringContainsString('šafránovka', (string) file_get_contents($this->dir.'/out.txt'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function failures(): array
    {
        return [
            'an extraction error without its code' => ['new \App\Extraction\ExtractionException(\App\Enums\ExtractionError::Unexpected)', 8],
            'a runtime exception' => ['new \RuntimeException("planted")', 8],
            'an error of PHP' => ['new \TypeError("planted")', 8],
            'an extraction error with its code' => ['new \App\Extraction\ExtractionException(\App\Enums\ExtractionError::PasswordProtected)', 6],
        ];
    }

    #[DataProvider('failures')]
    public function test_the_script_ends_with_code_8_after_any_other_failure_never_with_1_or_255(string $throwable, int $code): void
    {
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));
        $output = $this->dir.'/out.txt';
        $prepend = $this->dir.'/prepend.php';
        File::put($prepend, '<?php namespace App\Extraction; final class TextLayout { public function __construct() { throw '.$throwable.'; } }');
        $arguments = [base_path('bin/package-text.php'), $input, $output, $this->packageMimeType('docx'), '10000', '104857600', '10485760', '100', '1000000', '4194304', '3'];

        $run = (new ToolRunner(30))->run(PHP_BINARY, ['-d', 'display_errors=stderr', '-d', 'auto_prepend_file='.$prepend, ...$arguments]);

        $this->assertSame([$code, ''], [$run['exit'], $run['stdout']], 'The reader throws inside read().');
        $this->assertFileDoesNotExist($output);
    }

    public function test_the_script_ends_with_code_8_when_the_text_cannot_be_written(): void
    {
        $input = $this->input(base_path('tests/Fixtures/files/package-text.docx'));
        $output = $this->dir.'/out.txt';
        symlink($this->dir.'/missing/out.txt', $output);
        $arguments = [base_path('bin/package-text.php'), $input, $output, $this->packageMimeType('docx'), '10000', '104857600', '10485760', '100', '1000000', '4194304', '3'];

        $run = (new ToolRunner(30))->run(PHP_BINARY, ['-d', 'display_errors=stderr', '-d', 'log_errors=0', ...$arguments]);

        $this->assertSame([8, ''], [$run['exit'], $run['stdout']], 'The output path passes the checks (a dangling link does not exist) but cannot be written, also as root.');
        $this->assertStringContainsString('Failed to open stream', $run['stderr']);
        $this->assertDirectoryDoesNotExist($this->dir.'/missing');
    }

    public function test_the_temporary_directory_is_empty_after_success_truncation_and_failure_and_the_worker_goes_on(): void
    {
        Storage::fake('documents');
        config(['contexico.extraction.temp_dir' => $this->dir.'/temp']);
        $storage = $this->app->make(DocumentStorage::class);
        $extraction = new StoredFileExtraction(new PackageTextExtractor, $storage, new TextNormalizer(3));
        $storage->put('bomb', $this->deflateBombPackage(20971520, 'docx', true));
        $storage->put('text', base_path('tests/Fixtures/files/package-text.docx'));
        $storage->put('sheet', base_path('tests/Fixtures/files/package-sheet.ods'));

        $this->expectErrorCode(ExtractionError::TooLarge, fn () => $extraction->extract('bomb', $this->packageMimeType('docx')));
        $this->assertTemporaryDirectoryEmpty('after a bomb');
        $text = $extraction->extract('text', $this->packageMimeType('docx'));
        $this->assertTemporaryDirectoryEmpty('after a text');
        $this->assertStringContainsString("IČO:\t12345670\nIČO\t12345670\nDIČ\tCZ12345670", (string) $text['content']);
        $this->assertFalse($text['truncated']);
        $this->assertSame(ExtractionMethod::Office, $text['result']->method);

        config(['contexico.extraction.max_text_bytes' => 30]);
        $sheet = $extraction->extract('sheet', $this->packageMimeType('ods'));
        $this->assertTrue($sheet['truncated']);
        $this->assertLessThanOrEqual(30, strlen((string) $sheet['content']));
        $this->assertTemporaryDirectoryEmpty('after a cut text');
    }

    public function test_only_the_six_package_types_are_read(): void
    {
        $extractor = new PackageTextExtractor;

        foreach (PackageText::FORMATS as $mimeType => $format) {
            $this->assertTrue($extractor->supports($mimeType), $format);
        }
        foreach (['application/pdf', 'application/zip', 'application/msword', 'text/plain', ''] as $mimeType) {
            $this->assertFalse($extractor->supports($mimeType), $mimeType);
        }
        $this->expectErrorCode(ExtractionError::UnsupportedType, fn () => $extractor->extract(base_path('tests/Fixtures/files/sample.pdf'), 'application/pdf'));
        $this->assertSame(PHP_BINARY, config('contexico.extraction.php'), 'Without PHP_CLI_BIN the PHP running the queue reads.');
    }

    private function extract(string $input): ExtractionResult
    {
        return (new PackageTextExtractor)->extract($input, $this->packageMimeType(pathinfo($input, PATHINFO_EXTENSION)));
    }

    private function expectErrorCode(ExtractionError $error, callable $call): ExtractionError
    {
        try {
            $call();
            $this->fail("Expected {$error->value}");
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error);

            return $e->error;
        }
    }

    /** Copies $source into the test directory under a random name with its extension, as StoredFileExtraction does. */
    private function input(string $source): string
    {
        $input = $this->dir.'/'.bin2hex(random_bytes(8)).'.'.pathinfo($source, PATHINFO_EXTENSION);
        File::copy($source, $input);

        return $input;
    }

    /** Fake PHP (PHP_CLI_BIN) running the shell $body with the arguments of the reader. */
    private function fake(string $body): void
    {
        File::put($this->dir.'/php', "#!/bin/sh\n".$body."\n");
        chmod($this->dir.'/php', 0755);
        config(['contexico.extraction.php' => $this->dir.'/php']);
    }

    /**
     * Files left in the test directory (or its $subdirectory), without the notes of the fake program.
     *
     * @return list<string>
     */
    private function files(string $subdirectory = ''): array
    {
        $listed = is_dir($this->dir.$subdirectory) ? scandir($this->dir.$subdirectory) : false;
        $files = $listed === false ? [] : array_values(array_diff($listed, ['.', '..', 'args.txt', 'nice.txt', 'limit.txt']));
        sort($files);

        return $files;
    }

    /** Nothing is left in the temporary directory of StoredFileExtraction. */
    private function assertTemporaryDirectoryEmpty(string $when): void
    {
        $this->assertSame([], $this->files('/temp'), $when);
    }

    /** XLSX whose sheet uses $count different shared strings: its strings need more than 16 MB of PHP memory. */
    private function manyStringsWorkbook(int $count): string
    {
        $strings = '';
        $rows = '';
        for ($n = 0; $n < $count; $n++) {
            $strings .= '<si><t>shared string number '.$n.'</t></si>';
        }
        for ($n = 0; $n < 100; $n++) {
            $rows .= '<row><c t="s"><v>'.($n * 1000).'</v></c></row>';
        }
        $parts = $this->packageParts('xlsx');
        $parts['xl/sharedStrings.xml'] = '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$strings.'</sst>';
        $parts['xl/worksheets/sheet1.xml'] = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rows.'</sheetData></worksheet>';
        $parts['xl/_rels/workbook.xml.rels'] = str_replace('</Relationships>', '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>', $parts['xl/_rels/workbook.xml.rels']);

        return $this->writePackage($parts, 'xlsx');
    }
}
