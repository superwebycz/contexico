import { test, expect } from '@playwright/test';
import { addField, code, confirmDialog, createType, login, row, uid } from './support';

test.describe('Typy dokladů', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('SC-05 zálohová faktura se všemi sedmi datovými typy je ve verzi 1', async ({ page }) => {
        const name = uid('Zálohová faktura');
        await createType(page, name, code('zalohova'), [
            { name: 'Číslo zálohy', key: 'advance_number', type: 'Text', required: true },
            { name: 'Množství', key: 'quantity', type: 'Číslo' },
            { name: 'Datum splatnosti', key: 'due_date', type: 'Datum' },
            { name: 'Záloha', key: 'advance_amount', type: 'Částka s měnou', required: true },
            { name: 'Způsob úhrady', key: 'payment_method', type: 'Výběr ze seznamu', options: 'Převodem\nHotově\nKartou' },
            { name: 'Středisko', key: 'cost_department', type: 'Odkaz na oddělení' },
            { name: 'Schvalovatel', key: 'approver', type: 'Odkaz na uživatele' },
        ]);
        await expect(row(page, name).locator('td').nth(2)).toHaveText('1');
        await expect(row(page, name)).toContainText('Aktivní');
    });

    test('SC-06 dopis: typ s jedním polem, duplicitní kód server odmítne', async ({ page }) => {
        const name = uid('Dopis');
        const typeCode = code('dopis');
        await createType(page, name, typeCode, [{ name: 'Adresát', key: 'recipient', type: 'Text', required: true }]);

        await page.goto('/document-types/create');
        await page.locator('#type-name').fill(uid('Duplicitní dopis'));
        await page.locator('#type-code').fill(typeCode);
        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(page.locator('.field-error:visible').first()).toBeVisible();
        await expect(page).toHaveURL(/\/document-types\/create$/);
    });

    test('SC-07 změna polí vytvoří novou verzi typu, deaktivace typ skryje při zakládání dokladu', async ({ page }) => {
        const name = uid('Objednávka');
        await createType(page, name, code('objednavka'), [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text', required: true }]);

        await row(page, name).getByRole('link', { name: 'Upravit' }).click();
        await expect(page.locator('#type-name')).toHaveValue(name);
        await addField(page, { name: 'Dodavatel', key: 'supplier', type: 'Text' });
        await page.getByRole('button', { name: 'Uložit', exact: true }).click();
        await page.waitForURL(/\/document-types$/);
        await expect(row(page, name).locator('td').nth(2)).toHaveText('2');

        await page.goto('/documents/create');
        await expect(page.locator('#document-type option', { hasText: name })).toHaveCount(1);

        await page.goto('/document-types');
        await row(page, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(page);
        await expect(row(page, name)).toContainText('Neaktivní');

        await page.goto('/documents/create');
        await expect(page.locator('#document-type option', { hasText: name })).toHaveCount(0);
    });
});
