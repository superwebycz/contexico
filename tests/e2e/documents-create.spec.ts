import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import fs from 'node:fs';
import { USERS } from './support/env';
import { fieldError, fillContract, fixture, openNewDocument, readTotal, uid } from './support/ui';

async function fillInvoice(page: Page, name: string): Promise<void> {
    await openNewDocument(page, 'Faktura');
    await page.locator('#document-name').fill(name);
    await page.locator('#document-department').selectOption({ label: 'Finance' });
    await page.locator('#meta-invoice_number').fill('FV-2026-0001');
    await page.locator('#meta-quantity').fill('12.5');
    await page.locator('#meta-due_date').fill('2026-10-31');
    await page.locator('#meta-amount_total').fill('1250.40');
    await page.getByLabel('Měna').selectOption('EUR');
    await page.locator('#meta-payment_method').selectOption('Hotově');
    await page.locator('#meta-cost_department').selectOption({ label: 'Právní' });
    await page.locator('#meta-approver').selectOption({ label: USERS.bob.name });
    await page.locator('#meta-variable_symbol').fill('20260001');
}

function save(page: Page) {
    return page.getByRole('button', { name: 'Uložit' }).click();
}

test.describe('Založení dokladu', () => {
    test('DOC-C-01 bez výběru typu se metadata nezobrazí, po výběru jen pole daného typu', async ({ asAlice }) => {
        await asAlice.goto('/documents/create');
        await expect(asAlice.getByText('Nejprve vyberte typ dokumentu.')).toBeVisible();
        await expect(asAlice.locator('[id^="meta-"]')).toHaveCount(0);

        await asAlice.locator('#document-type').selectOption({ label: 'Smlouva' });
        await expect(asAlice.locator('#meta-contract_number')).toBeVisible();
        await expect(asAlice.locator('#meta-invoice_number')).toHaveCount(0);

        await asAlice.locator('#document-type').selectOption({ label: 'Faktura' });
        await expect(asAlice.locator('#meta-invoice_number')).toBeVisible();
        await expect(asAlice.locator('#meta-contract_number')).toHaveCount(0);
    });

    test('DOC-C-02 povinná pole mají hvězdičku a vysvětlivku, formulář nabízí správné ovládací prvky', async ({ asAlice }) => {
        await openNewDocument(asAlice, 'Faktura');

        await expect(asAlice.getByText('Pole označená * jsou povinná.')).toBeVisible();
        await expect(asAlice.locator('label[for="meta-invoice_number"]')).toHaveText('Číslo faktury *');
        await expect(asAlice.locator('label[for="meta-quantity"]')).toHaveText('Množství');
        await expect(asAlice.locator('#meta-quantity')).toHaveAttribute('inputmode', 'decimal');
        await expect(asAlice.locator('#meta-due_date')).toHaveAttribute('type', 'date');
        await expect(asAlice.locator('#meta-payment_method option')).toHaveText(['Vyberte…', 'Převodem', 'Hotově']);
        await expect(asAlice.getByLabel('Měna')).toHaveValue('CZK');
        await expect(asAlice.locator('#meta-approver option', { hasText: USERS.carol.name })).toHaveCount(1);
    });

    test('DOC-C-03 faktura se všemi typy polí se uloží a detail ukáže naformátované hodnoty', async ({ asAlice }) => {
        const name = uid('Faktura úplná');
        await fillInvoice(asAlice, name);
        await save(asAlice);

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name })).toBeVisible();
        const metadata = asAlice.locator('.form-panel').filter({ hasText: 'Metadata' });
        for (const [label, value] of [
            ['Číslo faktury', 'FV-2026-0001'], ['Množství', '12,5'], ['Datum splatnosti', '31. 10. 2026'], ['Částka celkem', '1 250,4 EUR'],
            ['Způsob úhrady', 'Hotově'], ['Nákladové oddělení', 'Právní'], ['Schvalovatel', USERS.bob.name], ['Variabilní symbol', '20260001'],
        ]) {
            await expect(metadata.locator('.details-row', { hasText: label }).locator('dd')).toHaveText(value.replace(/ /g, ' ').replace(' EUR', ' EUR').replace('31. 10. 2026', '31. 10. 2026'));
        }
        await expect(asAlice.getByText('Doklad se řídí verzí 2 typu dokumentu.')).toBeVisible();
    });

    test('DOC-C-04 smlouva jen s povinnými údaji; nevyplněná pole se zobrazí jako pomlčka', async ({ asAlice }) => {
        await fillContract(asAlice, uid('Smlouva minimální'));
        await save(asAlice);

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details-row', { hasText: 'Platnost od' }).locator('dd')).toHaveText('–');
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
    });

    test('DOC-C-05 chybějící povinné údaje prohlížeč neodešle a doklad nevznikne', async ({ asAlice }) => {
        const before = await readTotal(asAlice);
        let posts = 0;
        asAlice.on('request', (request) => { if (request.method() === 'POST' && request.url().endsWith('/api/documents')) posts += 1; });

        await asAlice.goto('/documents/create');
        await save(asAlice);
        await fillContract(asAlice, '');
        await save(asAlice);
        await fillContract(asAlice, uid('Bez čísla'), '');
        await save(asAlice);

        expect(posts).toBe(0);
        expect(await readTotal(asAlice)).toBe(before);
    });

    test('DOC-C-14 číslo a částka v českém zápisu (mezery v tisících, desetinná čárka) se uloží správně; text místo čísla skončí chybou u pole', async ({ asAlice }) => {
        const name = uid('Faktura český zápis');
        await fillInvoice(asAlice, name);
        await asAlice.locator('#meta-quantity').fill('12,5');
        await asAlice.locator('#meta-amount_total').fill('27 866,30');
        await save(asAlice);

        await asAlice.waitForURL(/\/documents\/\d+$/);
        const metadata = asAlice.locator('.form-panel').filter({ hasText: 'Metadata' });
        await expect(metadata.locator('.details-row', { hasText: 'Množství' }).locator('dd')).toHaveText('12,5');
        await expect(metadata.locator('.details-row', { hasText: 'Částka celkem' }).locator('dd')).toHaveText('27\u00a0866,3 EUR');

        await fillInvoice(asAlice, uid('Faktura slovy'));
        await asAlice.locator('#meta-quantity').fill('dvanáct');
        await save(asAlice);
        await expect(fieldError(asAlice, '#meta-quantity')).toContainText('Množství');
        await expect(asAlice).toHaveURL(/\/documents\/create$/);
    });

    test('DOC-C-06 chyba ze serveru se zobrazí u příslušného pole a doklad nevznikne', async ({ asAlice }) => {
        await fillInvoice(asAlice, uid('Příliš velké číslo'));
        await asAlice.locator('#meta-quantity').fill('10000000000000000');
        await save(asAlice);

        await expect(fieldError(asAlice, '#meta-quantity')).toContainText('Množství');
        await expect(asAlice.locator('.error').first()).toContainText('Uložení se nezdařilo');
        await expect(asAlice).toHaveURL(/\/documents\/create$/);
    });

    test('DOC-C-07 přílohy vybrané při zakládání se nahrají a jsou v detailu', async ({ asAlice }) => {
        await fillContract(asAlice, uid('S přílohami'));
        await asAlice.locator('#document-files').setInputFiles([fixture('sample.pdf'), fixture('sample.png')]);
        await save(asAlice);

        await asAlice.waitForURL(/\/documents\/\d+$/);
        const files = asAlice.locator('.form-panel').filter({ hasText: 'Přílohy' }).locator('tbody tr');
        await expect(files).toHaveCount(2);
        await expect(files.nth(0)).toContainText('sample.pdf');
        await expect(files.nth(1)).toContainText('sample.png');
    });

    test('DOC-C-08 neplatná příloha: doklad se uloží, chyba řekne proč a nelze odeslat znovu', async ({ asAlice }) => {
        const name = uid('Špatná příloha');
        await fillContract(asAlice, name);
        await asAlice.locator('#document-files').setInputFiles([
            { name: 'sample.txt', mimeType: 'text/plain', buffer: fs.readFileSync(fixture('sample.txt')) },
            { name: 'faktura.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><body>není pdf</body></html>') },
            { name: 'program.exe', mimeType: 'application/octet-stream', buffer: Buffer.from('MZ binary') },
            { name: 'prazdny.txt', mimeType: 'text/plain', buffer: Buffer.alloc(0) },
        ]);
        await save(asAlice);

        await expect(asAlice.locator('.error').first()).toContainText('Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.');
        await expect(asAlice.getByText('Soubor faktura.pdf se nepodařilo nahrát. Obsah souboru neodpovídá jeho příponě.')).toBeVisible();
        await expect(asAlice.getByText('Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.')).toBeVisible();
        await expect(asAlice.getByText('Soubor prazdny.txt se nepodařilo nahrát.')).toBeVisible();
        await expect(asAlice.getByRole('button', { name: 'Uložit' })).toBeHidden();

        await asAlice.getByRole('link', { name: 'Detail dokladu' }).click();
        await expect(asAlice.getByRole('heading', { name })).toBeVisible();
        await expect(asAlice.locator('.form-panel').filter({ hasText: 'Přílohy' }).locator('tbody tr')).toHaveCount(1);
    });

    test('DOC-C-09 dvojklik na Uložit nevytvoří dva doklady', async ({ asAlice }) => {
        const before = await readTotal(asAlice);
        await fillContract(asAlice, uid('Dvojklik'));
        await asAlice.getByRole('button', { name: 'Uložit' }).dblclick();
        await asAlice.waitForURL(/\/documents\/\d+$/);

        expect(await readTotal(asAlice)).toBe(before + 1);
    });

    test('DOC-C-10 HTML a skripty v názvu a metadatech se zobrazí jako text', async ({ asAlice }) => {
        let dialogs = 0;
        asAlice.on('dialog', async (dialog) => { dialogs += 1; await dialog.dismiss(); });
        const payload = `<img src=x onerror=alert(1)><script>alert(2)</script> ${uid('XSS')}`;
        await fillContract(asAlice, payload, '<b onmouseover=alert(3)>S-1</b>');
        await save(asAlice);

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name: payload })).toBeVisible();
        await expect(asAlice.locator('.details-row', { hasText: 'Číslo smlouvy' }).locator('dd')).toHaveText('<b onmouseover=alert(3)>S-1</b>');
        await asAlice.goto('/documents');
        await expect(asAlice.getByRole('link', { name: payload })).toBeVisible();
        expect(dialogs).toBe(0);
    });

    test('DOC-C-11 odkaz Zpět na seznam doklad nevytvoří', async ({ asAlice }) => {
        const before = await readTotal(asAlice);
        await fillContract(asAlice, uid('Nedokončený'));
        await asAlice.getByRole('link', { name: 'Zpět na seznam' }).click();

        await expect(asAlice).toHaveURL(/\/documents$/);
        expect(await readTotal(asAlice)).toBe(before);
    });

    test('DOC-C-13 rychlé přepínání typů zobrazí vždy pole naposledy vybraného typu', async ({ asAlice }) => {
        await asAlice.route('**/api/document-types/*', async (route) => {
            if (route.request().url().match(/document-types\/\d+$/) && (await route.request().headerValue('accept'))?.includes('json')) {
                const isInvoice = !(await (await route.fetch()).text()).includes('contract_number');
                await new Promise((resolve) => setTimeout(resolve, isInvoice ? 600 : 0));
            }
            await route.continue();
        });
        await asAlice.goto('/documents/create');
        await asAlice.locator('#document-type').selectOption({ label: 'Faktura' });
        await asAlice.locator('#document-type').selectOption({ label: 'Smlouva' });
        await asAlice.waitForTimeout(1200);

        await expect(asAlice.locator('#meta-contract_number')).toBeVisible();
        await expect(asAlice.locator('#meta-invoice_number')).toHaveCount(0);
    });

    test('DOC-C-12 změna typu po vyplnění vymaže hodnoty předchozího typu', async ({ asAlice }) => {
        await fillContract(asAlice, uid('Přepnutí typu'));
        await asAlice.locator('#document-type').selectOption({ label: 'Faktura' });
        await asAlice.locator('#document-type').selectOption({ label: 'Smlouva' });

        await expect(asAlice.locator('#meta-contract_number')).toHaveValue('');
    });
});

