import { test, expect, type Page } from '@playwright/test';
import { PEOPLE, ensureUsers, login, pageAs } from './support';

// Služby při startu (Nastavení): správce vidí, které služby dohled spouští a zda běží; běžný uživatel k nim
// přístup nemá. Scénář nic nevypíná — dev instance na těch službách sama běží.

test.describe.serial('Nastavení: služby při startu', () => {
    let admin: Page;
    let author: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
    });

    test.afterAll(async () => {
        for (const page of [admin, author]) await page.context().close();
    });

    test('SC-113 správce vidí služby při startu se stavem a zaškrtávátky, běžný uživatel se k nim nedostane', async () => {
        await admin.goto('/settings');
        const panel = admin.locator('#setting-services');
        await expect(panel.getByRole('heading', { name: 'Služby při startu' })).toBeVisible();
        await expect(admin.locator('#services-supervisor')).toContainText(/Dohled (běží|neběží)/);
        for (const key of ['queue', 'scheduler', 'web']) {
            const row = panel.locator(`.service-row[data-service="${key}"]`);
            await expect(row.locator(`#service-${key}`)).toBeVisible();
            await expect(row).toContainText(/běží|neběží|není nainstalovaná/);
        }
        await expect(panel.locator('.service-row[data-service="queue"]')).toContainText('Fronta úloh');

        const status = await author.evaluate(async () => (await fetch('/api/admin/services', { headers: { Accept: 'application/json' } })).status);
        expect(status).toBe(403);
    });
});
