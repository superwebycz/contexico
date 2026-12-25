import { test, expect } from './support/fixtures';

test('SMOKE login page renders', async ({ page }) => {
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Přihlásit' })).toBeVisible();
});

test('SMOKE stored session opens dashboard', async ({ asAlice }) => {
    await asAlice.goto('/dashboard');
    await expect(asAlice.locator('.user-name')).toHaveText('Alice Nováková');
});
