<?php

namespace App\Settings;

use DateTimeImmutable;
use Illuminate\Http\Request;

/**
 * The languages of the interface (milestone 21): two-letter codes from config/contexico.php, names in lang. A user
 * either has an own choice (users.locale) or none (null), and the browser may carry the choice made on the sign-in page
 * in an unencrypted cookie.
 */
final class Locales
{
    public const COOKIE = 'contexico_locale';

    /**
     * The attribute of the request in which SetRequestLocale keeps the language of the installation for the rest of
     * the request (setLocale overwrites config('app.locale') with the language of the user).
     */
    public const INSTALL_ATTRIBUTE = 'contexico.install_locale';

    /**
     * The language of machine messages, used when a code is not supported.
     */
    public const FALLBACK = 'en';

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        $codes = config('contexico.locales', []);

        return array_values(array_filter(is_array($codes) ? $codes : [], 'is_string'));
    }

    /**
     * The code itself when it is one of the supported codes (exact match: neither "EN" nor "cs-CZ" passes), else null.
     */
    public static function supported(mixed $code): ?string
    {
        return is_string($code) && in_array($code, self::codes(), true) ? $code : null;
    }

    /**
     * The code itself when it is supported, else English.
     */
    public static function normalized(mixed $code): string
    {
        return self::supported($code) ?? self::FALLBACK;
    }

    /**
     * The language of the installation (APP_LOCALE): the value SetRequestLocale kept in the request before it set the
     * language of the user, outside a request (CLI, queues) config('app.locale'). Never config('app.locale') in the
     * middle of a request, which already holds the language of the user.
     */
    public static function installLocale(): string
    {
        $request = app()->bound('request') ? app('request') : null;
        $kept = $request instanceof Request ? $request->attributes->get(self::INSTALL_ATTRIBUTE) : null;

        return self::supported($kept) ?? self::normalized(config('app.locale'));
    }

    /**
     * The name of the language in that language ("Čeština", "English").
     */
    public static function name(string $code): string
    {
        $name = trans('dms.locale.self_name', [], $code);

        return is_string($name) ? $name : $code;
    }

    /**
     * A format of the language from lang (dms.locale.format.*: decimal, thousands, date, csv_separator,
     * currency), so a new language needs no change of the code; without a language the language of the request.
     */
    public static function format(string $name, ?string $locale = null): string
    {
        $format = trans('dms.locale.format.'.$name, [], $locale ?? app()->getLocale());

        return is_string($format) ? $format : '';
    }

    /**
     * A date (Y-m-d) in the pattern of the language: "15. 10. 2026", "10/15/2026". A value that is not a valid date is
     * returned as it is.
     */
    public static function date(string $date, ?string $locale = null): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed->format(self::format('date', $locale)) : $date;
    }

    /**
     * An amount with two decimal places and the separators of the language, followed by the currency:
     * "12 345,50 CZK", "12,345.50 CZK".
     */
    public static function amount(float $value, string $currency = '', ?string $locale = null): string
    {
        return trim(number_format($value, 2, self::format('decimal', $locale), self::format('thousands', $locale)).' '.$currency);
    }
}
