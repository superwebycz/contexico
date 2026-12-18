import { test, expect, type Locator, type Page } from '@playwright/test';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import {
    ROOT, RUN, api, code, confirmDialog, ensureUser, ensureUsers, pageAs, restoreLocales, runRole, scenarioEmail, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 31 (SC-200 až SC-206): Hromadné úpravy v seznamu Dokumenty. Doklady, typy, oddělení a role zakládá soubor přes
// API jen s kódem běhu RUN…42; doklady zakládá vždy uživatel, který je pak mění (cizí doklad by se přeskočil), a vybírá
// jen své doklady filtrem na oddělení nebo typ běhu, nikdy „Vybrat všech N“ bez podmínky běhu. Na celkové počty dev
// netvrdí. Před každým spuštěním počká, až doběhne případná cizí hromadná změna (naráz běží jedna), nejvýš 10 minut. Na
// doběhnutí změny ve frontě čeká opakovaným čtením API; zpracuje ji worker dev, a když se půl minuty nic neděje, frontu
// default zpracuje i tento proces (asynchronně, služby dev nikdy nezastavuje). Limit hromadných změn v Nastavení mění jen
// SC-205 (pojistka scripts/scenario-locale.php ho uloží před během a vrátí po něm) a afterAll vrátí původní hodnotu i po
// chybě. Volání API se rozkládají mezi víc uživatelů běhu (limit throttle:app). Jazyk mění jen uživatelům běhu přes
// useLocale a restoreLocales() ho v afterAll vrátí. Úklid scénářů smaže doklady běhu i jejich hromadné změny.

type Detail = {
    id: number; action: string; summary: string; status: string; total: number; processed: number;
    counts: { changed: number; unchanged: number; skipped: Record<string, number> }; waiting: boolean; can_stop: boolean; can_undo: boolean;
    undo_of: number | null; undone_by: number | null; user: { id: number; name: string };
};
type Overview = { data: Detail[]; active: { status: string; processed: number; total: number } | null; meta: { limit: number; sync_max: number } };
type Preview = {
    total: number; not_found: number; change: number; unchanged: number; skipped: Record<string, number>;
    samples: { change: { id: number; name: string }[]; skipped: { id: number; name: string; reason: string }[] }; expected_count: number; fingerprint: string;
};
type Started = { status: number; detail: Detail };
type DocumentState = { id: number; name: string; status: string; type_version: number; department: { id: number; name: string }; metadata: Record<string, unknown> };
type PartnerState = { state: string; counterparties: { id: number; name: string | null }[] };
type OurCompany = { filled: boolean; ico: string; values: string[] };
type Department = { id: number; name: string };

const MINUTE = 60_000;
const WAIT = 10 * MINUTE;
const ACTIVE = ['queued', 'running'];
/** A word of letters only from the run code: digits could read as a number or a date in a search. */
const LETTERS = RUN.replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
/** The IČO of the business partner of the run, from the time of day it started; the register of the instance must not know it. */
const PARTNER_ICO = `4${RUN.slice(-6)}2`;
const DUE = '2027-03-31';
const SKIP_PARTNER = 'Naše firma instance je prázdná — obchodní partnery hromadná změna bez ní nemění a scénáře Naši firmu nemění.';
/** The fields of the invoice type of the run, as scenario 33 has them: the business partner comes from IČO dodavatele. */
const INVOICE_FIELDS = [
    { name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false },
    { name: 'IČO odběratele', key: 'customer_ico', data_type: 'text', required: false },
    { name: 'Poznámka', key: 'poznamka', data_type: 'text', required: false },
];
const NOTE = { name: 'Poznámka', key: 'poznamka', data_type: 'text', required: false };
const DUE_FIELD = { name: 'Splatnost', key: 'splatnost', data_type: 'date', required: false };

/** Queue workers this process started (drainQueue); afterAll waits for them. */
const drains: Promise<unknown>[] = [];

function rows(page: Page): Locator {
    return page.locator('table.documents-table tbody');
}

function pick(page: Page, id: number): Locator {
    return page.locator(`table.documents-table input.batch-pick[data-document="${id}"]`);
}

async function idOf(page: Page): Promise<number> {
    const me = await api<{ data: { id: number } }>(page, 'GET', '/me');
    expect(me.status, 'GET /api/me').toBe(200);
    return me.data.data.id;
}

async function createDepartment(admin: Page, name: string): Promise<Department> {
    const created = await api<{ data: { id: number } }>(admin, 'POST', '/departments', { name });
    expect(created.status, `POST /api/departments ${name}: ${JSON.stringify(created.data)}`).toBe(201);
    return { id: created.data.data.id, name };
}

async function createType(admin: Page, name: string, fields: Record<string, unknown>[], counterparties: boolean): Promise<number> {
    const created = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', { name, code: code('hromadne_zmeny'), counterparties, fields });
    expect(created.status, `POST /api/document-types ${name}: ${JSON.stringify(created.data)}`).toBe(201);
    return created.data.data.id;
}

/** The documents of the signed-in user of the page, created through the API in the given order; their ids in that order. */
async function createDocuments(page: Page, typeId: number, departmentId: number, names: string[], metadata: Record<string, unknown> = {}): Promise<number[]> {
    const ids: number[] = [];
    for (const name of names) {
        const created = await api<{ data: { id: number } }>(page, 'POST', '/documents', { document_type_id: typeId, department_id: departmentId, name, metadata });
        expect(created.status, `POST /api/documents ${name}: ${JSON.stringify(created.data)}`).toBe(201);
        ids.push(created.data.data.id);
    }
    return ids;
}

async function documentState(page: Page, id: number): Promise<DocumentState> {
    const answer = await api<{ data: DocumentState }>(page, 'GET', `/documents/${id}`);
    expect(answer.status, `GET /api/documents/${id}`).toBe(200);
    return answer.data.data;
}

async function partnerState(page: Page, id: number): Promise<PartnerState> {
    const answer = await api<{ data: PartnerState }>(page, 'GET', `/documents/${id}/counterparty`);
    expect(answer.status, `GET /api/documents/${id}/counterparty`).toBe(200);
    return answer.data.data;
}

async function overview(page: Page): Promise<Overview> {
    const answer = await api<Overview>(page, 'GET', '/document-batches');
    expect(answer.status, 'GET /api/document-batches').toBe(200);
    return answer.data;
}

/**
 * Naše firma of the instance, read by an administrator: whether it is filled in, its first IČO (the customer of the
 * invoice of the run, '' when it has only a DIČ) and all its numbers (the number of the run must differ from them).
 */
async function ourCompany(admin: Page): Promise<OurCompany> {
    const answer = await api<{ data: { our_company: { ico: string | null; dic: string | null }[] } }>(admin, 'GET', '/admin/settings');
    expect(answer.status, 'GET /api/admin/settings').toBe(200);
    const companies = answer.data.data.our_company;
    return {
        filled: companies.length > 0,
        ico: companies.find((company) => company.ico !== null)?.ico ?? '',
        values: companies.flatMap((company) => [company.ico, company.dic]).filter((value): value is string => value !== null),
    };
}

/**
 * Processes the queue default of the dev instance in this process, asynchronously (php artisan queue:work until it is
 * empty, at most two minutes; the worker of the dev instance keeps running beside it).
 */
function drainQueue(): Promise<unknown> {
    const drain = promisify(execFile)('php', ['artisan', 'queue:work', '--queue=default', '--stop-when-empty', '--tries=3', '--max-time=120'], { cwd: ROOT, timeout: 5 * MINUTE }).catch(() => undefined);
    drains.push(drain);
    return drain;
}

/**
 * Waits until done() holds, at most 10 minutes. The worker of the dev instance does the work; when it has not happened
 * after 30 s this process drains the queue default as well, then again a minute after each drain ended.
 */
async function settle(done: () => Promise<boolean>, what: string): Promise<void> {
    const deadline = Date.now() + WAIT;
    let next = Date.now() + 30_000;
    let draining = false;
    for (;;) {
        if (await done()) return;
        if (Date.now() > deadline) throw new Error(`${what}: nestalo se do 10 minut.`);
        if (!draining && Date.now() > next) {
            draining = true;
            test.info().annotations.push({ type: 'fronta', description: `${what}: po 30 s se nic nestalo, frontu default zpracoval i scénář.` });
            void drainQueue().then(() => {
                draining = false;
                next = Date.now() + MINUTE;
            });
        }
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
}

/** The change once it is no longer queued or running (read through the API by its author). */
async function untilOver(page: Page, id: number): Promise<Detail> {
    const last: { detail?: Detail } = {};
    await settle(async () => {
        const answer = await api<{ data: Detail }>(page, 'GET', `/document-batches/${id}`);
        expect(answer.status, `GET /api/document-batches/${id}`).toBe(200);
        last.detail = answer.data.data;
        return !ACTIVE.includes(answer.data.data.status);
    }, `Hromadná změna #${id} doběhne`);
    return last.detail as Detail;
}

/** Waits until no bulk change of the installation is queued or running (refinement 10: one at a time), at most 10 minutes. */
async function idle(page: Page): Promise<void> {
    await expect.poll(async () => (await overview(page)).active, { timeout: WAIT, intervals: [2000, 5000, 10_000], message: 'Žádná jiná hromadná změna neběží (pojistka 10 minut)' }).toBeNull();
}

/**
 * Opens the list at the address and waits until it (count documents on the page, without a count at least one), the
 * limit of the bulk changes and the user are loaded.
 */
async function openList(page: Page, url: string, count?: number): Promise<void> {
    const limits = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/document-batches' && response.request().method() === 'GET');
    await page.goto(url);
    expect((await limits).status(), 'GET /api/document-batches při otevření stránky').toBe(200);
    if (count === undefined) await expect(rows(page).first()).toBeVisible();
    else await expect(rows(page)).toHaveCount(count);
    await page.waitForLoadState('networkidle');
}

/** Zobrazit náhled in the dialog: the answer of the dry run, shown as the preview step. */
async function dryRun(page: Page): Promise<Preview> {
    const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/document-batches/preview' && response.request().method() === 'POST');
    await page.locator('#batch-dialog-dry-run').click();
    const response = await answered;
    const body = (await response.json()) as { data: Preview };
    expect(response.status(), `POST /api/document-batches/preview: ${JSON.stringify(body)}`).toBe(200);
    await expect(page.locator('#batch-dialog')).toHaveAttribute('data-step', 'preview');
    return body.data;
}

/**
 * Potvrdit in the preview, the confirmation of the application with the count (severity warning) and the answer of the
 * start; it waits first until no other change runs, and when another change started meanwhile (409 batch_running) it
 * waits for it again and confirms once more.
 */
async function confirmChange(page: Page, ask: string, path = '/api/document-batches'): Promise<Started> {
    for (let attempt = 1; attempt <= 3; attempt++) {
        await idle(page);
        const started = page.waitForResponse((response) => new URL(response.url()).pathname === path && response.request().method() === 'POST');
        await page.locator('#batch-dialog-confirm').click();
        await expect(page.locator('#confirm-dialog-message')).toHaveText(ask);
        await expect(page.locator('#confirm-dialog')).toHaveAttribute('data-severity', 'warning');
        await confirmDialog(page);
        const response = await started;
        const body = (await response.json()) as { data: Detail; error?: { code?: string } };
        if (response.status() === 409 && body.error?.code === 'batch_running') {
            test.info().annotations.push({ type: 'hromadná změna', description: 'Mezitím začala jiná hromadná změna (409); scénář počkal a potvrdil znovu.' });
            continue;
        }
        expect([200, 202], `POST ${path}: ${response.status()} ${JSON.stringify(body)}`).toContain(response.status());
        return { status: response.status(), detail: body.data };
    }
    throw new Error('Hromadnou změnu se nepodařilo spustit: třikrát běžela jiná.');
}

/** The change started from the dialog, done: at once (200) or after the queue (202); the dialog shows its end. */
async function finished(page: Page, started: Started, doneText: string): Promise<Detail> {
    const detail = started.status === 200 ? started.detail : await untilOver(page, started.detail.id);
    expect(detail.status, `Hromadná změna #${detail.id} skončila`).toBe('done');
    await expect(page.locator('#batch-state-text')).toHaveText(doneText, { timeout: WAIT });
    return detail;
}

/** The row of a change in the dialog Hromadné změny, opened by the button of the toolbar (no document ticked). */
async function openChanges(page: Page): Promise<Locator> {
    await expect(page.locator('#documents-batch-bar')).toBeHidden();
    await page.locator('#documents-batches').click();
    const dialog = page.locator('#batches-dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

/** Puts the limit of the bulk changes back to the value read at the start, through the API of the panel, only when it differs. */
async function restoreLimit(admin: Page, original: number | null): Promise<void> {
    if (original === null) return;
    if ((await admin.locator('#locale-button').count()) === 0) await admin.goto('/dashboard');
    const now = await api<{ data: { limit: number } }>(admin, 'GET', '/admin/document-batches/settings');
    expect(now.status, 'GET /api/admin/document-batches/settings').toBe(200);
    if (now.data.data.limit === original) return;
    const answer = await api(admin, 'PUT', '/admin/document-batches/settings', { limit: original });
    if (!answer.ok) {
        throw new Error(`The limit of the bulk changes was not restored to ${original}: PUT /api/admin/document-batches/settings answered ${answer.status}; php scripts/scenario-locale.php restore puts it back.`);
    }
}

test.describe.serial('Hromadné změny (milník 31)', () => {
    let adminPage: Page | undefined;
    let authorPage: Page | undefined;
    let colleaguePage: Page | undefined;
    let approverPage: Page | undefined;
    let fielderPage: Page | undefined;
    let moverPage: Page | undefined;
    let hiddenPage: Page | undefined;
    let originalLimit: number | null = null;
    let ours: OurCompany = { filled: false, ico: '', values: [] };
    let invoiceType = 0;
    let dueType = 0;
    let authorId = 0;
    const departments: Record<'a' | 'b' | 'w' | 's' | 'm', Department> = { a: { id: 0, name: '' }, b: { id: 0, name: '' }, w: { id: 0, name: '' }, s: { id: 0, name: '' }, m: { id: 0, name: '' } };

    const runAdmin: ScenarioUser = { name: uid('Správce hromadných změn'), email: scenarioEmail('admin') };
    const author: ScenarioUser = { name: uid('Účetní hromadných změn'), email: scenarioEmail('ucetni') };
    const colleague: ScenarioUser = { name: uid('Kolega hromadných změn'), email: scenarioEmail('kolega') };
    const approver: ScenarioUser = { name: uid('Schvalovatel hromadných změn'), email: scenarioEmail('schvalovatel') };
    const fielder: ScenarioUser = { name: uid('Referent splatností'), email: scenarioEmail('referent') };
    const mover: ScenarioUser = { name: uid('Referent stěhování dokladů'), email: scenarioEmail('stehovani') };
    const hidden: ScenarioUser = { name: uid('Uživatel bez typu splatností'), email: scenarioEmail('bez-typu') };
    const invoiceTypeName = uid('Faktura hromadných změn');
    const dueTypeName = uid('Doklad se splatností');
    const authorRole = uid('Role hromadných změn');
    const hiddenRole = uid('Role bez typu splatností');
    const partnerName = `${uid('Dodavatel hromadných změn')} s.r.o.`;
    const sc200 = { names: [uid('Koncept k přeřazení 1'), uid('Koncept k přeřazení 2'), uid('Koncept k přeřazení 3')], ids: [] as number[], batch: 0, undo: 0 };
    const sc201 = { concept: uid('Koncept se schvalováním'), approved: uid('Schválený doklad'), submitted: uid('Odeslaný doklad'), foreign: uid('Koncept kolegy'), partnerDoc: uid('Faktura dodavatele běhu'), ids: {} as Record<string, number>, partner: 0, batch: 0 };
    const sc202 = { old: [] as number[], current: [] as number[] };

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(6 * MINUTE);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUsers([colleague, approver, fielder, mover]);
        adminPage = await pageAs(browser, baseURL, runAdmin);
        const settings = await api<{ data: { limit: number } }>(adminPage, 'GET', '/admin/document-batches/settings');
        expect(settings.status, 'GET /api/admin/document-batches/settings').toBe(200);
        originalLimit = settings.data.data.limit;
        ours = await ourCompany(adminPage);
        departments.a = await createDepartment(adminPage, uid('Středisko A hromadných změn'));
        departments.b = await createDepartment(adminPage, uid('Středisko B hromadných změn'));
        departments.w = await createDepartment(adminPage, uid('Středisko se schvalováním'));
        departments.s = await createDepartment(adminPage, uid('Středisko splatností'));
        departments.m = await createDepartment(adminPage, uid('Středisko velké změny'));
        invoiceType = await createType(adminPage, invoiceTypeName, INVOICE_FIELDS, true);
        dueType = await createType(adminPage, dueTypeName, [NOTE], false);
        runRole(author, authorRole, [invoiceType], { seesAllDocuments: true });
        runRole(hidden, hiddenRole, [invoiceType], { seesAllDocuments: true });
        authorPage = await pageAs(browser, baseURL, author);
        colleaguePage = await pageAs(browser, baseURL, colleague);
        approverPage = await pageAs(browser, baseURL, approver);
        fielderPage = await pageAs(browser, baseURL, fielder);
        moverPage = await pageAs(browser, baseURL, mover);
        hiddenPage = await pageAs(browser, baseURL, hidden);
        authorId = await idOf(authorPage);
        const workflow = await api(adminPage, 'PUT', `/departments/${departments.w.id}/workflow`, { levels: [{ level_order: 1, name: uid('Schválení hromadných změn'), approvers: [await idOf(approverPage)] }] });
        expect(workflow.status, `PUT /api/departments/${departments.w.id}/workflow: ${JSON.stringify(workflow.data)}`).toBe(200);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        if (adminPage) await restoreLimit(adminPage, originalLimit).catch((error: unknown) => errors.push(error));
        await Promise.allSettled(drains);
        for (const page of [hiddenPage, moverPage, fielderPage, approverPage, colleaguePage, authorPage, adminPage]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-200 autor ve filtru oddělení A zaškrtne své tři koncepty, „Změnit oddělení“ na B s náhledem „Změní se: 3“ a potvrzením „Změnit oddělení u 3 dokladů?“ dá „Změněno: 3“; detail ukáže oddělení B a štítek „Hromadná změna“ v historii; anglicky „Change department“, „3 documents“, „Bulk change“', async () => {
        test.setTimeout(8 * MINUTE);
        const page = authorPage!;
        sc200.ids = await createDocuments(page, invoiceType, departments.a.id, sc200.names);

        await openList(page, '/documents', 3);
        await page.locator('#filter-department').selectOption({ label: departments.a.name });
        await page.getByRole('button', { name: 'Filtrovat', exact: true }).click();
        await expect(rows(page)).toHaveCount(3);
        await expect(page.locator('#documents-batch-bar')).toBeHidden();
        for (const id of sc200.ids) await pick(page, id).check();
        await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno: 3');
        await expect(page.locator('#documents-batch-department')).toHaveText('Změnit oddělení');
        await page.locator('#documents-batch-department').click();
        await expect(page.locator('#batch-dialog-title')).toHaveText('Změnit oddělení');
        await expect(page.locator('#batch-dialog-scope')).toHaveText('Vybráno: 3 doklady');
        await page.locator('#batch-department').selectOption({ label: departments.b.name });
        const preview = await dryRun(page);
        expect(preview).toMatchObject({ total: 3, not_found: 0, change: 3, unchanged: 0, expected_count: 3 });
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 3');
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 0');
        await expect(page.locator('#batch-preview-change li')).toHaveText(sc200.names);

        const detail = await finished(page, await confirmChange(page, 'Změnit oddělení u 3 dokladů?'), 'Dokončeno');
        sc200.batch = detail.id;
        expect(detail.counts).toEqual({ changed: 3, unchanged: 0, skipped: {} });
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Změněno: 3', 'Beze změny: 0', 'Přeskočeno: 0']);
        await expect(page.locator('#batch-dialog-summary')).toHaveText(`Oddělení → ${departments.b.name}`);
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await expect(page.locator('#documents-batch-bar'), 'Po změně se výběr zruší').toBeHidden();
        await expect(rows(page), 'Seznam se načte znovu: přeřazené doklady filtru oddělení A už neodpovídají').toHaveCount(0);

        await page.goto(`/documents/${sc200.ids[0]}`);
        await expect(page.locator('.details dd').filter({ hasText: departments.b.name })).toBeVisible();
        await expect(page.locator('#history-panel li[data-event="document.updated"] .batch-chip')).toHaveText('Hromadná změna');
        for (const id of sc200.ids) expect((await documentState(page, id)).department.id, `Doklad ${id} je v oddělení B`).toBe(departments.b.id);

        const back = await useLocale(page, 'en');
        await openList(page, `/documents?department_id=${departments.b.id}`, 3);
        for (const id of sc200.ids) await pick(page, id).check();
        await expect(page.locator('#documents-batch-count')).toHaveText('Selected: 3');
        await expect(page.locator('#documents-batch-department')).toHaveText('Change department');
        await page.locator('#documents-batch-department').click();
        await expect(page.locator('#batch-dialog-title')).toHaveText('Change department');
        await expect(page.locator('#batch-dialog-scope')).toHaveText('Selected: 3 documents');
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await expect(page.locator('#documents-batch-count'), 'Zavření dialogu bez spuštění výběr nechá').toHaveText('Selected: 3');
        await page.goto(`/documents/${sc200.ids[0]}`);
        await expect(page.locator('#history-panel li[data-event="document.updated"] .batch-chip')).toHaveText('Bulk change');
        await back();
    });

    test('SC-201 smíšený výběr: koncept, schválený a odeslaný doklad autora a koncept kolegy; změna oddělení ukáže „Změní se: 1“ a přeskočené „Doklad je ve schvalování nebo schválený: 2“ a „Cizí doklad: 1“ s názvy; „Nastavit partnera“ (partner běhu) změní 3 a cizí přeskočí; anglicky důvody přeskočení', async () => {
        test.setTimeout(10 * MINUTE);
        const page = authorPage!;
        const ids = sc201.ids;
        [ids.concept, ids.approved, ids.submitted] = await createDocuments(page, invoiceType, departments.w.id, [sc201.concept, sc201.approved, sc201.submitted]);
        [ids.foreign] = await createDocuments(colleaguePage!, invoiceType, departments.w.id, [sc201.foreign]);
        for (const id of [ids.approved, ids.submitted]) {
            const submitted = await api<{ data: { status: string } }>(page, 'POST', `/documents/${id}/submit`);
            expect(submitted.status, `POST /api/documents/${id}/submit: ${JSON.stringify(submitted.data)}`).toBe(200);
        }
        const approval = await api<{ data: { rounds: { steps: { id: number; can_decide: boolean }[] }[] } }>(approverPage!, 'GET', `/documents/${ids.approved}/approval`);
        expect(approval.status, `GET /api/documents/${ids.approved}/approval`).toBe(200);
        const step = approval.data.data.rounds[approval.data.data.rounds.length - 1]?.steps.find((item) => item.can_decide);
        expect(step, 'Schvalovatel běhu o dokladu rozhoduje').toBeTruthy();
        const approved = await api<{ data: { status: string } }>(approverPage!, 'POST', `/documents/${ids.approved}/approval/steps/${step?.id ?? 0}/approve`, {});
        expect(approved.status, `Schválení dokladu ${ids.approved}: ${JSON.stringify(approved.data)}`).toBe(200);
        expect([(await documentState(page, ids.approved)).status, (await documentState(page, ids.submitted)).status]).toEqual(['approved', 'in_approval']);

        if (ours.filled) {
            expect(ours.values.map((value) => value.replace(/^CZ/, '')), `IČO běhu ${PARTNER_ICO} je číslo Naší firmy instance`).not.toContain(PARTNER_ICO);
            const known = await api<{ data: { id: number }[] }>(adminPage!, 'GET', `/counterparties?q=${PARTNER_ICO}`);
            expect(known.data.data.map((party) => party.id), `IČO běhu ${PARTNER_ICO} už na instanci patří obchodnímu partnerovi`).toEqual([]);
            [ids.partnerDoc] = await createDocuments(page, invoiceType, departments.b.id, [sc201.partnerDoc], { supplier_ico: PARTNER_ICO, ...(ours.ico === '' ? {} : { customer_ico: ours.ico }) });
            await settle(async () => (await partnerState(page, ids.partnerDoc)).state === 'auto', 'Obchodní partner dokladu běhu se spočítá podle IČO');
            const found = await api<{ data: { id: number }[] }>(page, 'GET', `/counterparties?q=${PARTNER_ICO}`);
            expect(found.data.data, `Obchodní partner s IČO ${PARTNER_ICO}`).toHaveLength(1);
            sc201.partner = found.data.data[0].id;
            const named = await api(page, 'PUT', `/counterparties/${sc201.partner}`, { name: partnerName });
            expect(named.status, `PUT /api/counterparties/${sc201.partner}: ${JSON.stringify(named.data)}`).toBe(200);
        }

        await openList(page, `/documents?department_id=${departments.w.id}`, 4);
        await page.locator('#documents-select-page').check();
        await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno: 4');
        await page.locator('#documents-batch-department').click();
        await page.locator('#batch-department').selectOption({ label: departments.a.name });
        const moved = await dryRun(page);
        expect(moved).toMatchObject({ total: 4, not_found: 0, change: 1, unchanged: 0, skipped: { forbidden: 1, state: 2 } });
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 1');
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 3');
        await expect(page.locator('#batch-preview-reasons [data-reason="state"]')).toHaveText('Doklad je ve schvalování nebo schválený: 2');
        await expect(page.locator('#batch-preview-reasons [data-reason="forbidden"]')).toHaveText('Cizí doklad: 1');
        await expect(page.locator('#batch-preview-change li')).toHaveText([sc201.concept]);
        for (const [id, name, reason] of [[ids.approved, sc201.approved, 'Doklad je ve schvalování nebo schválený'], [ids.submitted, sc201.submitted, 'Doklad je ve schvalování nebo schválený'], [ids.foreign, sc201.foreign, 'Cizí doklad']] as const) {
            const item = page.locator(`#batch-preview-skipped li[data-document="${id}"]`);
            await expect(item.locator('.related-name')).toHaveText(name);
            await expect(item.locator('.hint')).toHaveText(reason);
        }
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await expect(page.locator('#documents-batch-count'), 'Zrušený náhled výběr nechá').toHaveText('Vybráno: 4');

        if (!ours.filled) {
            test.info().annotations.push({ type: 'přeskočeno', description: `Nastavit partnera: ${SKIP_PARTNER}` });
            await expect(page.locator('#documents-batch-counterparty'), 'Bez Naší firmy se akce Obchodní partner nenabízí').toBeHidden();
        } else {
            await expect(page.locator('#documents-batch-counterparty')).toHaveText('Obchodní partner');
            await page.locator('#documents-batch-counterparty').click();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Obchodní partner');
            await expect(page.locator('#batch-partner-set')).toBeChecked();
            await page.locator('#batch-counterparty').fill(PARTNER_ICO);
            const option = page.locator(`#batch-counterparty-options li[data-option="${sc201.partner}"]`);
            await expect(option).toBeVisible();
            await option.click();
            await expect(page.locator('#batch-counterparty-chosen')).toHaveText(partnerName);
            const partner = await dryRun(page);
            expect(partner).toMatchObject({ total: 4, change: 3, unchanged: 0, skipped: { forbidden: 1 } });
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 3');
            await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 1');
            await expect(page.locator('#batch-preview-reasons [data-reason="forbidden"]')).toHaveText('Cizí doklad: 1');
            await expect(page.locator(`#batch-preview-skipped li[data-document="${ids.foreign}"] .related-name`)).toHaveText(sc201.foreign);

            const detail = await finished(page, await confirmChange(page, 'Nastavit obchodního partnera u 3 dokladů?'), 'Dokončeno');
            sc201.batch = detail.id;
            expect(detail.counts).toEqual({ changed: 3, unchanged: 0, skipped: { forbidden: 1 } });
            await expect(page.locator('#batch-result-counts li')).toHaveText(['Změněno: 3', 'Beze změny: 0', 'Přeskočeno: 1']);
            await expect(page.locator('#batch-dialog-summary')).toHaveText(`Obchodní partner → ${partnerName}`);
            await page.locator('#batch-dialog-close').click();
            await expect(page.locator('#batch-dialog')).toBeHidden();
            for (const id of [ids.concept, ids.approved, ids.submitted]) {
                const state = await partnerState(page, id);
                expect([state.state, state.counterparties.map((party) => party.id)], `Doklad ${id} má ručně vybraného partnera běhu v každém stavu`).toEqual(['manual', [sc201.partner]]);
            }
            expect((await partnerState(page, ids.foreign)).state, 'Cizí doklad se nezměnil').not.toBe('manual');
        }

        const back = await useLocale(page, 'en');
        await openList(page, `/documents?department_id=${departments.w.id}`, 4);
        await page.locator('#documents-select-page').check();
        await page.locator('#documents-batch-department').click();
        await page.locator('#batch-department').selectOption({ label: departments.a.name });
        await dryRun(page);
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Will be skipped: 3');
        await expect(page.locator('#batch-preview-reasons [data-reason="state"]')).toHaveText('The document is in approval or approved: 2');
        await expect(page.locator('#batch-preview-reasons [data-reason="forbidden"]')).toHaveText('Someone else\'s document: 1');
        await expect(page.locator(`#batch-preview-skipped li[data-document="${ids.foreign}"] .hint`)).toHaveText('Someone else\'s document');
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await back();
    });

    test('SC-202 hodnota pole: typ běhu ve dvou verzích (Splatnost jen v novější), 26 dokladů ve filtru typu, zaškrtávátko stránky a „Vybrat všech 26 dokladů podle filtru“; náhled přeskočí starší verzi „Pole v této verzi typu není“, doklady novější verze mají datum; anglicky „Change field value“ s „Clear the value“ pole odebere', async () => {
        test.setTimeout(10 * MINUTE);
        const page = fielderPage!;
        const limit = (await overview(page)).meta.limit;
        test.skip(limit < 26, `Limit hromadných změn instance je ${limit}; „Vybrat všech 26“ potřebuje aspoň 26 a mimo SC-205 scénáře limit nemění.`);
        const name = (index: number) => uid(`Splatnost ${LETTERS} ${String(index).padStart(2, '0')}`);
        const oldNames = [1, 2, 3].map(name);
        sc202.old = await createDocuments(page, dueType, departments.s.id, oldNames, { poznamka: 'starší verze' });
        const versioned = await api(adminPage!, 'PUT', `/document-types/${dueType}`, { name: dueTypeName, fields: [NOTE, DUE_FIELD] });
        expect(versioned.status, `PUT /api/document-types/${dueType}: ${JSON.stringify(versioned.data)}`).toBe(200);
        sc202.current = await createDocuments(page, dueType, departments.s.id, Array.from({ length: 23 }, (_, index) => name(index + 4)), { poznamka: 'novější verze' });
        const [older, newer] = [await documentState(page, sc202.old[0]), await documentState(page, sc202.current[0])];
        expect(newer.type_version, 'Doklady jsou ve dvou verzích typu').toBe(older.type_version + 1);

        await openList(page, `/documents?document_type_id=${dueType}`, 25);
        await page.locator('#documents-select-page').check();
        await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno: 25');
        await expect(page.locator('#documents-batch-all')).toHaveText('Vybrat všech 26 dokladů podle filtru');
        await page.locator('#documents-batch-all').click();
        await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno všech 26 dokladů podle filtru');
        await expect(page.locator('#documents-batch-field')).toHaveText('Změnit hodnotu pole');
        await page.locator('#documents-batch-field').click();
        await expect(page.locator('#batch-dialog-title')).toHaveText('Změnit hodnotu pole');
        await expect(page.locator('#batch-dialog-scope')).toHaveText('Vybráno všech 26 dokladů podle filtru');
        await expect(page.locator('#batch-field-type')).toHaveText(`Pole typu ${dueTypeName}`);
        await page.locator('#batch-field').selectOption('splatnost');
        await page.locator('#batch-value').fill(DUE);
        const preview = await dryRun(page);
        expect(preview).toMatchObject({ total: 26, not_found: 0, change: 23, unchanged: 0, skipped: { field_missing: 3 }, expected_count: 26 });
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 23');
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 3');
        await expect(page.locator('#batch-preview-reasons [data-reason="field_missing"]')).toHaveText('Pole v této verzi typu není: 3');
        await expect(page.locator('#batch-preview-skipped li .related-name')).toHaveText(oldNames);

        const detail = await finished(page, await confirmChange(page, 'Změnit hodnotu pole u 23 dokladů?'), 'Dokončeno');
        expect(detail.counts).toEqual({ changed: 23, unchanged: 0, skipped: { field_missing: 3 } });
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Změněno: 23', 'Beze změny: 0', 'Přeskočeno: 3']);
        await expect(page.locator('#batch-dialog-summary')).toHaveText(`Splatnost → ${DUE}`);
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        for (const id of sc202.current) expect((await documentState(page, id)).metadata.splatnost, `Doklad ${id} novější verze má splatnost`).toBe(DUE);
        for (const id of sc202.old) expect((await documentState(page, id)).metadata, `Doklad ${id} starší verze pole nemá`).not.toHaveProperty('splatnost');

        const back = await useLocale(page, 'en');
        await openList(page, `/documents?document_type_id=${dueType}`, 25);
        await page.locator('#documents-select-page').check();
        await expect(page.locator('#documents-batch-all')).toHaveText('Select all 26 documents by the filter');
        await page.locator('#documents-batch-all').click();
        await expect(page.locator('#documents-batch-count')).toHaveText('All 26 documents selected by the filter');
        await expect(page.locator('#documents-batch-field')).toHaveText('Change field value');
        await page.locator('#documents-batch-field').click();
        await expect(page.locator('#batch-dialog-title')).toHaveText('Change field value');
        await page.locator('#batch-field').selectOption('splatnost');
        await expect(page.locator('label.batch-clear')).toHaveText('Clear the value');
        await page.locator('#batch-clear').check();
        await expect(page.locator('#batch-value')).toBeDisabled();
        const cleared = await dryRun(page);
        expect(cleared).toMatchObject({ total: 26, change: 23, unchanged: 0, skipped: { field_missing: 3 } });
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 23');
        await expect(page.locator('#batch-preview-reasons [data-reason="field_missing"]')).toHaveText('The field is not in this version of the type: 3');
        await finished(page, await confirmChange(page, 'Change the field value of 23 documents?'), 'Done');
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Changed: 23', 'Unchanged: 0', 'Skipped: 3']);
        await expect(page.locator('#batch-dialog-summary')).toHaveText('Splatnost → clear the value');
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        for (const id of sc202.current) expect((await documentState(page, id)).metadata, `Doklad ${id}: vymazané pole zmizí`).not.toHaveProperty('splatnost');
        await back();
    });

    test('SC-203 vrácení: autor jeden doklad ze SC-200 ručně přeřadí v detailu; bez zaškrtnutí otevře „Hromadné změny“, „Vrátit tuto změnu“ ukáže „Vrátí se: 2“ a přeskočený „Doklad se od změny změnil“; dva doklady jsou zpět v oddělení A se štítkem „Vrácení hromadné změny“ a podruhé vrátit nejde; vrácení partnera ze SC-201 vrátí automatiku; anglicky „Undo this change“', async () => {
        test.setTimeout(10 * MINUTE);
        const page = authorPage!;
        const [manual, ...rest] = sc200.ids;
        await page.goto(`/documents/${manual}/edit`);
        await page.locator('#document-department').selectOption({ label: departments.w.name });
        await page.getByRole('button', { name: 'Uložit', exact: true }).click();
        await page.waitForURL(new RegExp(`/documents/${manual}$`));
        await expect(page.locator('.details dd').filter({ hasText: departments.w.name })).toBeVisible();

        await openList(page, '/documents');
        const dialog = await openChanges(page);
        await expect(page.locator('#batches-dialog-title')).toHaveText('Hromadné změny');
        await expect(page.locator('#batches-dialog-hint')).toHaveText('Vašich posledních 20 změn.');
        const row = dialog.locator(`li.batch-change[data-batch="${sc200.batch}"]`);
        await expect(row.locator('.related-name')).toHaveText(`Oddělení → ${departments.b.name}`);
        await expect(row.locator('.batch-status').first()).toHaveText('Dokončeno');
        await expect(row.locator('.batch-change-counts')).toHaveText('Změněno: 3 · Beze změny: 0 · Přeskočeno: 0');
        await expect(row.locator('.batch-change-undo')).toHaveText('Vrátit tuto změnu');
        const undoPreview = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/document-batches/preview' && response.request().method() === 'POST');
        await row.locator('.batch-change-undo').click();
        expect((await undoPreview).status(), 'Náhled vrácení').toBe(200);
        await expect(dialog).toBeHidden();
        await expect(page.locator('#batch-dialog-title')).toHaveText('Vrátit tuto změnu');
        await expect(page.locator('#batch-dialog')).toHaveAttribute('data-step', 'preview');
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Vrátí se: 2');
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 1');
        await expect(page.locator('#batch-preview-reasons [data-reason="changed_since"]')).toHaveText('Doklad se od změny změnil: 1');
        await expect(page.locator(`#batch-preview-skipped li[data-document="${manual}"] .related-name`)).toHaveText(sc200.names[0]);

        const undone = await finished(page, await confirmChange(page, 'Vrátit změnu u 2 dokladů?', `/api/document-batches/${sc200.batch}/undo`), 'Dokončeno');
        sc200.undo = undone.id;
        expect([undone.undo_of, undone.counts]).toEqual([sc200.batch, { changed: 2, unchanged: 0, skipped: { changed_since: 1 } }]);
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Vráceno: 2', 'Beze změny: 0', 'Přeskočeno: 1']);
        await expect(page.locator('#batch-dialog-summary')).toHaveText(`Vrácení: Oddělení → ${departments.b.name}`);
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        for (const id of rest) expect((await documentState(page, id)).department.id, `Doklad ${id} je zpět v oddělení A`).toBe(departments.a.id);
        expect((await documentState(page, manual)).department.id, 'Ručně přeřazený doklad zůstal, kam ho autor dal').toBe(departments.w.id);
        await page.goto(`/documents/${rest[0]}`);
        await expect(page.locator('#history-panel .batch-chip')).toHaveText(['Vrácení hromadné změny', 'Hromadná změna']);

        await openList(page, '/documents');
        const again = await openChanges(page);
        const original = again.locator(`li.batch-change[data-batch="${sc200.batch}"]`);
        await expect(original.locator('.batch-status').nth(1)).toHaveText('Vráceno');
        await expect(original.locator('.batch-change-undo'), 'Změnu jde vrátit jen jednou').toBeHidden();
        await expect(again.locator(`li.batch-change[data-batch="${sc200.undo}"] .related-name`)).toHaveText(`Vrácení: Oddělení → ${departments.b.name}`);
        await expect(again.locator(`li.batch-change[data-batch="${sc200.undo}"] .batch-change-undo`), 'Vrácení samo vrátit nejde').toBeHidden();
        await page.locator('#batches-dialog-close').click();
        await expect(again).toBeHidden();
        const refused = await api(page, 'POST', '/document-batches/preview', { undo_of: sc200.batch });
        expect(refused.status, 'Druhý náhled vrácení').toBe(409);
        expect(JSON.stringify(refused.data)).toContain('undo_not_allowed');

        if (sc201.batch === 0) {
            test.info().annotations.push({ type: 'přeskočeno', description: `Vrácení partnera: ${SKIP_PARTNER}` });
            return;
        }
        const back = await useLocale(page, 'en');
        await openList(page, '/documents');
        const list = await openChanges(page);
        await expect(page.locator('#batches-dialog-title')).toHaveText('Bulk changes');
        const partnerRow = list.locator(`li.batch-change[data-batch="${sc201.batch}"]`);
        await expect(partnerRow.locator('.related-name')).toHaveText(`Business partner → ${partnerName}`);
        await expect(partnerRow.locator('.batch-change-undo')).toHaveText('Undo this change');
        const partnerPreview = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/document-batches/preview' && response.request().method() === 'POST');
        await partnerRow.locator('.batch-change-undo').click();
        expect((await partnerPreview).status(), 'Náhled vrácení partnera').toBe(200);
        await expect(page.locator('#batch-dialog-title')).toHaveText('Undo this change');
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will be undone: 3');
        await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Will be skipped: 0');
        const partnerUndo = await finished(page, await confirmChange(page, 'Undo the change of 3 documents?', `/api/document-batches/${sc201.batch}/undo`), 'Done');
        expect(partnerUndo.counts).toEqual({ changed: 3, unchanged: 0, skipped: {} });
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Undone: 3', 'Unchanged: 0', 'Skipped: 0']);
        await expect(page.locator('#batch-dialog-summary')).toHaveText(`Undo: Business partner → ${partnerName}`);
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await back();
        for (const id of [sc201.ids.concept, sc201.ids.approved, sc201.ids.submitted]) {
            const state = await partnerState(page, id);
            expect([state.state === 'manual', state.counterparties], `Doklad ${id} má zase automaticky určené partnery (bez IČO žádné)`).toEqual([false, []]);
        }
    });

    test('SC-204 velká změna: 60 konceptů podle filtru oddělení jde do fronty a odpoví „Čeká na zpracování“ nebo „Zpracováno N z 60“; stránka ukazuje průběh až do „Změněno: 60“, znovu otevřená stránka bez výběru ukáže pruh, běží-li změna ještě, a výsledek je v „Hromadných změnách“; anglicky „Waiting for processing“', async () => {
        test.setTimeout(20 * MINUTE);
        const page = moverPage!;
        const meta = (await overview(page)).meta;
        test.skip(meta.limit < 60, `Limit hromadných změn instance je ${meta.limit}; 60 dokladů najednou nejde a mimo SC-205 scénáře limit nemění.`);
        await createDocuments(page, dueType, departments.m.id, Array.from({ length: 60 }, (_, index) => uid(`Spis k přestěhování ${String(index + 1).padStart(2, '0')}`)));

        await openList(page, `/documents?department_id=${departments.m.id}`, 25);
        await page.locator('#documents-select-page').check();
        await expect(page.locator('#documents-batch-all')).toHaveText('Vybrat všech 60 dokladů podle filtru');
        await page.locator('#documents-batch-all').click();
        await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno všech 60 dokladů podle filtru');
        await page.locator('#documents-batch-department').click();
        await page.locator('#batch-department').selectOption({ label: departments.b.name });
        const preview = await dryRun(page);
        expect(preview).toMatchObject({ total: 60, not_found: 0, change: 60, unchanged: 0, expected_count: 60 });
        await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 60');
        await expect(page.locator('#batch-preview-queue')).toHaveText(`Víc než ${meta.sync_max} dokladů se zpracuje po částech ve frontě úloh; průběh uvidíte nad seznamem.`);

        const english = await page.context().newPage();
        const back = await useLocale(english, 'en');
        await page.evaluate(() => {
            const seen: string[] = [];
            (window as unknown as { batchTexts: string[] }).batchTexts = seen;
            const dialog = document.getElementById('batch-dialog');
            if (dialog === null) return;
            new MutationObserver(() => {
                const text = document.getElementById('batch-state-text')?.textContent?.trim() ?? '';
                if (text !== '' && seen[seen.length - 1] !== text) seen.push(text);
            }).observe(dialog, { subtree: true, childList: true, characterData: true });
        });
        const started = await confirmChange(page, 'Změnit oddělení u 60 dokladů?');
        expect(started.status, 'Změna nad 50 dokladů jde do fronty (202)').toBe(202);
        expect(ACTIVE, 'Odpověď nese čekající nebo běžící změnu').toContain(started.detail.status);
        const id = started.detail.id;
        const over = untilOver(page, id);
        over.catch(() => undefined);

        const strip = english.locator('#documents-batch-progress');
        const stripState = english.locator('#documents-batch-progress-state');
        const loaded = english.waitForResponse((response) => new URL(response.url()).pathname === '/api/document-batches' && response.request().method() === 'GET');
        await english.goto('/documents');
        const listed = (await (await loaded).json()) as Overview;
        const own = listed.data.find((item) => item.id === id);
        if (own !== undefined && ACTIVE.includes(own.status)) {
            await expect(strip, 'Znovu otevřená stránka bez výběru ukáže pruh běžící změny').toHaveAttribute('data-batch', String(id));
            await expect(stripState).toHaveText(/^(Waiting for processing|\d+ of 60 processed|The bulk change has finished\. Changed: 60 · Unchanged: 0 · Skipped: 0)$/);
            test.info().annotations.push({ type: 'pruh', description: `Po novém otevření: ${await stripState.textContent()}` });
            await expect(stripState).toHaveText('The bulk change has finished. Changed: 60 · Unchanged: 0 · Skipped: 0', { timeout: WAIT });
        } else {
            test.info().annotations.push({ type: 'pruh', description: 'Změna doběhla dřív, než se stránka znovu otevřela; pruh se proto neukázal.' });
            await expect(strip).toBeHidden();
        }

        const detail = await over;
        expect([detail.status, detail.counts]).toEqual(['done', { changed: 60, unchanged: 0, skipped: {} }]);
        await expect(page.locator('#batch-state-text')).toHaveText('Dokončeno', { timeout: WAIT });
        await expect(page.locator('#batch-result-counts li')).toHaveText(['Změněno: 60', 'Beze změny: 0', 'Přeskočeno: 0']);
        const seen = await page.evaluate(() => (window as unknown as { batchTexts?: string[] }).batchTexts ?? []);
        test.info().annotations.push({ type: 'průběh', description: seen.join(' → ') });
        expect(seen.some((text) => /^(Čeká na zpracování|Zpracováno \d+ z 60)$/.test(text)), `Dialog ukázal čekání nebo průběh (${seen.join(' → ')})`).toBe(true);
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await expect(page.locator('#documents-batch-progress-state')).toHaveText('Hromadná změna doběhla. Změněno: 60 · Beze změny: 0 · Přeskočeno: 0');
        await back();
        await english.close();

        await openList(page, `/documents?department_id=${departments.b.id}`, 25);
        await expect(page.locator('#documents-batch-progress'), 'Doběhlá změna se po novém otevření stránky v pruhu neukazuje').toBeHidden();
        const list = await openChanges(page);
        const row = list.locator(`li.batch-change[data-batch="${id}"]`);
        await expect(row.locator('.related-name')).toHaveText(`Oddělení → ${departments.b.name}`);
        await expect(row.locator('.batch-status').first()).toHaveText('Dokončeno');
        await expect(row.locator('.batch-change-counts')).toHaveText('Změněno: 60 · Beze změny: 0 · Přeskočeno: 0');
        await page.locator('#batches-dialog-close').click();
        const moved = await api<{ meta: { total: number } }>(page, 'GET', `/documents?department_id=${departments.b.id}&per_page=1`);
        expect(moved.data.meta.total, 'Všech 60 dokladů je v novém oddělení').toBe(60);
    });

    test('SC-205 limit a výběr: správce v Nastavení vidí panel „Hromadné změny“ a nastaví 10; uživatel s 26 doklady ve filtru zaškrtne 10, jedenáctý nejde a lišta řekne „Najednou jde změnit nejvýš 10 dokladů“, stránka se nezaškrtne a „Vybrat všech 26“ se nenabídne; bez filtru a s hledaným textem se „Vybrat všech N“ nenabídne (anglicky); limit se vrátí', async () => {
        test.setTimeout(10 * MINUTE);
        const admin = adminPage!;
        test.skip(sc202.current.length === 0, 'SC-202 se přeskočilo, 26 dokladů ve filtru typu chybí.');
        await admin.goto('/settings');
        const panel = admin.locator('#setting-document-batches');
        await expect(panel.locator('h3')).toHaveText('Hromadné změny');
        await expect(panel.locator('label[for="document-batches-limit"]')).toHaveText('Nejvýš dokladů v jedné změně');
        const limit = admin.locator('#document-batches-limit');
        await expect(limit).toHaveValue(String(originalLimit));
        await expect(admin.locator('#document-batches-limit-help')).toHaveText('Celé číslo od 1 do 1000, výchozí 500. Velká změna běží po částech ve frontě úloh.');
        try {
            const saved = admin.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/document-batches/settings' && response.request().method() === 'PUT');
            await limit.fill('10');
            await limit.blur();
            expect((await saved).status(), 'PUT /api/admin/document-batches/settings').toBe(200);
            await expect(admin.locator('.success')).toBeVisible();

            const page = fielderPage!;
            const count = page.locator('#documents-batch-count');
            const note = page.locator('#documents-batch-note');
            await openList(page, `/documents?document_type_id=${dueType}`, 25);
            expect((await overview(page)).meta.limit, 'Běžný uživatel čte limit z přehledu změn').toBe(10);
            await page.locator('#documents-select-page').click();
            await expect(page.locator('#documents-select-page'), 'Stránka nad limitem nezaškrtne nic').not.toBeChecked();
            await expect(count).toHaveText('Vybráno: 0');
            await expect(note).toHaveText('Najednou jde změnit nejvýš 10 dokladů.');
            const boxes = page.locator('table.documents-table input.batch-pick');
            for (let index = 0; index < 10; index++) await boxes.nth(index).check();
            await expect(count).toHaveText('Vybráno: 10');
            await expect(boxes.nth(10), 'Jedenáctý doklad zaškrtnout nejde').toBeDisabled();
            await expect(note).toHaveText('Najednou jde změnit nejvýš 10 dokladů.');
            await expect(page.locator('#documents-batch-all'), '„Vybrat všech 26“ se nad limitem nenabídne').toBeHidden();
            await page.locator('#documents-select-page').click();
            await expect(count, 'Stránka, která se do limitu nevejde, výběr nezmění').toHaveText('Vybráno: 10');

            const roomy = Math.max(originalLimit ?? 30, 30);
            const opened = await api(admin, 'PUT', '/admin/document-batches/settings', { limit: roomy });
            expect(opened.status, `Limit ${roomy} pro zbytek scénáře`).toBe(200);
            const back = await useLocale(page, 'en');
            await openList(page, '/documents', 25);
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Selected: 25');
            await expect(page.locator('#documents-batch-all'), 'Bez podmínky filtru se „Vybrat všech N“ nenabídne').toBeHidden();
            await expect(note).toHaveText('Without a condition of the filter, all documents cannot be selected. Narrow the list by at least one condition.');
            await page.locator('#topsearch-q').fill(LETTERS);
            await page.locator('#topsearch-q').press('Enter');
            await expect(page.locator('#documents-batch-bar'), 'Nové hledání výběr zruší').toBeHidden();
            await expect(rows(page)).toHaveCount(25);
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Selected: 25');
            await expect(page.locator('#documents-batch-all'), 'S hledaným textem se „Vybrat všech N“ nenabídne').toBeHidden();
            await expect(note).toHaveText('With a searched text, only ticked documents can be selected.');
            await back();
        } finally {
            await restoreLimit(admin, originalLimit);
        }
        await admin.goto('/settings');
        await expect(admin.locator('#document-batches-limit'), 'Limit je zpět na původní hodnotě').toHaveValue(String(originalLimit));
    });

    test('SC-206 soukromí: uživatel s rolí bez typu splatností pošle doklad toho typu a náhled řekne jen „Nenalezeno: 1“ bez názvu; kolega dostane na cizí změnu 404 a v „Hromadných změnách“ ji nevidí (anglicky); správce ji vidí s autorem a v Auditu najde jednu událost změny; karty na Přehledu zaškrtávátka nemají', async () => {
        test.setTimeout(8 * MINUTE);
        const secret = sc202.current[0] ?? (await createDocuments(fielderPage!, dueType, departments.s.id, [uid('Doklad mimo roli')]))[0];
        const secretName = (await documentState(fielderPage!, secret)).name;
        const hiddenView = hiddenPage!;
        const answer = await api<{ data: Preview }>(hiddenView, 'POST', '/document-batches/preview', { selection: { mode: 'ids', ids: [secret] }, action: 'department', value: { department_id: departments.a.id } });
        expect(answer.status, 'POST /api/document-batches/preview s dokladem mimo roli').toBe(200);
        expect(answer.data.data).toMatchObject({ total: 0, not_found: 1, change: 0, unchanged: 0, expected_count: 0, samples: { change: [], skipped: [] } });
        expect(JSON.stringify(answer.data), 'Název dokladu, který uživatel v seznamu nevidí, v odpovědi není').not.toContain(secretName);

        const foreign = colleaguePage!;
        for (const id of [sc200.batch, sc200.undo]) {
            expect((await api(foreign, 'GET', `/document-batches/${id}`)).status, `GET /api/document-batches/${id} cizí změny`).toBe(404);
        }
        expect((await api(foreign, 'POST', '/document-batches/preview', { undo_of: sc200.batch })).status, 'Náhled vrácení cizí změny').toBe(404);
        const back = await useLocale(foreign, 'en');
        await openList(foreign, '/documents', 1);
        const list = await openChanges(foreign);
        await expect(foreign.locator('#batches-dialog-title')).toHaveText('Bulk changes');
        await expect(foreign.locator('#batches-dialog-hint')).toHaveText('Your last 20 changes.');
        await expect(list.locator('li.batch-change'), 'Kolega cizí změny nevidí').toHaveCount(0);
        await expect(foreign.locator('#batches-empty')).toHaveText('No bulk change yet.');
        await foreign.locator('#batches-dialog-close').click();
        await back();

        const admin = adminPage!;
        await openList(admin, '/documents');
        const all = await openChanges(admin);
        await expect(admin.locator('#batches-dialog-hint')).toHaveText('Posledních 20 změn všech uživatelů.');
        const row = all.locator(`li.batch-change[data-batch="${sc200.undo}"]`);
        await expect(row.locator('.related-name')).toHaveText(`Vrácení: Oddělení → ${departments.b.name}`);
        await expect(row.locator('.batch-change-meta')).toContainText(`Autor: ${author.name}`);
        await admin.locator('#batches-dialog-close').click();

        const events = await api<{ data: { id: number }[] }>(admin, 'GET', `/audit?event=document_batch.undone&actor_id=${authorId}`);
        expect(events.status, 'GET /api/audit').toBe(200);
        const ofChange: number[] = [];
        for (const event of events.data.data) {
            const shown = await api<{ data: { context: { key: string; value: string }[] } }>(admin, 'GET', `/audit/${event.id}`);
            if (shown.data.data.context.some((pair) => pair.key === 'batch_id' && pair.value === String(sc200.undo))) ofChange.push(event.id);
        }
        expect(ofChange, 'Změna má v auditu právě jednu svou událost').toHaveLength(1);
        await admin.goto('/audit');
        await expect(admin.locator(`#audit-actor option[value="${authorId}"]`)).toHaveCount(1);
        await admin.locator('#audit-actor').selectOption(String(authorId));
        await admin.locator('#audit-event').fill('document_batch.undone');
        await admin.locator('#audit-filters').getByRole('button', { name: 'Filtrovat' }).click();
        const line = admin.locator(`#audit-table tr[data-audit="${ofChange[0]}"]`);
        await expect(line).toBeVisible();
        await expect(line).toContainText(`${author.name} – vrácení hromadné změny (Oddělení): vráceno 2, beze změny 0, přeskočeno 1 z 3`);

        const own = authorPage!;
        await own.goto('/dashboard');
        await expect(own.locator('.doc-card').first()).toBeVisible();
        await expect(own.locator('.doc-card input[type="checkbox"]'), 'Karty na Přehledu zaškrtávátka nemají').toHaveCount(0);
    });
});
