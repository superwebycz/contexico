import { test, expect, type Page } from '@playwright/test';
import { execFile, spawn, type ChildProcess } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import net, { type AddressInfo } from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {
    PEOPLE, ROOT, activateModule, confirmDialog, dropIntoInbox, ensureUsers, guardScenarioInbox, guardScenarioModules, login, moduleId, moduleRow, openInboxItem, pageAs, processQueue, putModule,
    refreshModules, scanInbox,
} from './support';

// Milník 13 (SC-96 až SC-98): komu a kam jde klíč, potvrzení adresy, pole zamčená z .env modulu a spotřeba
// tokenů hlášená modulem. Skutečný AI modul (serve + worker) s poskytovatelem fake.

const MODULE = path.join(ROOT, 'modules/ai-suggest');
const KEY = 'sk-ant-scenar-cil-klice-0123456789';
const ADMIN_ONLY_VALUE = '7777';

async function freePort(): Promise<number> {
    const server = net.createServer();
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address() as AddressInfo;
    await new Promise((resolve) => server.close(resolve));
    return port;
}

async function waitForPort(port: number): Promise<void> {
    for (let i = 0; i < 50; i++) {
        const open = await new Promise<boolean>((resolve) => {
            const socket = net.connect(port, '127.0.0.1', () => { socket.end(); resolve(true); });
            socket.on('error', () => resolve(false));
        });
        if (open) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(`Nothing listens on port ${port}.`);
}

async function dispatchWebhooks(): Promise<void> {
    await promisify(execFile)('php', ['artisan', 'contexico:webhooks-dispatch'], { cwd: ROOT, timeout: 60_000 });
}

async function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<{ ok: boolean; status: number; data: T }> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<{ ok: boolean; status: number; data: T }>;
}

