<?php

namespace App\Classification;

/**
 * User regular expressions (PCRE, Unicode, case-insensitive) evaluated in bounded time: the JIT is off
 * during the match so that pcre.backtrack_limit (CLASSIFY_REGEX_BACKTRACK_LIMIT) always applies; an
 * exceeded limit or any other PCRE error is reported as an error, never as a match.
 */
final class SafeRegex
{
    private const DELIMITER = "\x01";

    public static function delimited(string $pattern): string
    {
        return self::DELIMITER.$pattern.self::DELIMITER.'iu';
    }

    /**
     * Compiles the expression; null when valid, otherwise a short PCRE error message.
     */
    public static function compileError(string $pattern, int $groups = -1): ?string
    {
        if (str_contains($pattern, self::DELIMITER)) {
            return 'invalid character';
        }

        $error = 'invalid expression';
        set_error_handler(function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            $result = preg_match(self::delimited($pattern), '');
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            return trim((string) preg_replace('/^preg_match\(\):\s*(Compilation failed:\s*)?/', '', $error));
        }

        if ($groups >= 0 && self::groupCount($pattern) !== $groups) {
            return 'groups';
        }

        return null;
    }

    /**
     * @return array{matched: bool, error: bool, groups: list<array{0: string, 1: int}>}
     */
    public static function match(string $pattern, string $subject): array
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', (string) max(1000, (int) config('contexico.classification.regex_backtrack_limit')));

        try {
            $result = @preg_match(self::delimited($pattern), $subject, $matches, PREG_OFFSET_CAPTURE);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        if ($result === false || preg_last_error() !== PREG_NO_ERROR) {
            return ['matched' => false, 'error' => true, 'groups' => []];
        }

        return ['matched' => $result === 1, 'error' => false, 'groups' => array_values($matches)];
    }

    /**
     * Every match of the pattern, each as the list of its groups with byte offsets.
     *
     * @return array{error: bool, matches: list<list<array{0: string, 1: int}>>}
     */
    public static function matchAll(string $pattern, string $subject): array
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', (string) max(1000, (int) config('contexico.classification.regex_backtrack_limit')));

        try {
            $result = @preg_match_all(self::delimited($pattern), $subject, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        if ($result === false || preg_last_error() !== PREG_NO_ERROR) {
            return ['error' => true, 'matches' => []];
        }

        return ['error' => false, 'matches' => array_map(array_values(...), $matches)];
    }

    private static function groupCount(string $pattern): int
    {
        @preg_match(self::delimited('(?:'.$pattern.')|'), '', $matches, PREG_UNMATCHED_AS_NULL);

        return count($matches) - 1;
    }
}
