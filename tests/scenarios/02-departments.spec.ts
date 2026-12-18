import { test, expect } from '@playwright/test';
import { confirmDialog, createDepartment, login, row, uid } from './support';

test.describe('Střediska (oddělení)', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('SC-03 založení, duplicita, zrušení formuláře, přejmenování', async ({ page }) => {
        const name = uid('Středisko');
        await createDepartment(page, name);
        await expect(page.locator('#department-name')).toBeHidden();

        await page.getByRole('button', { name: 'Nové oddělení' }).click();
        await page.locator('#department-name').fill(name.toUpperCase());
        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(page.locator('.form-panel .field-error')).toHaveText(/už je použita/);
        await page.getByRole('button', { name: 'Zrušit' }).click();
        await expect(page.locator('#department-name')).toBeHidden();

        await row(page, name).getByRole('button', { name: 'Upravit' }).click();
        await expect(page.getByRole('heading', { name: 'Úprava oddělení' })).toBeVisible();
        await page.locator('#department-name').fill(`${name} přejmenované`);
        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(row(page, `${name} přejmenované`)).toBeVisible();
    });

    test('SC-04 deaktivace oddělení: zrušení potvrzení nic nezmění, po potvrzení se nenabízí u nového dokladu', async ({ page }) => {
        const name = uid('Rušené středisko');
        await createDepartment(page, name);

        await row(page, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(page, false);
        await expect(row(page, name)).toContainText('Aktivní');

        await row(page, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(page);
        await expect(row(page, name)).toContainText('Neaktivní');

        await page.goto('/documents/create');
        await expect(page.locator('#document-department option', { hasText: name })).toHaveCount(0);
    });
});
