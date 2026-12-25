<?php

namespace App\Settings;

use App\Audit\AuditLog;
use App\Documents\CompanyIdentifiers;
use App\Enums\AuditEventType;
use App\Jobs\RecomputeLinkChecks;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Administration settings stored in the database. A missing value means the default.
 */
class AppSettings
{
    public const FOUR_EYES = 'four_eyes';

    public const THEME = 'appearance.theme';

    /**
     * Naše firma (milestone 19, part A3): the IČO and DIČ of the own company, up to OUR_COMPANY_ROWS rows (a group of
     * companies); while it is empty the counterparty check is not done.
     */
    public const OUR_COMPANY = 'our_company';

    public const OUR_COMPANY_ROWS = 5;

    /**
     * The default language of the instance (milestone 21): one of Locales::codes(); no row means the language of the
     * installation (APP_LOCALE).
     */
    public const DEFAULT_LOCALE = 'default_locale';

    /**
     * The attribute of the request that keeps the result of presentation() for the rest of the request.
     */
    public const PRESENTATION_ATTRIBUTE = 'contexico.presentation';

    /**
     * Appearance themes fixed in the code (public/css/tokens.css).
     */
    public const THEMES = ['teal', 'light', 'dark'];

    /**
     * @var array{four_eyes: bool, 'appearance.theme': string, our_company: list<array{ico: string|null, dic: string|null}>}
     */
    public const DEFAULTS = [self::FOUR_EYES => true, self::THEME => 'teal', self::OUR_COMPANY => []];

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * Four-eyes rule: the author and the submitter of a document are never its approvers.
     * When switched off they may approve their own document if the workflow names them.
     */
    public function fourEyes(): bool
    {
        $stored = $this->stored(self::FOUR_EYES);

        return $stored === null ? self::DEFAULTS[self::FOUR_EYES] : (bool) $stored;
    }

    /**
     * Appearance theme for every user; an unknown stored value is read as the default.
     */
    public function theme(): string
    {
        return self::themeOf($this->stored(self::THEME));
    }

    /**
     * The default language of the instance: the valid stored value, else the language of the installation. It serves
     * users without an own choice and without the cookie, the separators of CSV and the external API of modules.
     */
    public function defaultLocale(): string
    {
        return Locales::supported($this->stored(self::DEFAULT_LOCALE)) ?? Locales::installLocale();
    }

    /**
     * The appearance theme and the stored default language read by ONE query and kept in the request for the language
     * middleware, the layout (the single exception of P-1) and the order of the currencies. Kept only for the request
     * and forgotten by set(); theme(), defaultLocale() and all() read the database themselves.
     *
     * @return array{theme: string, default_locale: string|null}
     *
     * @phpstan-impure
     */
    public function presentation(Request $request): array
    {
        $kept = $request->attributes->get(self::PRESENTATION_ATTRIBUTE);
        if (! is_array($kept)) {
            $kept = DB::table('settings')->whereIn('key', [self::THEME, self::DEFAULT_LOCALE])->pluck('value', 'key')
                ->map(fn (mixed $value) => $value === null ? null : json_decode((string) $value, true))->all();
            $request->attributes->set(self::PRESENTATION_ATTRIBUTE, $kept);
        }

        return ['theme' => self::themeOf($kept[self::THEME] ?? null), 'default_locale' => Locales::supported($kept[self::DEFAULT_LOCALE] ?? null)];
    }

    /**
     * The rows of Naše firma, normalized like the identifiers of documents; a stored row that no longer normalizes is
     * left out.
     *
     * @return list<array{ico: string|null, dic: string|null}>
     */
    public function ourCompany(): array
    {
        $stored = $this->stored(self::OUR_COMPANY);

        return self::ourCompanyRows(is_array($stored) ? array_values($stored) : []);
    }

    /**
     * The identifiers of Naše firma for the comparison (CompanyIdentifiers::same); none while it is empty.
     *
     * @return list<array{kind: string, value: string}>
     */
    public function ourIdentifiers(): array
    {
        $identifiers = [];
        foreach ($this->ourCompany() as $row) {
            if ($row['ico'] !== null) {
                $identifiers[] = ['kind' => CompanyIdentifiers::COMPANY, 'value' => $row['ico']];
            }
            if ($row['dic'] !== null) {
                $identifiers[] = ['kind' => CompanyIdentifiers::VAT, 'value' => $row['dic']];
            }
        }

        return $identifiers;
    }

