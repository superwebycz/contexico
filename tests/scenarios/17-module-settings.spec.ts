import { test, expect, type Page } from '@playwright/test';
import { execFile, spawn, type ChildProcess } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import http from 'node:http';
import net, { type AddressInfo } from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {
    ROOT, activateModule, api, code, confirmDialog, createDepartment, createType, dropIntoInbox, ensureUser, guardScenarioInbox, guardScenarioModules, login, moduleId, moduleRow, openInboxItem,
    pageAs, processQueue, putModule, refreshModules, restoreLocales, scanInbox, scenarioEmail, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 12 (SC-91 až SC-95): nastavení AI modulu v Administraci → Moduly — konektory s API klíčem, výběr
// modelu, ověření. Místo Anthropicu odpovídá zástupný server v tomto procesu (seznam modelů, odpověď modelu).

const MODULE = path.join(ROOT, 'modules/ai-suggest');
const GOOD_KEY = 'sk-ant-scenario-platny-klic-0123456789';
const TRUNCATED = 'Model dostal jen část dlouhého textu.';
const INPUT_HELP = {
    cs: 'Prázdné = podle konektoru: Anthropic 100 000, Ollama a OpenAI 12 000 (AI u dokladu 12 000). Zadaná hodnota platí pro Příchozí i AI u dokladu, rozsah 2 000–100 000. Delší text: začátek a konec.',
    en: 'Empty = by connector: Anthropic 100,000, Ollama and OpenAI 12,000 (AI in the document detail 12,000). A value you enter applies to the Inbox and to AI in the document detail, 2,000–100,000. A longer text: its start and end.',
};

type Contract = { name: string; head: string; middle: string; end: string; invoice: string; text: string };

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

test.describe.serial('Nastavení modulu v Administraci', () => {
    let admin: Page;
    let baseURL: string;
    let data = '';
    let modulePort = 0;
    let stubPort = 0;
    let env: Record<string, string> = {};
    let stub: http.Server;
    let runAdminPage: Page | null = null;
    let workerOutput = '';
    const seenKeys: string[] = [];
    const prompts: string[] = [];
    const contracts: Contract[] = [];
    const processes: ChildProcess[] = [];
    const id = moduleId('nastaveni');
    const moduleName = `AI nastavení ${id}`;
    const department = uid('Účtárna nastavení');
    const typeName = uid('Faktura nastavení');
    const typeCode = code('faktura_nastaveni');
    const marker = moduleId('soubor');

    function startModule(): void {
        for (const args of [['serve', '--port', String(modulePort)], ['worker', '--sleep', '1', '--refresh', '5']]) {
            const child = spawn('php', ['bin/ai-suggest', ...args], { cwd: MODULE, env: { PATH: String(process.env.PATH), ...env }, stdio: ['ignore', args[0] === 'worker' ? 'pipe' : 'ignore', 'ignore'] });
            child.stdout?.on('data', (chunk: Buffer) => { workerOutput += chunk.toString(); });
            processes.push(child);
        }
    }

    function workerReloads(): number {
        return workerOutput.split('settings changed, reloading').length - 1;
    }

    async function openSettings(): Promise<void> {
        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Nastavení' }).click();
        await expect(admin.locator('#module-settings')).toBeVisible();
    }

    function card(group: string) {
        return admin.locator(`#module-connectors .connector[data-group="${group}"]`);
    }

    function inputField(page: Page) {
        return page.locator('#module-settings-form .setting[data-field="max_input_chars"]');
    }

    async function storedInputChars(page: Page): Promise<unknown> {
        const answer = await api<{ data: { values: Record<string, unknown> } }>(page, 'GET', `/admin/modules/${id}/settings`);
        expect(answer.status).toBe(200);
        return answer.data.data.values.max_input_chars;
    }

    function contract(suffix: string): Contract {
        const tag = `${marker}-${suffix}`;
        const head = `SMLOUVA O DÍLO č. ${tag}`;
        const invoice = `FV-${tag}`;
        const middle = `Zhotovitel vystaví fakturu za dílo pod číslem ${invoice} do deseti dnů od převzetí díla.`;
        const end = `Smlouva ${tag} je vyhotovena ve dvou stejnopisech a každá strana obdrží jeden.`;
        const article = (number: number) => [
            `Článek ${number}`,
            'Zhotovitel provede dílo s odbornou péčí podle projektové dokumentace, kterou objednatel předal při podpisu této smlouvy.',
            'O postupu prací bude zhotovitel objednatele informovat na adrese stavba@objednatel.example.com a změny rozsahu díla strany sjednají písemným dodatkem.',
            'Objednatel poskytne zhotoviteli součinnost, zejména přístup na staveniště v pracovní dny od 7 do 17 hodin.',
            '',
        ].join('\n');
        const lines = [
            head,
            'Objednatel: Vzorová stavební s.r.o., Ukázková 1, 110 00 Praha 1, e-mail info@objednatel.example.com',
            'Zhotovitel: Příkladná montážní a.s., Smyšlená 2, 602 00 Brno, web https://www.zhotovitel.example.org',
            '',
        ];
        let number = 1;
        while (lines.join('\n').length < 15_000) lines.push(article(number++));
        lines.push(middle, '');
        while (lines.join('\n').length < 30_000) lines.push(article(number++));
        lines.push(end);
        const made = { name: `smlouva-${tag}.txt`, head, middle, end, invoice, text: lines.join('\n') };
        contracts.push(made);
        return made;
    }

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
        test.setTimeout(240_000);
        baseURL = String(info.project.use.baseURL);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-settings-scenario-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await guardScenarioModules(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, typeCode, [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text', required: true }]);

        stub = http.createServer((request, response) => {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                const key = String(request.headers['x-api-key'] ?? '');
                seenKeys.push(key);
                if (key !== GOOD_KEY) {
                    response.writeHead(401, { 'Content-Type': 'application/json' }).end(JSON.stringify({ type: 'error', error: { type: 'authentication_error', message: 'invalid x-api-key' } }));
                    return;
                }
                if (request.method === 'GET' && String(request.url).startsWith('/v1/models')) {
                    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({ data: [
                        { type: 'model', id: 'scenario-model-velky', display_name: 'Scénářový model velký', created_at: '2026-09-01T00:00:00Z' },
                        { type: 'model', id: 'scenario-model-maly', display_name: 'Scénářový model malý', created_at: '2026-09-01T00:00:00Z' },
                    ], has_more: false, first_id: 'scenario-model-velky', last_id: 'scenario-model-maly' }));
                    return;
                }
                const sent = JSON.parse(body || '{}') as { model?: string };
                const model = sent.model ?? '';
                const prompt = JSON.stringify(sent);
                prompts.push(prompt);
                const signed = contracts.find((made) => prompt.includes(made.head));
                const field = signed === undefined
                    ? { key: 'invoice_number', value: 'FV-2026-0042', evidence: 'Číslo faktury: FV-2026-0042', confidence: 'high' }
                    : { key: 'invoice_number', value: signed.invoice, evidence: signed.middle, confidence: 'high' };
                const answer = { document_type_code: typeCode, department, overall_confidence: 'high', reason: `Navrhl ${model}.`, fields: [field] };
                response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({
                    id: 'msg_scenario', type: 'message', role: 'assistant', model, content: [{ type: 'text', text: JSON.stringify(answer) }], stop_reason: 'end_turn', stop_sequence: null, usage: { input_tokens: 900, output_tokens: 60 },
                }));
            });
        });
        await new Promise<void>((resolve) => stub.listen(0, '127.0.0.1', resolve));
        stubPort = (stub.address() as AddressInfo).port;
    });

    test.afterAll(async () => {
        let failure: unknown = null;
        try {
            await restoreLocales();
        } catch (error) {
            failure = error;
        }
        await Promise.all(processes.map((child) => new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) { resolve(null); return; }
            child.once('exit', resolve);
            child.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        })));
        await new Promise((resolve) => stub.close(resolve));
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
        if (runAdminPage !== null) await runAdminPage.context().close();
        if (failure !== null) throw failure;
    });

    test('SC-91 aktivace ukáže blok konfigurace ke zkopírování a Nastavení ukáže konektory z popisu modulu', async () => {
        test.setTimeout(180_000);
        modulePort = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${modulePort}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        await expect(admin.locator('#module-config')).toHaveText(`CONTEXICO_URL=${baseURL.replace(/\/$/, '')}\nCONTEXICO_TOKEN=${token}\nCONTEXICO_WEBHOOK_SECRET=${secret}`);
        await expect(admin.locator('#module-config-copy')).toBeVisible();

        env = { AI_DATA_DIR: data, AI_BASE_URL: `http://127.0.0.1:${stubPort}`, CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        startModule();
        await waitForPort(modulePort);

        await openSettings();
        await expect(admin.locator('#module-connectors h4')).toHaveText('Konektory');
        for (const [group, label] of [['anthropic', 'Anthropic (Claude)'], ['openai', 'OpenAI a kompatibilní servery'], ['ollama', 'Ollama (lokálně)']]) {
            await expect(card(group).locator('.connector-head strong')).toHaveText(label);
        }
        await expect(card('anthropic').locator('[data-connection-status]')).toHaveText('Nepřipojeno');
        await expect(card('anthropic').locator('#setting-anthropic_api_key')).toHaveAttribute('type', 'password');
        await expect(admin.locator('#setting-provider')).toBeVisible();
    });

    test('SC-92 konektor: neplatný klíč ukáže Chybu, platný Připojeno a klíč se už nikde nezobrazí', async () => {
        test.setTimeout(120_000);
        await card('anthropic').locator('#setting-anthropic_api_key').fill('sk-ant-spatny-klic');
        await admin.locator('#module-secret-ack').check();
        await card('anthropic').getByRole('button', { name: 'Uložit změny' }).click();
        await expect(card('anthropic').locator('[data-connection-status]')).toHaveText('Chyba', { timeout: 20_000 });
        await expect(card('anthropic').locator('.connector-checks')).toContainText('Poskytovatel klíč odmítl');

        await card('anthropic').locator('#setting-anthropic_api_key').fill(GOOD_KEY);
        await card('anthropic').getByRole('button', { name: 'Uložit změny' }).click();
        await expect(card('anthropic').locator('[data-connection-status]')).toHaveText('Připojeno', { timeout: 20_000 });
        await expect(card('anthropic').locator('#setting-anthropic_api_key')).toHaveValue('');
        await expect(card('anthropic').locator('#setting-anthropic_api_key')).toHaveAttribute('placeholder', /•+/);

        await admin.reload();
        await openSettings();
        await expect(card('anthropic').locator('[data-connection-status]')).toHaveText('Připojeno', { timeout: 20_000 });
        expect(await admin.content()).not.toContain(GOOD_KEY);
        const api = await admin.evaluate(async (slug) => JSON.stringify(await (await fetch(`/api/admin/modules/${slug}/settings`, { headers: { Accept: 'application/json' } })).json()), id);
        expect(api).not.toContain(GOOD_KEY);
        expect(api).toContain('"is_set":true');
    });

    test('SC-93 výběr konektoru, načtení modelů od poskytovatele, uložení a ověření nastavení', async () => {
        test.setTimeout(120_000);
        await admin.locator('#setting-provider').selectOption('anthropic');
        await admin.locator('#setting-load-model').click();
        await expect(admin.locator('#setting-model option')).toHaveText(['–', 'Scénářový model velký (scenario-model-velky)', 'Scénářový model malý (scenario-model-maly)'], { timeout: 20_000 });
        await admin.locator('#setting-model').selectOption('scenario-model-maly');
        await admin.locator('#setting-cloud_ack').check();
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toHaveText('Nastavení je uložené.');

        await admin.locator('#module-settings-check').click();
        await expect(admin.locator('#module-settings-checks')).toContainText('Model scenario-model-maly je dostupný.', { timeout: 20_000 });
        await expect(admin.locator('#module-settings-checks li[data-check="error"]')).toHaveCount(0);

        await admin.reload();
        await openSettings();
        await expect(admin.locator('#setting-model option:checked')).toHaveText('scenario-model-maly');
    });

    test('SC-94 modul použije nastavení z Administrace bez restartu: návrh v Příchozích pochází ze zvoleného modelu', async () => {
        test.setTimeout(300_000);
        const name = `nastaveni-${marker}-94.pdf`;
        dropIntoInbox(name, 'klasifikace-faktura.pdf');
        await scanInbox(admin, [name]);
        await expect.poll(async () => {
            await dispatchWebhooks();
            processQueue();
            expect(await openInboxItem(admin, name)).toBe(true);
            const notice = admin.locator('#suggestion-notice');
            return notice.waitFor({ state: 'visible', timeout: 5_000 }).then(() => notice.innerText(), () => '');
        }, { timeout: 180_000, intervals: [3000] }).toContain('Navrhl scenario-model-maly.');
        await expect(admin.locator('#suggestion-notice')).toContainText(`Navrženo modulem ${moduleName}`);
        await expect(admin.locator('#meta-invoice_number')).toHaveValue('FV-2026-0042');
        expect(seenKeys.filter((key) => key !== '' && key !== GOOD_KEY && key !== 'sk-ant-spatny-klic'), 'The provider only ever saw the keys entered in the administration.').toEqual([]);
    });

    test('SC-224 dlouhá smlouva v Příchozích: s prázdným polem dostane Anthropic celý text, po zadání 12 000 jen začátek a konec s upozorněním', async () => {
        test.setTimeout(480_000);
        const whole = contract('224a');
        const shortened = contract('224b');
        expect(whole.text.length).toBeGreaterThan(29_000);
        expect(whole.text.indexOf(whole.middle) / whole.text.length).toBeGreaterThan(0.4);

        await openSettings();
        await expect(admin.locator('#setting-max_input_chars')).toHaveValue('');
        await admin.locator('#module-settings-check').click();
        await expect(admin.locator('#module-settings-checks')).toContainText('Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).', { timeout: 20_000 });

        dropIntoInbox(whole.name, null, whole.text);
        await scanInbox(admin, [whole.name]);
        await noticeOf(whole.name, 'Navrhl scenario-model-maly.');
        await expect(admin.locator('#suggestion-notice')).toContainText(`Navrženo modulem ${moduleName}`);
        await expect(admin.locator('#suggestion-module-note').getByText(TRUNCATED, { exact: true })).toBeHidden();
        await expect(admin.locator('#meta-invoice_number')).toHaveValue(whole.invoice);
        const wholePrompts = prompts.filter((prompt) => prompt.includes(whole.head));
        expect(wholePrompts.length, 'The provider got the contract of SC-224 with the empty field.').toBeGreaterThan(0);
        for (const prompt of wholePrompts) expect(prompt.includes(whole.middle), 'The sentence from the middle reached the provider.').toBe(true);

        await openSettings();
        const reloads = workerReloads();
        await admin.locator('#setting-max_input_chars').fill('12000');
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toHaveText('Nastavení je uložené.');
        expect(await storedInputChars(admin)).toBe(12000);
        await expect.poll(workerReloads, { message: 'The worker reloaded the settings with 12 000 characters.', timeout: 60_000, intervals: [500] }).toBeGreaterThan(reloads);

        dropIntoInbox(shortened.name, null, shortened.text);
        await scanInbox(admin, [shortened.name]);
        await noticeOf(shortened.name, 'Navrhl scenario-model-maly.');
        await expect(admin.locator('#suggestion-module-note').getByText(TRUNCATED, { exact: true })).toBeVisible();
        await expect(admin.locator('#suggestion-dropped')).toContainText('Číslo faktury – doložený úryvek v textu není');
        await expect(admin.locator('#meta-invoice_number')).toHaveValue('');
        const shortenedPrompts = prompts.filter((prompt) => prompt.includes(shortened.head));
        expect(shortenedPrompts.length, 'The provider got the contract of SC-224 after entering 12 000.').toBeGreaterThan(0);
        for (const prompt of shortenedPrompts) {
            expect(prompt.includes(shortened.middle), 'The sentence from the middle stayed out of the shortened text.').toBe(false);
            expect(prompt.includes(shortened.end), 'The end of the contract reached the provider.').toBe(true);
        }
    });

    test('SC-225 pole Nejvýše znaků textu pro model: nápověda, hodnota mimo rozsah se neuloží, 30 000 se uloží a ukáže Ověřit nastavení; česky i anglicky', async ({ browser }) => {
        test.setTimeout(300_000);
        await openSettings();
        const czech = inputField(admin);
        await expect(czech.locator('label')).toHaveText('Nejvýše znaků textu pro model');
        await expect(czech.getByText(INPUT_HELP.cs, { exact: true })).toBeVisible();
        await expect(czech.getByText(INPUT_HELP.en, { exact: true })).toHaveCount(0);
        await expect(admin.locator('#setting-max_input_chars')).toHaveValue('12000');
        await expect(admin.locator('#setting-max_input_chars')).toHaveAttribute('min', '2000');
        await expect(admin.locator('#setting-max_input_chars')).toHaveAttribute('max', '100000');

        await admin.locator('#setting-max_input_chars').fill('500');
        await admin.locator('#module-settings-save').click();
        await expect(czech.locator('.field-error')).toHaveText('Zadejte celé číslo od 2 000 do 100 000.');
        expect(await storedInputChars(admin)).toBe(12000);

        await admin.locator('#setting-max_input_chars').fill('30000');
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toHaveText('Nastavení je uložené.');
        await expect(czech.locator('.field-error')).toBeHidden();
        expect(await storedInputChars(admin)).toBe(30000);
        await admin.locator('#module-settings-check').click();
        await expect(admin.locator('#module-settings-checks')).toContainText('Text pro model u Příchozích: nejvýše 30 000 znaků (z Administrace).', { timeout: 20_000 });

        const runAdmin: ScenarioUser = { name: uid('Správce nastavení modulu'), email: scenarioEmail('admin') };
        ensureUser(runAdmin, 'admin');
        runAdminPage = await pageAs(browser, baseURL, runAdmin);
        const restoreRunAdmin = await useLocale(runAdminPage, 'en');
        await runAdminPage.goto('/modules');
        await moduleRow(runAdminPage, id).getByRole('button', { name: 'Settings', exact: true }).click();
        await expect(runAdminPage.locator('#module-settings')).toBeVisible();
        const english = inputField(runAdminPage);
        await expect(english.locator('label')).toHaveText('Maximum characters of text for the model');
        await expect(english.getByText(INPUT_HELP.en, { exact: true })).toBeVisible();
        await expect(english.getByText(INPUT_HELP.cs, { exact: true })).toHaveCount(0);
        await expect(runAdminPage.locator('#setting-max_input_chars')).toHaveValue('30000');

        await runAdminPage.locator('#setting-max_input_chars').fill('500');
        await runAdminPage.locator('#module-settings-save').click();
        await expect(english.locator('.field-error')).toHaveText('Enter a whole number from 2,000 to 100,000.');
        expect(await storedInputChars(runAdminPage)).toBe(30000);

        await runAdminPage.locator('#setting-max_input_chars').fill('30000');
        await runAdminPage.locator('#module-settings-save').click();
        await expect(runAdminPage.locator('#modules-message')).toHaveText('Settings saved.');
        await expect(english.locator('.field-error')).toBeHidden();
        await runAdminPage.locator('#module-settings-check').click();
        await expect(runAdminPage.locator('#module-settings-checks')).toContainText('Text for the model in the Inbox: at most 30,000 characters (from Administration).', { timeout: 20_000 });

        await restoreRunAdmin();
        expect(await storedInputChars(admin)).toBe(30000);
    });

    test('SC-95 když modul neběží, Načíst a Ověřit srozumitelně selžou a uložení nastavení přesto funguje', async () => {
        test.setTimeout(120_000);
        for (const child of processes.splice(0)) child.kill('SIGTERM');
        await new Promise((resolve) => setTimeout(resolve, 1500));
        await openSettings();
        await expect(admin.locator('#module-overridden-unknown')).toHaveText('Nelze zjistit, které hodnoty jsou přepsané na serveru (modul neodpovídá).');
        await admin.locator('#setting-load-model').click();
        await expect(admin.locator('#module-settings .error')).toContainText('Modul neodpovídá', { timeout: 30_000 });
        await admin.locator('#module-settings-check').click();
        await expect(admin.locator('#module-settings-checks')).toContainText('Modul neodpovídá', { timeout: 30_000 });

        await admin.locator('#setting-max_requests_per_hour').fill('12');
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toHaveText('Nastavení je uložené.');

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Neaktivní');
    });
});
