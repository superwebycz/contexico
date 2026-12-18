<?php

namespace App\Extraction;

use App\Documents\FileTypes;
use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;

class ToolExtractor implements TextExtractor
{
    /**
     * Whether text is read from files of $mimeType: PDF, PNG, JPEG, plain text and the six Office and OpenDocument
     * packages (milestone 27). Static, so it can be asked without the container, like Thumbnails::supports.
     */
    public static function readsText(?string $mimeType): bool
    {
        return $mimeType === 'application/pdf' || $mimeType === 'text/plain' || in_array($mimeType, ['image/png', 'image/jpeg'], true) || in_array($mimeType, FileTypes::OFFICE_MIME_TYPES, true);
    }

    public function supports(string $mimeType): bool
    {
        return self::readsText($mimeType);
    }

    public function extract(string $localPath, string $mimeType): ExtractionResult
    {
        if (in_array($mimeType, FileTypes::OFFICE_MIME_TYPES, true)) {
            return (new PackageTextExtractor)->extract($localPath, $mimeType);
        }

        $runner = new ToolRunner((int) config('contexico.extraction.timeout'), 0, (int) config('contexico.extraction.nice'), (int) config('contexico.extraction.threads'));

        return match (true) {
            $mimeType === 'application/pdf' => $this->pdf($runner, $localPath),
            in_array($mimeType, ['image/png', 'image/jpeg'], true) => $this->image($runner, $localPath),
            $mimeType === 'text/plain' => $this->plain($localPath),
            default => throw new ExtractionException(ExtractionError::UnsupportedType),
        };
    }

    private function pdf(ToolRunner $runner, string $path): ExtractionResult
    {
        $output = $this->scratch($path, 'txt');

        try {
            $result = $runner->run($this->binary('pdftotext'), ['-layout', '-enc', 'UTF-8', $path, $output]);

            if ($result['exit'] !== 0) {
                throw new ExtractionException($this->pdfError($result['exit'], $result['stderr']));
            }

            $raw = is_file($output) ? (string) file_get_contents($output) : '';
        } finally {
            $this->remove([$output]);
        }

        $pages = max(1, substr_count($raw, "\f"));
        $visible = (int) preg_match_all('/\S/u', $raw);

        if ($visible >= (int) config('contexico.extraction.min_chars_per_page') * $pages) {
            return new ExtractionResult($raw, ExtractionMethod::TextLayer, $pages);
        }

        return $this->scan($runner, $path, $pages);
    }

    private function scan(ToolRunner $runner, string $path, int $pages): ExtractionResult
    {
        $this->assertOcrEnabled();
        $limit = max(1, (int) config('contexico.extraction.ocr_max_pages'));
        $prefix = $this->scratch($path, 'page');
        $text = [];

        try {
            $result = $runner->run($this->binary('pdftoppm'), ['-r', '300', '-png', '-f', '1', '-l', (string) min($pages, $limit), $path, $prefix]);

            if ($result['exit'] !== 0) {
                throw new ExtractionException(ExtractionError::OcrFailed);
            }

            $images = glob($prefix.'-*.png') ?: [];
            sort($images);

            foreach ($images as $image) {
                $text[] = $this->ocr($runner, $image);
            }
        } finally {
            $this->remove(glob($prefix.'-*.png') ?: []);
        }

        return new ExtractionResult(implode("\n", $text), ExtractionMethod::Ocr, $pages, $pages > $limit);
    }

    private function image(ToolRunner $runner, string $path): ExtractionResult
    {
        $this->assertOcrEnabled();

        return new ExtractionResult($this->ocr($runner, $path), ExtractionMethod::Ocr, 1);
    }

    private function ocr(ToolRunner $runner, string $image): string
    {
        $size = @getimagesize($image);

        if ($size === false) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }

        if ((int) config('contexico.extraction.ocr_max_pixels') < $size[0] * $size[1]) {
            throw new ExtractionException(ExtractionError::TooLarge);
        }

        $languages = (string) config('contexico.extraction.ocr_languages');

        if (preg_match('/^[A-Za-z0-9_]+(\+[A-Za-z0-9_]+)*$/', $languages) !== 1) {
            throw new ExtractionException(ExtractionError::Unexpected);
        }

        $result = $runner->run($this->binary('tesseract'), [$image, 'stdout', '-l', $languages]);

        if ($result['exit'] !== 0) {
            throw new ExtractionException(ExtractionError::OcrFailed);
        }

        return $result['stdout'];
    }

    private function plain(string $path): ExtractionResult
    {
        $text = (string) file_get_contents($path);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }

        return new ExtractionResult($text, ExtractionMethod::Plain);
    }

    private function assertOcrEnabled(): void
    {
        if (! config('contexico.extraction.ocr_enabled')) {
            throw new ExtractionException(ExtractionError::OcrDisabled);
        }
    }

    private function binary(string $key): string
    {
        return (string) config('contexico.extraction.'.$key);
    }

    private function scratch(string $path, string $suffix): string
    {
        return dirname($path).'/'.bin2hex(random_bytes(8)).($suffix === 'page' ? '' : '.'.$suffix);
    }

    /**
     * @param  array<int, string>  $files
     */
    private function remove(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function pdfError(int $exit, string $stderr): ExtractionError
    {
        if ($exit === 3 || stripos($stderr, 'password') !== false) {
            return ExtractionError::PasswordProtected;
        }

        return ExtractionError::CorruptFile;
    }
}
