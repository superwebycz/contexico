import { test, expect, type Page } from '@playwright/test';
import {
    PEOPLE, code, createDepartment, createDocument, createType, dropIntoInbox, ensureUsers, guardScenarioInbox, login, openInboxItem, pageAs,
    scanInbox, setWorkflow, submitForApproval, uid,
} from './support';

// Menu (M17 část C): skupiny s nadpisy a oddělovači, žádná dřívější položka nechybí, sbalení panelu na ikony a sbalení
// skupiny Dokumenty přežije obnovení stránky (stav je jen v prohlížeči scénáře), bublinka u sbalených ikon, počítadla
// Příchozí a Ke schválení odpovídají skutečnosti — ověřeno na vlastních datech scénáře: doklad odeslaný ke schválení
// vedoucímu a položka Příchozích přiřazená autorovi zvýší jejich počítadla o jedna.

const ITEMS = ['Dashboard', 'Dokumenty', 'Ke schválení', 'Příchozí', 'Typy dokumentů', 'Oddělení', 'Pravidla zatřídění', 'Uživatelé', 'Role', 'Indexace', 'Import', 'Audit', 'Moduly', 'Stav systému', 'Nastavení', 'Změna hesla'];
const width = (page: Page) => page.locator('nav.sidebar').evaluate((nav) => (nav as HTMLElement).offsetWidth);
const badge = async (page: Page, id: string): Promise<number> => {
    await page.goto('/dashboard');
    await expect(page.locator('nav.sidebar')).toBeVisible();
    await page.waitForLoadState('networkidle');
    const count = page.locator(`${id} .count`);
    return (await count.isVisible()) ? Number(await count.textContent()) : 0;
};

test.describe.serial('Menu: skupiny, sbalení a počítadla', () => {
    const run = code('nav');
    const department = uid('Středisko menu');
    const typeName = uid('Typ menu');
    let admin: Page;
    let author: Page;
    let chief: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.chief]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [{ name: 'Vedoucí', approvers: [PEOPLE.chief.name] }]);
        await createType(admin, typeName, code('menu'), [{ name: 'Poznámka', key: 'poznamka', type: 'Text' }]);
        [author, chief] = await Promise.all([PEOPLE.author, PEOPLE.chief].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const page of [admin, author, chief]) await page.context().close();
    });

    test('SC-115 menu má skupiny s oddělovači, žádná položka nechybí, sbalení se pamatuje a počítadla odpovídají skutečnosti', async () => {
        await admin.goto('/dashboard');
        const nav = admin.locator('nav.sidebar');
        for (const heading of ['Zpracování', 'Katalog', 'Lidé', 'Systém', 'Účet']) {
            const element = nav.locator('.nav-heading', { hasText: heading });
            await expect(element).toBeVisible();
            expect(await element.evaluate((el) => getComputedStyle(el).borderTopStyle), `oddělovač nad skupinou ${heading}`).toBe('solid');
        }
        for (const item of ITEMS) await expect(nav.getByRole('link', { name: item }).first()).toBeVisible();
        await expect(nav.locator('a .icon')).toHaveCount(await nav.locator('a').count());

        if (await nav.locator('.nav-toggle').isVisible()) {
            await nav.locator('.nav-toggle').click();
            await expect(nav.locator('#nav-document-groups')).toBeHidden();
            await admin.reload();
            await expect(nav.locator('#nav-document-groups')).toBeHidden();
            await nav.locator('.nav-toggle').click();
            await expect(nav.locator('#nav-document-groups')).toBeVisible();
        }

        expect(await width(admin)).toBeGreaterThan(150);
        await nav.locator('.nav-collapse').click();
        await expect.poll(() => width(admin)).toBeLessThan(100);
        await admin.reload();
        await expect(admin.locator('nav.sidebar')).toHaveClass(/collapsed/);
        expect(await width(admin), 'Sbalení přežije obnovení stránky').toBeLessThan(100);
        const modules = admin.locator('nav.sidebar').getByRole('link', { name: 'Moduly' });
        await expect(modules, 'Odkaz má jméno i bez viditelného textu').toHaveCount(1);
        const label = modules.locator('.nav-label');
        expect(await label.evaluate((el) => getComputedStyle(el).clipPath), 'Popisek je mimo najetí skrytý').not.toBe('none');
        await modules.hover();
        await expect.poll(() => label.evaluate((el) => getComputedStyle(el).clipPath), { message: 'Při najetí se ukáže bublinka' }).toBe('none');
        expect((await label.boundingBox())?.width ?? 0).toBeGreaterThan(20);
        await admin.locator('nav.sidebar .nav-collapse').click();
        await expect.poll(() => width(admin)).toBeGreaterThan(150);

        const approvalsBefore = await badge(chief, '#nav-approvals');
        const name = uid('Doklad menu');
        const id = await createDocument(author, typeName, department, name, { poznamka: 'počítadlo' });
        await submitForApproval(author, id);
        expect(await badge(chief, '#nav-approvals'), 'Ke schválení přičte doklad čekající na vedoucího').toBe(approvalsBefore + 1);
        const pending = await chief.evaluate(async () => (await (await fetch('/api/approvals/pending?per_page=100', { headers: { Accept: 'application/json' } })).json()).data.length as number);
        expect(pending, 'Počítadlo = počet úkolů v přehledu Ke schválení').toBe(approvalsBefore + 1);

        const inboxBefore = await badge(author, '#nav-inbox');
        const file = `menu-${run}.pdf`;
        dropIntoInbox(file, 'search-text.pdf');
        await scanInbox(admin, [file]);
        expect(await openInboxItem(admin, file)).toBe(true);
        await admin.locator('#inbox-assign-user').selectOption({ label: PEOPLE.author.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(PEOPLE.author.name);
        expect(await badge(author, '#nav-inbox'), 'Příchozí přičte položku přiřazenou autorovi').toBe(inboxBefore + 1);

        await author.goto('/dashboard');
        await expect(author.locator('nav.sidebar .nav-heading', { hasText: 'Katalog' })).toHaveCount(0);
        await expect(author.locator('nav.sidebar').getByRole('link', { name: 'Změna hesla' })).toBeVisible();
    });
});
