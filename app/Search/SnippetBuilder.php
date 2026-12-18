<?php

namespace App\Search;

class SnippetBuilder
{
    /**
     * @param  list<string>  $needles
     * @return list<array{text: string, match: bool}>
     */
    public function fragments(string $text, array $needles, bool $leadingCut = false, bool $trailingCut = false): array
    {
        $text = strtr($text, "\t\n", '  ');
        $chars = mb_str_split($text);
        $folded = mb_str_split(TextFolder::fold($text));
        $marked = array_fill(0, count($chars), false);

        foreach ($needles as $needle) {
            $marked = $this->mark($folded, mb_str_split(TextFolder::fold($needle)), str_contains($needle, ' '), $marked);
        }

        $texts = [];
        $flags = [];

        foreach ($chars as $index => $char) {
            $last = count($texts) - 1;

            if ($last >= 0 && $flags[$last] === $marked[$index]) {
                $texts[$last] .= $char;
            } else {
                $texts[] = $char;
                $flags[] = $marked[$index];
            }
        }

        if ($texts !== []) {
            $texts[0] = ($leadingCut ? '…' : '').$texts[0];
            $texts[count($texts) - 1] .= $trailingCut ? '…' : '';
        }

        $fragments = [];

        foreach ($texts as $index => $fragment) {
            $fragments[] = ['text' => $fragment, 'match' => $flags[$index]];
        }

        return $fragments;
    }

    /**
     * @param  list<string>  $haystack
     * @param  list<string>  $needle
     * @param  array<int, bool>  $marked
     * @return array<int, bool>
     */
    private function mark(array $haystack, array $needle, bool $phrase, array $marked): array
    {
        $length = count($needle);

        if ($length === 0) {
            return $marked;
        }

        for ($start = 0, $total = count($haystack) - $length; $start <= $total; $start++) {
            if (($start > 0 && $this->isWordChar($haystack[$start - 1])) || array_slice($haystack, $start, $length) !== $needle) {
                continue;
            }

            $end = $start + $length;

            while (! $phrase && $end < count($haystack) && $this->isWordChar($haystack[$end])) {
                $end++;
            }

            for ($i = $start; $i < $end; $i++) {
                $marked[$i] = true;
            }

            $start = $end - 1;
        }

        return $marked;
    }

    private function isWordChar(string $char): bool
    {
        return preg_match('/^[\p{L}\p{N}]$/u', $char) === 1;
    }
}
