import { test, expect } from '@playwright/test';
import { code, createDepartment, createDocument, createType, detail, login, uid } from './support';

test('SC-00 Kompletní tok: střediska, typy dokladů, faktura a smlouva', async ({ page }) => {
    const finance = uid('Finance');
    const legal = uid('Právní');
    const invoiceType = uid('Faktura');
    const contractType = uid('Smlouva');

    await login(page);
    await createDepartment(page, finance);
    await createDepartment(page, legal);

    await createType(page, invoiceType, code('faktura'), [
        { name: 'Číslo faktury', key: 'invoice_number', type: 'Text', required: true },
        { name: 'Datum splatnosti', key: 'due_date', type: 'Datum' },
        { name: 'Částka celkem', key: 'amount_total', type: 'Částka s měnou', required: true },
        { name: 'Způsob úhrady', key: 'payment_method', type: 'Výběr ze seznamu', options: 'Převodem\nHotově' },
        { name: 'Nákladové oddělení', key: 'cost_department', type: 'Odkaz na oddělení' },
    ]);
    await createType(page, contractType, code('smlouva'), [
        { name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true },
        { name: 'Platnost od', key: 'valid_from', type: 'Datum' },
        { name: 'Hodnota', key: 'value', type: 'Číslo' },
    ]);

    const invoiceName = uid('Faktura za služby');
    await createDocument(page, invoiceType, finance, invoiceName, {
        invoice_number: 'FV-2026-001', due_date: '2026-12-31', amount_total: '12500.50', payment_method: 'Převodem', cost_department: legal,
    });
    await expect(detail(page, 'Číslo faktury')).toHaveText('FV-2026-001');
    await expect(detail(page, 'Způsob úhrady')).toHaveText('Převodem');
    await expect(detail(page, 'Nákladové oddělení')).toHaveText(legal);

    const contractName = uid('Smlouva o dílo');
    await createDocument(page, contractType, legal, contractName, { contract_number: 'S-001', valid_from: '2026-11-01', value: '250000' });
    await expect(detail(page, 'Číslo smlouvy')).toHaveText('S-001');

    await page.goto('/documents');
    await expect(page.getByRole('link', { name: invoiceName })).toBeVisible();
    await expect(page.getByRole('link', { name: contractName })).toBeVisible();
});
