import { test, expect, type Page } from '@playwright/test';
import { code, createDepartment, createDocument, createType, detail, documentsTotal, fillDocument, login, row, uid } from './support';

test.describe.serial('Doklady', () => {
    let page: Page;
    const finance = uid('Finance');
    const legal = uid('Právní');
    const advanceType = uid('Zálohová faktura');
    const letterType = uid('Dopis');
    const contractType = uid('Smlouva');

    test.beforeAll(async ({ browser }) => {
        page = await (await browser.newContext()).newPage();
        await login(page);
        await createDepartment(page, finance);
        await createDepartment(page, legal);
        await createType(page, advanceType, code('zaloha'), [
            { name: 'Číslo zálohy', key: 'advance_number', type: 'Text', required: true },
            { name: 'Záloha', key: 'advance_amount', type: 'Částka s měnou', required: true },
            { name: 'Splatnost', key: 'due_date', type: 'Datum' },
            { name: 'Způsob úhrady', key: 'payment_method', type: 'Výběr ze seznamu', options: 'Převodem\nHotově' },
            { name: 'Schvalovatel', key: 'approver', type: 'Odkaz na uživatele' },
        ]);
        await createType(page, letterType, code('dopis'), [
            { name: 'Adresát', key: 'recipient', type: 'Text', required: true },
            { name: 'Odesláno', key: 'sent_on', type: 'Datum' },
        ]);
        await createType(page, contractType, code('smlouva'), [
            { name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true },
            { name: 'Hodnota', key: 'value', type: 'Číslo' },
        ]);
    });

    test.afterAll(async () => {
        await page.context().close();
    });

    test('SC-08 zálohová faktura se všemi typy polí, detail ukazuje hodnoty a koncept', async () => {
        const name = uid('Záloha na materiál');
        await createDocument(page, advanceType, finance, name, {
            advance_number: 'ZF-001', advance_amount: '5000', due_date: '2026-12-15', payment_method: 'Hotově',
        });
        await page.goto(page.url());
        await expect(detail(page, 'Číslo zálohy')).toHaveText('ZF-001');
        await expect(detail(page, 'Způsob úhrady')).toHaveText('Hotově');
        await expect(page.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
        await expect(page.getByText('Doklad se řídí verzí 1 typu dokumentu.')).toBeVisible();
    });

    test('SC-09 dopis se založí jen s povinným polem, nevyplněné pole je pomlčka', async () => {
        await createDocument(page, letterType, legal, uid('Dopis klientovi'), { recipient: 'Jan Novák' });
        await expect(detail(page, 'Adresát')).toHaveText('Jan Novák');
        await expect(detail(page, 'Odesláno')).toHaveText('–');
    });

    test('SC-10 chybějící povinné údaje prohlížeč neodešle a počet dokladů se nezmění', async () => {
        const before = await documentsTotal(page);
        await page.goto('/documents/create');
        await page.getByRole('button', { name: 'Uložit' }).click();
        await fillDocument(page, contractType, finance, uid('Bez čísla'), {});
        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(page).toHaveURL(/\/documents\/create$/);
        expect(await documentsTotal(page)).toBe(before);
    });

    test('SC-11 úprava konceptu změní název, metadata i středisko; typ nelze změnit', async () => {
        const name = uid('Smlouva k úpravě');
        await createDocument(page, contractType, finance, name, { contract_number: 'S-OLD', value: '100' });
        await page.getByRole('link', { name: 'Upravit' }).click();
        await expect(page.getByRole('heading', { name: 'Úprava dokladu' })).toBeVisible();
        await expect(page.locator('#document-name')).toHaveValue(name);
        await expect(page.locator('#document-type')).toBeDisabled();
        await expect(page.locator('#meta-contract_number')).toHaveValue('S-OLD');

        await page.locator('#document-name').fill(`${name} upravená`);
        await page.locator('#document-department').selectOption({ label: legal });
        await page.locator('#meta-contract_number').fill('S-NEW');
        await page.locator('#meta-value').fill('999');
        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(page.getByRole('heading', { name: `${name} upravená` })).toBeVisible();
        await expect(detail(page, 'Číslo smlouvy')).toHaveText('S-NEW');
        await expect(page.locator('.details dd').filter({ hasText: legal })).toBeVisible();
    });

    test('SC-12 seznam: filtr podle typu, střediska a stavu, zrušení filtrů', async () => {
        await page.goto('/documents');
        await expect(page.locator('tbody tr').first()).toBeVisible();

        await page.locator('#filter-type').selectOption({ label: letterType });
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await expect(row(page, 'Dopis klientovi')).toBeVisible();

        await page.locator('#filter-type').selectOption({ label: advanceType });
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await expect(row(page, 'Záloha na materiál')).toBeVisible();

        await page.getByRole('button', { name: 'Zrušit filtry' }).click();
        await page.locator('#filter-department').selectOption({ label: legal });
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(page.locator('tbody tr')).toHaveCount(2);
        await expect(page.locator('tbody tr').filter({ hasText: legal })).toHaveCount(2);
        await expect(row(page, 'Dopis klientovi')).toBeVisible();

        await page.getByRole('button', { name: 'Zrušit filtry' }).click();
        await page.locator('#filter-status').selectOption({ label: 'Koncept' });
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('SC-13 odkaz Zpět na seznam doklad nevytvoří, dvojklik na Uložit vytvoří jen jeden', async () => {
        const before = await documentsTotal(page);
        await fillDocument(page, contractType, finance, uid('Nedokončený'), { contract_number: 'S-X' });
        await page.getByRole('link', { name: 'Zpět na seznam' }).click();
        await expect(page).toHaveURL(/\/documents$/);
        expect(await documentsTotal(page)).toBe(before);

        await fillDocument(page, contractType, finance, uid('Dvojklik'), { contract_number: 'S-DBL' });
        await page.getByRole('button', { name: 'Uložit' }).dblclick();
        await page.waitForURL(/\/documents\/\d+$/);
        expect(await documentsTotal(page)).toBe(before + 1);
    });

    test('SC-14 HTML a skripty v názvu se zobrazí jako text', async () => {
        const payload = `<b>tučně</b> <img src=x onerror=alert(1)> ${uid('XSS')}`;
        await createDocument(page, contractType, finance, payload, { contract_number: '<i>S-1</i>' });
        await expect(detail(page, 'Číslo smlouvy')).toHaveText('<i>S-1</i>');
        await page.goto('/documents');
        await expect(page.getByRole('link', { name: payload })).toBeVisible();
    });
});
