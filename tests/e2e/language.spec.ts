import type { Browser, BrowserContext, Page } from '@playwright/test';
import { test, expect, untranslatedKeys, watch } from './support/fixtures';
import { BASE_URL, PASSWORD, USERS } from './support/env';
import { LANGUAGE_DOCUMENT_NAME, LANGUAGE_USERS, LOCALE_COOKIE, czechTextsIn, languageSeed, languageState, localeCookie, setLocale, storedLocales, type LanguageAccount } from './support/language';

type Problems = { list: string[] };
type Me = { data: { email: string; locale: string | null }; meta: { locale: string } };

const SHARED_EMAILS = Object.values(USERS).map((user) => user.email);
const LANGUAGE_EMAILS = Object.values(LANGUAGE_USERS).map((user) => user.email);
// otherPages of scripts/theme-screenshots.mjs; LANG-01 adds the main screens of the script, the detail, the document form,
// Inbox and Change password.
const OTHER_PAGES = ['/approvals', '/inbox/import', '/document-types/create', '/departments', '/indexing', '/classification-rules', '/audit', '/users', '/roles', '/modules', '/system'];
const contexts: BrowserContext[] = [];

function nulls(emails: string[]): Record<string, null> {
    return Object.fromEntries(emails.map((email) => [email, null]));
}

async function languagePage(browser: Browser, account: LanguageAccount, problems: Problems): Promise<Page> {
    const context = await browser.newContext({ storageState: languageState(account) });
    contexts.push(context);
    const page = await context.newPage();
    await watch(page, problems);
    return page;
}

async function signIn(page: Page, account: LanguageAccount): Promise<void> {
    await page.locator('#email').fill(LANGUAGE_USERS[account].email);
    await page.locator('#password').fill(PASSWORD);
    await page.locator('#login-submit').click();
    await page.waitForURL(/\/dashboard$/);
}

