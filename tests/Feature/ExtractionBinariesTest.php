<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Extraction\ExtractionException;
use App\Extraction\ExtractionResult;
use App\Extraction\ToolAvailability;
use App\Extraction\ToolExtractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

/**
 * Real poppler-utils and tesseract against the fixtures in tests/Fixtures/extraction.
 * Skipped when the tools are missing; CONTEXICO_REQUIRE_BINARIES=1 turns a skip into a failure (CI).
 */
#[Group('extraction-binaries')]
class ExtractionBinariesTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    /**
     * @param  list<'pdftotext'|'pdftoppm'|'tesseract'>  $tools
     */
    private function requireTools(array $tools): void
    {
        $availability = new ToolAvailability;
        $available = $availability->tools();
        $missing = array_values(array_filter($tools, fn (string $tool) => ! $available[$tool]));

        if (in_array('tesseract', $tools, true) && $available['tesseract'] && $availability->languages()['missing'] !== []) {
            $missing[] = 'tesseract languages '.implode(',', $availability->languages()['missing']);
        }

        if ($missing === []) {
            return;
        }

        $message = 'Missing extraction tools: '.implode(', ', $missing);

        if (getenv('CONTEXICO_REQUIRE_BINARIES') === '1') {
            $this->fail($message);
        }

        $this->markTestSkipped($message);
    }

    private static function fixture(string $name): string
    {
        return base_path('tests/Fixtures/extraction/'.$name);
    }

    private function extract(string $name, string $mime): ExtractionResult
    {
        return (new ToolExtractor)->extract(self::fixture($name), $mime);
    }

    private function expectError(ExtractionError $error, string $name, string $mime): void
    {
        try {
            $this->extract($name, $mime);
            $this->fail("Expected {$error->value}");
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error);
        }
    }

    private static function folded(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', $text));
    }

    public function test_pdf_with_text_layer_keeps_czech_diacritics(): void
    {
        $this->requireTools(['pdftotext']);

        $result = $this->extract('text.pdf', 'application/pdf');

        $this->assertSame(ExtractionMethod::TextLayer, $result->method);
        $this->assertSame(1, $result->pages);
        $this->assertStringContainsString('borůvkovník', $result->text);
        $this->assertStringContainsString('Příliš žluťoučký kůň úpěl ďábelské ódy', $result->text);
    }

    public function test_password_protected_pdf(): void
    {
        $this->requireTools(['pdftotext']);
        $this->expectError(ExtractionError::PasswordProtected, 'encrypted.pdf', 'application/pdf');
    }

    public function test_corrupt_pdf(): void
    {
        $this->requireTools(['pdftotext']);
        $this->expectError(ExtractionError::CorruptFile, 'corrupt.pdf', 'application/pdf');
    }

    public function test_image_with_giant_declared_dimensions_is_rejected(): void
    {
        $this->requireTools(['tesseract']);
        $this->expectError(ExtractionError::TooLarge, 'huge.png', 'image/png');
    }

    public function test_scanned_image_is_recognised_with_czech_diacritics(): void
    {
        $this->requireTools(['tesseract']);

        $result = $this->extract('scan.png', 'image/png');

        $this->assertSame(ExtractionMethod::Ocr, $result->method);
        $this->assertStringContainsString('šafránovník', self::folded($result->text));
        $this->assertStringContainsString('žluťoučký kůň', self::folded($result->text));
    }

    public function test_pdf_made_of_images_is_recognised_by_ocr(): void
    {
        $this->requireTools(['pdftotext', 'pdftoppm', 'tesseract']);

        $result = $this->extract('scan.pdf', 'application/pdf');

        $this->assertSame(ExtractionMethod::Ocr, $result->method);
        $this->assertSame(1, $result->pages);
        $this->assertStringContainsString('šafránovník', self::folded($result->text));
    }

    public function test_blank_pdf_has_no_text_and_is_not_an_error(): void
    {
        $this->requireTools(['pdftotext', 'pdftoppm', 'tesseract']);

        $result = $this->extract('blank.pdf', 'application/pdf');

        $this->assertSame(ExtractionMethod::Ocr, $result->method);
        $this->assertSame('', trim($result->text));
    }

    public function test_slow_tool_is_stopped_by_the_timeout(): void
    {
        $this->requireTools(['pdftotext']);
        $script = storage_path('framework/testing/slow-pdftotext-'.getmypid());
        file_put_contents($script, "#!/bin/sh\nsleep 10\n");
        chmod($script, 0755);
        config(['contexico.extraction.pdftotext' => $script, 'contexico.extraction.timeout' => 1]);

        try {
            $this->expectError(ExtractionError::Timeout, 'text.pdf', 'application/pdf');
        } finally {
            unlink($script);
        }
    }

    public function test_extractor_leaves_no_intermediate_files_next_to_the_input(): void
    {
        $this->requireTools(['pdftotext', 'pdftoppm', 'tesseract']);
        $directory = storage_path('framework/testing/extraction-scratch-'.getmypid());
        File::ensureDirectoryExists($directory);
        $cases = ['text.pdf' => 'application/pdf', 'scan.pdf' => 'application/pdf', 'corrupt.pdf' => 'application/pdf', 'scan.png' => 'image/png'];

        try {
            foreach ($cases as $name => $mime) {
                File::copy(self::fixture($name), $directory.'/'.$name);

                try {
                    (new ToolExtractor)->extract($directory.'/'.$name, $mime);
                } catch (ExtractionException) {
                }

                $this->assertSame([$name], array_values(array_diff((array) scandir($directory), ['.', '..'])), $name);
                File::delete($directory.'/'.$name);
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_whole_pipeline_cleans_the_temporary_directory_after_success_and_failure(): void
    {
        $this->requireTools(['pdftotext']);
        Storage::fake('documents');
        $temp = storage_path('framework/testing/extraction-binaries-'.getmypid());
        config(['contexico.extraction.temp_dir' => $temp]);
        $document = $this->makeDocument(User::factory()->create());
        $ok = $this->storedFile($document, (string) file_get_contents(self::fixture('text.pdf')));
        $bad = $this->storedFile($document, (string) file_get_contents(self::fixture('corrupt.pdf')));
        $this->textFor($ok);
        $this->textFor($bad);

        try {
            $this->runExtraction($ok);
            $this->assertSame([], array_values(array_diff((array) scandir($temp), ['.', '..'])));
            $this->runExtraction($bad);
            $this->assertSame([], array_values(array_diff((array) scandir($temp), ['.', '..'])));
        } finally {
            File::deleteDirectory($temp);
        }

        $this->assertSame(ExtractionStatus::Done, $this->textOf($ok)->status);
        $this->assertStringContainsString('borůvkovník', (string) $this->textOf($ok)->content);
        $this->assertSame(ExtractionStatus::Failed, $this->textOf($bad)->status);
        $this->assertSame(ExtractionError::CorruptFile, $this->textOf($bad)->error_code);
    }
}
