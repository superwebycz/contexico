import { test, expect } from '@playwright/test';
import { code, createDepartment, createDocument, createType, documentsTotal, login, uid } from './support';

test.describe('Navigace a přehled', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('SC-18 menu vede na správné stránky, položka Moduly vede na správu modulů', async ({ page }) => {
        const nav = page.locator('.sidebar');
        await nav.getByRole('link', { name: 'Dokumenty' }).click();
        await expect(page).toHaveURL(/\/documents$/);
        await nav.getByRole('link', { name: 'Typy dokumentů' }).click();
        await expect(page).toHaveURL(/\/document-types$/);
        await nav.getByRole('link', { name: 'Oddělení' }).click();
        await expect(page).toHaveURL(/\/departments$/);
        await nav.getByRole('link', { name: 'Dashboard' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);

        await nav.getByRole('link', { name: 'Ke schválení' }).click();
        await expect(page).toHaveURL(/\/approvals$/);
        await expect(page.getByRole('heading', { name: 'Ke schválení' })).toBeVisible();
        await nav.getByRole('link', { name: /Moduly/ }).click();
        await expect(page).toHaveURL(/\/modules$/);
        await expect(page.getByRole('heading', { name: 'Moduly' })).toBeVisible();
        await expect(page.getByText('Připravujeme')).toHaveCount(0);
    });

    test('SC-19 počítadlo dokladů na přehledu roste po založení dokladu', async ({ page }) => {
        const department = uid('Středisko přehledu');
        const typeName = uid('Typ přehledu');
        await createDepartment(page, department);
        await createType(page, typeName, code('prehled'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);

        const before = await documentsTotal(page);
        await createDocument(page, typeName, department, uid('Doklad přehledu'), {});
        expect(await documentsTotal(page)).toBe(before + 1);
    });
});
