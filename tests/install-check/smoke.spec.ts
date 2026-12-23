import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const email = process.env.INSTALL_CHECK_EMAIL ?? '';
const password = process.env.INSTALL_CHECK_PASSWORD ?? '';
const inbox = process.env.INSTALL_CHECK_INBOX ?? '';
const locale = process.env.INSTALL_CHECK_LOCALE ?? '';

const TEXTS = {
    cs: {
        signIn: 'Přihlásit', adminRole: 'Správce', types: ['Faktura', 'Objednávka', 'Smlouva'], invoiceType: 'Faktura',
        supplier: 'Ukázková dodávka s.r.o.', order: 'Objednávka OBJ-2026-0001',
        draft: 'Faktura FV-2026-0001 (koncept)', waiting: 'Faktura FV-2026-0002 (ke schválení)', approved: 'Faktura FV-2026-0003 (schválená)',
        waitingNumber: 'FV-2026-0002', currency: 'CZK', amountFilter: 'Celkem k úhradě: v CZK',
        companyId: 'IČO 12345678', counterparty: 'Obchodní partner podle dokladu: IČO 12345678',
        file: 'examples/demo-files/demo-faktura.pdf', ok: 'v pořádku',
    },
    en: {
        signIn: 'Sign in', adminRole: 'Administrator', types: ['Contract', 'Invoice', 'Purchase order'], invoiceType: 'Invoice',
        supplier: 'Demo Supplies Ltd.', order: 'Purchase order PO-2026-0001',
        draft: 'Invoice INV-2026-0001 (draft)', waiting: 'Invoice INV-2026-0002 (awaiting approval)', approved: 'Invoice INV-2026-0003 (approved)',
        waitingNumber: 'INV-2026-0002', currency: 'EUR', amountFilter: 'Total due: in EUR',
        companyId: 'Company ID 12345678', counterparty: 'Business partner from the document: Company ID 12345678',
        file: 'examples/demo-files/en/demo-invoice.pdf', ok: 'ok',
    },
};

test(`IC-SMOKE čistá instalace (${locale}): jazyk, přihlášení, ukázkové doklady, jejich propojení a protistrana, hledání, příchozí soubor a Stav systému bez chyb`, async ({ page }) => {
    expect(email && password && inbox && locale in TEXTS, 'started by scripts/install-check.sh').toBeTruthy();
    const t = TEXTS[locale as keyof typeof TEXTS];
    const expectLanguage = async () => {
        await expect(page.locator('html'), 'The language of the installation.').toHaveAttribute('lang', locale);
        if (locale === 'en') {
            const lines = (await page.locator('body').innerText()).split('\n').map((line) => line.trim());
            expect(lines.filter((line) => /[ěščřžůťďň]/i.test(line) && line !== 'Čeština'), `Czech text in an English installation on ${page.url()}`).toEqual([]);
        }
    };

    await page.goto('/login');
    await expectLanguage();
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: t.signIn }).click();
    await page.waitForURL(/\/dashboard$/);

    const api = (path: string) => page.evaluate(async (apiPath) => {
        const dms = (window as unknown as { dms: { request: (method: string, path: string) => Promise<{ ok: boolean; status: number; data: any }> } }).dms;
        return dms.request('GET', apiPath);
    }, path);
    const me = await api('/me');
    expect(me.data?.meta?.counterparties_available, 'Naše firma and the switch Protistrany of the demo types make counterparties available (milestone 22).').toBe(true);
    expect(me.data?.data?.role?.name, 'The first migration names the system roles in the language of the installation.').toBe(t.adminRole);
    await expectLanguage();
    const types = await api('/document-types');
    expect(types.data.data.filter((type: { counterparties: boolean }) => type.counterparties).map((type: { name: string }) => type.name).sort(), 'The demo switches Protistrany on for its three types.').toEqual(t.types);
    await page.goto('/counterparties');
    const supplier = page.locator('#counterparties-table tbody tr').filter({ hasText: t.supplier });
    await expect(supplier, 'The demo names the counterparty of its invoices.').toHaveCount(1);
    await expect(supplier.locator('.name-proposed')).toBeHidden();
    await expect(supplier.locator('a.counterparty-documents')).toHaveText('3');
    await supplier.locator('a.counterparty-documents').click();
    await page.waitForURL(/\/documents\?counterparty_id=\d+/);
    await expect(page.locator('#counterparty-filter')).toContainText(t.supplier);
    await expect(page.getByRole('link', { name: t.approved })).toBeVisible();

    await page.goto('/documents');
    await expect(page.getByRole('link', { name: t.approved })).toBeVisible();

    const invoiceType = types.data.data.find((type: { name: string }) => type.name === t.invoiceType);
    await page.goto('/documents?' + new URLSearchParams({ document_type_id: String(invoiceType.id), 'fields[amount_total][currency]': t.currency }).toString());
    await expect(page.locator('[data-filter="field:amount_total"]'), 'A filter of a field over the demo (milestone 23).').toContainText(t.amountFilter);
    await expect(page.locator('tbody tr td.doc-name a'), 'The two demo invoices in the main currency of the demo, not the one in the other currency.').toHaveCount(2);
    await expect(page.getByRole('link', { name: t.draft })).toBeVisible();
    await expect(page.getByRole('link', { name: t.waiting })).toBeVisible();
    await expect(page.locator('#documents-filters-panel')).toBeVisible();

    await page.getByRole('link', { name: t.draft }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    await expect.poll(async () => {
        await page.reload();
        return page.locator('#related-panel .related-item[data-related]').filter({ hasText: t.order }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { message: 'The queue links the demo invoice with its order (milestone 18).', timeout: 120_000, intervals: [5_000] }).toBe(true);
    await expect.poll(async () => {
        await page.reload();
        return page.locator('#related-counterparty', { hasText: t.companyId }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { message: 'Naše firma of the demo is its customer, so the supplier is the counterparty of the demo invoice (milestone 19).', timeout: 60_000, intervals: [5_000] }).toBe(true);
    await expect(page.locator('#related-counterparty')).toHaveText(t.counterparty);
    await expectLanguage();

    await page.goto('/documents?q=' + encodeURIComponent(t.waitingNumber));
    await expect(page.getByText(t.waiting).first()).toBeVisible();

    const file = path.basename(t.file);
    fs.copyFileSync(path.resolve(t.file), path.join(inbox, file));
    await expect.poll(async () => {
        await page.goto('/inbox');
        return page.getByRole('link', { name: file }).waitFor({ timeout: 4_000 }).then(() => true, () => false);
    }, { timeout: 150_000, intervals: [5_000] }).toBe(true);
    await expectLanguage();

    await expect.poll(async () => {
        await page.goto('/system');
        await page.locator('#system-checks tr').first().waitFor();
        return page.locator('#system-checks tr[data-check-status="error"]').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-check')));
    }, { timeout: 150_000, intervals: [10_000] }).toEqual([]);
    await expect(page.locator('[data-heartbeat="scheduler"] .badge')).toHaveText(t.ok);
    await expect(page.locator('[data-heartbeat="queue"] .badge')).toHaveText(t.ok);
    await expectLanguage();
});
