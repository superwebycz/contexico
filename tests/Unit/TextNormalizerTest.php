<?php

namespace Tests\Unit;

use App\Enums\ExtractionError;
use App\Extraction\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function samples(): array
    {
        return [
            'nul and control characters' => ["a\x00b\x01c\x1Fd\x7Fe", 'abcde'],
            'short whitespace collapsed within a line, lines kept' => ["  jedna \tdva\r\n\n\ntři  ", "jedna dva\ntři"],
            'layout columns become a tab' => ["Datum splatnosti:     29. 9. 2026        VS: 1\fDruhá strana", "Datum splatnosti:\t29. 9. 2026\tVS: 1\nDruhá strana"],
            'two spaces are no gap' => ['a  b', 'a b'],
            'three spaces are a gap' => ['a   b', "a\tb"],
            'four spaces are a gap' => ['a    b', "a\tb"],
            'tabs and spaces mixed' => ["a \t b\t\tc", "a\tb c"],
            'gap at the line edges is trimmed' => ["    a    \n\tb", "a\nb"],
            'unicode whitespace' => ["a\u{00A0}\u{2003}b", 'a b'],
            'invalid utf8 scrubbed' => ["ok\xC3 konec", 'ok? konec'],
            'only whitespace' => [" \n\t\x00 ", null],
            'empty' => ['', null],
            'czech kept' => ['Příliš žluťoučký kůň', 'Příliš žluťoučký kůň'],
            'markup kept as text' => ['<script>alert(1)</script>', '<script>alert(1)</script>'],
        ];
    }

    #[DataProvider('samples')]
    public function test_text_is_cleaned(string $input, ?string $expected): void
    {
        $this->assertSame([$expected, false], (new TextNormalizer(3))->normalize($input, 1000));
    }

    public function test_the_gap_length_is_configurable(): void
    {
        $this->assertSame(["a\tb c", false], (new TextNormalizer(2))->normalize('a  b c', 100));
        $this->assertSame(['a b', false], (new TextNormalizer(5))->normalize('a    b', 100));
    }

    public function test_truncation_happens_on_a_character_boundary(): void
    {
        [$text, $truncated] = (new TextNormalizer(3))->normalize('ab'.str_repeat('č', 10), 7);

        $this->assertTrue($truncated);
        $this->assertSame('abčč', $text);
        $this->assertTrue(mb_check_encoding((string) $text, 'UTF-8'));
    }

    public function test_four_byte_characters_are_never_split(): void
    {
        foreach (range(1, 8) as $limit) {
            [$text] = (new TextNormalizer(3))->normalize('📄📄📄', $limit);
            $this->assertTrue(mb_check_encoding((string) $text, 'UTF-8'), "limit $limit");
            $this->assertSame(intdiv($limit, 4) * 4, strlen((string) $text));
        }
    }

    public function test_text_at_the_limit_is_not_truncated(): void
    {
        $this->assertSame(['abcd', false], (new TextNormalizer(3))->normalize('abcd', 4));
        $this->assertSame(['abc', true], (new TextNormalizer(3))->normalize('abcd', 3));
    }

    public function test_error_codes_are_the_fixed_list_and_classified(): void
    {
        $this->assertSame(
            ['unsupported_type', 'binary_missing', 'timeout', 'corrupt_file', 'password_protected', 'too_large', 'ocr_failed', 'unexpected', 'extraction_disabled', 'ocr_disabled', 'file_missing'],
            array_map(fn (ExtractionError $e) => $e->value, ExtractionError::cases()),
        );

        foreach ([ExtractionError::CorruptFile, ExtractionError::PasswordProtected, ExtractionError::TooLarge, ExtractionError::UnsupportedType, ExtractionError::FileMissing] as $permanent) {
            $this->assertFalse($permanent->isTransient(), $permanent->value);
        }
        foreach ([ExtractionError::BinaryMissing, ExtractionError::Timeout] as $transient) {
            $this->assertTrue($transient->isTransient(), $transient->value);
            $this->assertFalse($transient->isSkip());
        }
        $this->assertSame([ExtractionError::UnsupportedType, ExtractionError::ExtractionDisabled, ExtractionError::OcrDisabled], array_values(array_filter(ExtractionError::cases(), fn (ExtractionError $e) => $e->isSkip())));
    }
}
