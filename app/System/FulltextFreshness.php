<?php

namespace App\System;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the FULLTEXT indexes still find the rows they hold, for the row db_fulltext_fresh of contexico:doctor and
 * System status. After a crash of the database server InnoDB can give new rows the internal FULLTEXT numbers of rows
 * deleted just before the crash; the index keeps those numbers as deleted, so search leaves the new rows out until
 * the table is rebuilt (OPTIMIZE TABLE). Read-only: samples the rows changed last, the newest rows and rows spread
 * over each table, and asks the index for words of their own text.
 */
class FulltextFreshness
{
    /**
     * The FULLTEXT indexes of Contexico by table: the columns of each index, as the migrations create them.
     */
    public const INDEXES = [
        'documents' => [['name', 'search_text'], ['summary']],
        'document_file_texts' => [['content']],
        'counterparties' => [['name']],
    ];

    public const RECENT = 1000;

    public const NEWEST = 100;

    public const SPREAD = 100;

    private const BATCH = 200;

    public const TEXT_LENGTH = 500;

    private const WORDS = 3;

    /**
     * The default stopwords of InnoDB (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD); the index leaves them out.
     */
    private const STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    /**
     * @return array{sampled: int, missing: int, tables: list<string>}
     */
    public function check(): array
    {
        $min = max(1, (int) (self::value(DB::selectOne('select @@innodb_ft_min_token_size as v'), 'v') ?? 3));
        $max = max($min, (int) (self::value(DB::selectOne('select @@innodb_ft_max_token_size as v'), 'v') ?? 84));
        $sampled = 0;
        $missing = 0;
        $tables = [];

        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $ids = $this->sample($table);
            $probed = [];
            $lost = [];
            foreach ($indexes as $columns) {
                [$withWords, $notFound] = $this->probe($table, $columns, $ids, $min, $max);
                $probed += array_fill_keys($withWords, true);
                $lost += array_fill_keys($notFound, true);
            }
            $sampled += count($probed);
            $missing += count($lost);
            if ($lost !== []) {
                $tables[] = $table;
            }
        }

