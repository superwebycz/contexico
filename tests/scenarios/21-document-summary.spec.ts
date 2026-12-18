import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFile, execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import net, { type AddressInfo } from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {
    ROOT, SCENARIO_PASSWORD, activateModule, code, createDepartment, createType, dropIntoInbox, guardScenarioInbox, guardScenarioModules, login, moduleId, openInboxItem,
    pageAs, processQueue, putModule, refreshModules, restoreSwitches, result, scanInbox, scenarioEmail, searchFor, silenceOtherAssistants, uid, type ScenarioUser,
} from './support';

// Milník 15 (SC-107 až SC-109): pole Shrnutí. Skutečný AI modul z modules/ai-suggest s poskytovatelem fake
// (deterministický, bez sítě); jeho shrnutí obsahuje slovo, které v textu souboru není.

const MODULE = path.join(ROOT, 'modules/ai-suggest');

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

test.describe.serial('Shrnutí dokladu', () => {
    let admin: Page;
    let baseURL: string;
    let browserRef: Browser;
    const pages: Page[] = [];
    const processes: ChildProcess[] = [];
    let data = '';
    const id = moduleId('shrnuti');
    const moduleName = `AI shrnutí ${id}`;
    const department = uid('Oddělení shrnutí');
    const typeName = uid('Faktura shrnutí');
    const typeCode = code('faktura_shrnuti');
    const otherType = uid('Smlouva shrnutí');
    const marker = moduleId('soubor');
    const word = 'granulovnik' + marker.replace(/\D/g, '');
    const suggested = `Faktura za ${word} pro služební psy. Dodávka na celý rok.`;
    const edited = `Faktura za ${word} pro služební psy krajské policie.`;
    const documentName = uid('Faktura se shrnutím');
    const outsider: ScenarioUser = { name: uid('Jen smlouvy'), email: scenarioEmail('smlouvy') };
    let documentId = 0;

    async function noticeOf(name: string, expected: string): Promise<void> {
        await expect.poll(async () => {
            await dispatchWebhooks();
            processQueue();
            expect(await openInboxItem(admin, name)).toBe(true);
            const notice = admin.locator('#suggestion-notice');
            return notice.waitFor({ state: 'visible', timeout: 5_000 }).then(() => notice.innerText(), () => '');
        }, { timeout: 180_000, intervals: [3000] }).toContain(expected);
    }

    test.beforeAll(async ({ browser }, info) => {
        test.setTimeout(300_000);
        baseURL = String(info.project.use.baseURL);
        browserRef = browser;
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-summary-scenario-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await guardScenarioModules(admin);
        await restoreSwitches(admin, 'document_assistant');
        await silenceOtherAssistants(admin, 'document_assistant', id, /^shrnuti-/);
        await createDepartment(admin, department);
        await createType(admin, typeName, typeCode, [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text', required: true }]);
        await createType(admin, otherType, code('smlouva_shrnuti'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }]);

        const roleName = uid('Role jen smlouvy');
        execFileSync('php', ['artisan', 'tinker', '--execute', `$type = App\\Models\\DocumentType::query()->where('name', ${JSON.stringify(otherType)})->value('id'); $role = App\\Models\\Role::query()->create(['name' => ${JSON.stringify(roleName)}, 'name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)}), 'sees_all_documents' => true]); $role->documentTypes()->sync([$type]); App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(outsider.email)}], ['name' => ${JSON.stringify(outsider.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });

        const output = (summary: string, number: string) => ({
            document_type_code: typeCode, department, overall_confidence: 'high', reason: 'Hlavička faktury a číslo faktury.', summary,
            fields: [{ key: 'invoice_number', value: number, evidence: `Číslo faktury: ${number}`, confidence: 'high' }],
        });
        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({
            rules: [
                { contains: 'FV-2026-0042', output: output(suggested, 'FV-2026-0042') },
                { contains: 'BEZSHRNUTI-109', output: output('', 'BEZSHRNUTI-109') },
            ],
        }));

        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        const env = { AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data, CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        for (const args of [['serve', '--port', String(port)], ['worker', '--sleep', '1']]) {
            processes.push(spawn('php', ['bin/ai-suggest', ...args], { cwd: MODULE, env: { PATH: String(process.env.PATH), ...env }, stdio: 'ignore' }));
        }
        await waitForPort(port);
    });

    test.afterAll(async () => {
        if (admin) {
            await restoreSwitches(admin, 'document_assistant').catch((error: unknown) => console.error(String(error)));
        }
        await Promise.all(processes.map((child) => new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) { resolve(null); return; }
            child.once('exit', resolve);
            child.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        })));
        for (const page of [admin, ...pages]) {
            await page.context().close();
        }
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
    });

    test('SC-107 modul navrhne Shrnutí: pole je předvyplněné s označením „Navrženo modulem“, uživatel ho upraví, doklad ho ukáže v detailu a změna je v auditu', async () => {
        test.setTimeout(300_000);
        const name = `shrnuti-${marker}-107.pdf`;
        dropIntoInbox(name, 'klasifikace-faktura.pdf');
        await scanInbox(admin, [name]);
        await noticeOf(name, `Navrženo modulem ${moduleName}`);

        await expect(admin.locator('#inbox-summary')).toHaveValue(suggested);
        const badge = admin.locator('label[for="inbox-summary"] .badge.suggested');
        await expect(badge).toBeVisible();
        await expect(badge).toHaveAttribute('title', `Navrženo modulem ${moduleName}`);
        await admin.locator('#inbox-summary').fill(edited);
        await expect(badge).toBeHidden();

        await admin.locator('#document-name').fill(documentName);
        await admin.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        documentId = Number(admin.url().match(/\/documents\/(\d+)$/)?.[1] ?? 0);
        await expect(admin.locator('#document-summary')).toBeVisible();
        await expect(admin.locator('#document-summary p')).toHaveText(edited);

        await admin.locator('#document-audit-open').click();
        const created = admin.locator('#document-audit .audit-entry[data-event="document.created"]');
        await expect(created.locator('tr[data-field="Shrnutí"]')).toContainText(edited);
        await admin.locator('#document-audit-close').click();
    });

    test('SC-108 hledání podle slova, které je jen ve shrnutí, doklad najde; uživatel bez práva na typ ho nenajde a odpověď neprozradí jeho existenci', async () => {
        expect(documentId).toBeGreaterThan(0);
        await searchFor(admin, word);
        await expect(result(admin, documentName)).toBeVisible();
        await expect(result(admin, documentName)).toContainText('shrnutí');

        const user = await pageAs(browserRef, baseURL, outsider);
        pages.push(user);
        await searchFor(user, word);
        await expect(user.locator('.search-empty')).toBeVisible();
        await expect(result(user, documentName)).toHaveCount(0);
        await expect(user.locator('body')).not.toContainText(documentName);
        await user.goto(`/documents/${documentId}`);
        await expect(user.locator('.error')).toHaveText('Doklad nebyl nalezen.');
    });

    test('SC-109 modul bez shrnutí: Příchozí i doklad fungují beze změny, prázdné Shrnutí se v detailu neukáže a ruční vyplnění funguje', async () => {
        test.setTimeout(300_000);
        const name = `shrnuti-${marker}-109.txt`;
        const plainName = uid('Faktura bez shrnutí');
        const manual = `Ručně doplněné shrnutí ${word}x.`;
        dropIntoInbox(name, null, 'Faktura – daňový doklad\nČíslo faktury: BEZSHRNUTI-109\nDodavatel: Scénář s.r.o.\n');
        await scanInbox(admin, [name]);
        await noticeOf(name, `Navrženo modulem ${moduleName}`);

        await expect(admin.locator('#inbox-summary')).toHaveValue('');
        await expect(admin.locator('label[for="inbox-summary"] .badge.suggested')).toBeHidden();
        await expect(admin.locator('#meta-invoice_number')).toHaveValue('BEZSHRNUTI-109');
        await admin.locator('#document-name').fill(plainName);
        await admin.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        const plainId = Number(admin.url().match(/\/documents\/(\d+)$/)?.[1] ?? 0);
        await expect(admin.getByRole('heading', { name: plainName })).toBeVisible();
        await expect(admin.locator('#document-summary')).toBeHidden();

        await admin.goto(`/documents/${plainId}/edit`);
        await admin.locator('#document-summary').fill(manual);
        await admin.getByRole('button', { name: 'Uložit' }).click();
        await admin.waitForURL(new RegExp(`/documents/${plainId}$`));
        await expect(admin.locator('#document-summary p')).toHaveText(manual);
    });
});
