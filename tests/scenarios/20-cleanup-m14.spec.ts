import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFile, execFileSync } from 'node:child_process';
import net, { type AddressInfo } from 'node:net';
import { promisify } from 'node:util';
import {
    ROOT, SCENARIO_PASSWORD, activateModule, code, confirmDialog, createDepartment, createDocument, createType, ensureUser, guardScenarioModules, login, moduleId, moduleRow, pageAs, putModule,
    refreshModules, result, row, scenarioEmail, searchFor, uid, type ScenarioUser,
} from './support';

// Úklid po milníku 14 (SC-105, SC-106): výchozí viditelnost „Vidí všechny doklady povolených typů“ v prohlížeči
// a zdraví modulů ve Stavu systému. Vlastní osoby, vlastní trvalá role se zapnutým oprávněním (systémové role
// Správce a Uživatel se nemění) a vlastní modul s kódem běhu.

const ALLOWED_ROLE = 'Scénáře – všechny doklady povolených typů';

async function freePort(): Promise<number> {
    const server = net.createServer();
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address() as AddressInfo;
    await new Promise((resolve) => server.close(resolve));
    return port;
}

async function api(page: Page, method: string, uri: string, body?: unknown): Promise<{ status: number; data: { message?: string } }> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ status: number; data: unknown }> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<{ status: number; data: { message?: string } }>;
}

