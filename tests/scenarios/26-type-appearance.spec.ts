import { test, expect, type Page } from '@playwright/test';
import { code, createDepartment, createDocument, createType, login, row, uid } from './support';

// Barvy a ikony typů, stavové štítky (M17 část D): typ má barvu a ikonu, jejich změna v Administraci se projeví
// v seznamu i na detailu dokladu a verze typu zůstane stejná; stav dokladu je rozlišený textem, ikonou i barvou.
// Scénář si zakládá vlastní oddělení, typ a doklad (kód běhu v názvu, úklid UT-4 je smaže).

const chipOf = (scope: ReturnType<Page['locator']>) => scope.locator('.type-chip').first();

test.describe.serial('Typy dokumentů: barva, ikona a stavové štítky', () => {
    let admin: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        admin = await (await browser.newContext({ baseURL: String(testInfo.project.use.baseURL), viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
    });

    test.afterAll(async () => {
        await admin.context().close();
    });

    test('SC-116 typ má barvu a ikonu, jejich změna se projeví v seznamu i na detailu, verze typu zůstane; stav má text, ikonu i barvu', async () => {
        const department = uid('Středisko barev');
        const typeName = uid('Typ barev');
        const documentName = uid('Doklad barev');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('barvy'), [{ name: 'Poznámka', key: 'poznamka', type: 'Text' }]);

        const typeRow = row(admin, typeName);
        await expect(chipOf(typeRow)).toHaveAttribute('data-accent', /^[1-8]$/);
        await expect(chipOf(typeRow).locator('use')).toHaveAttribute('href', /#[a-z_]+$/);
        const versionBefore = (await typeRow.locator('td').nth(2).textContent())?.trim();

        const id = await createDocument(admin, typeName, department, documentName, { poznamka: 'barevný štítek' });
        const status = admin.locator('dl.details dd .status-chip').first();
        await expect(status).toHaveText('Koncept');
        await expect(status.locator('use')).toHaveAttribute('href', /#edit$/);
        const statusBackground = await status.evaluate((el) => getComputedStyle(el).backgroundColor);
        const neutralBackground = await admin.locator('.department-chip').first().evaluate((el) => getComputedStyle(el).backgroundColor);
        expect(statusBackground, 'Stav má vlastní barvu, ne neutrální').not.toBe(neutralBackground);

        await admin.goto('/document-types');
        await row(admin, typeName).getByRole('link', { name: 'Upravit' }).click();
        await admin.locator('label.swatch[data-accent="5"]').click();
        await admin.locator('label.icon-choice[title="Právní"]').click();
        await expect(admin.locator('#type-preview-chip')).toHaveAttribute('data-accent', '5');
        await admin.getByRole('button', { name: 'Uložit', exact: true }).click();
        await admin.waitForURL(/\/document-types$/);
        await expect(chipOf(row(admin, typeName))).toHaveAttribute('data-accent', '5');
        await expect(row(admin, typeName).locator('td').nth(2)).toHaveText(versionBefore ?? '', { useInnerText: true });

        await admin.goto('/documents');
        const listRow = admin.locator('tbody tr').filter({ hasText: documentName });
        await expect(chipOf(listRow)).toHaveAttribute('data-accent', '5');
        await expect(chipOf(listRow).locator('use')).toHaveAttribute('href', /#gavel$/);
        await expect(listRow).toHaveAttribute('data-accent', '5');

        await admin.goto(`/documents/${id}`);
        const detailChip = admin.locator('dl.details dd .type-chip').first();
        await expect(detailChip).toHaveAttribute('data-accent', '5');
        await expect(detailChip.locator('use')).toHaveAttribute('href', /#gavel$/);
        await expect(detailChip).toContainText(typeName);
    });
});
