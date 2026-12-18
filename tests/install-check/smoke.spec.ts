import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const email = process.env.INSTALL_CHECK_EMAIL ?? '';
const password = process.env.INSTALL_CHECK_PASSWORD ?? '';
const inbox = process.env.INSTALL_CHECK_INBOX ?? '';

test('IC-SMOKE čistá instalace: přihlášení, ukázkové doklady, jejich propojení a protistrana, hledání, příchozí soubor a Stav systému bez chyb', async ({ page }) => {
    expect(email && password && inbox, 'started by scripts/install-check.sh').toBeTruthy();

    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Přihlásit' }).click();
    await page.waitForURL(/\/dashboard$/);

    const api = (path: string) => page.evaluate(async (apiPath) => {
        const dms = (window as unknown as { dms: { request: (method: string, path: string) => Promise<{ ok: boolean; status: number; data: any }> } }).dms;
        return dms.request('GET', apiPath);
    }, path);
    const me = await api('/me');
    expect(me.data?.meta?.counterparties_available, 'Naše firma and the switch Protistrany of the demo types make counterparties available (milestone 22).').toBe(true);
    const types = await api('/document-types');
    expect(types.data.data.filter((type: { counterparties: boolean }) => type.counterparties).map((type: { name: string }) => type.name).sort(), 'The demo switches Protistrany on for its three types.').toEqual(['Faktura', 'Objednávka', 'Smlouva']);
    await page.goto('/counterparties');
    const supplier = page.locator('#counterparties-table tbody tr').filter({ hasText: 'Ukázková dodávka s.r.o.' });
    await expect(supplier, 'The demo names the counterparty of its invoices.').toHaveCount(1);
    await expect(supplier.locator('.name-proposed')).toBeHidden();
    await expect(supplier.locator('a.counterparty-documents')).toHaveText('3');
    await supplier.locator('a.counterparty-documents').click();
    await page.waitForURL(/\/documents\?counterparty_id=\d+/);
    await expect(page.locator('#counterparty-filter')).toContainText('Ukázková dodávka s.r.o.');
    await expect(page.getByRole('link', { name: 'Faktura FV-2026-0003 (schválená)' })).toBeVisible();

    await page.goto('/documents');
    await expect(page.getByRole('link', { name: 'Faktura FV-2026-0003 (schválená)' })).toBeVisible();

    const invoiceType = types.data.data.find((type: { name: string }) => type.name === 'Faktura');
    await page.goto('/documents?' + new URLSearchParams({ document_type_id: String(invoiceType.id), 'fields[amount_total][currency]': 'CZK' }).toString());
    await expect(page.locator('[data-filter="field:amount_total"]'), 'A filter of a field over the demo (milestone 23).').toContainText('Celkem k úhradě: v CZK');
    await expect(page.locator('tbody tr td.doc-name a'), 'The two demo invoices in CZK, not the one in EUR.').toHaveCount(2);
    await expect(page.getByRole('link', { name: 'Faktura FV-2026-0001 (koncept)' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Faktura FV-2026-0002 (ke schválení)' })).toBeVisible();
    await expect(page.locator('#documents-filters-panel')).toBeVisible();

    await page.getByRole('link', { name: 'Faktura FV-2026-0001 (koncept)' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    await expect.poll(async () => {
        await page.reload();
        return page.locator('#related-panel .related-item[data-related]').filter({ hasText: 'Objednávka OBJ-2026-0001' }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { message: 'The queue links the demo invoice with its order (milestone 18).', timeout: 120_000, intervals: [5_000] }).toBe(true);
    await expect.poll(async () => {
        await page.reload();
        return page.locator('#related-counterparty', { hasText: 'IČO 12345678' }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { message: 'Naše firma of the demo is its customer, so the supplier is the counterparty of the demo invoice (milestone 19).', timeout: 60_000, intervals: [5_000] }).toBe(true);
    await expect(page.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: IČO 12345678');

    await page.goto('/documents?q=' + encodeURIComponent('FV-2026-0002'));
    await expect(page.getByText('Faktura FV-2026-0002 (ke schválení)').first()).toBeVisible();

    fs.copyFileSync(path.resolve('examples/demo-files/demo-faktura.pdf'), path.join(inbox, 'demo-faktura.pdf'));
    await expect.poll(async () => {
        await page.goto('/inbox');
        return page.getByRole('link', { name: 'demo-faktura.pdf' }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { timeout: 150_000, intervals: [5_000] }).toBe(true);

    await expect.poll(async () => {
        await page.goto('/system');
        await page.locator('#system-checks tr').first().waitFor();
        return page.locator('#system-checks tr[data-check-status="error"]').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-check')));
    }, { timeout: 150_000, intervals: [10_000] }).toEqual([]);
    await expect(page.locator('[data-heartbeat="scheduler"] .badge')).toHaveText('v pořádku');
    await expect(page.locator('[data-heartbeat="queue"] .badge')).toHaveText('v pořádku');
});
