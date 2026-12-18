import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import { code, confirmDialog, createDepartment, createDocument, createType, fixture, login, uid } from './support';

test.describe.serial('Přílohy', () => {
    let page: Page;
    const department = uid('Archiv příloh');
    const typeName = uid('Smlouva s přílohami');

    test.beforeAll(async ({ browser }) => {
        page = await (await browser.newContext()).newPage();
        await login(page);
        await createDepartment(page, department);
        await createType(page, typeName, code('smlouva_pril'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
    });

    test.afterAll(async () => {
        await page.context().close();
    });

    const files = () => page.locator('.form-panel').filter({ hasText: 'Přílohy' }).locator('tbody tr');

    test('SC-15 přílohy vybrané při zakládání dokladu se nahrají', async () => {
        await createDocument(page, typeName, department, uid('Doklad s přílohami'), { contract_number: 'P-1' }, ['sample.pdf', 'sample.png']);
        await expect(files()).toHaveCount(2);
        await expect(files().nth(0)).toContainText('sample.pdf');
        await expect(files().nth(1)).toContainText('sample.png');
    });

    test('SC-16 doklad bez příloh: dodatečné nahrání, stažení a odebrání s potvrzením', async () => {
        await createDocument(page, typeName, department, uid('Doklad bez příloh'), { contract_number: 'P-2' });
        await expect(page.getByText('Doklad nemá žádné přílohy.')).toBeVisible();

        await page.locator('#upload-files').setInputFiles([fixture('sample.txt'), fixture('sample.docx'), fixture('sample.xlsx')]);
        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(files()).toHaveCount(3);

        const [download] = await Promise.all([
            page.waitForEvent('download', (item) => !item.url().startsWith('blob:')),
            files().filter({ hasText: 'sample.txt' }).getByRole('link', { name: 'Stáhnout' }).click(),
        ]);
        expect(download.suggestedFilename()).toBe('sample.txt');
        expect(fs.readFileSync((await download.path())!, 'utf8')).toContain('Contexico test file.');

        await files().filter({ hasText: 'sample.docx' }).getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(page, false);
        await expect(files()).toHaveCount(3);

        await files().filter({ hasText: 'sample.docx' }).getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(page);
        await expect(files()).toHaveCount(2);
        await expect(files().filter({ hasText: 'sample.docx' })).toHaveCount(0);
    });

    test('SC-17 nepovolené a falešné soubory server odmítne, ostatní se nahrají', async () => {
        await createDocument(page, typeName, department, uid('Doklad se špatnou přílohou'), { contract_number: 'P-3' });
        await page.locator('#upload-files').setInputFiles([
            { name: 'program.exe', mimeType: 'application/octet-stream', buffer: fs.readFileSync(fixture('program.exe')) },
            { name: 'faktura.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><body>není pdf</body></html>') },
            { name: 'sample.jpg', mimeType: 'image/jpeg', buffer: fs.readFileSync(fixture('sample.jpg')) },
        ]);
        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(page.getByText('Soubor program.exe se nepodařilo nahrát.')).toBeVisible();
        await expect(page.getByText('Soubor faktura.pdf se nepodařilo nahrát.')).toBeVisible();
        await expect(files()).toHaveCount(1);
        await expect(files().first()).toContainText('sample.jpg');
    });

    test('SC-28 náhled přílohy vedle detailu dokladu: PDF, obrázek, nepodporovaný typ a stažení z lišty', async () => {
        await createDocument(page, typeName, department, uid('Doklad s náhledem'), { contract_number: 'P-4' }, ['sample.pdf', 'sample.png', 'sample.docx']);
        const panel = page.locator('#preview-panel');

        await expect(panel.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        await panel.locator('#preview-file').selectOption({ label: 'sample.png' });
        await expect(panel.locator('#preview-image')).toBeVisible();
        await panel.locator('#preview-file').selectOption({ label: 'sample.docx' });
        await expect(panel.getByText('Náhled tohoto typu souboru není k dispozici.')).toBeVisible();

        await panel.locator('#preview-file').selectOption({ label: 'sample.pdf' });
        const [download] = await Promise.all([page.waitForEvent('download', (item) => !item.url().startsWith('blob:')), panel.getByRole('link', { name: 'Stáhnout' }).click()]);
        expect(download.suggestedFilename()).toBe('sample.pdf');
    });
});
