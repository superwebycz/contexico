import { test, expect } from '@playwright/test';
import { EMAIL, login } from './support';

test.describe('Přihlášení', () => {
    test('SC-01 špatné heslo nepustí dál, správné přihlásí a odhlášení vrátí na login', async ({ page }) => {
        await page.goto('/login');
        await page.locator('#email').fill(EMAIL);
        await page.locator('#password').fill('špatné-heslo-123');
        await page.getByRole('button', { name: 'Přihlásit' }).click();
        await expect(page.getByText('Nesprávný e-mail nebo heslo.')).toBeVisible();
        await expect(page).toHaveURL(/\/login$/);

        await login(page);
        await expect(page.getByRole('heading', { name: 'Přehled' })).toBeVisible();

        await page.getByRole('link', { name: 'Odhlásit' }).click();
        await page.waitForURL(/\/login$/);
        await page.goto('/documents');
        await expect(page).toHaveURL(/\/login$/);
    });

    test('SC-02 nepřihlášený je z chráněných stránek přesměrován na přihlášení', async ({ page }) => {
        for (const url of ['/dashboard', '/documents', '/documents/create', '/document-types', '/departments']) {
            await page.goto(url);
            await expect(page).toHaveURL(/\/login$/);
        }
    });
});
