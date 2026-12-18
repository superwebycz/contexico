import { test, expect, type Page } from '@playwright/test';
import { PEOPLE, ensureUsers, login, pageAs, setTheme } from './support';

// Vzhled (M17 část B): správce v Nastavení → Vzhled vybere vzhled, náhled se ukáže bez uložení, Zrušit ho vrátí,
// Uložit ho zapíše pro všechny uživatele i pro přihlašovací stránku. Vzhled je globální nastavení správce: scénář ho
// na konci vrátí na původní hodnotu, i když selže.

const themeOf = (page: Page) => page.evaluate(() => document.documentElement.dataset.theme);
const background = (page: Page) => page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--color-bg').trim());

test.describe.serial('Nastavení: vzhled', () => {
    let admin: Page;
    let author: Page;
    let original = '';

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        await admin.goto('/settings');
        original = (await themeOf(admin)) ?? 'teal';
    });

    test.afterAll(async () => {
        if (original !== '') await setTheme(admin, original);
        for (const page of [admin, author]) await page.context().close();
    });

    test('SC-114 správce vybere vzhled s náhledem, Zrušit ho vrátí, Uložit ho zapíše pro všechny; běžný uživatel ho nezmění', async ({ browser }, testInfo) => {
        if (original === 'light') await setTheme(admin, 'teal');
        await admin.goto('/settings');
        const start = await themeOf(admin);
        const panel = admin.locator('#setting-appearance');
        await expect(panel.getByRole('heading', { name: 'Vzhled' })).toBeVisible();
        await expect(panel.getByRole('radio')).toHaveCount(3);

        await admin.locator('#theme-light').click();
        expect(await themeOf(admin)).toBe('light');
        await expect(admin.locator('#appearance-preview-note')).toBeVisible();
        await admin.locator('#appearance-cancel').click();
        expect(await themeOf(admin)).toBe(start);
        await expect(admin.locator('#appearance-preview-note')).toBeHidden();

        await admin.locator(`#theme-${start}`).focus();
        await admin.keyboard.press('ArrowRight');
        const next = { teal: 'light', light: 'dark', dark: 'teal' }[start ?? 'teal'] ?? 'light';
        await expect(admin.locator(`#theme-${next}`)).toBeFocused();
        expect(await themeOf(admin), 'Šipka vybere další vzhled jako náhled').toBe(next);
        await admin.locator('#appearance-cancel').click();

        const backgrounds = new Set<string>();
        for (const theme of ['teal', 'light', 'dark']) {
            await admin.locator(`#theme-${theme}`).click();
            backgrounds.add(await background(admin));
        }
        expect(backgrounds.size, 'Každý vzhled má jinou barvu pozadí').toBe(3);
        await admin.locator('#appearance-cancel').click();

        await admin.locator('#theme-light').click();
        await admin.locator('#appearance-save').click();
        await expect(admin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await admin.reload();
        expect(await themeOf(admin)).toBe('light');
        await expect(admin.locator('#theme-light')).toHaveAttribute('aria-checked', 'true');

        const guest = await (await browser.newContext({ baseURL: String(testInfo.project.use.baseURL) })).newPage();
        await guest.goto('/login');
        expect(await themeOf(guest), 'Vzhled platí i na přihlašovací stránce').toBe('light');
        await guest.context().close();

        await author.goto('/dashboard');
        expect(await themeOf(author), 'Vzhled platí pro všechny uživatele').toBe('light');
        await author.goto('/settings');
        await expect(author.locator('#setting-appearance')).toHaveCount(0);
        const status = await author.evaluate(async () => (await fetch('/api/admin/settings', {
            method: 'PUT',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '' },
            body: JSON.stringify({ appearance: { theme: 'dark' } }),
        })).status);
        expect(status).toBe(403);

        const audit = await admin.evaluate(async () => (await (await fetch('/api/audit?event=settings.updated&limit=5', { headers: { Accept: 'application/json' } })).json()).data as { sentence: string }[]);
        expect(audit[0].sentence).toContain('appearance.theme');
        expect(audit[0].sentence).toContain('light');
    });
});