test.describe('Měna podle výchozího jazyka instance', () => {
    function setDefaultLanguage(admin: Page, locale: string | null): Promise<number> {
        return admin.evaluate(async (value) => {
            const dms = (window as unknown as { dms: { request: (method: string, path: string, body: unknown) => Promise<{ status: number }> } }).dms;
            return (await dms.request('PUT', '/admin/settings', { default_locale: value })).status;
        }, locale);
    }

    test.beforeEach(async ({ asAdmin }) => {
        await asAdmin.goto('/dashboard');
    });

    test.afterEach(async ({ asAdmin }) => {
        expect(await setDefaultLanguage(asAdmin, null)).toBe(200);
    });

    test('DOC-C-15 měnu předvyplní výchozí jazyk instance: angličtina EUR, čeština CZK', async ({ asAdmin, asAlice }) => {
        for (const [locale, first, second] of [['en', 'EUR', 'CZK'], ['cs', 'CZK', 'EUR']]) {
            expect(await setDefaultLanguage(asAdmin, locale)).toBe(200);
            await openNewDocument(asAlice, 'Faktura');
            const currency = asAlice.locator('#meta-amount_total + select');
            await expect(currency).toHaveValue(first);
            await expect(currency.locator('option').nth(1)).toHaveAttribute('value', second);
        }
    });
});
