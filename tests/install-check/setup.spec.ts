import { test, expect } from '@playwright/test';

const name = process.env.INSTALL_CHECK_NAME ?? '';
const email = process.env.INSTALL_CHECK_EMAIL ?? '';
const password = process.env.INSTALL_CHECK_PASSWORD ?? '';

test('IC-SETUP první nastavení v prohlížeči: volba češtiny, chyby u polí, založení správce, přihlášení a zavření stránky', async ({ page, browser }) => {
    expect(name && email && password, 'started by scripts/install-check.sh --browser').toBeTruthy();

    await page.goto('/');
    await page.waitForURL(/\/setup$/);
    await expect(page.locator('html'), 'A new installation starts in English.').toHaveAttribute('lang', 'en');
    await expect(page.locator('#setup-submit')).toHaveText('Finish setup');
    await page.getByRole('button', { name: 'Čeština' }).click();
    await expect(page.locator('html')).toHaveAttribute('lang', 'cs');

    await page.locator('#setup-name').fill(name);
    await page.locator('#setup-email').fill(email);
    await page.locator('#setup-password').fill('kratke');
    await page.locator('#setup-password-again').fill('jine');
    await page.getByRole('button', { name: 'Dokončit nastavení' }).click();
    await expect(page.locator('.field-error').filter({ hasText: 'heslo' })).toBeVisible();
    await expect(page).toHaveURL(/\/setup$/);

    await page.locator('#setup-password').fill(password);
    await page.locator('#setup-password-again').fill(password);
    await page.getByRole('button', { name: 'Dokončit nastavení' }).click();
    await page.waitForURL(/\/dashboard$/);
    await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
    await expect(page.locator('body')).toContainText(name);

    const visitor = await browser.newPage();
    await visitor.goto('/setup');
    await expect(visitor, 'The setup is closed for good.').toHaveURL(/\/login$/);
    await expect(visitor.locator('html'), 'The chosen language is the default language of the instance.').toHaveAttribute('lang', 'cs');
    await visitor.close();
});
