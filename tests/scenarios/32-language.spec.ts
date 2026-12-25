import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    ROOT, code, createDepartment, createDocument, createType, detail, ensureUser, ensureUsers, fillDocument, guardScenarioModules, login, loginById, moduleId, moduleRow, pageAs,
    putModule, refreshModules, restoreLocales, scenarioEmail, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 21 (SC-138 až SC-141): jazyk rozhraní cs/en. Scénáře zůstávají česky (cookie cs z globální přípravy), anglicky
// přepínají jen uživatelé běhu přes useLocale a restoreLocales() jim jazyk v afterAll vrátí. Výchozí jazyk instance mění
// jen SC-140: původní stav načte beforeAll a afterAll ho vrátí přes panel Nastavení (pojistkou je scenario-locale.php
// restore). Kontexty bez cookie se přihlašují přes loginById (#login-submit).

const ZONE = 'Europe/Prague';
const LANGUAGE_NAMES: Record<string, string> = { cs: 'Čeština', en: 'English' };

type Answer<T> = { ok: boolean; status: number; data: T };
type Me = { data: { email: string; locale: string | null }; meta: { locale: string } };
type Settings = { data: { default_locale: string | null }; meta: { install_locale: string } };
type Metadata = { amount?: { value: number; currency: string }; pieces?: number; due_date?: string };

async function api<T>(page: Page, method: string, url: string): Promise<Answer<T>> {
    return await page.evaluate(async ([m, u]) => {
        const answer = await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms.request(m, u);
        return { ok: answer.ok, status: answer.status, data: answer.data };
    }, [method, url]) as Answer<T>;
}

async function me(page: Page): Promise<Me> {
    const answer = await api<Me>(page, 'GET', '/me');
    expect(answer.status).toBe(200);
    return answer.data;
}

async function metadataOf(page: Page, id: number): Promise<Metadata> {
    const answer = await api<{ data: { metadata: Metadata } }>(page, 'GET', `/documents/${id}`);
    expect(answer.status).toBe(200);
    return answer.data.data.metadata;
}

async function localeCookie(page: Page): Promise<string | null> {
    return (await page.context().cookies()).find((cookie) => cookie.name === 'contexico_locale')?.value ?? null;
}

const html = (page: Page) => page.locator('html');

/** A date of the API (created_at) as Intl prints it in the zone of the scenarios: "11/12/2026", "12. 11. 2026". */
function shortDate(iso: string, locale: string): string {
    return new Intl.DateTimeFormat(locale, { timeZone: ZONE }).format(new Date(iso));
}

