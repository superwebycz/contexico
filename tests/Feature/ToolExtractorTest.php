<?php

namespace Tests\Feature;

use App\Documents\FileTypes;
use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Extraction\ExtractionException;
use App\Extraction\PackageText;
use App\Extraction\TextExtractor;
use App\Extraction\ToolExtractor;
use App\Extraction\ToolRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tool based extractor against small shell scripts standing in for poppler and tesseract,
 * so the decision logic is tested without the real binaries (those are in ExtractionBinariesTest).
 */
class ToolExtractorTest extends TestCase
{
    private string $dir;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/tools-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
        $this->log = $this->dir.'/calls.log';
        config(['contexico.extraction.timeout' => 20, 'contexico.extraction.ocr_languages' => 'ces+eng']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function tool(string $name, string $body): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, "#!/bin/sh\necho \"$name \$*\" >> '{$this->log}'\n$body\n");
        chmod($path, 0755);
        config(['contexico.extraction.'.$name => $path]);

        return $path;
    }

    private function pdftotext(string $text, int $exit = 0, string $stderr = ''): void
    {
        $file = $this->dir.'/pdftotext.out';
        file_put_contents($file, $text);
        $this->tool('pdftotext', "echo '$stderr' >&2\n[ $exit -eq 0 ] && cp '$file' \"\$5\"\nexit $exit");
    }

    private function pdftoppm(int $exit = 0): void
    {
        $png = base_path('tests/Fixtures/files/sample.png');
        $this->tool('pdftoppm', "[ $exit -ne 0 ] && exit $exit\ni=1; while [ \$i -le \$7 ]; do cp '$png' \"\$9-\$i.png\"; i=\$((i+1)); done");
    }

    private function tesseract(string $text = 'rozpoznany text', int $exit = 0): void
    {
        $this->tool('tesseract', "[ $exit -ne 0 ] && exit $exit\nprintf '%s' '$text'");
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return is_file($this->log) ? array_values(array_filter(explode("\n", (string) file_get_contents($this->log)))) : [];
    }

    private function input(string $content, string $name = 'input'): string
    {
        file_put_contents($this->dir.'/'.$name, $content);

        return $this->dir.'/'.$name;
    }

    private function expectError(ExtractionError $error, callable $run): void
    {
        try {
            $run();
            $this->fail("Expected {$error->value}");
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error);
        }
    }

    public function test_supported_types_are_pdf_png_jpeg_plain_text_and_the_six_package_types(): void
    {
        $extractor = new ToolExtractor;

        foreach (['application/pdf', 'image/png', 'image/jpeg', 'text/plain', ...FileTypes::OFFICE_MIME_TYPES] as $mime) {
            $this->assertTrue($extractor->supports($mime), $mime);
            $this->assertTrue(ToolExtractor::readsText($mime), $mime);
        }
        foreach (['application/msword', 'application/vnd.ms-excel', 'application/vnd.oasis.opendocument.text-template', 'image/svg+xml', 'text/html', 'application/zip', ''] as $mime) {
            $this->assertFalse($extractor->supports($mime), $mime);
            $this->assertFalse(ToolExtractor::readsText($mime), $mime);
        }
        $this->assertFalse(ToolExtractor::readsText(null), 'A file without a type has no text.');
        $this->assertEqualsCanonicalizing(FileTypes::OFFICE_MIME_TYPES, array_keys(PackageText::FORMATS), 'The reader reads exactly the six types of FileTypes.');
        $this->expectError(ExtractionError::UnsupportedType, fn () => $extractor->extract($this->input('x'), 'application/zip'));
        $this->assertInstanceOf(ToolExtractor::class, $this->app->make(TextExtractor::class), 'ToolExtractor stays the only binding (T1).');
    }

    public function test_package_types_go_to_the_package_reader_in_its_subprocess(): void
    {
        $php = $this->dir.'/php';
        file_put_contents($php, "#!/bin/sh\nprintf '%s\\n' \"$@\" >> '{$this->log}'\nprintf 'Text z balíku' > \"\${11}\"\n");
        chmod($php, 0755);
        config(['contexico.extraction.php' => $php]);
        $this->pdftotext('nikdy');

        foreach (FileTypes::OFFICE_MIME_TYPES as $mime) {
            $result = (new ToolExtractor)->extract($this->input('PK'), $mime);

            $this->assertSame(['Text z balíku', ExtractionMethod::Office, null, false], [$result->text, $result->method, $result->pages, $result->truncated], $mime);
        }
        $calls = $this->calls();
        $this->assertSame(base_path('bin/package-text.php'), $calls[8], 'The reader script, never pdftotext.');
        $this->assertSame(FileTypes::OFFICE_MIME_TYPES, array_values(array_filter($calls, fn (string $line) => in_array($line, FileTypes::OFFICE_MIME_TYPES, true))));
        $this->assertNotContains('pdftotext', array_map(fn (string $line) => strtok($line, ' '), $calls));
        $this->assertSame([], glob($this->dir.'/*.txt') ?: [], 'The output file of the reader is removed.');

        file_put_contents($php, "#!/bin/sh\nexit 7\n");
        $this->expectError(ExtractionError::BinaryMissing, fn () => (new ToolExtractor)->extract($this->input('PK'), FileTypes::OFFICE_MIME_TYPES[0]));
        $this->assertTrue(ExtractionError::BinaryMissing->isTransient(), 'A missing zip is retried and ends as Error in Indexing (refinement 12).');
    }

    public function test_pdf_with_a_text_layer_uses_pdftotext_only(): void
    {
        $this->pdftotext(str_repeat('Hustý textový obsah stránky. ', 3)."\f".str_repeat('Druhá strana textu. ', 3)."\f");
        $this->tesseract();

        $result = (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf');

        $this->assertSame(ExtractionMethod::TextLayer, $result->method);
        $this->assertSame(2, $result->pages);
        $this->assertStringContainsString('Druhá strana', $result->text);
        $this->assertFalse($result->truncated);
        $calls = $this->calls();
        $this->assertCount(1, $calls);
        $this->assertMatchesRegularExpression('#^pdftotext -layout -enc UTF-8 '.preg_quote($this->dir, '#').'/input '.preg_quote($this->dir, '#').'/[0-9a-f]{16}\.txt$#', $calls[0]);
    }

    public function test_pdf_with_too_little_text_per_page_is_treated_as_a_scan(): void
    {
        $this->pdftotext("12\f3\f\f");
        $this->pdftoppm();
        $this->tesseract('text ze skenu');

        $result = (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf');

        $this->assertSame(ExtractionMethod::Ocr, $result->method);
        $this->assertSame(3, $result->pages);
        $this->assertSame("text ze skenu\ntext ze skenu\ntext ze skenu", $result->text);
        $this->assertFalse($result->truncated);
        $calls = $this->calls();
        $this->assertCount(5, $calls);
        $this->assertMatchesRegularExpression('#^pdftoppm -r 300 -png -f 1 -l 3 \S+/input \S+/[0-9a-f]{16}$#', $calls[1]);
        $this->assertMatchesRegularExpression('#^tesseract \S+-1\.png stdout -l ces\+eng$#', $calls[2]);
        $this->assertMatchesRegularExpression('#^tesseract \S+-3\.png stdout -l ces\+eng$#', $calls[4]);
    }

    public function test_scan_threshold_is_twenty_visible_characters_per_page(): void
    {
        $this->pdftotext(str_repeat('a', 20)."\f".str_repeat(' ', 50).str_repeat('b', 19)."\f");
        $this->pdftoppm();
        $this->tesseract();

        $this->assertSame(ExtractionMethod::Ocr, (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf')->method, '39 visible characters on 2 pages.');

        $this->pdftotext(str_repeat('a', 20)."\f".str_repeat('b', 20)."\f");
        $this->assertSame(ExtractionMethod::TextLayer, (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf')->method);
    }

    public function test_ocr_of_a_long_scan_is_limited_to_the_configured_pages_and_marked_truncated(): void
    {
        config(['contexico.extraction.ocr_max_pages' => 2]);
        $this->pdftotext(str_repeat("\f", 5));
        $this->pdftoppm();
        $this->tesseract('strana');

        $result = (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf');

        $this->assertSame(5, $result->pages);
        $this->assertTrue($result->truncated);
        $this->assertSame("strana\nstrana", $result->text);
        $this->assertStringContainsString(' -l 2 ', $this->calls()[1]);
    }

    /**
     * @return array<string, array{int, string, ExtractionError}>
     */
    public static function pdftotextFailures(): array
    {
        return [
            'password' => [1, 'Command Line Error: Incorrect password', ExtractionError::PasswordProtected],
            'permissions' => [3, '', ExtractionError::PasswordProtected],
            'corrupt' => [1, "Syntax Error: Couldn't read xref table", ExtractionError::CorruptFile],
            'other' => [99, '', ExtractionError::CorruptFile],
        ];
    }

    #[DataProvider('pdftotextFailures')]
    public function test_pdftotext_failures_map_to_fixed_codes(int $exit, string $stderr, ExtractionError $error): void
    {
        $this->pdftotext('', $exit, $stderr);

        $this->expectError($error, fn () => (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf'));
    }

    public function test_failing_rasterisation_or_ocr_is_ocr_failed(): void
    {
        $this->pdftotext('');
        $this->pdftoppm(1);
        $this->expectError(ExtractionError::OcrFailed, fn () => (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf'));

        $this->tesseract('', 1);
        $this->expectError(ExtractionError::OcrFailed, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png'));
    }

    public function test_missing_binaries_are_reported(): void
    {
        config(['contexico.extraction.pdftotext' => $this->dir.'/missing', 'contexico.extraction.tesseract' => 'surely-not-installed-tesseract']);

        $this->expectError(ExtractionError::BinaryMissing, fn () => (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf'));
        $this->expectError(ExtractionError::BinaryMissing, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png'));
    }

    public function test_slow_tool_is_killed_after_the_timeout(): void
    {
        config(['contexico.extraction.timeout' => 1]);
        $this->tool('pdftotext', 'sleep 5');
        $started = microtime(true);

        $this->expectError(ExtractionError::Timeout, fn () => (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf'));

        $this->assertLessThan(4, microtime(true) - $started);
    }

    public function test_the_timeout_covers_the_whole_extraction_not_each_call(): void
    {
        $runner = new ToolRunner(0);

        $this->expectError(ExtractionError::Timeout, fn () => $runner->run(PHP_BINARY, ['-v']));
    }

    public function test_a_memory_cap_runs_the_tool_under_prlimit_and_stops_a_greedy_one(): void
    {
        if (ToolRunner::resolve('prlimit') === null) {
            $this->markTestSkipped('Missing tool prlimit (util-linux)');
        }
        $greedy = ['-n', '-d', 'memory_limit=-1', '-r', 'echo strlen(str_repeat("x", 400 * 1024 * 1024));'];

        $this->assertSame(['exit' => 0, 'stdout' => '1'], array_intersect_key((new ToolRunner(10, 256 * 1024 * 1024))->run(PHP_BINARY, ['-n', '-r', 'echo 1;']), ['exit' => 0, 'stdout' => '']));
        $this->assertNotSame(0, (new ToolRunner(10, 256 * 1024 * 1024))->run(PHP_BINARY, $greedy)['exit'], 'A tool over the cap fails instead of eating the memory of the worker.');
        $this->assertSame(0, (new ToolRunner(10))->run('true', [])['exit'], 'Without a cap nothing changes (text extraction).');
    }

    public function test_a_priority_option_runs_the_tool_under_nice_inside_prlimit(): void
    {
        if (ToolRunner::resolve('nice') === null) {
            $this->markTestSkipped('Missing tool nice (coreutils)');
        }
        $base = (int) trim((new ToolRunner(10))->run('nice', [])['stdout']);

        $this->assertSame((string) min(19, $base + 10), trim((new ToolRunner(10, 0, 10))->run('nice', [])['stdout']), 'nice adds to the priority of the worker (at most 19).');
        $this->assertSame((string) $base, trim((new ToolRunner(10, 0, 0))->run('nice', [])['stdout']), 'Without the option nothing changes.');

        if (ToolRunner::resolve('prlimit') !== null) {
            $limited = (new ToolRunner(10, 256 * 1024 * 1024, 10))->run('sh', ['-c', 'ulimit -v; nice']);
            $this->assertSame([(string) (256 * 1024), (string) min(19, $base + 10)], explode("\n", trim($limited['stdout'])), 'prlimit --as=… -- nice -n 10 tool');
        }
    }

    public function test_a_threads_option_limits_the_openmp_threads_of_the_tool_and_keeps_its_inherited_environment(): void
    {
        $inherited = getenv('OMP_THREAD_LIMIT');

        $this->assertSame('2', trim((new ToolRunner(10, 0, 0, 2))->run('printenv', ['OMP_THREAD_LIMIT'])['stdout']), 'OMP_THREAD_LIMIT reaches the tool (milestone 28, T7).');
        $this->assertSame($inherited === false ? '' : $inherited, trim((new ToolRunner(10))->run('printenv', ['OMP_THREAD_LIMIT'])['stdout']), 'Without the option nothing changes.');
        $this->assertSame((new ToolRunner(10))->run('printenv', ['PATH'])['stdout'], (new ToolRunner(10, 0, 0, 1))->run('printenv', ['PATH'])['stdout'], 'The variable is added to the environment of the worker, nothing else changes.');
        $this->assertSame(
            count(array_filter(explode("\n", (new ToolRunner(10))->run('printenv', [])['stdout']), fn (string $line) => ! str_starts_with($line, 'OMP_THREAD_LIMIT=') && $line !== '')) + 1,
            count(array_filter(explode("\n", (new ToolRunner(10, 0, 0, 1))->run('printenv', [])['stdout']), fn (string $line) => $line !== '')),
            'One variable more, none lost.',
        );

        if (ToolRunner::resolve('nice') !== null && ToolRunner::resolve('prlimit') !== null) {
            $base = (int) trim((new ToolRunner(10))->run('nice', [])['stdout']);
            $limited = (new ToolRunner(10, 256 * 1024 * 1024, 10, 1))->run('sh', ['-c', 'ulimit -v; nice; printenv OMP_THREAD_LIMIT']);
            $this->assertSame([(string) (256 * 1024), (string) min(19, $base + 10), '1'], explode("\n", trim($limited['stdout'])), 'prlimit --as=… -- nice -n 10 tool, with the thread limit.');
        }
    }

    public function test_text_extraction_and_ocr_run_with_lower_priority_and_one_openmp_thread(): void
    {
        if (ToolRunner::resolve('nice') === null) {
            $this->markTestSkipped('Missing tool nice (coreutils)');
        }
        $base = (int) trim((new ToolRunner(10))->run('nice', [])['stdout']);
        $environment = 'echo "$(basename "$0") threads=$OMP_THREAD_LIMIT nice=$(nice)" >> \''.$this->dir.'/environment.log\'';
        $this->tool('pdftotext', $environment."\nprintf '%s' 'x' > \"\$5\"");
        $png = base_path('tests/Fixtures/files/sample.png');
        $this->tool('pdftoppm', $environment."\ncp '$png' \"\$9-1.png\"");
        $this->tool('tesseract', $environment."\nprintf '%s' 'rozpoznany text'");

        $this->assertSame(1, config('contexico.extraction.threads'), 'Always one thread (P0-2): two workers with more threads were slower than one.');
        $this->assertSame(10, config('contexico.extraction.nice'));
        $result = (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf');
        (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png');

        $this->assertSame([ExtractionMethod::Ocr, 'rozpoznany text'], [$result->method, $result->text]);
        $nice = min(19, $base + 10);
        $this->assertSame([
            "pdftotext threads=1 nice=$nice", "pdftoppm threads=1 nice=$nice", "tesseract threads=1 nice=$nice", "tesseract threads=1 nice=$nice",
        ], explode("\n", trim((string) file_get_contents($this->dir.'/environment.log'))), 'pdftotext, pdftoppm and tesseract (milestone 28, T7).');
    }

    public function test_a_tool_killed_by_a_signal_is_an_unexpected_transient_failure(): void
    {
        foreach (['kill -SEGV $$', 'kill -KILL $$'] as $script) {
            $this->expectError(ExtractionError::Unexpected, fn () => (new ToolRunner(10))->run('sh', ['-c', $script]));
        }
        $this->assertTrue(ExtractionError::Unexpected->isTransient());
    }

    public function test_image_is_recognised_with_the_configured_languages(): void
    {
        $this->tesseract('Kontrolní slovo');

        $result = (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png');

        $this->assertSame(ExtractionMethod::Ocr, $result->method);
        $this->assertSame(1, $result->pages);
        $this->assertSame('Kontrolní slovo', $result->text);
        $this->assertStringEndsWith('stdout -l ces+eng', $this->calls()[0]);
    }

    public function test_image_with_huge_declared_dimensions_is_rejected_before_ocr(): void
    {
        $this->tesseract();

        $this->expectError(ExtractionError::TooLarge, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/extraction/huge.png')), 'image/png'));

        $this->assertSame([], $this->calls());
    }

    public function test_pixel_limit_comes_from_configuration(): void
    {
        config(['contexico.extraction.ocr_max_pixels' => 0]);
        $this->tesseract();

        $this->expectError(ExtractionError::TooLarge, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png'));
    }

    public function test_unreadable_image_is_corrupt(): void
    {
        $this->tesseract();

        $this->expectError(ExtractionError::CorruptFile, fn () => (new ToolExtractor)->extract($this->input('not an image'), 'image/jpeg'));
        $this->assertSame([], $this->calls());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeLanguages(): array
    {
        return ['shell' => ['ces; rm -rf /'], 'option' => ['--help'], 'empty' => [''], 'path' => ['../eng']];
    }

    #[DataProvider('unsafeLanguages')]
    public function test_unsafe_language_configuration_never_reaches_the_tool(string $languages): void
    {
        config(['contexico.extraction.ocr_languages' => $languages]);
        $this->tesseract();

        $this->expectError(ExtractionError::Unexpected, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png'));
        $this->assertSame([], $this->calls());
    }

    public function test_disabled_ocr_skips_images_and_scans_but_not_text_layers(): void
    {
        config(['contexico.extraction.ocr_enabled' => false]);
        $this->tesseract();
        $this->pdftoppm();

        $this->expectError(ExtractionError::OcrDisabled, fn () => (new ToolExtractor)->extract((string) realpath(base_path('tests/Fixtures/files/sample.png')), 'image/png'));
        $this->pdftotext('');
        $this->expectError(ExtractionError::OcrDisabled, fn () => (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf'));
        $this->pdftotext(str_repeat('text vrstva ', 5));
        $this->assertSame(ExtractionMethod::TextLayer, (new ToolExtractor)->extract($this->input('%PDF'), 'application/pdf')->method);
    }

    public function test_plain_text_is_read_as_utf8(): void
    {
        $extractor = new ToolExtractor;

        $result = $extractor->extract($this->input("\xEF\xBB\xBFPříliš žluťoučký"), 'text/plain');
        $this->assertSame('Příliš žluťoučký', $result->text);
        $this->assertSame(ExtractionMethod::Plain, $result->method);
        $this->assertNull($result->pages);

        $this->expectError(ExtractionError::CorruptFile, fn () => $extractor->extract($this->input("neplatn\xE9 UTF-8"), 'text/plain'));
        $this->assertSame([], $this->calls(), 'Plain text never starts a process.');
    }

    public function test_tool_paths_are_resolved_without_a_shell(): void
    {
        $this->assertNull(ToolRunner::resolve(''));
        $this->assertNull(ToolRunner::resolve($this->dir.'/missing'));
        $this->assertNull(ToolRunner::resolve('surely-not-installed-tool'));
        $this->assertSame(PHP_BINARY, ToolRunner::resolve(PHP_BINARY));
        $this->assertNotNull(ToolRunner::resolve('sh'));

        $result = (new ToolRunner(5))->run('sh', ['-c', 'printf "%s" "$0"', 'a b; echo injected']);
        $this->assertSame('a b; echo injected', $result['stdout'], 'Arguments are passed verbatim, never parsed by a shell.');
    }
}
