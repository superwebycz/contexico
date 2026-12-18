import { test, expect } from './support/fixtures';
import { USERS } from './support/env';
import { login } from './support/ui';

const PROTECTED = ['/dashboard', '/documents', '/documents/create', '/documents/1', '/documents/1/edit', '/document-types', '/document-types/create', '/departments'];

test.describe('Přihlášení a odhlášení', () => {
    test('AUTH-01 přihlašovací stránka nabízí e-mail, heslo a tlačítko', async ({ page }) => {
        await page.goto('/login');

        await expect(page.getByLabel('E-mail')).toBeVisible();
        await expect(page.getByLabel('Heslo')).toHaveAttribute('type', 'password');
        await expect(page.getByRole('button', { name: 'Přihlásit' })).toBeEnabled();
        await expect(page.getByLabel('E-mail')).toBeFocused();
    });

    test('AUTH-02 špatné heslo zobrazí chybu a uživatel zůstane na přihlášení', async ({ page }) => {
        await login(page, USERS.alice.email, 'spatne-heslo');

        await expect(page.locator('.error')).toHaveText('Nesprávný e-mail nebo heslo.');
        await expect(page).toHaveURL(/\/login$/);
    });

    test('AUTH-03 neexistující e-mail dostane stejnou chybu jako špatné heslo', async ({ page }) => {
        await login(page, 'nikdo@e2e.test', 'cokoli');

        await expect(page.locator('.error')).toHaveText('Nesprávný e-mail nebo heslo.');
    });

    test('AUTH-04 prázdný nebo neplatný formulář prohlížeč neodešle', async ({ page }) => {
        let requests = 0;
        page.on('request', (request) => { if (request.url().endsWith('/api/login')) requests += 1; });
        await page.goto('/login');

        await page.getByRole('button', { name: 'Přihlásit' }).click();
        await page.getByLabel('E-mail').fill('neni-email');
        await page.getByLabel('Heslo').fill('x');
        await page.getByRole('button', { name: 'Přihlásit' }).click();

        expect(requests).toBe(0);
        await expect(page).toHaveURL(/\/login$/);
    });

    test('AUTH-05 správné údaje přihlásí uživatele na dashboard s jeho jménem', async ({ page }) => {
        await login(page, USERS.alice.email);

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.locator('.topbar')).toContainText(USERS.alice.name);
    });

    test('AUTH-06 e-mail s velkými písmeny a mezerami přihlásí tentýž účet', async ({ page }) => {
        await login(page, `  ${USERS.alice.email.toUpperCase()}  `);

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.locator('.topbar')).toContainText(USERS.alice.name);
    });

    test('AUTH-07 přihlášený uživatel je z /login přesměrován na dashboard', async ({ asAlice }) => {
        await asAlice.goto('/login');

        await expect(asAlice).toHaveURL(/\/dashboard$/);
    });

    test('AUTH-08 odhlášení vrátí na přihlášení a chráněné stránky jsou znovu zamčené', async ({ page }) => {
        await login(page, USERS.bob.email);
        await expect(page).toHaveURL(/\/dashboard$/);

        await page.getByRole('link', { name: 'Odhlásit' }).click();
        await expect(page).toHaveURL(/\/login$/);

        await page.goto('/documents');
        await expect(page).toHaveURL(/\/login$/);
        await page.goBack();
        await page.goBack();
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByText(USERS.bob.name)).toHaveCount(0);
    });

    for (const uri of PROTECTED) {
        test(`AUTH-09 nepřihlášený uživatel na ${uri} skončí na přihlášení bez obsahu`, async ({ page }) => {
            await page.goto(uri);

            await expect(page).toHaveURL(/\/login$/);
            await expect(page.locator('.topbar')).toHaveCount(0);
        });
    }

    test('AUTH-10 relace je v httpOnly cookie a v úložišti prohlížeče není žádný token', async ({ page }) => {
        await login(page, USERS.alice.email);
        await expect(page).toHaveURL(/\/dashboard$/);

        const session = (await page.context().cookies()).find((cookie) => cookie.name.endsWith('-session'));
        expect(session?.httpOnly).toBe(true);
        expect(await page.evaluate(() => JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage }))).toBe('{}{}');
    });
});
