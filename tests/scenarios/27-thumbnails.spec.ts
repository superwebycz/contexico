import { test, expect, type Page } from '@playwright/test';
import { PEOPLE, code, createDepartment, createDocument, createType, ensureUsers, login, pageAs, processQueue, uid } from './support';

// Miniatury a karty (M17 část F): po nahrání PDF se v zobrazení Karty objeví miniatura první strany, TXT má ikonu
// souboru, přepínač Tabulka/Karty se pamatuje v prohlížeči; uživatel bez práv k dokladu dostane na adrese miniatury
// stejnou odpověď jako u neexistujícího dokladu. Scénář zakládá vlastní oddělení, typ a doklady (úklid UT-4 je smaže
// i s miniaturami).

const thumbnailOf = (page: Page, id: number) => page.evaluate(async (documentId) => {
    const response = await fetch(`/api/documents/${documentId}/thumbnail`, { headers: { Accept: 'application/json' } });
    return { status: response.status, type: response.headers.get('Content-Type'), body: (await response.text()).replace(/\] \d+/g, '] N') };
}, id);

test.describe.serial('Miniatury a kartové zobrazení', () => {
    const department = uid('Středisko náhledů');
    const typeName = uid('Typ náhledů');
    let admin: Page;
    let author: Page;
    let stranger: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.stranger]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('nahledy'), [{ name: 'Poznámka', key: 'poznamka', type: 'Text' }]);
        [author, stranger] = await Promise.all([PEOPLE.author, PEOPLE.stranger].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const page of [admin, author, stranger]) await page.context().close();
    });

    test('SC-117 PDF má v kartách miniaturu, TXT ikonu souboru, přepínač se pamatuje; cizí doklad odpoví jako neexistující', async () => {
        const pdfName = uid('Doklad s PDF');
        const txtName = uid('Doklad s TXT');
        const pdf = await createDocument(author, typeName, department, pdfName, { poznamka: 'náhled' }, ['sample.pdf']);
        const txt = await createDocument(author, typeName, department, txtName, { poznamka: 'ikona' }, ['sample.txt']);
        processQueue();
        await expect.poll(async () => (await thumbnailOf(author, pdf)).status, { timeout: 30_000, message: 'Miniatura PDF vznikne ve frontě po zpracování textu' }).toBe(200);
        expect((await thumbnailOf(author, pdf)).type).toBe('image/png');
        expect((await thumbnailOf(author, txt)).status, 'TXT nemá miniaturu').toBe(404);

        await author.goto('/documents');
        await author.locator('#filter-department').selectOption({ label: department });
        await author.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(author.locator('table.documents-table tbody tr')).toHaveCount(2);
        await author.locator('#documents-view-cards').click();
        await expect(author.locator('#documents-view-cards')).toHaveAttribute('aria-pressed', 'true');
        const pdfCard = author.locator('.doc-card').filter({ hasText: pdfName });
        const txtCard = author.locator('.doc-card').filter({ hasText: txtName });
        await expect(pdfCard.locator('.doc-thumb img')).toBeVisible();
        await expect.poll(() => pdfCard.locator('.doc-thumb img').evaluate((img) => (img as HTMLImageElement).naturalWidth), { message: 'Obrázek se načetl' }).toBeGreaterThan(100);
        await expect(txtCard.locator('.doc-thumb img')).toHaveCount(0);
        await expect(txtCard.locator('.doc-thumb use')).toHaveAttribute('href', /#subject$/);
        await expect(pdfCard.getByRole('link', { name: 'Stáhnout' })).toBeVisible();

        await author.reload();
        await expect(author.locator('#documents-cards'), 'Volba Karty přežije obnovení stránky').toBeVisible();
        await expect(author.locator('table.documents-table')).toBeHidden();
        await author.locator('#documents-view-table').click();
        await author.reload();
        await expect(author.locator('table.documents-table')).toBeVisible();

        const hidden = await thumbnailOf(stranger, pdf);
        const missing = await thumbnailOf(stranger, 999_999_999);
        expect(hidden.status).toBe(404);
        expect(hidden, 'Cizí doklad odpoví stejně jako neexistující').toEqual(missing);
    });
});
