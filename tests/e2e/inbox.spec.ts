import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from './support/fixtures';
import { INBOX_ROOT } from './support/env';
import { fixture, uid } from './support/ui';
import type { Page } from '@playwright/test';

function drop(name: string, source = 'sample.pdf'): void {
    const target = path.join(INBOX_ROOT, name);
    fs.copyFileSync(fixture(source), target);
    const past = new Date(Date.now() - 120_000);
    fs.utimesSync(target, past, past);
}

async function scan(admin: Page): Promise<void> {
    await admin.goto('/inbox/import');
    await admin.locator('#inbox-scan').click();
    await expect(admin.locator('.success').filter({ hasText: /Sken byl spuštěn|Sken už běží/ })).toBeVisible();
}

async function openItem(page: Page, name: string): Promise<void> {
    await page.goto('/inbox');
    await page.getByRole('link', { name, exact: true }).click();
    await page.waitForURL(/\/inbox\/\d+$/);
}

test.describe('Příchozí položky', () => {
    test('INBX-01 admin naskenuje adresář, položku přiřadí a přiřazená uživatelka ji zatřídí do konceptu', async ({ asAdmin, asAlice }) => {
        const name = uid('faktura').replace(/\s/g, '-') + '.pdf';
        drop(name);
        await scan(asAdmin);
        expect(fs.existsSync(path.join(INBOX_ROOT, name))).toBe(false);

        await asAdmin.goto('/inbox');
        const label = asAdmin.locator('#inbox-table tbody tr').filter({ hasText: name }).locator('[data-source-label]');
        await expect(label).toHaveCount(1);
        await expect(label, 'an item from the folder has no label of a message (milestone 30)').toBeHidden();
        await openItem(asAdmin, name);
        await expect(asAdmin.locator('#inbox-status-badge')).toHaveText('Nová');
        for (const row of ['sender', 'forwarded', 'subject', 'date', 'mailbox']) {
            await expect(asAdmin.locator(`#inbox-mail-${row}`)).toHaveCount(1);
            await expect(asAdmin.locator(`#inbox-mail-${row}`), 'and its detail no rows of a message').toBeHidden();
        }
        await expect(asAdmin.locator('#inbox-details dt').filter({ hasText: /^(Odesílatel|Předmět|Schránka|Datum zprávy|Přeposlal)$/ }).filter({ visible: true })).toHaveCount(0);
        await expect(asAdmin.locator('#preview-pdf')).toBeVisible();
        await asAdmin.locator('#inbox-assign-user').selectOption({ label: 'Alice Nováková' });
        await asAdmin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(asAdmin.locator('#inbox-assignee')).toHaveText('Alice Nováková');

        await asAlice.goto('/dashboard');
        await expect(asAlice.locator('#nav-inbox .count')).toHaveText(/^\d+$/);
        await openItem(asAlice, name);
        await expect(asAlice.locator('#inbox-assign')).toBeHidden();
        await asAlice.locator('#document-type').selectOption({ label: 'Smlouva' });
        await asAlice.locator('#document-department').selectOption({ label: 'Finance' });
        await asAlice.locator('#document-name').fill('Smlouva ' + name);
        await asAlice.locator('#meta-contract_number').fill('S-INBX');
        await asAlice.getByRole('button', { name: 'Zatřídit', exact: true }).click();

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
        await expect(asAlice.locator('tbody tr').filter({ hasText: name })).toBeVisible();
    });

    test('INBX-02 cizí uživatel položku nevidí a import je jen pro admina', async ({ asAdmin, asBob }) => {
        const name = uid('cizi').replace(/\s/g, '-') + '.pdf';
        drop(name);
        await scan(asAdmin);
        await openItem(asAdmin, name);
        const itemUrl = asAdmin.url();

        await asBob.goto('/inbox');
        await expect(asBob.getByRole('link', { name, exact: true })).toHaveCount(0);
        await asBob.goto(itemUrl);
        await expect(asBob.locator('.error')).toHaveText('Příchozí položka neexistuje nebo k ní nemáte přístup.');
        await expect(asBob.locator('nav.sidebar').getByRole('link', { name: 'Import' })).toHaveCount(0);
        expect((await asBob.goto('/inbox/import'))?.status()).toBe(403);
    });

    test('INBX-03 soubor, který nejde převzít, je vidět v importu s chybou a HTML v názvu se nevykreslí', async ({ asAdmin }) => {
        const name = `<img src=x onerror="window.__xss=1">${uid('spatny').replace(/\s/g, '-')}.pdf`;
        drop(name, 'program.exe');
        await scan(asAdmin);

        const row = asAdmin.locator('#inbox-failed tbody tr').filter({ hasText: name });
        await expect(row).toContainText('unsupported_type');
        await expect(row).toContainText('archivu odmítnutých');
        await expect(row.locator('img')).toHaveCount(0);
        expect(await asAdmin.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined();
    });

    test('INBX-04 přiřazená uživatelka položku zatřídí a rovnou odešle ke schválení; bez workflow oddělení se nezatřídí nic', async ({ asAdmin, asAlice, asDave }) => {
        const name = uid('ke-schvaleni').replace(/\s/g, '-') + '.pdf';
        const withoutWorkflow = uid('Bez workflow');
        await asAdmin.goto('/departments');
        await asAdmin.getByRole('button', { name: 'Nové oddělení' }).click();
        await asAdmin.locator('#department-name').fill(withoutWorkflow);
        await asAdmin.getByRole('button', { name: 'Uložit' }).click();
        await expect(asAdmin.locator('tbody tr').filter({ hasText: withoutWorkflow })).toBeVisible();
        drop(name);
        await scan(asAdmin);
        await openItem(asAdmin, name);
        await expect(asAdmin.locator('#inbox-assign')).toContainText('Schvalovatele dokladu tím nevybíráte');
        await asAdmin.locator('#inbox-assign-user').selectOption({ label: 'Alice Nováková' });
        await asAdmin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(asAdmin.locator('#inbox-assignee')).toHaveText('Alice Nováková');

        await openItem(asAlice, name);
        await asAlice.locator('#document-type').selectOption({ label: 'Smlouva' });
        await asAlice.locator('#document-department').selectOption({ label: withoutWorkflow });
        await asAlice.locator('#document-name').fill('Smlouva ' + name);
        await asAlice.locator('#meta-contract_number').fill('S-SCHV');
        await asAlice.getByRole('button', { name: 'Zatřídit a odeslat ke schválení' }).click();
        await expect(asAlice.locator('#inbox-convert-workflow')).toHaveText('Oddělení dokladu nemá schvalovací workflow, doklad nelze odeslat ke schválení.');
        await expect(asAlice).toHaveURL(/\/inbox\/\d+$/);

        await asAlice.locator('#document-department').selectOption({ label: 'Finance' });
        await asAlice.getByRole('button', { name: 'Zatřídit a odeslat ke schválení' }).click();
        await expect(asAlice.locator('#inbox-submitted')).toContainText(/Doklad #\d+ je zatříděný a odeslaný ke schválení\./);
        await expect(asAlice).toHaveURL(/\/inbox$/);
        await expect(asAlice.getByRole('link', { name, exact: true })).toHaveCount(0);
        await asAlice.locator('#inbox-submitted').getByRole('link', { name: 'Otevřít doklad' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();

        await asDave.goto('/approvals');
        await expect(asDave.getByRole('link', { name: 'Smlouva ' + name })).toBeVisible();
    });
});
