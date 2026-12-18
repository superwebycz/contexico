<?php

namespace App\Extraction;

class TextNormalizer
{
    public function __construct(private readonly ?int $lineGap = null) {}

    /**
     * @return array{0: string|null, 1: bool}
     */
    public function normalize(string $text, int $maxBytes): array
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', '', $text);
        $text = (string) preg_replace('/\r\n?|\f|\x{2028}|\x{2029}/u', "\n", $text);
        $gap = $this->lineGap ?? (int) config('contexico.classification.line_gap');
        $lines = array_map(fn (string $line) => trim((string) preg_replace_callback(
            '/[^\S\n]+/u',
            fn (array $run) => mb_strlen($run[0]) >= $gap ? "\t" : ' ',
            $line,
        )), explode("\n", $text));
        $text = implode("\n", array_filter($lines, fn (string $line) => $line !== ''));

        if ($text === '') {
            return [null, false];
        }

        if (strlen($text) <= $maxBytes) {
            return [$text, false];
        }

        return [rtrim(mb_strcut($text, 0, $maxBytes, 'UTF-8')), true];
    }
}
