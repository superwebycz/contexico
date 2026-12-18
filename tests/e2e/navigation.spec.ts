import { test, expect } from './support/fixtures';
import { createContract, documentsTotal, readTotal, uid } from './support/ui';

test.describe('Navigace a role', () => {
    test('NAV-01 běžný uživatel vidí Dashboard, Dokumenty a Ke schválení, ne administraci ani Moduly', async ({ asAlice }) => {
        await asAlice.goto('/dashboard');
        const nav = asAlice.locator('nav.sidebar');

        for (const item of ['Dashboard', 'Dokumenty', 'Ke schválení']) {
            await expect(nav.getByRole('link', { name: item })).toBeVisible();
        }
        for (const heading of ['Katalog', 'Lidé', 'Systém']) {
            await expect(nav.locator('.nav-heading', { hasText: heading })).toHaveCount(0);
        }
        await expect(nav.getByRole('link', { name: 'Typy dokumentů' })).toHaveCount(0);
        await expect(nav.getByRole('link', { name: 'Moduly' })).toHaveCount(0);
    });

    test('NAV-02 admin vidí i skupiny administrace (Katalog, Lidé, Systém) a jejich odkazy fungují', async ({ asAdmin }) => {
        await asAdmin.goto('/dashboard');
        const nav = asAdmin.locator('nav.sidebar');

        for (const heading of ['Katalog', 'Lidé', 'Systém']) {
            await expect(nav.locator('.nav-heading', { hasText: heading })).toBeVisible();
        }
        await nav.getByRole('link', { name: 'Typy dokumentů' }).click();
        await expect(asAdmin.getByRole('heading', { name: 'Typy dokumentů' })).toBeVisible();
        await nav.getByRole('link', { name: 'Oddělení' }).click();
        await expect(asAdmin.getByRole('heading', { name: 'Oddělení' })).toBeVisible();
    });

    test('NAV-03 položka Moduly v administraci vede na správu modulů a nehlásí Připravujeme', async ({ asAdmin }) => {
        await asAdmin.goto('/dashboard');

        await asAdmin.locator('nav.sidebar').getByRole('link', { name: 'Moduly' }).click();
        await expect(asAdmin).toHaveURL(/\/modules$/);
        await expect(asAdmin.getByRole('heading', { name: 'Moduly' })).toBeVisible();
        await expect(asAdmin.locator('nav.sidebar a.active')).toHaveText(/Moduly/);
        await expect(asAdmin.getByText('Připravujeme')).toHaveCount(0);
    });

    test('NAV-07 odkaz Ke schválení vede na přehled schvalování a je zvýrazněný', async ({ asAlice }) => {
        await asAlice.goto('/dashboard');
        await asAlice.locator('nav.sidebar').getByRole('link', { name: 'Ke schválení' }).click();

        await expect(asAlice).toHaveURL(/\/approvals$/);
        await expect(asAlice.locator('nav.sidebar a.active')).toHaveText(/Ke schválení/);
        await expect(asAlice.getByText('Nic nečeká na vaše schválení.')).toBeVisible();
    });

    test('NAV-04 odkaz Dokumenty vede na seznam a je zvýrazněný', async ({ asAlice }) => {
        await asAlice.goto('/dashboard');
        await asAlice.locator('nav.sidebar').getByRole('link', { name: 'Dokumenty' }).click();

        await expect(asAlice).toHaveURL(/\/documents$/);
        await expect(asAlice.locator('nav.sidebar a.active')).toHaveText(/Dokumenty/);
    });

    for (const uri of ['/document-types', '/document-types/create', '/document-types/1/edit', '/departments']) {
        test(`NAV-05 běžný uživatel na admin stránce ${uri} dostane 403 bez obsahu`, async ({ asAlice }) => {
            const response = await asAlice.goto(uri);

            expect(response?.status()).toBe(403);
            await expect(asAlice.locator('.topbar')).toHaveCount(0);
        });
    }

    test('NAV-06 neexistující stránka vrací 404', async ({ asAlice }) => {
        for (const uri of ['/documents/abc', '/documents/1/delete']) {
            expect((await asAlice.goto(uri))?.status(), uri).toBe(404);
        }
        expect((await asAlice.goto('/settings'))?.status(), '/settings is admin only since 0.7.2').toBe(403);
        for (const uri of ['/audit', '/users']) {
            expect((await asAlice.goto(uri))?.status(), `${uri} is admin only since 0.8.0`).toBe(403);
        }
        expect((await asAlice.goto('/modules'))?.status(), '/modules is admin only since 0.9.0').toBe(403);
    });
});

test.describe('Dashboard', () => {
    test('DASH-01 karta Dokumenty celkem ukazuje počet vlastních dokladů', async ({ asCarol }) => {
        await asCarol.goto('/dashboard');

        await expect(documentsTotal(asCarol)).toHaveText('30');
    });

    test('DASH-02 admin vidí počet všech dokladů', async ({ asAdmin, asCarol }) => {
        const carol = await readTotal(asCarol);
        const admin = await readTotal(asAdmin);

        expect(admin).toBeGreaterThan(carol);
    });

    test('DASH-03 po založení dokladu se počet zvýší o jedna', async ({ asAlice }) => {
        const before = await readTotal(asAlice);
        await createContract(asAlice, uid('Dashboard'));

        expect(await readTotal(asAlice)).toBe(before + 1);
    });

    test('DASH-04 karty jsou skutečné a vedou na seznamy; žádná ukázková data (M17)', async ({ asAlice }) => {
        await asAlice.goto('/dashboard');

        await expect(asAlice.locator('.card .label', { hasText: 'Čeká na schválení' })).toBeVisible();
        await expect(asAlice.getByText('ukázka')).toHaveCount(0);
        await expect(asAlice.locator('.card[data-placeholder]')).toHaveCount(0);
        const week = asAlice.locator('[data-card="documents-week"]');
        await expect(week).toHaveText(/^\d[\d\s]*$/);
        const since = new Date(Date.now() - 7 * 86400000).toISOString();
        const expected = await asAlice.evaluate(async (from) => (await (await fetch('/api/documents?per_page=1&created_after=' + encodeURIComponent(from), { headers: { Accept: 'application/json' } })).json()).meta.total as number, since);
        await expect(week).toHaveText(String(expected));
        await expect(asAlice.locator('a.card', { has: week })).toHaveAttribute('href', /\/documents$/);
    });
});