test.describe.serial('Úklid po milníku 14', () => {
    let admin: Page;
    let baseURL: string;
    let browserRef: Browser;
    const pages: Page[] = [];

    const department = uid('Oddělení viditelnosti');
    const invoiceType = uid('Faktura viditelnosti');
    const contractType = uid('Smlouva viditelnosti');
    const group = uid('Faktury viditelnosti');
    const viewer: ScenarioUser = { name: uid('Vidí povolené'), email: scenarioEmail('vidi') };
    const ownOnly: ScenarioUser = { name: uid('Jen vlastní'), email: scenarioEmail('vlastni') };
    const foreignInvoice = uid('Faktura ostružiník');
    const foreignContract = uid('Smlouva kapradina');
    let invoiceId = 0;
    let contractId = 0;

    async function as(user: ScenarioUser): Promise<Page> {
        const page = await pageAs(browserRef, baseURL, user);
        pages.push(page);
        return page;
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        browserRef = browser;
        ensureUser(ownOnly);
        execFileSync('php', ['artisan', 'tinker', '--execute', `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(ALLOWED_ROLE)})], ['name' => ${JSON.stringify(ALLOWED_ROLE)}, 'description' => 'Testovací role scénářů (nemazat ručně)', 'all_types' => false, 'sees_all_documents' => true, 'can_process_inbox' => false]); $role->forceFill(['all_types' => false, 'sees_all_documents' => true])->save(); App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(viewer.email)}], ['name' => ${JSON.stringify(viewer.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, invoiceType, code('faktura'), [{ name: 'Číslo', key: 'number', type: 'Text', required: true }]);
        await createType(admin, contractType, code('smlouva'), [{ name: 'Číslo', key: 'number', type: 'Text', required: true }]);
    });

    test.afterAll(async () => {
        for (const page of [admin, ...pages]) {
            await page.context().close();
        }
    });

    test('SC-105 role „Vidí všechny doklady povolených typů“: cizí doklad povoleného typu je v seznamu, skupině i hledání, ale nejde upravit ani odeslat; nepovolený typ ani vypnutá role ho nevidí', async () => {
        await admin.goto('/document-types?tab=groups');
        await admin.locator('#group-name').fill(group);
        await admin.getByRole('button', { name: 'Přidat skupinu' }).click();
        await expect(admin.locator('#groups-table tbody tr').filter({ hasText: group })).toBeVisible();
        await admin.goto('/document-types');
        await admin.locator('#types-panel tbody tr').filter({ hasText: invoiceType }).getByRole('link', { name: 'Upravit' }).click();
        await expect(admin.locator('#type-name')).toHaveValue(invoiceType);
        await admin.locator('#type-group').selectOption({ label: group });
        await admin.getByRole('button', { name: 'Uložit', exact: true }).click();
        await admin.waitForURL(/\/document-types$/);

        await admin.goto('/roles');
        const roleRow = row(admin, ALLOWED_ROLE);
        await roleRow.getByRole('button', { name: 'Upravit' }).click();
        await admin.locator('#role-selected-types').check();
        await admin.locator('#role-types .role-type-group').filter({ hasText: group }).getByRole('button', { name: 'Vybrat celou skupinu' }).click();
        await expect(admin.locator('#role-sees-all')).toBeChecked();
        await admin.locator('#role-editor').getByRole('button', { name: 'Uložit' }).click();
        await expect(admin.locator('.success')).toHaveText('Role byla uložena.');
        await expect(roleRow).toContainText(invoiceType);
        await expect(roleRow).not.toContainText('jen vlastní a ke schválení');

        invoiceId = await createDocument(admin, invoiceType, department, foreignInvoice, { number: 'F-105' });
        contractId = await createDocument(admin, contractType, department, foreignContract, { number: 'S-105' });

        const user = await as(viewer);
        await user.goto('/dashboard');
        await user.locator('nav.sidebar a.sub', { hasText: group }).click();
        await expect(user.locator('#documents-title')).toHaveText(group);
        await expect(user.locator('tbody tr').filter({ hasText: foreignInvoice })).toBeVisible();
        await user.goto('/documents');
        await expect(user.locator('tbody tr').filter({ hasText: foreignInvoice })).toBeVisible();
        await expect(user.locator('tbody tr').filter({ hasText: foreignContract })).toHaveCount(0);
        await searchFor(user, 'ostružiník');
        await expect(result(user, foreignInvoice)).toBeVisible();
        await searchFor(user, 'kapradina');
        await expect(result(user, foreignContract)).toHaveCount(0);

        await user.goto(`/documents/${invoiceId}`);
        await expect(user.getByRole('heading', { name: foreignInvoice })).toBeVisible();
        await expect(user.getByRole('link', { name: 'Upravit', exact: true })).toBeHidden();
        await expect(user.getByRole('button', { name: 'Odeslat ke schválení' })).toHaveCount(0);
        const edit = await api(user, 'PUT', `/documents/${invoiceId}`, { name: 'Přepsáno', metadata: { number: 'X' } });
        const submit = await api(user, 'POST', `/documents/${invoiceId}/submit`);
        expect([edit.status, submit.status]).toEqual([403, 403]);
        expect(submit.data.message).toBe(edit.data.message);
        expect((await api(user, 'GET', `/documents/${contractId}`)).status).toBe(404);
        await user.goto(`/documents/${contractId}`);
        await expect(user.locator('.error')).toHaveText('Doklad nebyl nalezen.');

        const own = await as(ownOnly);
        await Promise.all([own.waitForResponse((r) => r.url().includes('/api/documents?') && r.request().method() === 'GET'), own.goto('/documents')]);
        await expect(own.locator('tbody tr').filter({ hasText: foreignInvoice })).toHaveCount(0);
        await searchFor(own, 'ostružiník');
        await expect(own.locator('.search-empty')).toBeVisible();
        await expect(result(own, foreignInvoice)).toHaveCount(0);
        await own.goto(`/documents/${invoiceId}`);
        await expect(own.locator('.error')).toHaveText('Doklad nebyl nalezen.');
        await admin.goto(`/documents/${invoiceId}`);
        await expect(admin.getByRole('heading', { name: foreignInvoice })).toBeVisible();
    });

    test('SC-106 modul s nedosažitelnou adresou ukáže po události ve Stavu systému varování s radou a na kartě modulu; po deaktivaci ze Stavu systému zmizí', async () => {
        test.setTimeout(180_000);
        await guardScenarioModules(admin);
        const id = moduleId('nedosazitelny');
        putModule(id, { name: `Nedosažitelný ${id}`, scopes: ['documents:read'], events: ['document.created'], webhook_url: `http://127.0.0.1:${await freePort()}/webhook` });
        await refreshModules(admin);
        await activateModule(admin, id);

        await admin.goto('/system');
        const status = admin.locator(`#system-modules tr[data-module="${id}"]`);
        await expect(status).toContainText('Zatím nic nedoručeno.');
        await expect(status.locator('.badge')).toHaveText('v pořádku');

        await createDocument(admin, invoiceType, department, uid('Faktura pro modul'), { number: 'F-106' });
        for (let attempt = 0; attempt < 20; attempt++) {
            await promisify(execFile)('php', ['artisan', 'contexico:webhooks-dispatch'], { cwd: ROOT, timeout: 60_000 });
            await admin.goto('/system');
            if ((await status.getAttribute('data-check-status')) === 'warning') break;
            await new Promise((resolve) => setTimeout(resolve, 1_000));
        }
        await expect(status).toHaveAttribute('data-check-status', 'warning');
        await expect(status.locator('.badge')).toHaveText('varování');
        await expect(status).toContainText('Doručení události za poslední hodinu selhalo.');
        await expect(status.locator('[data-module-advice]')).toHaveText('Modul neodpovídá — běží jeho služba (např. serve) na 127.0.0.1?');
        await expect(status).not.toContainText('/webhook');

        await admin.goto('/modules');
        await expect(moduleRow(admin, id).locator('[data-module-health]')).toContainText('varování');

        await moduleRow(admin, id).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Neaktivní');
        await expect(moduleRow(admin, id).locator('[data-module-health]')).toBeHidden();
        await admin.goto('/system');
        await expect(admin.locator('#system-overview')).toBeVisible();
        await expect(status).toHaveCount(0);
    });
});