test.describe.serial('Klíče a spotřeba modulů', () => {
    let admin: Page;
    let baseURL: string;
    let data = '';
    let port = 0;
    const processes: ChildProcess[] = [];
    const id = moduleId('cil');
    const quiet = moduleId('tichy');
    const moduleName = `AI cíl ${id}`;
    const marker = moduleId('soubor');

    async function openSettings(): Promise<void> {
        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Nastavení' }).click();
        await expect(admin.locator('#module-settings')).toBeVisible();
        await expect(admin.locator('#module-connectors .connector[data-group="anthropic"] [data-connection-status]')).not.toHaveText('Ověřuji…', { timeout: 20_000 });
    }

    test.beforeAll(async ({ browser }, info) => {
        test.setTimeout(240_000);
        baseURL = String(info.project.use.baseURL);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-keys-scenario-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await guardScenarioModules(admin);

        port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${port}/webhook` });
        putModule(quiet, { name: `Tichý ${quiet}`, scopes: ['usage:write'] });
        await refreshModules(admin);
    });

    test.afterAll(async () => {
        await Promise.all(processes.map((child) => new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) { resolve(null); return; }
            child.once('exit', resolve);
            child.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        })));
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
    });

    test('SC-96 karta konektoru ukáže modul, verzi a hostitele; první uložení klíče vyžaduje potvrzení a audit je bez hodnoty klíče', async () => {
        test.setTimeout(240_000);
        await moduleRow(admin, id).getByRole('button', { name: 'Aktivovat' }).click();
        await expect(admin.locator('#module-activate-origin')).toContainText('Autor (uvádí modul): Contexico');
        await expect(admin.locator('#module-origin-unverified')).toHaveText('Původ modulu nelze ověřit.');
        await admin.locator('#module-activate-dialog').getByRole('button', { name: 'Zrušit' }).click();
        const { token, secret } = await activateModule(admin, id);
        await activateModule(admin, quiet);

        const stored = await api(admin, 'PUT', `/admin/modules/${id}/settings`, { values: { max_input_chars: ADMIN_ONLY_VALUE }, only: ['max_input_chars'] });
        expect(stored.ok).toBe(true);
        const env = { PATH: String(process.env.PATH), AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(data, 'missing.json'), AI_MAX_INPUT_CHARS: '5000', AI_DATA_DIR: data,
            CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        for (const args of [['serve', '--port', String(port)], ['worker', '--sleep', '1', '--refresh', '5']]) {
            processes.push(spawn('php', ['bin/ai-suggest', ...args], { cwd: MODULE, env, stdio: 'ignore' }));
        }
        await waitForPort(port);

        await openSettings();
        const anthropic = admin.locator('#module-connectors .connector[data-group="anthropic"]');
        await expect(anthropic.locator('.connector-target')).toHaveText(`Klíč uloží Contexico šifrovaně a poskytne ho modulu ${moduleName} (1.0.0-dev), běžícímu na 127.0.0.1:${port}.`);
        await expect(admin.locator('#module-secret-remote')).toBeHidden();

        await anthropic.locator('#setting-anthropic_api_key').fill(KEY);
        await anthropic.getByRole('button', { name: 'Uložit změny' }).click();
        await expect(admin.locator('#module-secret-target .field-error')).toHaveText(`Potvrďte, že klíč poskytovatele dostane modul ${moduleName} na adrese 127.0.0.1:${port}.`);
        await admin.locator('#module-secret-ack').check();
        await anthropic.getByRole('button', { name: 'Uložit změny' }).click();
        await expect(admin.locator('#modules-message')).toContainText('Nastavení je uložené.');
        await expect(anthropic.locator('[data-saved]')).toContainText('Uloženo');
        await expect(admin.locator('#module-secret-ack')).toBeHidden();
        await expect(anthropic.locator('#setting-anthropic_api_key')).toHaveAttribute('placeholder', /•+/);

        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('module.secret_acknowledged');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const row = admin.locator('#audit-table tbody tr[data-event="module.secret_acknowledged"]').first();
        await expect(row).toBeVisible();
        await expect(row).toContainText(`potvrzení, kam se odešle klíč modulu ${id}`);
        await row.getByRole('button', { name: 'Podrobnosti' }).click();
        await expect(row.locator('.audit-details')).toContainText(`127.0.0.1:${port}`);
        expect(await admin.content()).not.toContain(KEY);
        const events = await api<{ data: { context: unknown }[] }>(admin, 'GET', '/audit?event=module.');
        expect(JSON.stringify(events.data)).not.toContain(KEY);
    });

    test('SC-97 pole přepsané v .env modulu je zamčené s vysvětlením, ostatní pole zůstávají upravitelná a hodnota zamčeného pole není ve stránce', async () => {
        test.setTimeout(120_000);
        await openSettings();
        for (const key of ['provider', 'max_input_chars']) {
            await expect(admin.locator(`#module-settings [data-field="${key}"] [data-locked]`)).toHaveText('Nastaveno na serveru (.env), změna zde se neprojeví.');
            await expect(admin.locator(`#setting-${key}`)).toHaveCount(0);
        }
        await expect(admin.locator('#setting-model')).toBeEditable();
        await expect(admin.locator('#setting-max_requests_per_hour')).toBeEditable();
        await expect(admin.locator('#module-overridden-unknown')).toBeHidden();
        expect(await admin.content()).not.toContain(ADMIN_ONLY_VALUE);

        await admin.locator('#setting-load-model').click();
        await admin.locator('#setting-model').selectOption('fake-small');
        await admin.locator('#setting-max_requests_per_hour').fill('15');
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toContainText('Nastavení je uložené.');
        const saved = await api<{ data: { values: Record<string, unknown> } }>(admin, 'GET', `/admin/modules/${id}/settings`);
        expect([saved.data.data.values.max_requests_per_hour, saved.data.data.values.max_input_chars]).toEqual([15, null]);
        expect(JSON.stringify(saved.data), 'The value of an overridden field is not even in the API answer.').not.toContain(ADMIN_ONLY_VALUE);
        const ignored = await api<{ data: { ignored: string[]; warning: string } }>(admin, 'PUT', `/admin/modules/${id}/settings`, { values: { max_input_chars: '100' }, only: ['max_input_chars'] });
        expect(ignored.data.data.ignored).toEqual(['max_input_chars']);
        expect(ignored.data.data.warning).toContain('nastavené na serveru');
    });

    test('SC-98 modul nahlásí spotřebu a správce ji vidí v záložce Spotřeba; tichý modul ukáže prázdný stav; běžný uživatel záložku nevidí', async ({ browser }) => {
        test.setTimeout(300_000);
        const name = `spotreba-${marker}-98.pdf`;
        dropIntoInbox(name, 'klasifikace-faktura.pdf');
        await scanInbox(admin, [name]);
        await expect.poll(async () => {
            await dispatchWebhooks();
            processQueue();
            const usage = await api<{ data: { totals: { today: { requests: number } } } }>(admin, 'GET', `/admin/modules/${id}/usage`);
            return usage.data.data.totals.today.requests;
        }, { timeout: 180_000, intervals: [3000], message: 'the module reported its usage' }).toBeGreaterThan(0);
        expect(await openInboxItem(admin, name)).toBe(true);

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Spotřeba' }).click();
        const panel = admin.locator('#module-usage');
        await expect(panel).toContainText('Údaje ohlašuje modul');
        await expect(panel.locator('#module-usage-totals tr[data-counter="requests"] td[data-period="today"]')).not.toHaveText('0');
        await expect(panel.locator('#module-usage-rows tr[data-usage-row="fake"]').first()).toContainText('fake');
        await expect(panel.locator('#module-usage-reported')).toBeVisible();

        await moduleRow(admin, quiet).getByRole('button', { name: 'Spotřeba' }).click();
        await expect(admin.locator('#module-usage-empty')).toContainText('Modul zatím nic nehlásil.');

        ensureUsers([PEOPLE.stranger]);
        const stranger = await pageAs(browser, baseURL, PEOPLE.stranger);
        expect((await stranger.goto('/modules'))?.status()).toBe(403);
        await stranger.goto('/dashboard');
        expect((await api(stranger, 'GET', `/admin/modules/${id}/usage`)).status).toBe(403);
        await stranger.close();

        for (const slug of [id, quiet]) {
            await admin.goto('/modules');
            await moduleRow(admin, slug).getByRole('button', { name: 'Deaktivovat' }).click();
            await confirmDialog(admin);
            await expect(moduleRow(admin, slug).locator('[data-module-status]')).toHaveText('Neaktivní');
        }
    });
});
