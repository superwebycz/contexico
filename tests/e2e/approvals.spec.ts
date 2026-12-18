import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { USERS } from './support/env';
import { createContract, uid } from './support/ui';

const activeStep = (page: Page) => page.locator('.approval-step[data-status="active"]');

async function openDocument(page: Page, id: number): Promise<void> {
    await page.goto(`/documents/${id}`);
    await expect(page.locator('#approval-panel')).toBeVisible();
}

async function submitForApproval(page: Page, id: number): Promise<void> {
    await openDocument(page, id);
    await page.getByRole('button', { name: 'Odeslat ke schválení' }).click();
    await expect(page.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
}

async function decide(page: Page, id: number, action: 'Schválit' | 'Zamítnout', comment?: string): Promise<void> {
    await openDocument(page, id);
    if (comment !== undefined) {
        await activeStep(page).locator('textarea').fill(comment);
    }
    await activeStep(page).getByRole('button', { name: action }).click();
}

async function pendingCount(page: Page): Promise<number> {
    await page.goto('/dashboard');
    const card = page.locator('[data-card="approvals-pending"]');
    await expect(card).toHaveText(/^\d+$/);
    return Number(await card.innerText());
}

test.describe('Schvalování dokladů', () => {
    test('APR-01 admin sestaví workflow oddělení, uloží ho a po obnovení stránky je tam', async ({ asAdmin }) => {
        await asAdmin.goto('/departments');
        await asAdmin.locator('tbody tr').filter({ hasText: 'Obchod' }).getByRole('button', { name: 'Workflow' }).click();
        const panel = asAdmin.locator('#workflow-panel');
        await expect(panel.getByText('Změna workflow se týká jen dokladů odeslaných po uložení.')).toBeVisible();

        await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
        await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
        await panel.locator('input[type="text"]').nth(0).fill('Vedoucí obchodu');
        await panel.locator('.workflow-level').nth(0).getByLabel(USERS.dave.name).check();
        await panel.locator('input[type="text"]').nth(1).fill('Ředitel');
        await panel.locator('.workflow-level').nth(1).getByLabel(USERS.erin.name).check();
        await panel.locator('.workflow-level').nth(1).getByLabel(USERS.alice.name).check();
        await panel.getByRole('button', { name: 'Posunout výš' }).nth(1).click();
        await panel.getByRole('button', { name: 'Uložit' }).click();
        await expect(panel.getByText('Workflow bylo uloženo.')).toBeVisible();

        await asAdmin.reload();
        await asAdmin.locator('tbody tr').filter({ hasText: 'Obchod' }).getByRole('button', { name: 'Workflow' }).click();
        await expect(panel.locator('input[type="text"]').nth(0)).toHaveValue('Ředitel');
        await expect(panel.locator('input[type="text"]').nth(1)).toHaveValue('Vedoucí obchodu');
        await expect(panel.locator('.workflow-level').nth(0).getByLabel(USERS.alice.name)).toBeChecked();
        await expect(panel.locator('.workflow-level').nth(1).getByLabel(USERS.dave.name)).toBeChecked();
    });

    test('APR-02 editor workflow nepustí úroveň bez schvalovatele ani bez názvu', async ({ asAdmin }) => {
        await asAdmin.goto('/departments');
        await asAdmin.locator('tbody tr').filter({ hasText: 'Právní' }).getByRole('button', { name: 'Workflow' }).click();
        const panel = asAdmin.locator('#workflow-panel');
        await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
        await panel.getByRole('button', { name: 'Uložit' }).click();

        await expect(panel.locator('.field-error')).toContainText('název úrovně');
        await expect(panel.getByText('Workflow bylo uloženo.')).toBeHidden();
    });

    test('APR-03 celé schválení: odeslání, dvě úrovně, neměnný schválený doklad, přehled a dashboard', async ({ asAlice, asDave, asErin }) => {
        const name = uid('Schvalovaná smlouva');
        const id = await createContract(asAlice, name, 'Finance');
        const daveBefore = await pendingCount(asDave);
        const erinBefore = await pendingCount(asErin);

        await submitForApproval(asAlice, id);
        await expect(asAlice.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(asAlice.getByRole('button', { name: 'Odeslat ke schválení' })).toBeHidden();
        await expect(asAlice.locator('#upload-files')).toBeHidden();
        await expect(asAlice.locator('.approval-step')).toHaveCount(2);
        await expect(activeStep(asAlice)).toContainText('Vedoucí');

        expect(await pendingCount(asDave)).toBe(daveBefore + 1);
        expect(await pendingCount(asErin)).toBe(erinBefore);
        await asDave.goto('/approvals');
        await expect(asDave.getByRole('link', { name })).toBeVisible();

        await decide(asDave, id, 'Schválit', 'V pořádku');
        await expect(asDave.locator('.approval-step').first()).toContainText('V pořádku');
        expect(await pendingCount(asDave)).toBe(daveBefore);
        expect(await pendingCount(asErin)).toBe(erinBefore + 1);

        await decide(asErin, id, 'Schválit');
        await expect(asErin.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();

        await openDocument(asAlice, id);
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        await expect(asAlice.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(asAlice.locator('#upload-files')).toBeHidden();
        await expect(asAlice.getByText('V tomto stavu nelze doklad upravovat ani měnit jeho přílohy.')).toBeVisible();
        expect((await asAlice.goto(`/documents/${id}/edit`))?.status()).toBe(200);
        await expect(asAlice.getByRole('button', { name: 'Uložit' })).toBeVisible();
        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await expect(asAlice.locator('.error').first()).toContainText('Doklad v tomto stavu už nelze měnit.');
    });

    test('APR-04 zamítnutí vyžaduje komentář, autor doklad upraví a pošle znovu, historie kol zůstane', async ({ asAlice, asDave }) => {
        const id = await createContract(asAlice, uid('Zamítnutá smlouva'), 'Finance');
        await submitForApproval(asAlice, id);

        await decide(asDave, id, 'Zamítnout');
        await expect(asDave.locator('#approval-panel .field-error')).toContainText('komentář');
        await activeStep(asDave).locator('textarea').fill('abc');
        await activeStep(asDave).getByRole('button', { name: 'Zamítnout' }).click();
        await expect(asDave.locator('#approval-panel .field-error')).toContainText('alespoň 5 znaků');

        await activeStep(asDave).locator('textarea').fill('<b>Chybí</b> příloha');
        await activeStep(asDave).getByRole('button', { name: 'Zamítnout' }).click();
        await expect(asDave.locator('.details dd').filter({ hasText: 'Zamítnuto' })).toBeVisible();
        await expect(asDave.locator('.approval-comment:visible')).toHaveText('<b>Chybí</b> příloha');
        await expect(asDave.locator('.approval-step[data-status="cancelled"]')).toHaveCount(1);

        await openDocument(asAlice, id);
        await expect(asAlice.getByRole('link', { name: 'Upravit' })).toBeVisible();
        await asAlice.getByRole('link', { name: 'Upravit' }).click();
        await asAlice.locator('#document-name').fill(uid('Opravená smlouva'));
        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);

        await asAlice.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
        await expect(asAlice.locator('.approval-round')).toHaveCount(2);
        await expect(asAlice.locator('.approval-round').first()).toContainText('Kolo 2');
        await expect(asAlice.getByText('Historie předchozích kol')).toBeVisible();
        await expect(asAlice.locator('.approval-round').nth(1)).toContainText('Zamítnuto');
        await expect(asAlice.locator('.approval-round').first().locator('.approval-step[data-status="active"]')).toHaveCount(1);
    });

    test('APR-05 odeslání oddělení bez workflow ukáže chybu a doklad zůstane konceptem', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Bez workflow'), 'Právní');
        await openDocument(asAlice, id);
        await asAlice.getByRole('button', { name: 'Odeslat ke schválení' }).click();

        await expect(asAlice.locator('#approval-panel .field-error')).toContainText('nemá schvalovací workflow');
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
    });

    test('APR-06 schvalovatel ani cizí uživatel doklad neupraví; cizí ho před odesláním nevidí', async ({ asAlice, asDave, asErin }) => {
        const id = await createContract(asAlice, uid('Soukromá smlouva'), 'Finance');

        await asDave.goto(`/documents/${id}`);
        await expect(asDave.getByText('Doklad nebyl nalezen.')).toBeVisible();

        await submitForApproval(asAlice, id);
        await openDocument(asDave, id);
        await expect(asDave.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(asDave.locator('#upload-files')).toBeHidden();
        await expect(activeStep(asDave).getByRole('button', { name: 'Schválit' })).toBeVisible();

        await asErin.goto(`/documents/${id}`);
        await expect(asErin.locator('.approval-step')).toHaveCount(2);
        await expect(asErin.getByRole('button', { name: 'Schválit' })).toBeHidden();
    });

    test('APR-07 admin bez uvedení mezi schvalovateli nerozhoduje, ale doplní schvalovatele', async ({ asAlice, asAdmin }) => {
        const id = await createContract(asAlice, uid('Doplnění schvalovatele'), 'Finance');
        await submitForApproval(asAlice, id);

        await openDocument(asAdmin, id);
        await expect(asAdmin.getByRole('button', { name: 'Schválit' })).toBeHidden();
        await activeStep(asAdmin).locator('select').selectOption({ label: USERS.frank.name });
        await activeStep(asAdmin).getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await expect(activeStep(asAdmin).locator('.approval-approvers')).toContainText(USERS.frank.name);
    });

    test('APR-08 doplněný schvalovatel může rozhodnout; autora doplnit nejde', async ({ asAlice, asAdmin, asFrank }) => {
        const id = await createContract(asAlice, uid('Zástup'), 'Finance');
        await submitForApproval(asAlice, id);

        await openDocument(asAdmin, id);
        await activeStep(asAdmin).locator('select').selectOption({ label: USERS.alice.name });
        await activeStep(asAdmin).getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await expect(asAdmin.locator('#approval-panel .field-error')).toContainText('Autor ani odesílatel');

        await activeStep(asAdmin).locator('select').selectOption({ label: USERS.frank.name });
        await activeStep(asAdmin).getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await decide(asFrank, id, 'Schválit');
        await expect(asFrank.locator('.approval-step[data-status="approved"]')).toHaveCount(1);
        await expect(asFrank.locator('.approval-step[data-status="active"]')).toHaveCount(1);
    });

    test('APR-09 filtr seznamu podle nových stavů a štítek stavu', async ({ asAlice }) => {
        const name = uid('Filtr stavu');
        const id = await createContract(asAlice, name, 'Finance');
        await submitForApproval(asAlice, id);

        await asAlice.goto('/documents');
        await asAlice.locator('#filter-status').selectOption({ label: 'Ve schvalování' });
        await asAlice.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asAlice.locator('tbody tr').filter({ hasText: name }).locator('.status-chip')).toHaveText('Ve schvalování');
        await asAlice.locator('#filter-status').selectOption({ label: 'Koncept' });
        await asAlice.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asAlice.locator('tbody tr').filter({ hasText: name })).toHaveCount(0);
    });

    test('APR-10 schvalovatel vidí doklad v seznamu dokladů po odeslání', async ({ asAlice, asDave }) => {
        const name = uid('Viditelný schvalovateli');
        const id = await createContract(asAlice, name, 'Finance');
        await submitForApproval(asAlice, id);

        await asDave.goto('/documents');
        await expect(asDave.getByRole('link', { name })).toBeVisible();
    });
});
