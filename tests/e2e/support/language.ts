import type { APIRequestContext, Cookie, Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { PASSWORD, ROOT, STATE_DIR, serverEnv } from './env';

export type LanguageAccount = 'lang-admin' | 'lang-user';

/**
 * Accounts only for tests/e2e/language.spec.ts (milestone 21, D3). global-setup.ts creates them, signs them in
 * (STATE_DIR/lang-admin.json, lang-user.json) and gives lang-user one draft invoice (STATE_DIR/language.json), so the
 * language tests never change the shared accounts the later files use with Czech locators.
 */
export const LANGUAGE_USERS: Record<LanguageAccount, { email: string; name: string; admin: boolean }> = {
    'lang-admin': { email: 'lang-admin@e2e.test', name: 'Lang Admin E2E', admin: true },
    'lang-user': { email: 'lang-user@e2e.test', name: 'Lang User E2E', admin: false },
};

export const LANGUAGE_DOCUMENT_NAME = 'Language check invoice';
export const LANGUAGE_SEED = path.join(STATE_DIR, 'language.json');
export const LOCALE_COOKIE = 'contexico_locale';

export function languageState(account: LanguageAccount): string {
    return path.join(STATE_DIR, `${account}.json`);
}

export function languageSeed(): { document: number } {
    return JSON.parse(fs.readFileSync(LANGUAGE_SEED, 'utf8')) as { document: number };
}

export type CzechText = { key: string; text: string };

// Prints every text of lang/cs/dms.php and lang/en/dms.php as {"cs": {"dot.key": "text"}, "en": {…}}; plain PHP, no
// application and no database.
const LANG_DUMP = [
    '$flat = function (array $values, string $prefix = "") use (&$flat): array {',
    '    $out = [];',
    '    foreach ($values as $key => $value) {',
    '        if (is_array($value)) { $out += $flat($value, $prefix.$key."."); } else { $out[$prefix.$key] = (string) $value; }',
    '    }',
    '    return $out;',
    '};',
    'echo json_encode(["cs" => $flat(require "lang/cs/dms.php"), "en" => $flat(require "lang/en/dms.php")], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);',
].join('\n');

let czech: CzechText[] | null = null;

export function normaliseText(text: string): string {
    return text.replace(/\s+/gu, ' ').trim().toLocaleLowerCase('cs');
}

function segments(text: string): string[] {
    return text
        .split('|')
        .map((form) => form.replace(/^\s*(\{\d+\}|\[[\d*]+,\s*[\d*]+\])\s*/u, ''))
        .flatMap((form) => form.split(/<[^>]*>|:[A-Za-z_][A-Za-z0-9_]*/u))
        .map(normaliseText)
        .filter((part) => [...part].length > 12);
}

/**
 * Czech texts that must not show on an English page, built at run time from the language files (once per worker):
 * `php -r` reads lang/cs/dms.php and lang/en/dms.php; every Czech text is cut into its plural forms (`|`, without the
 * `{0}` / `[2,*]` prefix) and into the pieces between placeholders (`:name`) and HTML tags; a piece counts when it is
 * longer than 12 characters after collapsing white space and differs from English, i.e. it is not part of the English
 * text of the same key nor of any other English text. Compared in lower case, because CSS may print a text in capitals.
 */
export function czechTexts(): CzechText[] {
    if (czech === null) {
        const { cs, en } = JSON.parse(execFileSync('php', ['-r', LANG_DUMP], { cwd: ROOT, encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 })) as { cs: Record<string, string>; en: Record<string, string> };
        const english = Object.values(en).map(normaliseText);
        const found = new Map<string, string>();
        for (const [key, value] of Object.entries(cs)) {
            for (const text of segments(value)) {
                if (!found.has(text) && !english.some((item) => item.includes(text))) {
                    found.set(text, `dms.${key}`);
                }
            }
        }
        czech = [...found].map(([text, key]) => ({ key, text }));
    }
    return czech;
}

/** The Czech texts of czechTexts() found in the visible text of the page (innerText), as "dms.key: text". */
export async function czechTextsIn(page: Page): Promise<string[]> {
    const text = normaliseText(await page.locator('body').innerText());
    return czechTexts().filter((item) => text.includes(item.text)).map((item) => `${item.key}: ${item.text}`);
}

/**
 * Sets the own language of an account through the API, with a token of its own (the browser sessions of the account
 * stay as they are): POST /api/login, PUT /api/me/locale, POST /api/logout (the token is deleted). null = no own choice.
 */
export async function setLocale(request: APIRequestContext, email: string, locale: 'cs' | 'en' | null): Promise<void> {
    const headers = { Accept: 'application/json' };
    const login = await request.post('/api/login', { headers, data: { email, password: PASSWORD, device_name: 'e2e-language' } });
    const token = login.ok() ? ((await login.json()) as { token?: string }).token : undefined;
    if (token === undefined) {
        throw new Error(`Setting the language of ${email} to ${JSON.stringify(locale)}: POST /api/login answered ${login.status()} without a token.`);
    }
    const auth = { ...headers, Authorization: `Bearer ${token}` };
    const saved = await request.put('/api/me/locale', { headers: auth, data: { locale } });
    const stored = saved.ok() ? ((await saved.json()) as { data?: { locale?: string | null } }).data?.locale : undefined;
    await request.post('/api/logout', { headers: auth });
    if (stored !== locale) {
        throw new Error(`Setting the language of ${email} to ${JSON.stringify(locale)}: PUT /api/me/locale answered ${saved.status()} with data.locale ${JSON.stringify(stored)}.`);
    }
}

/** users.locale of the given accounts straight from the e2e database (tinker, like global-setup.ts): {email: locale}. */
export function storedLocales(emails: string[]): Record<string, string | null> {
    const output = execFileSync('php', ['artisan', 'tinker', '--execute', `echo json_encode(App\\Models\\User::query()->whereIn("email", ${JSON.stringify(emails)})->pluck("locale", "email"));`], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' });
    return JSON.parse(output.trim().split('\n').pop() ?? '{}') as Record<string, string | null>;
}

export async function localeCookie(page: Page): Promise<Cookie | undefined> {
    return (await page.context().cookies()).find((cookie) => cookie.name === LOCALE_COOKIE);
}