        return ['sampled' => $sampled, 'missing' => $missing, 'tables' => $tables];
    }

    /**
     * The rows changed last (the first rows written after a crash are the ones the index can lose, and they stay among
     * them for a long time), the newest rows and rows spread evenly over the ids of the table.
     *
     * @return list<int>
     */
    private function sample(string $table): array
    {
        $recent = DB::table($table)->orderByDesc('updated_at')->orderByDesc('id')->limit(self::RECENT)->pluck('id')->all();
        $newest = DB::table($table)->orderByDesc('id')->limit(self::NEWEST)->pluck('id')->all();
        $bounds = get_object_vars(DB::table($table)->selectRaw('min(id) as low, max(id) as high')->first() ?? new \stdClass);
        $low = is_numeric($bounds['low'] ?? null) ? (int) $bounds['low'] : 0;
        $high = is_numeric($bounds['high'] ?? null) ? (int) $bounds['high'] : 0;
        $spread = [];
        if ($low > 0) {
            $query = null;
            foreach (array_unique(array_map(fn (int $i) => $low + intdiv(($high - $low) * $i, self::SPREAD), range(0, self::SPREAD - 1))) as $target) {
                $part = DB::table($table)->select('id')->where('id', '>=', $target)->orderBy('id')->limit(1);
                $query = $query === null ? $part : $query->unionAll($part);
            }
            $spread = $query?->pluck('id')->all() ?? [];
        }

        return array_values(array_unique(array_map(fn (mixed $id) => (int) (is_numeric($id) ? $id : 0), [...$recent, ...$newest, ...$spread])));
    }

    /**
     * Asks for the rarest word (in the sample) of each row first; a row not found is read again (it may have changed
     * meanwhile) and asked for with its three rarest words.
     *
     * @param  list<literal-string>  $columns
     * @param  list<int>  $ids
     * @return array{0: list<int>, 1: list<int>} the rows with words to ask for and the rows the index does not find
     */
    private function probe(string $table, array $columns, array $ids, int $min, int $max): array
    {
        $tokens = $this->tokens($table, $columns, $ids, $min, $max);
        $frequency = [];
        foreach ($tokens as $rowTokens) {
            foreach (array_keys($rowTokens) as $key) {
                $frequency[$key] = ($frequency[$key] ?? 0) + 1;
            }
        }
        $match = 'MATCH('.implode(', ', $columns).') AGAINST (? IN BOOLEAN MODE)';
        $candidates = $this->unfound($table, $match, array_map(fn (array $rowTokens) => array_slice(self::rarest($rowTokens, $frequency), 0, 1), $tokens));
        $notFound = $candidates === [] ? [] : $this->unfound($table, $match, array_map(fn (array $rowTokens) => self::rarest($rowTokens, $frequency), $this->tokens($table, $columns, $candidates, $min, $max)));

        return [array_keys($tokens), $notFound];
    }

    /**
     * @param  non-empty-array<int|string, string>  $tokens
     * @param  array<int|string, int>  $frequency
     * @return list<string> the three words of the row found in the fewest rows of the sample, the longer first
     */
    private static function rarest(array $tokens, array $frequency): array
    {
        $keys = array_keys($tokens);
        usort($keys, fn (int|string $a, int|string $b) => [$frequency[$a] ?? 0, mb_strlen($tokens[$b])] <=> [$frequency[$b] ?? 0, mb_strlen($tokens[$a])]);

        return array_map(fn (int|string $key) => $tokens[$key], array_slice($keys, 0, self::WORDS));
    }

    /**
     * @param  literal-string  $match
     * @param  array<int, list<string>>  $words
     * @return list<int> the rows none of whose words finds them
     */
    private function unfound(string $table, string $match, array $words): array
    {
        $unfound = [];
        foreach (array_chunk($words, self::BATCH, true) as $chunk) {
            $query = [];
            foreach ($chunk as $rowWords) {
                foreach ($rowWords as $word) {
                    $query[mb_strtolower($word)] = $word;
                }
            }
            $found = array_map(fn (mixed $id) => (int) (is_numeric($id) ? $id : 0), DB::table($table)->whereIn('id', array_keys($chunk))->whereRaw($match, [implode(' ', $query)])->pluck('id')->all());
            array_push($unfound, ...array_values(array_diff(array_keys($chunk), $found)));
        }

        return $unfound;
    }

    /**
     * The words of the start of each row the index keeps as they are: letters, digits and the underscore between
     * other characters, not next to an apostrophe or a combining mark, without characters outside the Basic
     * Multilingual Plane (MariaDB does not take them for letters), of an indexed length, no stopword; keyed by lower
     * case, written as in the text (the collation ignores case, lower case could change the letters).
     *
     * @param  list<literal-string>  $columns
     * @param  list<int>  $ids
     * @return array<int, non-empty-array<int|string, string>>
     */
    protected function tokens(string $table, array $columns, array $ids, int $min, int $max): array
    {
        if ($ids === []) {
            return [];
        }
        $select = ['id'];
        foreach ($columns as $column) {
            $select[] = DB::raw('LEFT('.$column.', '.self::TEXT_LENGTH.') as '.$column);
        }
        $result = [];

        foreach (DB::table($table)->whereIn('id', $ids)->get($select) as $row) {
            $data = get_object_vars($row);
            $tokens = [];
            foreach ($columns as $column) {
                $text = is_string($data[$column] ?? null) ? $data[$column] : '';
                if (mb_strlen($text) >= self::TEXT_LENGTH) {
                    $text = (string) preg_replace("/[\\p{L}\\p{N}_\\p{M}']+$/u", '', $text);
                }
                preg_match_all("/(?<![\\p{L}\\p{N}_\\p{M}'])[\\p{L}\\p{N}_]+(?![\\p{L}\\p{N}_\\p{M}'])/u", $text, $matches);
                foreach ($matches[0] as $token) {
                    $key = mb_strtolower($token);
                    $length = mb_strlen($token);
                    if ($length >= $min && $length <= $max && preg_match('/[\p{L}\p{N}]/u', $token) === 1 && preg_match('/[\x{10000}-\x{10FFFF}]/u', $token) !== 1 && ! in_array($key, self::STOPWORDS, true)) {
                        $tokens[$key] ??= $token;
                    }
                }
            }
            if ($tokens !== []) {
                $result[(int) (is_numeric($data['id'] ?? null) ? $data['id'] : 0)] = $tokens;
            }
        }

        return $result;
    }

    private static function value(mixed $row, string $name): ?string
    {
        $data = is_object($row) ? get_object_vars($row) : [];

        return isset($data[$name]) && is_scalar($data[$name]) ? (string) $data[$name] : null;
    }
}
