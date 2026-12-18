import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
    PEOPLE, ROOT, RUN, api, code, createDepartment, createRule, createType, deleteRule, dropIntoInbox, ensureUser, ensureUsers, fillDocument, guardScenarioInbox,
    hasTesseract, login, openInboxItem, pageAs, restoreLocales, scanInbox, scenarioEmail, textStatus, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 28 (SC-181 až SC-185): přílohy zpracovávají workery příloh dohledu služeb, lehké úlohy (sken Příchozích,
// „Znovu navrhnout“, tep fronty) mají vlastní worker a na dávku skenů nečekají. Soubor nikdy nevolá processQueue(),
// dávku 8 PDF po 40 stranách zpracují workery dohledu dev instance. Volba počtu workerů se vrací na původní hodnotu
// (SC-185, afterAll, po přerušení scripts/scenario-locale.php).

type Extraction = { setting: 'auto' | number; automatic: number; automatic_source: 'supervisor' | 'estimate'; effective: number; max: number; running: number; stopping: number };
type Overview = { supervisor: { running: boolean }; services: { key: string; running: boolean; extraction?: Extraction }[] };
type FileItem = { id: number; name: string; text_status: string | null };

const BATCH_FILES = 8;
const BATCH_PAGES = 40;
const SCAN = path.join(ROOT, 'tests/Fixtures/extraction/scan.pdf');
const MINUTE = 60_000;
const SKIP = 'Dávka skenů potřebuje pdfunite (poppler-utils) a Tesseract s jazykem ces (sudo apt install poppler-utils tesseract-ocr tesseract-ocr-ces).';

function hasPdfunite(): boolean {
    try {
        execFileSync('pdfunite', ['-v'], { stdio: 'pipe' });
        return true;
    } catch {
        return false;
    }
}

/**
 * The attachment workers of the queue service from the overview of services (GET /api/admin/services).
 */
async function attachmentWorkers(page: Page): Promise<Extraction> {
    const answer = await api<{ data: Overview }>(page, 'GET', '/admin/services');
    expect(answer.status, 'GET /api/admin/services').toBe(200);
    const extraction = answer.data.data.services.find((service) => service.key === 'queue')?.extraction;
    if (extraction === undefined) {
        throw new Error('The overview of services has no attachment workers at the queue service.');
    }
    return extraction;
}

async function filesOf(page: Page, id: number): Promise<FileItem[]> {
    const answer = await api<{ data: { files: FileItem[] } }>(page, 'GET', `/documents/${id}`);
    expect(answer.status, `GET /api/documents/${id}`).toBe(200);
    return answer.data.data.files;
}

/**
 * The row Fronta úloh in Nastavení → Služby při startu: its state, and the choice of attachment workers.
 */
function queueRow(page: Page) {
    const row = page.locator('#setting-services .service-row[data-service="queue"]');
    return { row, label: row.locator('label[for="service-queue-workers"]'), state: row.locator(':scope > span.hint'), select: row.locator('#service-queue-workers') };
}

/**
 * The text of the row Přílohy in the section Fronty of Stav systému, freshly loaded.
 */
async function attachmentsQueue(page: Page): Promise<string> {
    await page.goto('/system');
    const text = page.locator('#system-queues [data-queue="extraction"] dd > span');
    await expect(text).toHaveText(/\d/);
    return (await text.innerText()).trim();
}

/**
 * Waiting and running attachment jobs together, from „čeká N, zpracovává se M, …“.
 */
function waitingOrRunning(text: string): number {
    const counts = text.match(/^čeká (\d+), zpracovává se (\d+)/);
    return counts === null ? 0 : Number(counts[1]) + Number(counts[2]);
}

/**
 * The text state of an incoming item, freshly loaded.
 */
async function inboxText(page: Page, url: string): Promise<string> {
    await page.goto(url);
    await expect(page.locator('#inbox-status-badge')).toBeVisible();
    const status = page.locator('#inbox-text-status');
    return (await status.isVisible()) ? (await status.innerText()).trim() : '';
}

/**
 * Whether the incoming item, freshly loaded, shows the suggestion of the rule.
 */
async function suggestedBy(page: Page, url: string, rule: string): Promise<boolean> {
    await page.goto(url);
    await expect(page.locator('#inbox-status-badge')).toBeVisible();
    try {
        await expect(page.locator('#suggestion-notice')).toContainText(`Navrženo pravidlem ${rule}`, { timeout: 3000 });
        return true;
    } catch {
        return false;
    }
}

function seconds(since: number): string {
    return `${Math.round((Date.now() - since) / 1000)} s`;
}

test.describe.serial('Paralelní zpracování příloh (milník 28)', () => {
    let admin: Page | undefined;
    let english: Page | undefined;
    let author: Page | undefined;
    let dir = '';
    let original: 'auto' | number | null = null;
    let documentId = 0;
    let batchStarted = 0;
    let itemA = '';
    let itemB = '';
    const batchReady = hasPdfunite() && hasTesseract();

    const runAdmin: ScenarioUser = { name: uid('Správce front'), email: scenarioEmail('admin') };
    const department = uid('Podatelna dávek');
    const typeName = uid('Sken dávky');
    const documentName = uid('Doklad s dávkou skenů');
    const ruleName = uid('Pravidlo souběhu front');
    const word = `frontovka${RUN}`;
    const batch = Array.from({ length: BATCH_FILES }, () => `${code('davka-sken')}.pdf`);
    const inboxA = `${code('fronta-a')}.txt`;
    const inboxB = `${code('fronta-b')}.txt`;

    /**
     * Puts the original number of attachment workers back through the API of the screen, only when it differs.
     */
    async function restoreWorkers(page: Page): Promise<void> {
        if (original === null) return;
        await page.goto('/dashboard');
        if ((await attachmentWorkers(page)).setting === original) return;
        const answer = await api(page, 'PUT', '/admin/services/queue', { extraction_workers: original });
        if (!answer.ok) {
            throw new Error(`The number of attachment workers was not restored to ${JSON.stringify(original)}: PUT /api/admin/services/queue answered ${answer.status}; php scripts/scenario-locale.php restore puts it back.`);
        }
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUsers([PEOPLE.author]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        original = (await attachmentWorkers(admin)).setting;
        english = await pageAs(browser, baseURL, runAdmin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('sken_davky'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        if (batchReady) {
            dir = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-parallel39-'));
            const single = path.join(dir, `davka-${BATCH_PAGES}-stran.pdf`);
            execFileSync('pdfunite', [...Array<string>(BATCH_PAGES).fill(SCAN), single], { stdio: 'pipe' });
            expect(execFileSync('pdfinfo', [single], { encoding: 'utf8' })).toMatch(new RegExp(`^Pages:\\s+${BATCH_PAGES}$`, 'm'));
            for (const name of batch) fs.copyFileSync(single, path.join(dir, name));
        }
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        if (admin) {
            await restoreWorkers(admin).catch((error: unknown) => errors.push(error));
            await deleteRule(admin, ruleName).catch((error: unknown) => errors.push(error));
        }
        for (const page of [author, english, admin]) {
            if (page) await page.context().close();
        }
        if (dir !== '') fs.rmSync(dir, { recursive: true, force: true });
        if (errors.length > 0) throw errors[0];
    });

    test('SC-181 správce vidí u Fronty úloh „Souběžně zpracovávané přílohy“ s uloženou hodnotou, Automaticky podle serveru a stav lehkých úloh a příloh; běžný uživatel dostane 403; anglicky „Attachments processed at the same time“', async () => {
        const page = admin!;
        const workers = await attachmentWorkers(page);
        expect(workers.automatic_source, 'Dohled dev instance běží a počet Automaticky spočítal on').toBe('supervisor');
        expect(workers.automatic).toBeGreaterThanOrEqual(1);
        expect(workers.automatic).toBeLessThanOrEqual(4);

        await page.goto('/settings');
        const { row, label, state, select } = queueRow(page);
        await expect(row).toContainText('Fronta úloh');
        await expect(label).toHaveText('Souběžně zpracovávané přílohy');
        await expect(select).toHaveValue(String(original));
        await expect(select.locator('option')).toHaveText([`Automaticky (podle serveru: ${workers.automatic})`, '1', '2', '3', '4']);
        await expect(state).toHaveText(/^běží: lehké úlohy 1, přílohy [1-4](?!\d)/);

        const status = await author!.evaluate(async () => (await fetch('/api/admin/services', { headers: { Accept: 'application/json' } })).status);
        expect(status).toBe(403);

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/settings');
            const en = queueRow(english!);
            await expect(en.label).toHaveText('Attachments processed at the same time');
            await expect(en.select.locator('option[value="auto"]')).toHaveText(`Automatic (for this server: ${workers.automatic})`);
            await expect(en.state).toHaveText(/^running: light jobs 1, attachments [1-4](?!\d)/);
        } finally {
            await restore();
        }
    });

    test('SC-182 správce zvolí 2: do 30 s řádek bez ručního načtení ukáže přílohy 2 a Stav systému ukáže v sekci Fronty Lehké úlohy i Přílohy', async () => {
        const page = admin!;
        await page.goto('/settings');
        const { state, select } = queueRow(page);
        await expect(select).toHaveValue(String(original));
        const saved = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/services/queue' && response.request().method() === 'PUT');
        await select.selectOption('2');
        expect((await saved).status()).toBe(200);
        await expect(state).toHaveText(/^běží: lehké úlohy 1, přílohy 2(?!\d)(?!, \d+ končí)/, { timeout: 30_000 });
        expect(await attachmentWorkers(page)).toMatchObject({ setting: 2, effective: 2, running: 2, stopping: 0 });

        await page.goto('/system');
        await expect(page.getByRole('heading', { name: 'Fronty', level: 3, exact: true })).toBeVisible();
        const queues = page.locator('#system-queues');
        await expect(queues.locator('[data-queue="default"] dt')).toHaveText('Lehké úlohy');
        await expect(queues.locator('[data-queue="default"] dd')).toHaveText(/^čeká \d+, zpracovává se \d+$/);
        await expect(queues.locator('[data-queue="extraction"] dt')).toHaveText('Přílohy (text, OCR, náhledy)');
        await expect(queues.locator('[data-queue="extraction"] dd > span')).toHaveText(/^čeká \d+, zpracovává se \d+, (nejdéle čeká \d+ min, )?(poslední začala .+|zatím žádná nezačala)$/);
    });

    test('SC-183 před dávkou má TXT ze scénářového adresáře po „Skenovat nyní“ text zpracovaný; pak doklad s dávkou 8 skenů po 40 stranách a Stav systému ukáže přílohy ve frontě a tep fronty v pořádku', async () => {
        test.skip(!batchReady, SKIP);
        test.setTimeout(300_000);
        const page = admin!;
        await page.goto('/dashboard');
        await guardScenarioInbox(page);
        dropIntoInbox(inboxA, null, `Průvodka k dávce skenů\nKontrolní slovo: ${word}\n`);
        await scanInbox(page, [inboxA], { drain: false });
        expect(await openInboxItem(page, inboxA)).toBe(true);
        itemA = page.url();
        await expect.poll(() => inboxText(page, itemA), { timeout: 2 * MINUTE, intervals: [1000, 2000, 3000], message: 'Položka A má zpracovaný text' }).toBe('Text zpracován');

        await fillDocument(page, typeName, department, documentName, {});
        await page.locator('#document-files').setInputFiles(batch.map((name) => path.join(dir, name)));
        await page.getByRole('button', { name: 'Uložit' }).click();
        await page.waitForURL(/\/documents\/\d+$/, { timeout: 2 * MINUTE });
        await expect(page.getByRole('heading', { name: documentName })).toBeVisible();
        batchStarted = Date.now();
        documentId = Number(page.url().split('/').pop());
        expect((await filesOf(page, documentId)).map((file) => file.name).sort()).toEqual([...batch].sort());

        await expect.poll(async () => waitingOrRunning(await attachmentsQueue(page)), { timeout: 10_000, intervals: [1000], message: 'Stav systému ukáže u Přílohy čekající nebo zpracovávané úlohy' }).toBeGreaterThanOrEqual(1);
        await expect(page.locator('[data-heartbeat="queue"] .badge')).toHaveText('v pořádku');
    });

    test('SC-184 během dávky do 1 minuty: druhý TXT je po „Skenovat nyní“ v Příchozích, „Znovu navrhnout“ u položky A navrhne scénářový typ podle nového pravidla, tep fronty a kontrola Fronta příloh v pořádku; dávka pořád běží', async () => {
        test.skip(!batchReady, SKIP);
        test.setTimeout(300_000);
        const page = admin!;

        let started = Date.now();
        dropIntoInbox(inboxB, null, 'Druhá průvodka, vložená během dávky skenů\n');
        await scanInbox(page, [inboxB], { drain: false });
        expect(await openInboxItem(page, inboxB)).toBe(true);
        const arrived = Date.now() - started;
        expect(arrived, 'Položka B je v Příchozích do 1 minuty').toBeLessThanOrEqual(MINUTE);
        itemB = page.url();
        const textB = await inboxText(page, itemB);
        expect(['Text ve frontě', 'Text se zpracovává', 'Text zpracován']).toContain(textB);
        test.info().annotations.push({ type: 'položka B', description: `v Příchozích za ${Math.round(arrived / 1000)} s, text „${textB}“ (${seconds(batchStarted)} od nahrání dávky)` });

        await createRule(page, { name: ruleName, conditions: [{ source: 'text', operator: 'contains_any', value: word }], type: typeName, department });
        await page.goto(itemA);
        await expect(page.locator('#inbox-status-badge')).toBeVisible();
        const requested = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/reclassify') && response.request().method() === 'POST');
        started = Date.now();
        await page.locator('#inbox-reclassify').click();
        expect((await requested).status()).toBe(202);
        await expect.poll(() => suggestedBy(page, itemA, ruleName), { timeout: MINUTE, intervals: [1000, 2000], message: '„Znovu navrhnout“ navrhne scénářový typ do 1 minuty' }).toBe(true);
        await expect(page.locator('#document-type option:checked')).toHaveText(typeName);
        test.info().annotations.push({ type: 'Znovu navrhnout', description: `návrh za ${seconds(started)} (${seconds(batchStarted)} od nahrání dávky)` });

        await page.goto('/system');
        await expect(page.locator('[data-heartbeat="queue"] .badge')).toHaveText('v pořádku');
        const check = page.locator('#system-checks tr[data-check="queue_extraction"]');
        await expect(check).toHaveAttribute('data-check-status', 'ok');
        await expect(check).toContainText('Fronta příloh');
        await expect(page.locator('#system-queues-stuck')).toBeHidden();

        const unfinished = (await filesOf(page, documentId)).filter((file) => file.text_status !== 'done').length;
        test.info().annotations.push({ type: 'dávka', description: `po lehkých akcích (${seconds(batchStarted)} od nahrání) není zpracováno ${unfinished} z ${BATCH_FILES} skenů` });
        expect(unfinished, 'Dávka doběhla dřív než lehké akce, ty pak souběh neprokazují: zvětšit dávku (P0-3).').toBeGreaterThan(0);
    });

    test('SC-185 po dávce: všechny skeny Zpracováno, položka B má text, Stav systému Přílohy čeká 0 a zpracovává se 0 (anglicky Queues), správce vrátí původní volbu a smaže pravidlo', async () => {
        test.skip(!batchReady, SKIP);
        test.setTimeout(15 * MINUTE);
        const page = admin!;

        await expect.poll(async () => (await filesOf(page, documentId)).every((file) => ['done', 'failed', 'skipped'].includes(file.text_status ?? '')), {
            timeout: 10 * MINUTE, intervals: [5000, 10_000], message: 'Skeny dávky jsou zpracované (pojistka 10 minut proti zaseknutí, ne mez rychlosti)',
        }).toBe(true);
        test.info().annotations.push({ type: 'dávka', description: `texty všech ${BATCH_FILES} skenů hotové ${seconds(batchStarted)} od nahrání` });
        expect((await filesOf(page, documentId)).map((file) => file.text_status)).toEqual(Array<string>(BATCH_FILES).fill('done'));
        await page.goto(`/documents/${documentId}`);
        for (const name of batch) {
            await expect(await textStatus(page, name), name).toHaveText('Zpracováno');
        }

        await expect.poll(() => inboxText(page, itemB), { timeout: 2 * MINUTE, intervals: [2000, 5000], message: 'Položka B má zpracovaný text' }).toBe('Text zpracován');
        await expect.poll(() => attachmentsQueue(page), { timeout: 2 * MINUTE, intervals: [2000, 5000], message: 'Přílohy: čeká 0, zpracovává se 0 (náhledy se řadí až po textu)' }).toMatch(/^čeká 0, zpracovává se 0, /);
        test.info().annotations.push({ type: 'fronta příloh', description: `prázdná ${seconds(batchStarted)} od nahrání dávky` });

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/system');
            await expect(english!.getByRole('heading', { name: 'Queues', level: 3, exact: true })).toBeVisible();
            await expect(english!.locator('#system-queues [data-queue="default"] dt')).toHaveText('Light jobs');
            const row = english!.locator('#system-queues [data-queue="extraction"]');
            await expect(row.locator('dt')).toHaveText('Attachments (text, OCR, thumbnails)');
            await expect(row.locator('dd > span')).toHaveText(/^waiting 0, in progress 0, last started /);
        } finally {
            await restore();
        }

        await page.goto('/settings');
        const { state, select } = queueRow(page);
        await expect(select).toHaveValue('2');
        const saved = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/services/queue' && response.request().method() === 'PUT');
        await select.selectOption(String(original));
        expect((await saved).status()).toBe(200);
        const workers = await attachmentWorkers(page);
        expect(workers.setting).toBe(original);
        await expect(state).toHaveText(new RegExp(`^běží: lehké úlohy 1, přílohy ${workers.effective}(?!\\d)(?!, \\d+ končí)`), { timeout: MINUTE });
        await page.reload();
        await expect(select).toHaveValue(String(original));

        await deleteRule(page, ruleName);
    });
});
