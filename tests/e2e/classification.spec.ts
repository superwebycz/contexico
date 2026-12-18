import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from './support/fixtures';
import { BASE_URL, INBOX_ROOT, MODULES_ROOT } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { confirmDialog, fixture, uid } from './support/ui';
import type { Page } from '@playwright/test';

async function scan(admin: Page, name: string): Promise<void> {
    const target = path.join(INBOX_ROOT, name);
    fs.copyFileSync(fixture('klasifikace-faktura.pdf'), target);
    const past = new Date(Date.now() - 120_000);
    fs.utimesSync(target, past, past);
    await admin.goto('/inbox/import');
    await admin.locator('#inbox-scan').click();
    await expect.poll(() => fs.existsSync(target), { timeout: 20_000 }).toBe(false);
}

async function deactivateModule(admin: Page, slug: string): Promise<void> {
    await admin.goto('/modules');
    await admin.evaluate(async (id) => {
        const dms = (window as unknown as { dms: { request: (method: string, path: string) => Promise<{ status: number; data: { data?: { status?: string } } | null }> } }).dms;
        const module = await dms.request('GET', `/admin/modules/${id}`);
        if (['active', 'needs_review', 'missing'].includes(module.data?.data?.status ?? '')) {
            await dms.request('POST', `/admin/modules/${id}/deactivate`);
        }
    }, slug);
}

