import { test, expect, type Page } from '@playwright/test';
import { PEOPLE, code, createDepartment, createDocument, createType, ensureUsers, login, pageAs, processQueue, uid } from './support';

// Přehled (M17 část E): karty mají ikonu a vedou na své seznamy, „Nové tento týden“ je skutečný počet dokladů za
// posledních 7 dní viditelných danému uživateli (doklady autora ho zvýší jen autorovi, ne cizímu uživateli), v rozhraní
// nejsou ukázková data; poslední aktivita je seskupená podle dne s ikonou události, avatarem a přesným časem a blok
// Poslední doklady ukáže nový doklad s miniaturou. Scénář zakládá vlastní oddělení, typ a doklady (úklid UT-4 je smaže).

const cards = async (page: Page): Promise<Record<string, number>> => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    const values: Record<string, number> = {};
    for (const card of ['documents-total', 'documents-week']) {
        const value = page.locator(`[data-card="${card}"]`);
        await expect(value).toHaveText(/^\d[\d\s ]*$/);
        values[card] = Number((await value.innerText()).replace(/\D/g, ''));
    }
    return values;
};

test.describe.serial('Přehled: skutečné karty, aktivita po dnech a poslední doklady', () => {
    const department = uid('Středisko přehledu');
    const typeName = uid('Typ přehledu');
    let admin: Page;
    let author: Page;
    let stranger: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.stranger]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('prehled'), [{ name: 'Poznámka', key: 'poznamka', type: 'Text' }]);
        [author, stranger] = await Promise.all([PEOPLE.author, PEOPLE.stranger].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const page of [admin, author, stranger]) await page.context().close();
    });

    test('SC-118 karty vedou na seznamy a „Nové tento týden“ počítá skutečné doklady; aktivita po dnech s přesným časem; poslední doklady s miniaturou', async () => {
        const authorBefore = await cards(author);
        const strangerBefore = await cards(stranger);
        expect(authorBefore['documents-week']).toBeLessThanOrEqual(authorBefore['documents-total']);

        const pdfName = uid('Doklad přehledu PDF');
        const txtName = uid('Doklad přehledu TXT');
        const pdf = await createDocument(author, typeName, department, pdfName, { poznamka: 'přehled' }, ['sample.pdf']);
        await createDocument(author, typeName, department, txtName, { poznamka: 'přehled' }, ['sample.txt']);
        processQueue();

        const authorAfter = await cards(author);
        expect(authorAfter['documents-week'], 'Dva nové doklady autora jsou v kartě Nové tento týden').toBe(authorBefore['documents-week'] + 2);
        expect(authorAfter['documents-total']).toBe(authorBefore['documents-total'] + 2);
        expect(await cards(stranger), 'Cizí uživatel doklady autora nevidí ani v počtech').toEqual(strangerBefore);
        await expect(author.locator('main')).not.toContainText(/ukázk/i);

        const overview = author.locator('.cards');
        await expect(overview.locator('a.card').filter({ visible: true }).locator('.card-head .icon')).toHaveCount(await overview.locator('a.card:visible').count());
        await overview.locator('a.card', { has: author.locator('[data-card="documents-week"]') }).click();
        await expect(author).toHaveURL(/\/documents$/);
        await author.goto('/dashboard');
        await overview.locator('a.card', { has: author.locator('[data-card="approvals-pending"]') }).click();
        await expect(author).toHaveURL(/\/approvals$/);

        await author.goto('/dashboard');
        const today = author.locator('#recent-activity .activity-day').first();
        await expect(today.locator('.activity-day-label')).toHaveText(/^dnes$/i);
        const created = today.locator('li[data-event="document.created"]').filter({ hasText: pdfName }).first();
        await expect(created.getByRole('link', { name: new RegExp(pdfName) })).toHaveAttribute('href', new RegExp(`/documents/${pdf}$`));
        await expect(created.locator('.activity-time'), 'Přesný čas místo samotného „dnes“').toHaveText(/^dnes \d{1,2}:\d{2}$/);
        await expect(created.locator('.activity-icon use')).toHaveAttribute('href', /#note_add$/);
        await expect(created.locator('.avatar')).toHaveText('AS');

        const recent = author.locator('#recent-documents .doc-card');
        await expect(recent.first(), 'Nejnovější doklad je první').toContainText(txtName);
        expect(await recent.count()).toBeGreaterThanOrEqual(2);
        expect(await recent.count()).toBeLessThanOrEqual(6);
        const pdfCard = recent.filter({ hasText: pdfName });
        await expect(pdfCard.locator('.doc-thumb img')).toBeVisible();
        await expect.poll(() => pdfCard.locator('.doc-thumb img').evaluate((img) => (img as HTMLImageElement).naturalWidth), { message: 'Miniatura se načetla' }).toBeGreaterThan(100);
        await expect(recent.filter({ hasText: txtName }).locator('.doc-thumb use')).toHaveAttribute('href', /#subject$/);
    });
});