test.describe.serial('Jazyk rozhraní', () => {
    let baseURL = '';
    let admin: Page;
    let switcherPage: Page;
    let bystanderPage: Page;
    let authorPage: Page;
    let runAdminPage: Page;
    const pages: Page[] = [];
    let original: { stored: string | null; install: string } | null = null;

    const switcher: ScenarioUser = { name: uid('Přepínající jazyk'), email: scenarioEmail('prepinajici') };
    const bystander: ScenarioUser = { name: uid('Zůstává česky'), email: scenarioEmail('cesky') };
    const temporary: ScenarioUser = { name: uid('S dočasným heslem'), email: scenarioEmail('docasne') };
    const withoutChoice: ScenarioUser = { name: uid('Bez volby jazyka'), email: scenarioEmail('bezvolby') };
    const czechChoice: ScenarioUser = { name: uid('S volbou češtiny'), email: scenarioEmail('cestina') };
    const author: ScenarioUser = { name: uid('Autor čísel'), email: scenarioEmail('autor') };
    const runAdmin: ScenarioUser = { name: uid('Správce jazyka'), email: scenarioEmail('admin') };
    const department = uid('Oddělení jazyka');
    const typeName = uid('Faktura jazyka');
    const temporaryPassword = 'Docasne-heslo-2026';
    const moduleSlug = moduleId('jazyk');
    const moduleTexts = {
        name: `Jazykový modul ${moduleSlug}`,
        nameEn: `Language module ${moduleSlug}`,
        description: 'Ukázkový modul scénáře přepínače jazyka, nic neodesílá.',
        descriptionEn: 'Sample module of the language switch scenario, it sends nothing.',
        card: 'Připojení',
        cardEn: 'Connection',
        cardDescription: 'Kam se modul připojuje.',
        cardDescriptionEn: 'Where the module connects to.',
        label: 'Adresa serveru',
        labelEn: 'Server address',
        help: 'Adresa bez lomítka na konci.',
        helpEn: 'The address without a trailing slash.',
    };

    async function freshPage(browser: Browser, withoutCookie = false): Promise<Page> {
        const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ', ...(withoutCookie ? { storageState: { cookies: [], origins: [] } } : {}) });
        const page = await context.newPage();
        pages.push(page);
        return page;
    }

    async function signedIn(browser: Browser, user: ScenarioUser): Promise<Page> {
        const page = await pageAs(browser, baseURL, user);
        pages.push(page);
        return page;
    }

    async function defaultLocale(): Promise<{ stored: string | null; install: string }> {
        const answer = await api<Settings>(admin, 'GET', '/admin/settings');
        expect(answer.status).toBe(200);
        return { stored: answer.data.data.default_locale, install: answer.data.meta.install_locale };
    }

    /** Saves the default language in Administrace → Nastavení → Výchozí jazyk (null = Podle instalace). */
    async function saveDefaultLocale(value: string | null): Promise<void> {
        await admin.goto('/settings');
        await expect(admin.locator('#setting-locale')).toBeVisible();
        await admin.locator(`#default-locale-${value ?? 'install'}`).check();
        await admin.locator('#default-locale-save').click();
        await expect(admin.locator('.success')).toHaveText('Výchozí jazyk byl uložen. Projeví se při dalším načtení stránky.');
        await expect(admin.locator(`#default-locale-${value ?? 'install'}`)).toBeChecked();
    }

    function giveTemporaryPassword(user: ScenarioUser, password: string): void {
        execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Models\\User::query()->where('email', ${JSON.stringify(user.email)})->firstOrFail()->forceFill(['password' => ${JSON.stringify(password)}, 'must_change_password' => true])->save();`], { cwd: ROOT, stdio: 'pipe' });
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([switcher, bystander, temporary, withoutChoice, author]);
        ensureUser(czechChoice, 'user', { locale: 'cs' });
        ensureUser(runAdmin, 'admin');
        admin = await freshPage(browser);
        await login(admin);
        original = await defaultLocale();
        await guardScenarioModules(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('faktura_jazyk'), [
            { name: 'Částka', key: 'amount', type: 'Částka s měnou' },
            { name: 'Počet kusů', key: 'pieces', type: 'Číslo' },
            { name: 'Splatnost', key: 'due_date', type: 'Datum' },
        ]);
        switcherPage = await signedIn(browser, switcher);
        bystanderPage = await signedIn(browser, bystander);
        authorPage = await signedIn(browser, author);
        runAdminPage = await signedIn(browser, runAdmin);
    });

    test.afterAll(async () => {
        const failures: string[] = [];
        try {
            await restoreLocales();
        } catch (error) {
            failures.push(error instanceof Error ? error.message : String(error));
        }
        if (admin && original !== null) {
            try {
                if ((await defaultLocale()).stored !== original.stored) await saveDefaultLocale(original.stored);
            } catch (error) {
                failures.push(`The default language was not restored to ${JSON.stringify(original.stored)}: ${error instanceof Error ? error.message : String(error)}`);
            }
        }
        for (const page of pages) await page.context().close();
        if (failures.length > 0) throw new Error(failures.join('\n'));
    });

    test('SC-138 přepínač v horní liště: English a zpět Čeština, volba platí i po odhlášení; jiný uživatel zůstává česky', async () => {
        test.setTimeout(240_000);
        const documentName = uid('Doklad přepínače');
        const documentId = await createDocument(switcherPage, typeName, department, documentName, {});
        const created = (await api<{ data: { created_at: string } }>(switcherPage, 'GET', `/documents/${documentId}`)).data.data.created_at;

        await switcherPage.goto('/dashboard');
        await expect(html(switcherPage)).toHaveAttribute('lang', 'cs');
        await expect(switcherPage.locator('#nav-documents .nav-label')).toHaveText('Dokumenty');
        await expect(switcherPage.getByRole('heading', { name: 'Přehled', level: 2, exact: true })).toBeVisible();
        await expect(switcherPage.locator('#locale-button .locale-code')).toHaveText('CS');
        await switcherPage.locator('#locale-button').click();
        await expect(switcherPage.locator('#locale-button')).toHaveAttribute('aria-expanded', 'true');
        const menu = switcherPage.locator('#locale-menu');
        await expect(menu.locator('[role="menuitemradio"][data-locale="cs"]')).toHaveText('Čeština');
        await expect(menu.locator('[role="menuitemradio"][data-locale="cs"]')).toHaveAttribute('aria-checked', 'true');
        await expect(menu.locator('[role="menuitemradio"][data-locale="en"]')).toHaveText('English');
        await expect(menu.locator('[role="menuitemradio"][data-locale="en"]')).toHaveAttribute('aria-checked', 'false');
        await switcherPage.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(bystanderPage.locator('html')).toHaveAttribute('lang', 'cs');

        await switcherPage.goto('/documents');
        const listRow = switcherPage.locator('.documents-table tbody tr').filter({ hasText: documentName });
        await expect(listRow.locator('td').nth(8)).toHaveText(shortDate(created, 'cs'));

        const restoreSwitcher = await useLocale(switcherPage, 'en');
        await expect(html(switcherPage)).toHaveAttribute('lang', 'en');
        await expect(switcherPage.locator('.documents-table thead th').nth(8)).toHaveText('Created');
        await expect(listRow.locator('td').nth(8)).toHaveText(/^\d{1,2}\/\d{1,2}\/\d{4}$/);
        await expect(listRow.locator('td').nth(8)).toHaveText(shortDate(created, 'en-US'));
        await switcherPage.goto('/dashboard');
        await expect(switcherPage.locator('#nav-documents .nav-label')).toHaveText('Documents');
        await expect(switcherPage.getByRole('heading', { name: 'Overview', level: 2, exact: true })).toBeVisible();
        await expect(switcherPage.locator('#locale-button .locale-code')).toHaveText('EN');
        const english = await me(switcherPage);
        expect(english.data.locale).toBe('en');
        expect(english.meta.locale).toBe('en');

        await bystanderPage.goto('/dashboard');
        await expect(html(bystanderPage)).toHaveAttribute('lang', 'cs');
        await expect(bystanderPage.locator('#nav-documents .nav-label')).toHaveText('Dokumenty');

        await switcherPage.locator('header.topbar a[href$="/logout"]').click();
        await switcherPage.waitForURL('**/login');
        await expect(html(switcherPage)).toHaveAttribute('lang', 'en');
        await expect(switcherPage.locator('#login-submit')).toHaveText('Sign in');
        await expect(switcherPage.locator('nav.login-languages [aria-current="true"]')).toHaveText('English');
        expect(await localeCookie(switcherPage)).toBe('en');
        await loginById(switcherPage, switcher);
        await expect(html(switcherPage)).toHaveAttribute('lang', 'en');
        await expect(switcherPage.locator('#nav-documents .nav-label')).toHaveText('Documents');

        await switcherPage.locator('#locale-button').click();
        const saved = switcherPage.waitForResponse((response) => response.url().endsWith('/api/me/locale') && response.request().method() === 'PUT');
        await switcherPage.locator('#locale-menu [role="menuitemradio"][data-locale="cs"]').click();
        expect((await saved).status()).toBe(200);
        await expect(html(switcherPage)).toHaveAttribute('lang', 'cs');
        await switcherPage.waitForLoadState('load');
        await expect(switcherPage.locator('#nav-documents .nav-label')).toHaveText('Dokumenty');
        await expect(switcherPage.getByRole('heading', { name: 'Přehled', level: 2, exact: true })).toBeVisible();
        expect((await me(switcherPage)).data.locale).toBe('cs');
        expect(await localeCookie(switcherPage)).toBe('cs');

        await bystanderPage.reload();
        await expect(html(bystanderPage)).toHaveAttribute('lang', 'cs');
        expect((await me(bystanderPage)).data.locale).toBeNull();

        await restoreSwitcher();
        expect((await me(switcherPage)).data.locale).toBeNull();
        await expect(html(switcherPage)).toHaveAttribute('lang', 'cs');
    });

    test('SC-139 odkaz English na přihlašovací stránce zapíše jen cookie; s dočasným heslem jde jazyk přepnout na Změně hesla', async ({ browser }) => {
        test.setTimeout(180_000);
        const page = await freshPage(browser);
        await page.goto('/login');
        await expect(html(page)).toHaveAttribute('lang', 'cs');
        await expect(page.locator('#login-submit')).toHaveText('Přihlásit');
        await expect(page.locator('nav.login-languages [aria-current="true"]')).toHaveText('Čeština');
        expect(await localeCookie(page)).toBe('cs');
        const english = page.locator('nav.login-languages button[data-locale="en"]');
        await expect(english).toHaveText('English');
        await english.click();
        await expect(html(page)).toHaveAttribute('lang', 'en');
        await expect(page.locator('#login-submit')).toHaveText('Sign in');
        expect(await localeCookie(page)).toBe('en');

        giveTemporaryPassword(temporary, temporaryPassword);
        await loginById(page, temporary, temporaryPassword);
        await expect(page).toHaveURL(/\/password$/);
        await expect(html(page)).toHaveAttribute('lang', 'en');
        await expect(page.getByRole('heading', { name: 'Change password', level: 2, exact: true })).toBeVisible();
        await expect(page.locator('#password-forced')).toBeVisible();
        expect((await me(page)).data.locale, 'Odkaz na přihlašovací stránce do účtu nic nezapsal').toBeNull();
        expect(await localeCookie(page)).toBe('en');

        const restoreTemporary = await useLocale(page, 'cs', temporaryPassword);
        await expect(page).toHaveURL(/\/password$/);
        await expect(page.getByRole('heading', { name: 'Změna hesla', level: 2, exact: true })).toBeVisible();
        await expect(page.locator('#password-forced')).toBeVisible();
        expect((await me(page)).data.locale, 'PUT /api/me/locale projde i s dočasným heslem').toBe('cs');

        await page.goto('/documents');
        await page.waitForURL('**/password');
        await expect(html(page)).toHaveAttribute('lang', 'cs');

        await restoreTemporary();
        expect((await me(page)).data.locale).toBeNull();
    });

    test('SC-140 výchozí jazyk instance v Nastavení platí pro nový prohlížeč a uživatele bez volby; modul ukáže anglické texty správci v angličtině', async ({ browser }) => {
        test.setTimeout(300_000);
        if (original === null) throw new Error('The original default language was not read in beforeAll.');
        const start = original;
        await admin.goto('/settings');
        const panel = admin.locator('#setting-locale');
        await expect(panel.getByRole('heading', { name: 'Výchozí jazyk', exact: true })).toBeVisible();
        await expect(admin.locator(`#default-locale-${start.stored ?? 'install'}`)).toBeChecked();
        await expect(admin.locator('label[for="default-locale-install"]')).toHaveText(`Podle instalace (${LANGUAGE_NAMES[start.install] ?? start.install})`);
        await expect(admin.locator('label[for="default-locale-cs"]')).toHaveText('Čeština');
        await expect(admin.locator('label[for="default-locale-en"]')).toHaveText('English');

        // An English default already stored would save nothing and write no audit, so the run starts from "Podle instalace".
        if (start.stored === 'en') await saveDefaultLocale(null);
        await saveDefaultLocale('en');
        expect((await defaultLocale()).stored).toBe('en');
        await admin.reload();
        await expect(html(admin)).toHaveAttribute('lang', 'cs');

        const guest = await freshPage(browser, true);
        await guest.goto('/login');
        await expect(html(guest)).toHaveAttribute('lang', 'en');
        await expect(guest.locator('#login-submit')).toHaveText('Sign in');
        await loginById(guest, withoutChoice);
        await expect(html(guest)).toHaveAttribute('lang', 'en');
        await expect(guest.locator('#nav-documents .nav-label')).toHaveText('Documents');
        const guestMe = await me(guest);
        expect(guestMe.data.locale).toBeNull();
        expect(guestMe.meta.locale).toBe('en');
        expect(await localeCookie(guest), 'Přihlášení účtu bez volby cookie nezapíše').toBeNull();

        const czech = await freshPage(browser, true);
        await czech.goto('/login');
        await expect(html(czech)).toHaveAttribute('lang', 'en');
        await loginById(czech, czechChoice);
        await expect(html(czech)).toHaveAttribute('lang', 'cs');
        await expect(czech.locator('#nav-documents .nav-label')).toHaveText('Dokumenty');
        expect((await me(czech)).data.locale).toBe('cs');
        expect(await localeCookie(czech), 'Přihlášení zapíše cookie podle vlastní volby účtu').toBe('cs');

        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('settings.');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const change = admin.locator('#audit-table tbody tr[data-event="settings.updated"]').filter({ hasText: 'default_locale' }).first();
        await expect(change).toContainText('na „en“', { timeout: 20_000 });

        await saveDefaultLocale(start.stored);
        expect((await defaultLocale()).stored, 'Výchozí jazyk je zase jako před testem').toBe(start.stored);
        const after = await freshPage(browser, true);
        await after.goto('/login');
        await expect(html(after)).toHaveAttribute('lang', start.stored ?? start.install);

        putModule(moduleSlug, {
            name: moduleTexts.name, name_en: moduleTexts.nameEn, description: moduleTexts.description, description_en: moduleTexts.descriptionEn,
            setting_groups: [{ key: 'pripojeni', label: moduleTexts.card, label_en: moduleTexts.cardEn, description: moduleTexts.cardDescription, description_en: moduleTexts.cardDescriptionEn, connection: true }],
            settings: [{ key: 'server', type: 'text', group: 'pripojeni', label: moduleTexts.label, label_en: moduleTexts.labelEn, help: moduleTexts.help, help_en: moduleTexts.helpEn }],
        });
        await refreshModules(admin);
        await expect(moduleRow(admin, moduleSlug).locator('td').first()).toHaveText(moduleTexts.name);
        await expect(moduleRow(admin, moduleSlug).locator('[data-module-status]')).toHaveText('Neaktivní');

        const restoreRunAdmin = await useLocale(runAdminPage, 'en');
        await runAdminPage.goto('/modules');
        const row = moduleRow(runAdminPage, moduleSlug);
        await expect(row.locator('td').first()).toHaveText(moduleTexts.nameEn);
        await row.getByRole('button', { name: 'Details', exact: true }).click();
        const moduleDetail = runAdminPage.locator('#module-detail');
        await expect(moduleDetail.locator('h3')).toHaveText(moduleTexts.nameEn);
        await expect(moduleDetail.getByText(moduleTexts.descriptionEn, { exact: true })).toBeVisible();
        await expect(moduleDetail.getByText(moduleTexts.description, { exact: true })).toHaveCount(0);
        await row.getByRole('button', { name: 'Settings', exact: true }).click();
        const settings = runAdminPage.locator('#module-settings');
        await expect(settings.locator('h3')).toHaveText(`Settings for module ${moduleTexts.nameEn}`);
        const card = settings.locator('.connector[data-group="pripojeni"]');
        await expect(card.locator('.connector-head strong')).toHaveText(moduleTexts.cardEn);
        await expect(card.getByText(moduleTexts.cardDescriptionEn, { exact: true })).toBeVisible();
        await expect(card.locator('label[for="setting-server"]')).toHaveText(moduleTexts.labelEn);
        await expect(card.getByText(moduleTexts.helpEn, { exact: true })).toBeVisible();
        await expect(card.getByText(moduleTexts.help, { exact: true })).toHaveCount(0);

        await restoreRunAdmin();
        await expect(moduleRow(runAdminPage, moduleSlug).locator('td').first()).toHaveText(moduleTexts.name);
        expect((await me(runAdminPage)).data.locale).toBeNull();
    });

    test('SC-141 čísla, částky a data podle jazyka: anglicky s oddělovačem tisíců, „1,25“ je chyba pole; historie dokladu v jazyce čtenáře; česky jako dřív', async () => {
        test.setTimeout(300_000);
        const documentName = uid('Faktura čísel');
        const restoreAuthor = await useLocale(authorPage, 'en');
        await fillDocument(authorPage, typeName, department, documentName, { amount: '1,250.50', pieces: '12,000', due_date: '2026-10-17' });
        await authorPage.locator('#meta-amount + select').selectOption('CZK');
        await expect(authorPage.locator('#meta-amount')).toHaveAttribute('placeholder', '1,250.50');
        await authorPage.getByRole('button', { name: 'Save', exact: true }).click();
        await authorPage.waitForURL(/\/documents\/\d+$/);
        const id = Number(authorPage.url().split('/').pop());
        await expect(detail(authorPage, 'Částka')).toHaveText('1,250.5 CZK');
        await expect(detail(authorPage, 'Počet kusů')).toHaveText('12,000');
        await expect(detail(authorPage, 'Splatnost')).toHaveText('10/17/2026');
        expect(await metadataOf(authorPage, id)).toEqual({ amount: { value: 1250.5, currency: 'CZK' }, pieces: 12000, due_date: '2026-10-17' });

        await authorPage.goto(`/documents/${id}/edit`);
        await expect(authorPage.locator('#meta-amount')).toHaveValue('1250.5');
        await authorPage.locator('#meta-amount').fill('1,25');
        await authorPage.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(authorPage.locator('.field-error').filter({ hasText: 'Částka' })).toHaveText('The Částka field must be a number.');
        await expect(authorPage).toHaveURL(new RegExp(`/documents/${id}/edit$`));
        expect((await metadataOf(authorPage, id)).amount, '„1,25“ se neuloží').toEqual({ value: 1250.5, currency: 'CZK' });

        await authorPage.locator('#meta-amount').fill('2,000');
        await authorPage.getByRole('button', { name: 'Save', exact: true }).click();
        await authorPage.waitForURL(new RegExp(`/documents/${id}$`));
        await expect(detail(authorPage, 'Částka')).toHaveText('2,000 CZK');
        expect((await metadataOf(authorPage, id)).amount).toEqual({ value: 2000, currency: 'CZK' });

        const restoreRunAdmin = await useLocale(runAdminPage, 'en');
        await runAdminPage.goto(`/documents/${id}`);
        await runAdminPage.locator('#document-audit-open').click();
        const popup = runAdminPage.locator('#document-audit');
        await expect(popup).toBeVisible();
        const createdEntry = popup.locator('.audit-entry[data-event="document.created"]');
        const updatedEntry = popup.locator('.audit-entry[data-event="document.updated"]');
        await expect(updatedEntry).toHaveCount(1);
        await expect(createdEntry.locator('tr[data-field="Splatnost"] td').nth(3)).toHaveText('10/17/2026');
        await expect(createdEntry.locator('tr[data-field="Částka"] td').nth(1)).toHaveText('added');
        await expect(createdEntry.locator('tr[data-field="Částka"] td').nth(3)).toHaveText('1,250.50 CZK');
        await expect(updatedEntry.locator('tr[data-field="Částka"] td').nth(1)).toHaveText('changed');
        await expect(updatedEntry.locator('tr[data-field="Částka"] del')).toHaveText('1,250.50 CZK');
        await expect(updatedEntry.locator('tr[data-field="Částka"] td').nth(3)).toHaveText('2,000.00 CZK');

        await restoreRunAdmin();
        await runAdminPage.locator('#document-audit-open').click();
        await expect(popup).toBeVisible();
        await expect(createdEntry.locator('tr[data-field="Splatnost"] td').nth(3)).toHaveText('17. 10. 2026');
        await expect(createdEntry.locator('tr[data-field="Částka"] td').nth(1)).toHaveText('doplněno');
        await expect(createdEntry.locator('tr[data-field="Částka"] td').nth(3)).toHaveText('1 250,50 CZK');
        await expect(updatedEntry.locator('tr[data-field="Částka"] td').nth(1)).toHaveText('změněno');
        await expect(updatedEntry.locator('tr[data-field="Částka"] del')).toHaveText('1 250,50 CZK');
        await expect(updatedEntry.locator('tr[data-field="Částka"] td').nth(3)).toHaveText('2 000,00 CZK');
        await runAdminPage.locator('#document-audit-close').click();
        expect((await me(runAdminPage)).data.locale).toBeNull();

        await restoreAuthor();
        await authorPage.goto(`/documents/${id}/edit`);
        await expect(authorPage.locator('#meta-amount')).toHaveValue('2000');
        await expect(authorPage.locator('#meta-amount')).toHaveAttribute('placeholder', '1 250,50');
        await authorPage.locator('#meta-amount').fill('1 250,50');
        await authorPage.locator('#meta-pieces').fill('1,25');
        await authorPage.getByRole('button', { name: 'Uložit', exact: true }).click();
        await authorPage.waitForURL(new RegExp(`/documents/${id}$`));
        await expect(detail(authorPage, 'Počet kusů')).toHaveText('1,25');
        const czech = await metadataOf(authorPage, id);
        expect(czech.amount).toEqual({ value: 1250.5, currency: 'CZK' });
        expect(czech.pieces).toBe(1.25);
        expect((await me(authorPage)).data.locale).toBeNull();
    });
});