async function me(page: Page): Promise<Me> {
    return page.evaluate(async () => {
        const dms = (window as unknown as { dms: { request: (method: string, path: string) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms;
        const r = await dms.request('GET', '/me');
        if (!r.ok) throw new Error(`GET /api/me answered ${r.status}`);
        return r.data;
    }) as Promise<Me>;
}

async function chooseInTopBar(page: Page, locale: string): Promise<void> {
    await expect(page.locator('#locale-button')).toBeVisible();
    await page.waitForLoadState('networkidle');
    await page.locator('#locale-button').click();
    const saved = page.waitForResponse((response) => response.url().endsWith('/api/me/locale') && response.request().method() === 'PUT');
    await page.locator(`#locale-menu [role="menuitemradio"][data-locale="${locale}"]`).click();
    expect((await saved).status()).toBe(200);
    await expect(page.locator('html')).toHaveAttribute('lang', locale);
    await page.waitForLoadState('load');
}

async function visit(page: Page, url: string): Promise<void> {
    const response = await page.goto(url);
    expect.soft(response?.status(), url).toBe(200);
    await expect(page.locator('nav.sidebar'), url).toBeVisible();
    await page.waitForLoadState('networkidle');
}

async function checkEnglish(page: Page, label: string): Promise<void> {
    expect.soft(await page.locator('html').getAttribute('lang'), `html[lang] on ${label}`).toBe('en');
    expect.soft(await untranslatedKeys(page), `untranslated keys on ${label}`).toEqual([]);
    expect.soft(await czechTextsIn(page), `Czech texts on ${label}`).toEqual([]);
}

async function checkPages(page: Page, urls: string[], document: number): Promise<void> {
    for (const url of urls) {
        await visit(page, url);
        if (url === `/documents/${document}`) {
            await expect(page.locator('main.content')).toContainText(LANGUAGE_DOCUMENT_NAME);
        }
        if (url === `/documents/${document}/edit`) {
            await expect(page.locator('#meta-invoice_number')).toHaveValue('LANG-1');
        }
        await checkEnglish(page, url);
        if (url === '/documents/create') {
            await page.locator('#document-type').selectOption({ label: 'Faktura' });
            await expect(page.locator('#meta-invoice_number')).toBeVisible();
            await checkEnglish(page, `${url} with the type Faktura`);
        }
    }
}

test.describe('Jazyk rozhraní (milník 21)', () => {
    test.afterEach(async ({ request }) => {
        for (const context of contexts.splice(0)) {
            await context.close();
        }
        const failed: string[] = [];
        for (const email of LANGUAGE_EMAILS) {
            await setLocale(request, email, null).catch((error: unknown) => {
                failed.push(error instanceof Error ? error.message : String(error));
            });
        }
        expect(failed, 'the accounts of this file are back without an own language').toEqual([]);
    });

    test.afterAll(() => {
        const emails = [...SHARED_EMAILS, ...LANGUAGE_EMAILS];
        expect(storedLocales(emails), 'no account keeps an own language after this file').toEqual(nulls(emails));
    });

    test('LANG-01 správce i běžný uživatel přepnou v liště na English; žádná stránka nemá nepřeložený klíč ani český text a sdílené účty zůstanou bez volby', async ({ browser, problems, seed }) => {
        test.setTimeout(240_000);
        const document = languageSeed().document;
        const pages: Record<LanguageAccount, string[]> = {
            'lang-admin': ['/dashboard', '/documents', `/documents/${document}`, `/documents/${document}/edit`, '/documents/create', '/inbox', '/documents?q=faktura&literal=1',
                '/document-types', `/document-types/${seed.invoiceType}/edit`, '/settings', ...OTHER_PAGES, '/reports', '/password'],
            'lang-user': ['/dashboard', '/documents', `/documents/${document}`, `/documents/${document}/edit`, '/documents/create', '/inbox', '/documents?q=faktura&literal=1',
                '/approvals', '/password'],
        };

        for (const account of Object.keys(pages) as LanguageAccount[]) {
            await test.step(`${account} přepne v liště na English a projde stránky`, async () => {
                const page = await languagePage(browser, account, problems);
                await page.goto('/dashboard');
                await expect(page.locator('html')).toHaveAttribute('lang', 'cs');

                await chooseInTopBar(page, 'en');
                await expect(page.locator('#locale-button .locale-code')).toHaveText('EN');
                expect((await me(page)).data.locale).toBe('en');

                await checkPages(page, pages[account], document);
            });
        }

        await test.step('sdílené účty mají v databázi locale = null', async () => {
            expect(storedLocales(SHARED_EMAILS)).toEqual(nulls(SHARED_EMAILS));
        });
    });

    test('LANG-02 odkaz English na přihlašovací stránce zapíše jen cookie; po přihlášení je vše anglicky a účet zůstane bez vlastní volby', async ({ page }) => {
        await page.goto('/login');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(page.locator('#login-submit')).toHaveText('Přihlásit');
        await expect(page.locator('nav.login-languages [aria-current="true"]')).toHaveText('Čeština');
        expect(await localeCookie(page)).toBeUndefined();

        await page.locator('nav.login-languages button[data-locale="en"]').click();
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await expect(page.locator('#login-submit')).toHaveText('Sign in');
        await expect(page.locator('nav.login-languages [aria-current="true"]')).toHaveText('English');
        await expect(page.locator('nav.login-languages button[data-locale="cs"]')).toHaveText('Čeština');
        expect(await untranslatedKeys(page), 'untranslated keys on the English sign-in page').toEqual([]);
        expect(await czechTextsIn(page), 'Czech texts on the English sign-in page').toEqual([]);
        const cookie = await localeCookie(page);
        expect(cookie).toMatchObject({ value: 'en', path: '/', httpOnly: false, secure: false, sameSite: 'Lax' });
        expect(cookie?.expires ?? 0).toBeGreaterThan(Date.now() / 1000 + 364 * 86400);

        await signIn(page, 'lang-user');
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await expect(page.locator('#nav-documents .nav-label')).toHaveText('Documents');
        const account = await me(page);
        expect(account.data.locale).toBeNull();
        expect(account.meta.locale).toBe('en');
        expect((await localeCookie(page))?.value).toBe('en');
    });

    test('LANG-03 nabídka jazyka jde z klávesnice: Enter otevře, šipky přecházejí, Esc zavře a fokus se vrátí na tlačítko', async ({ browser, problems }) => {
        const page = await languagePage(browser, 'lang-admin', problems);
        await page.goto('/dashboard');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        const button = page.locator('#locale-button');
        const menu = page.locator('#locale-menu');
        const czech = menu.locator('[role="menuitemradio"][data-locale="cs"]');
        const english = menu.locator('[role="menuitemradio"][data-locale="en"]');
        await expect(button).toBeVisible();
        await expect(button).toHaveAttribute('aria-expanded', 'false');
        await expect(menu).toBeHidden();
        await expect(czech).toHaveAttribute('aria-checked', 'true');
        await expect(english).toHaveAttribute('aria-checked', 'false');

        await button.focus();
        await page.keyboard.press('Enter');
        await expect(menu).toBeVisible();
        await expect(button).toHaveAttribute('aria-expanded', 'true');
        await expect(czech).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(button).toHaveAttribute('aria-expanded', 'false');
        await expect(button).toBeFocused();

        await page.keyboard.press('ArrowDown');
        await expect(menu).toBeVisible();
        await expect(czech).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(english).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(czech).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(english).toBeFocused();
        await page.keyboard.press('Home');
        await expect(czech).toBeFocused();
        await page.keyboard.press('End');
        await expect(english).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(button).toBeFocused();

        await page.keyboard.press('Enter');
        await expect(czech).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(menu).toBeHidden();
        await expect(button).toHaveAttribute('aria-expanded', 'false');

        await button.focus();
        await page.keyboard.press('Enter');
        await expect(czech).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(english).toBeFocused();
        const saved = page.waitForResponse((response) => response.url().endsWith('/api/me/locale') && response.request().method() === 'PUT');
        await page.keyboard.press('Enter');
        expect((await saved).status()).toBe(200);
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await expect(page.locator('#locale-button .locale-code')).toHaveText('EN');
        await expect(menu).toBeHidden();
        await expect(english).toHaveAttribute('aria-checked', 'true');
        expect((await me(page)).data.locale).toBe('en');
    });

    test('LANG-04 účet s angličtinou má po přihlášení v novém prohlížeči cookie en a po odhlášení anglickou přihlašovací stránku', async ({ page, request }) => {
        await setLocale(request, LANGUAGE_USERS['lang-user'].email, 'en');
        await page.goto('/login');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        expect(await localeCookie(page)).toBeUndefined();

        await signIn(page, 'lang-user');
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        expect((await localeCookie(page))?.value).toBe('en');

        await page.locator('.topbar a[href$="/logout"]').click();
        await page.waitForURL(/\/login$/);
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await expect(page.locator('#login-submit')).toHaveText('Sign in');
        expect((await localeCookie(page))?.value).toBe('en');
    });

    test('LANG-04 přihlášení účtu bez vlastní volby cookie nezapíše a jazyk prohlížeče (en-US) se nepoužije', async ({ browser, problems }) => {
        const context = await browser.newContext({ locale: 'en-US' });
        contexts.push(context);
        const page = await context.newPage();
        await watch(page, problems);
        await page.goto('/login');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');

        await signIn(page, 'lang-admin');
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(page.locator('#nav-documents .nav-label')).toHaveText('Dokumenty');
        expect(await localeCookie(page)).toBeUndefined();
        const account = await me(page);
        expect(account.data.locale).toBeNull();
        expect(account.meta.locale).toBe('cs');
    });

    test('LANG-04 účet s volbou cs a cookie en: načtení stránky cookie nezmění a stránka je česky', async ({ browser, problems, request }) => {
        await setLocale(request, LANGUAGE_USERS['lang-user'].email, 'cs');
        const page = await languagePage(browser, 'lang-user', problems);
        await page.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);

        for (const url of ['/dashboard', '/password']) {
            await page.goto(url);
            await expect(page.locator('html'), url).toHaveAttribute('lang', 'cs');
            await expect(page.locator('#nav-documents .nav-label'), url).toHaveText('Dokumenty');
            await page.waitForLoadState('networkidle');
            expect((await localeCookie(page))?.value, url).toBe('en');
        }
        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await page.waitForLoadState('networkidle');
        expect((await localeCookie(page))?.value).toBe('en');
        const account = await me(page);
        expect(account.data.locale).toBe('cs');
        expect(account.meta.locale).toBe('cs');
    });
});