test.describe('Pravidla zatřídění', () => {
    test('CLS-01 admin založí pravidlo a pravidla pro pole; přiřazená uživatelka má formulář předvyplněný a označený', async ({ asAdmin, asAlice }) => {
        const marker = uid('klas').replace(/\W+/g, '-').toLowerCase();
        const fileName = `klasifikace-${marker}.pdf`;
        const ruleName = uid('Faktury z adresáře');

        await asAdmin.goto('/classification-rules');
        await asAdmin.locator('#rule-new').click();
        await asAdmin.locator('#rule-name').fill(ruleName);
        await asAdmin.locator('.condition textarea').first().fill('daňový doklad');
        await asAdmin.getByRole('button', { name: 'Přidat podmínku' }).click();
        await asAdmin.locator('.condition select').nth(2).selectOption('filename');
        await asAdmin.locator('.condition textarea').nth(1).fill(marker);
        await asAdmin.locator('#rule-type').selectOption({ label: 'Faktura' });
        await asAdmin.locator('#rule-department').selectOption({ label: 'Finance' });
        await asAdmin.locator('#rule-user').selectOption({ label: 'Alice Nováková' });
        await asAdmin.getByRole('button', { name: 'Uložit pravidlo' }).click();
        await expect(asAdmin.locator('#rules-table').getByText(ruleName)).toBeVisible();

        await asAdmin.goto('/document-types');
        await asAdmin.getByRole('row', { name: /Faktura/ }).getByRole('link', { name: 'Upravit' }).first().click();
        const numberRules = asAdmin.locator('.field-rules[data-field="invoice_number"]');
        await numberRules.getByRole('button', { name: 'Přidat pravidlo' }).click();
        await numberRules.getByRole('textbox', { name: /^Štítky/ }).fill('Číslo faktury');
        await asAdmin.locator('#field-rules-save').click();
        await expect(asAdmin.locator('#field-rules .success')).toBeVisible();

        await scan(asAdmin, fileName);

        await asAlice.goto('/inbox');
        await asAlice.getByRole('link', { name: fileName, exact: true }).click();
        await expect(asAlice.locator('#suggestion-notice')).toContainText(ruleName);
        await expect(asAlice.locator('#document-type')).toHaveValue(/\d+/);
        await expect(asAlice.locator('#meta-invoice_number')).toHaveValue('FV-2026-0042');
        const badge = asAlice.locator('label[for="meta-invoice_number"] .badge.suggested');
        await expect(badge).toBeVisible();
        await expect(badge, 'the badge says in words that a rule found the value').toHaveText('navrženo pravidlem');
        await expect(badge).toHaveAttribute('data-suggestion-source', 'rule');
        await expect(badge.locator('use')).toHaveAttribute('href', /#call_split$/);
        await expect(badge).toHaveAttribute('title', /^Hodnotu našlo pravidlo pole typu dokumentu – Nalezeno v textu: .*FV-2026-0042/);
        await expect(asAlice.locator('#nav-inbox')).toBeVisible();
        await expect(asAlice.locator('#field-rules-hint'), 'a user who cannot edit document types gets no link to the field rules').toHaveCount(0);

        await asAdmin.goto(asAlice.url());
        const link = asAdmin.locator('#field-rules-hint #field-rules-link');
        await expect(asAdmin.locator('#field-rules-hint')).toContainText('Pravidla, která hledají hodnoty polí, změníte v nastavení typu dokumentu v oddílu Automatické nalezení hodnoty.');
        await expect(link).toHaveAttribute('href', /\/document-types\/\d+\/edit#field-rules$/);
        await expect(link).toHaveAccessibleName('Upravit pravidla polí otevře se v nové kartě');
        const [settings] = await Promise.all([asAdmin.context().waitForEvent('page'), link.click()]);
        await expect(settings.locator('#field-rules .field-rules[data-field="invoice_number"] .field-rule')).not.toHaveCount(0);
        await settings.close();
        await asAlice.getByRole('button', { name: 'Zrušit návrh' }).click();
        await expect(asAlice.locator('#document-type')).toHaveValue('');

        await asAdmin.goto('/classification-rules');
        const row = asAdmin.locator('#rules-table tbody tr').filter({ hasText: ruleName });
        await row.getByRole('button', { name: 'Smazat' }).click();
        await confirmDialog(asAdmin);
        await expect(row).toHaveCount(0);
    });

    test('CLS-02 nástroj Vyzkoušet nad vloženým textem a neplatný regulární výraz', async ({ asAdmin }) => {
        await asAdmin.goto('/classification-rules');
        await asAdmin.locator('#test-text').fill('Faktura – daňový doklad <img src=x onerror="window.__xss=1">');
        await asAdmin.locator('#test-run').click();
        await expect(asAdmin.locator('#test-winner')).toBeVisible();

        await asAdmin.locator('#rule-new').click();
        await asAdmin.locator('#rule-name').fill(uid('Chybný výraz'));
        await asAdmin.locator('.condition select').nth(1).selectOption('regex');
        await asAdmin.locator('.condition textarea').first().fill('(neuzavřená');
        await asAdmin.locator('#rule-type').selectOption({ label: 'Faktura' });
        await asAdmin.getByRole('button', { name: 'Uložit pravidlo' }).click();
        await expect(asAdmin.locator('.condition .field-error')).toContainText('Neplatný regulární výraz');
        expect(await asAdmin.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined();
    });

    test('CLS-03 běžný uživatel pravidla nevidí', async ({ asBob }) => {
        await asBob.goto('/dashboard');
        await expect(asBob.locator('nav.sidebar').getByRole('link', { name: 'Pravidla zatřídění' })).toHaveCount(0);
        expect((await asBob.goto('/classification-rules'))?.status()).toBe(403);
    });

    test('CLS-04 odznak navržené hodnoty říká, zda ji našlo pravidlo pole, nebo modul (externí API), česky i anglicky', async ({ asAdmin, request, seed }) => {
        test.setTimeout(180_000);
        const id = `e2e-zdroj-${Date.now().toString(36)}`;
        const moduleName = `Návrhy ${id}`;
        const fileName = `zdroj-${id}.pdf`;
        const moduleDir = path.join(MODULES_ROOT, id);
        fs.mkdirSync(moduleDir, { recursive: true });
        fs.writeFileSync(path.join(moduleDir, 'manifest.json'), JSON.stringify({ manifest_version: 1, id, name: moduleName, version: '1.0.0', author: 'E2E', scopes: ['inbox:suggest'] }));

        try {
            await asAdmin.goto(`/document-types/${seed.invoiceType}/edit`);
            await expect(asAdmin.locator('#field-rules')).toBeVisible();
            const numberRules = asAdmin.locator('.field-rules[data-field="invoice_number"]');
            if ((await numberRules.locator('.field-rule').count()) === 0) {
                await numberRules.getByRole('button', { name: 'Přidat pravidlo' }).click();
                await numberRules.getByRole('textbox', { name: /^Štítky/ }).fill('Číslo faktury');
                await asAdmin.locator('#field-rules-save').click();
                await expect(asAdmin.locator('#field-rules .success')).toBeVisible();
            }

            await asAdmin.goto('/modules');
            await asAdmin.locator('#modules-refresh').click();
            await expect(asAdmin.locator('#modules-message')).toHaveText('Seznam modulů je obnovený.', { timeout: 60_000 });
            const row = asAdmin.locator(`tr[data-module="${id}"]`);
            await row.getByRole('button', { name: 'Aktivovat' }).click();
            await asAdmin.locator('#module-activate-confirm').check();
            await asAdmin.locator('#module-activate-submit').click();
            await expect(asAdmin.locator('#module-token')).toHaveText(/^ctx_/);
            const token = (await asAdmin.locator('#module-token').textContent()) ?? '';

            await scan(asAdmin, fileName);
            await asAdmin.goto('/inbox');
            await asAdmin.getByRole('link', { name: fileName, exact: true }).click();
            await asAdmin.waitForURL(/\/inbox\/\d+$/);
            const itemId = Number(new URL(asAdmin.url()).pathname.split('/').pop());
            const put = await request.put(`/api/ext/v1/inbox/${itemId}/suggestion`, {
                headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
                data: {
                    document_type_id: seed.invoiceType,
                    summary: 'Faktura za služby.',
                    fields: [
                        { key: 'invoice_number', value: 'MODUL-1', evidence: 'Číslo faktury: FV-2026-0042', confidence: 'low' },
                        { key: 'due_date', value: '2026-10-15', evidence: 'Datum splatnosti: 15. 10. 2026', confidence: 'high' },
                    ],
                },
            });
            expect(put.status(), await put.text()).toBe(200);

            await asAdmin.reload();
            await expect(asAdmin.locator('#suggestion-notice')).toContainText(`Navrženo modulem ${moduleName}`);
            const numberBadge = asAdmin.locator('label[for="meta-invoice_number"] .badge.suggested');
            const dueBadge = asAdmin.locator('label[for="meta-due_date"] .badge.suggested');
            const summaryBadge = asAdmin.locator('label[for="inbox-summary"] .badge.suggested');
            await expect(asAdmin.locator('#meta-invoice_number'), 'the field rule comes before the module').toHaveValue('FV-2026-0042');
            await expect(asAdmin.locator('#meta-due_date')).toHaveValue('2026-10-15');
            await expect(numberBadge).toHaveText('navrženo pravidlem');
            await expect(numberBadge).toHaveAttribute('data-suggestion-source', 'rule');
            await expect(numberBadge).toHaveAttribute('title', /^Hodnotu našlo pravidlo pole typu dokumentu – Nalezeno v textu: /);
            await expect(dueBadge).toHaveText('navrženo modulem');
            await expect(dueBadge).toHaveAttribute('data-suggestion-source', 'module');
            await expect(dueBadge.locator('use')).toHaveAttribute('href', /#extension$/);
            await expect(dueBadge).toHaveAttribute('title', `Navrženo modulem ${moduleName} – (jistota: vysoká) – Nalezeno v textu: Datum splatnosti: 15. 10. 2026`);
            await expect(summaryBadge).toHaveText('navrženo modulem');
            await expect(summaryBadge).toHaveAttribute('title', `Navrženo modulem ${moduleName}`);
            await expect(asAdmin.locator('#field-rules-hint')).toBeVisible();

            await asAdmin.locator('#meta-due_date').fill('2026-10-20');
            await expect(dueBadge, 'a changed value is no longer marked as suggested').toBeHidden();
            await expect(asAdmin.locator('#field-rules-hint'), 'the link stays while a value from a rule was suggested').toBeVisible();

            await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
            await asAdmin.reload();
            await expect(numberBadge).toHaveText('suggested by a rule');
            await expect(numberBadge).toHaveAttribute('title', /^Found by a field rule of the document type – Found in the text: /);
            await expect(dueBadge).toHaveText('suggested by a module');
            await expect(dueBadge).toHaveAttribute('title', `Suggested by module ${moduleName} – (confidence: high) – Found in the text: Datum splatnosti: 15. 10. 2026`);
            await expect(summaryBadge).toHaveText('suggested by a module');
            await expect(asAdmin.locator('#field-rules-hint')).toContainText('You can change the rules that look for field values in the document type settings, under Automatic value detection.');
            await expect(asAdmin.locator('#field-rules-link')).toHaveAccessibleName('Edit field rules opens in a new tab');
            await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'cs', url: BASE_URL }]);

            await asAdmin.goto('/modules');
            await row.getByRole('button', { name: 'Deaktivovat' }).click();
            await confirmDialog(asAdmin);
            await expect(row.locator('[data-module-status]')).toHaveText('Neaktivní');
        } finally {
            await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'cs', url: BASE_URL }]);
            await deactivateModule(asAdmin, id).catch(() => undefined);
            fs.rmSync(moduleDir, { recursive: true, force: true });
        }
    });
});