    /**
     * Rows of IČO and DIČ normalized by CompanyIdentifiers::normalize (the same function as the reader of documents):
     * an empty or invalid value is null, a row without either and a repeated row are left out, at most
     * OUR_COMPANY_ROWS rows.
     *
     * @param  array<int, mixed>  $rows
     * @return list<array{ico: string|null, dic: string|null}>
     */
    public static function ourCompanyRows(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $ico = is_array($row) && is_string($row['ico'] ?? null) ? CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, $row['ico']) : null;
            $dic = is_array($row) && is_string($row['dic'] ?? null) ? CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, $row['dic']) : null;
            if ($ico !== null || $dic !== null) {
                $normalized[$ico.'|'.$dic] ??= ['ico' => $ico, 'dic' => $dic];
            }
        }

        return array_slice(array_values($normalized), 0, self::OUR_COMPANY_ROWS);
    }

    /**
     * @return array{four_eyes: bool, 'appearance.theme': string, our_company: list<array{ico: string|null, dic: string|null}>, default_locale: string|null}
     */
    public function all(): array
    {
        return [self::FOUR_EYES => $this->fourEyes(), self::THEME => $this->theme(), self::OUR_COMPANY => $this->ourCompany(), self::DEFAULT_LOCALE => Locales::supported($this->stored(self::DEFAULT_LOCALE))];
    }

    /**
     * Stores a setting and audits a real change (without an administrator only for the demo data). Naše firma is
     * normalized first and audited with its key and the numbers of rows only, never the IČO or DIČ; its change queues
     * the checks of every link again (milestone 19, part A4).
     *
     * @param  bool|string|array<int, mixed>|null  $value
     */
    public function set(Request $request, ?User $admin, string $key, bool|string|array|null $value): void
    {
        if ($key === self::OUR_COMPANY) {
            $value = self::ourCompanyRows(is_array($value) ? $value : []);
        }
        self::forgetPresentation($request);

        if ($key === self::DEFAULT_LOCALE) {
            $this->setDefaultLocale($request, $admin, Locales::supported($value));

            return;
        }

        DB::transaction(function () use ($request, $admin, $key, $value) {
            $previous = $this->all()[$key] ?? null;
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_by' => $admin?->id, 'updated_at' => now(), 'created_at' => now()]);

            if ($previous !== $value && $key === self::OUR_COMPANY) {
                $this->audit->recordSettings($request, AuditEventType::SettingsOurCompanyUpdated, ['key' => $key, 'previous_count' => is_array($previous) ? count($previous) : 0, 'count' => is_array($value) ? count($value) : 0]);
                RecomputeLinkChecks::dispatch();
            } elseif ($previous !== $value) {
                $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => $key, 'previous' => $previous, 'value' => $value]);
            }
        });
    }

    /**
     * The default language compares the STORED values (null = no row), not the effective ones: creating, changing and
     * deleting the row are audited with the stored values, saving the stored value again writes nothing.
     */
    private function setDefaultLocale(Request $request, ?User $admin, ?string $value): void
    {
        DB::transaction(function () use ($request, $admin, $value) {
            $previous = $this->stored(self::DEFAULT_LOCALE);
            if ($previous === $value) {
                return;
            }

            if ($value === null) {
                DB::table('settings')->where('key', self::DEFAULT_LOCALE)->delete();
            } else {
                DB::table('settings')->updateOrInsert(['key' => self::DEFAULT_LOCALE], ['value' => json_encode($value), 'updated_by' => $admin?->id, 'updated_at' => now(), 'created_at' => now()]);
            }
            $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => self::DEFAULT_LOCALE, 'previous' => $previous, 'value' => $value]);
        });
    }

    /**
     * Forgets the kept presentation in the given request and in the current one (a FormRequest holds a copy of the
     * attributes of the request it was made from).
     */
    private static function forgetPresentation(Request $request): void
    {
        $request->attributes->remove(self::PRESENTATION_ATTRIBUTE);
        $current = app()->bound('request') ? app('request') : null;
        if ($current instanceof Request) {
            $current->attributes->remove(self::PRESENTATION_ATTRIBUTE);
        }
    }

    /**
     * An unknown stored theme is read as the default.
     */
    private static function themeOf(mixed $stored): string
    {
        return is_string($stored) && in_array($stored, self::THEMES, true) ? $stored : self::DEFAULTS[self::THEME];
    }

    private function stored(string $key): mixed
    {
        $stored = DB::table('settings')->where('key', $key)->value('value');

        return $stored === null ? null : json_decode((string) $stored, true);
    }
}
