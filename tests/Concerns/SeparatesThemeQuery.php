<?php

namespace Tests\Concerns;

use App\Settings\AppSettings;
use Illuminate\Support\Facades\DB;

/**
 * Web pages never query the database (P-1) with one exception since milestone 17: the layout reads the appearance
 * theme to write it on <html data-theme>, since milestone 21 in one query with the default language of the instance
 * (AppSettings::presentation). These helpers split that single query from the rest of the query log.
 */
trait SeparatesThemeQuery
{
    /**
     * @param  array{query: string, bindings: array<int, mixed>}  $query
     */
    private static function isThemeQuery(array $query): bool
    {
        return $query['query'] === 'select `value`, `key` from `settings` where `key` in (?, ?)' && $query['bindings'] === [AppSettings::THEME, AppSettings::DEFAULT_LOCALE];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function queriesOtherThanTheme(): array
    {
        return array_values(array_filter(DB::getQueryLog(), fn (array $query) => ! self::isThemeQuery($query)));
    }

    private static function themeQueryCount(): int
    {
        return count(array_filter(DB::getQueryLog(), fn (array $query) => self::isThemeQuery($query)));
    }
}
