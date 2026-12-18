<?php

namespace Tests\Unit;

use App\Documents\FileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileNameTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'plain' => ['Faktura 2026.pdf', 'Faktura 2026.pdf'],
            'diacritics kept' => ['Příliš žluťoučký kůň.docx', 'Příliš žluťoučký kůň.docx'],
            'unix traversal' => ['../../etc/passwd', 'passwd'],
            'windows traversal' => ['..\\..\\boot.ini', 'boot.ini'],
            'absolute path' => ['/var/www/x.txt', 'x.txt'],
            'null byte' => ["a\0b.pdf", 'ab.pdf'],
            'control characters' => ["a\r\n\tb.txt", 'ab.txt'],
            'only dots' => ['..', 'file'],
            'empty' => ['', 'file'],
            'trailing slash' => ['folder/', 'file'],
            'leading and trailing dots and spaces' => [' .hidden.txt. ', 'hidden.txt'],
            'invalid utf8' => ["a\xff.txt", 'a?.txt'],
            'quotes kept for display' => ['"x".pdf', '"x".pdf'],
        ];
    }

    #[DataProvider('names')]
    public function test_sanitize(string $input, string $expected): void
    {
        $this->assertSame($expected, FileName::sanitize($input));
    }

    public function test_long_name_is_cut_to_255_characters_keeping_the_extension(): void
    {
        $name = FileName::sanitize(str_repeat('ž', 300).'.xlsx');

        $this->assertSame(255, mb_strlen($name));
        $this->assertStringEndsWith('ž.xlsx', $name);
    }

    public function test_long_name_with_an_absurd_extension_is_simply_cut(): void
    {
        $name = FileName::sanitize('a.'.str_repeat('b', 300));

        $this->assertSame(255, mb_strlen($name));
        $this->assertStringStartsWith('a.bbb', $name);
    }

    public function test_name_of_exactly_255_characters_is_unchanged(): void
    {
        $name = str_repeat('a', 251).'.pdf';

        $this->assertSame($name, FileName::sanitize($name));
    }
}
