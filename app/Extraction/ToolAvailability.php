<?php

namespace App\Extraction;

use Symfony\Component\Process\Process;

class ToolAvailability
{
    /**
     * @return array{pdftotext: bool, pdftoppm: bool, tesseract: bool}
     */
    public function tools(): array
    {
        return [
            'pdftotext' => ToolRunner::resolve((string) config('contexico.extraction.pdftotext')) !== null,
            'pdftoppm' => ToolRunner::resolve((string) config('contexico.extraction.pdftoppm')) !== null,
            'tesseract' => ToolRunner::resolve((string) config('contexico.extraction.tesseract')) !== null,
        ];
    }

    /**
     * @return array{required: list<string>, installed: list<string>, missing: list<string>}
     */
    public function languages(): array
    {
        $required = array_values(array_filter(explode('+', (string) config('contexico.extraction.ocr_languages'))));
        $binary = ToolRunner::resolve((string) config('contexico.extraction.tesseract'));
        $installed = [];

        if ($binary !== null) {
            $process = new Process([$binary, '--list-langs']);
            $process->setTimeout(10);
            $process->run();
            $lines = preg_split('/\R/', $process->getOutput().$process->getErrorOutput()) ?: [];
            $installed = array_values(array_filter(array_map('trim', $lines), fn (string $line) => preg_match('/^[A-Za-z0-9_]+$/', $line) === 1));
        }

        return ['required' => $required, 'installed' => $installed, 'missing' => array_values(array_diff($required, $installed))];
    }
}
