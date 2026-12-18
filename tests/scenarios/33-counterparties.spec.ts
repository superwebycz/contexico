import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
    ROOT, RUN, SCENARIO_PASSWORD, code, confirmDialog, createDepartment, createDocument, decide, ensureUser, ensureUsers, fillDocument, login, pageAs, processQueue,
    restoreLocales, scenarioEmail, setWorkflow, submitForApproval, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 22 (SC-142 až SC-145): protistrana jako evidence firmy. Naši firmu scénář nikdy nemění: odběratelem je první IČO
// Naší firmy instance (GET /api/admin/settings); je-li Naše firma prázdná, protistrany se nepočítají a scénáře se
// přeskočí. IČO, VAT a EIN běhu jsou z času spuštění běhu a správce před během ověří, že je registr instance nezná. Typy,
// doklady, oddělení, role a jména protistran nesou kód běhu, úklid scénářů je smaže i s protistranami běhu. Globální
// nastavení scénář nemění; jazyk mění jen uživatelům běhu přes useLocale a restoreLocales() ho v afterAll vrátí.

const SKIP = 'Naše firma instance je prázdná — protistrany se bez ní nepočítají a scénáře Naši firmu nemění.';

// Values of the run from the time of day it started (HHMMSS of RUN), so they do not repeat in other runs.
const stamp = RUN.slice(-6);
const VALUES = {
    a: `3${stamp}1`,
    b: `3${stamp}2`,
    companyNo: `0${stamp}3`,
    gbVat: `9${stamp}33`,
    ein: `33${stamp}4`,
    x: `3${stamp}5`,
    y: `3${stamp}6`,
};
const spaced = (ico: string) => `${ico.slice(0, 3)} ${ico.slice(3, 5)} ${ico.slice(5)}`;
const gbSpaced = `GB ${VALUES.gbVat.slice(0, 3)} ${VALUES.gbVat.slice(3, 7)} ${VALUES.gbVat.slice(7)}`;
const einDashed = `${VALUES.ein.slice(0, 2)}-${VALUES.ein.slice(2)}`;

const FIELDS = [
    { name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false },
    { name: 'IČO odběratele', key: 'customer_ico', data_type: 'text', required: false },
    { name: 'Dodavatel', key: 'supplier', data_type: 'text', required: false },
];

type Answer<T> = { ok: boolean; status: number; data: T };
type Settings = { data: { our_company: { ico: string | null; dic: string | null }[] } };
type Party = { id: number; name: string | null; identifiers: { kind: string; value: string }[]; documents_count: number };
type DocumentState = { metadata: unknown; updated_at: string; type_version: number; status: string };
type OurCompany = { filled: boolean; ico: string; values: string[] };

async function api<T>(page: Page, method: string, url: string, body?: unknown): Promise<Answer<T>> {
    return await page.evaluate(async ([m, u, b]) => {
        const answer = await (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms.request(m as string, u as string, b);
        return { ok: answer.ok, status: answer.status, data: answer.data };
    }, [method, url, body] as const) as Answer<T>;
}

const escape = (text: string) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// Naše firma of the instance, read by an administrator: whether it is filled in, its first IČO (the customer of the run's
// invoices, '' when it has only a DIČ) and all its numbers (the run's values must differ from them).
async function ourCompany(admin: Page): Promise<OurCompany> {
    await admin.goto('/dashboard');
    const answer = await api<Settings>(admin, 'GET', '/admin/settings');
    expect(answer.status).toBe(200);
    const rows = answer.data.data.our_company;
    return {
        filled: rows.length > 0,
        ico: rows.find((row) => row.ico !== null)?.ico ?? '',
        values: rows.flatMap((row) => [row.ico, row.dic]).filter((value): value is string => value !== null),
    };
}

// The register shows an administrator every counterparty, also without documents: none may hold a value of the run.
async function assertUnused(admin: Page, ours: OurCompany, values: string[]): Promise<void> {
    for (const value of values) {
        expect(ours.values.map((ourValue) => ourValue.replace(/^CZ/, '')), `Hodnota běhu ${value} je číslo Naší firmy instance.`).not.toContain(value.replace(/^GB/, ''));
        const found = await api<{ data: Party[] }>(admin, 'GET', `/counterparties?q=${encodeURIComponent(value)}`);
        expect(found.status).toBe(200);
        expect(found.data.data.map((party) => party.id), `Hodnota běhu ${value} už na instanci patří protistraně — scénář by se spojil s cizími doklady.`).toEqual([]);
    }
}

// The run's invoice type with the text fields IČO dodavatele, IČO odběratele and Dodavatel; the switch Protistrany is
// sent explicitly, because by its fields the default would switch it on.
async function createRunType(admin: Page, name: string, typeCode: string, counterparties: boolean): Promise<number> {
    await admin.goto('/dashboard');
    const created = await api<{ data: { id: number; counterparties: boolean } }>(admin, 'POST', '/document-types', { name, code: typeCode, counterparties, fields: FIELDS });
    expect(created.status, JSON.stringify(created.data)).toBe(201);
    expect(created.data.data.counterparties).toBe(counterparties);
    return created.data.data.id;
}

async function partyOf(page: Page, value: string): Promise<number> {
    const found = await api<{ data: Party[] }>(page, 'GET', `/counterparties?q=${encodeURIComponent(value)}`);
    expect(found.status).toBe(200);
    expect(found.data.data, `Protistrana s číslem ${value}`).toHaveLength(1);
    return found.data.data[0].id;
}

// After processQueue(): the dev instance may run its own queue worker as well, so wait until the panel state of every
// document is the expected one (auto = from its numbers, none = it gives none; a text attachment is read first).
async function settle(page: Page, expected: Record<number, 'auto' | 'none'>): Promise<void> {
    const ids = Object.keys(expected).map(Number);
    await expect.poll(async () => Object.fromEntries(await Promise.all(ids.map(async (id) => [id, (await api<{ data: { state: string } }>(page, 'GET', `/documents/${id}/counterparty`)).data.data.state]))),
        { timeout: 90_000, intervals: [1000, 2000, 5000], message: 'Protistrany dokladů běhu jsou spočtené' }).toEqual(Object.fromEntries(ids.map((id) => [id, expected[id]])));
}

async function documentState(page: Page, id: number): Promise<DocumentState> {
    const answer = await api<{ data: DocumentState }>(page, 'GET', `/documents/${id}`);
    expect(answer.status).toBe(200);
    const { metadata, updated_at, type_version, status } = answer.data.data;
    return { metadata, updated_at, type_version, status };
}

// A document with a text attachment (read like the text of a PDF), so that labels and identifiers in the text count.
async function withText(page: Page, dir: string, typeName: string, department: string, name: string, meta: Record<string, string>, text: string): Promise<number> {
    const file = path.join(dir, `${name.replace(/\W+/g, '-')}.txt`);
    fs.writeFileSync(file, text);
    await fillDocument(page, typeName, department, name, meta);
    await page.locator('#document-files').setInputFiles(file);
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    return Number(page.url().split('/').pop());
}

// Panel Protistrana in the detail of the open document: Změnit, optionally drop chosen ones, look up the query in the
// combobox, pick the counterparty and save.
async function chooseCounterparty(page: Page, query: string, id: number, drop: number[] = []): Promise<void> {
    const panel = page.locator('#document-counterparty');
    await panel.locator('#document-counterparty-change').click();
    const input = page.locator('#document-counterparty-query');
    await expect(input).toBeFocused();
    for (const other of drop) {
        await page.locator(`#document-counterparty-chosen [data-chosen="${other}"] .counterparty-unchoose`).click();
        await expect(page.locator(`#document-counterparty-chosen [data-chosen="${other}"]`)).toHaveCount(0);
    }
    await input.fill(query);
    const option = page.locator(`#document-counterparty-options [data-hit="${id}"]`);
    await expect(option).toBeVisible();
    await option.click();
    await expect(page.locator(`#document-counterparty-chosen [data-chosen="${id}"]`)).toBeVisible();
    const saved = page.waitForResponse((response) => /\/api\/documents\/\d+\/counterparty$/.test(response.url()) && response.request().method() === 'PUT');
    await panel.locator('#document-counterparty-save').click();
    expect((await saved).status()).toBe(200);
    await expect(panel.locator('#document-counterparty-editor')).toBeHidden();
}

async function linkDocuments(page: Page, from: number, to: number, toName: string): Promise<void> {
    await page.goto(`/documents/${from}`);
    await page.locator('#related-add-open').click();
    await page.locator('#related-add-query').fill(`"${toName}"`);
    await page.locator('#related-add').getByRole('button', { name: 'Hledat' }).click();
    await page.locator(`#related-add-hits [data-hit="${to}"]`).getByRole('button', { name: 'Propojit' }).click();
    await expect(page.locator(`#related-panel [data-related="${to}"]`)).toBeVisible();
}

// Types the query into the search of the Protistrany page and waits for its answer.
async function searchRegister(page: Page, query: string): Promise<void> {
    const answered = page.waitForResponse((response) => response.url().includes('/api/counterparties?') && new URL(response.url()).searchParams.get('q') === query);
    await page.locator('#counterparties-q').fill(query);
    await answered;
}

// SC-142 a SC-143: typ běhu „Faktura …“ vznikne přes API s vypnutými Protistranami a správce (účet SCENARIO_EMAIL) je
// zapne v UI. Účetní a schvalovatel jsou uživatelé běhu s rolí scénářů (jen vlastní doklady).
test.describe.serial('Registr protistran a ruční protistrana', () => {
    let admin: Page;
    let accountantPage: Page | undefined;
    let approverPage: Page | undefined;
    let baseURL = '';
    let ours: OurCompany = { filled: false, ico: '', values: [] };
    let typeId = 0;
    const typeName = uid('Faktura');
    const typeCode = code('faktura_protistrany');
    const department = uid('Účtárna protistran');
    const accountant: ScenarioUser = { name: uid('Účetní protistran'), email: scenarioEmail('ucetni') };
    const approver: ScenarioUser = { name: uid('Schvalovatel protistran'), email: scenarioEmail('schvalovatel') };
    const supplierWord = uid('Dodavatel');
    const supplierName = `${supplierWord} s.r.o.`;
    const names = { a1: uid('Faktura A první'), a2: uid('Faktura A druhá'), b: uid('Faktura B'), bare: uid('Faktura jen s dodavatelem') };
    const ids: Record<string, number> = {};
    const parties: Record<string, number> = {};
    const customer = () => (ours.ico === '' ? {} : { customer_ico: ours.ico });

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        if (!ours.filled) return;
        await assertUnused(admin, ours, [VALUES.a, VALUES.b]);
        ensureUsers([accountant, approver]);
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [{ name: 'Schválení faktur', approvers: [approver.name] }]);
        typeId = await createRunType(admin, typeName, typeCode, false);
        accountantPage = await pageAs(browser, baseURL, accountant);
    });

    test.afterAll(async () => {
        for (const page of [accountantPage, approverPage]) if (page) await page.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-142 registr a pojmenování: správce zapne Protistrany u typu, účetní najde „123 45 678“ (jeden řádek, 2 doklady), protistranu pojmenuje bez možnosti přejmenovat; Všechny doklady se štítkem, × štítek i parametr zruší', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(300_000);
        const accountantView = accountantPage!;

        await admin.goto(`/document-types/${typeId}/edit`);
        await expect(admin.locator('#type-name')).toHaveValue(typeName);
        const toggle = admin.locator('#type-counterparties');
        await expect(toggle).not.toBeChecked();
        await toggle.check();
        await admin.getByRole('button', { name: 'Uložit', exact: true }).click();
        await admin.waitForURL(/\/document-types$/);
        await admin.goto(`/document-types/${typeId}/edit`);
        await expect(admin.locator('#type-name')).toHaveValue(typeName);
        await expect(toggle).toBeChecked();
        await expect(admin.locator('#linking-recompute')).toBeVisible();
        await expect(admin.locator('#linking-recompute')).toContainText('Přepočítat existující doklady');
        expect((await api<{ data: { counterparties: boolean } }>(admin, 'GET', `/document-types/${typeId}`)).data.data.counterparties).toBe(true);

        ids.a1 = await createDocument(accountantView, typeName, department, names.a1, { supplier_ico: VALUES.a, ...customer() });
        ids.a2 = await createDocument(accountantView, typeName, department, names.a2, { supplier_ico: VALUES.a, ...customer() });
        ids.b = await createDocument(accountantView, typeName, department, names.b, { supplier_ico: VALUES.b, ...customer() });
        processQueue();
        await settle(accountantView, { [ids.a1]: 'auto', [ids.a2]: 'auto', [ids.b]: 'auto' });

        await accountantView.goto('/dashboard');
        await accountantView.locator('#nav-counterparties').click();
        await accountantView.waitForURL(/\/counterparties$/);
        await searchRegister(accountantView, spaced(VALUES.a));
        const rows = accountantView.locator('#counterparties-table tbody tr');
        await expect(rows).toHaveCount(1);
        await expect(rows.locator('.counterparty-name a')).toHaveText(`IČO ${VALUES.a}`);
        await expect(rows.locator('.unnamed-chip')).toHaveText('bez jména');
        await expect(rows.locator('.counterparty-identifiers')).toHaveText(`IČO ${VALUES.a}`);
        await expect(rows.locator('a.counterparty-documents')).toHaveText('2');
        parties.a = Number(await rows.getAttribute('data-counterparty'));
        parties.b = await partyOf(accountantView, VALUES.b);

        await rows.locator('.counterparty-name a').click();
        await accountantView.waitForURL(new RegExp(`/counterparties/${parties.a}$`));
        await expect(accountantView.locator('#counterparty-title')).toHaveText('Bez jména');
        const naming = accountantView.locator('#counterparty-naming');
        await expect(naming).toBeVisible();
        await accountantView.locator('#counterparty-name').fill(supplierName);
        await accountantView.locator('#counterparty-name-save').click();
        await expect(accountantView.locator('#counterparty-message')).toContainText('Jméno je uložené.');
        await expect(accountantView.locator('#counterparty-title')).toHaveText(supplierName);
        await expect(naming).toBeHidden();
        await expect(accountantView.locator('#counterparty-rename')).toBeHidden();
        await expect(accountantView.locator('#counterparty-merge')).toBeHidden();
        await expect(accountantView.locator(`#counterparty-by-type tr[data-document-type="${typeId}"] a`)).toHaveText('2');
        const detail = await api<{ data: { name: string; can_rename: boolean; can_manage: boolean } }>(accountantView, 'GET', `/counterparties/${parties.a}`);
        expect(detail.data.data).toMatchObject({ name: supplierName, can_rename: false, can_manage: false });

        await accountantView.locator('#counterparty-all-documents').click();
        await accountantView.waitForURL(new RegExp(`/documents\\?counterparty_id=${parties.a}$`));
        const chip = accountantView.locator('#counterparty-filter');
        await expect(chip).toContainText(`Obchodní partner: ${supplierName}`);
        const list = accountantView.locator('.documents-table tbody tr');
        await expect(list).toHaveCount(2);
        await expect(list.locator('.counterparty-cell')).toHaveText([supplierName, supplierName]);
        for (const id of [ids.a1, ids.a2]) await expect(accountantView.locator(`.documents-table tbody tr a[href$="/documents/${id}"]`).first()).toBeVisible();
        await accountantView.locator('#counterparty-filter-clear').click();
        await expect(chip).toBeHidden();
        expect(new URL(accountantView.url()).searchParams.has('counterparty_id')).toBe(false);
        await expect(list.filter({ hasText: names.b })).toHaveCount(1);
        await expect(list.filter({ hasText: names.b }).locator('.counterparty-cell')).toHaveText(`IČO ${VALUES.b}`);
    });

    test('SC-143 ruční protistrana ve všech stavech: doklad bez IČO dostane ručně vybranou protistranu (metadata beze změny, záznam v historii); schválená faktura B ručně A sedí s fakturou A, Vrátit automatiku vrátí B a „jiná protistrana“', async ({ browser }) => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(360_000);
        const accountantView = accountantPage!;
        const panel = accountantView.locator('#document-counterparty');
        const source = panel.locator('#document-counterparty-source');

        ids.bare = await createDocument(accountantView, typeName, department, names.bare, { supplier: supplierName });
        processQueue();
        await settle(accountantView, { [ids.bare]: 'none' });
        await accountantView.goto(`/documents/${ids.bare}`);
        await expect(panel.locator('#document-counterparty-none')).toHaveText('Doklad obchodního partnera neuvádí.');
        const bareBefore = await documentState(accountantView, ids.bare);
        await chooseCounterparty(accountantView, supplierWord, parties.a);
        await expect(source).toHaveText(new RegExp(`^vybráno ručně · ${escape(accountant.name)} · `));
        await expect(panel.locator(`[data-counterparty="${parties.a}"]`)).toContainText(supplierName);
        await expect(panel.locator('#document-counterparty-none')).toBeHidden();
        expect(await documentState(accountantView, ids.bare), 'Metadata, změna, verze typu ani stav dokladu se nezměnily').toEqual(bareBefore);
        const setEntry = accountantView.locator('#history-panel li[data-event="document.counterparty_set"]');
        await expect(setEntry).toHaveCount(1);
        await expect(setEntry).toContainText('ruční výběr obchodního partnera');
        await accountantView.reload();
        await expect(source).toHaveText(/^vybráno ručně · /);

        await submitForApproval(accountantView, ids.b);
        approverPage = await pageAs(browser, baseURL, approver);
        await decide(approverPage, ids.b, 'Schválit');
        await expect(approverPage.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();

        await accountantView.goto(`/documents/${ids.b}`);
        await expect(accountantView.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        await expect(source).toHaveText('podle dokladu');
        await expect(panel.locator(`[data-counterparty="${parties.b}"]`)).toContainText(`IČO ${VALUES.b}`);
        const approvedBefore = await documentState(accountantView, ids.b);
        await chooseCounterparty(accountantView, supplierWord, parties.a, [parties.b]);
        await expect(source).toHaveText(new RegExp(`^vybráno ručně · ${escape(accountant.name)} · `));
        await expect(panel.locator('.counterparty-party')).toHaveCount(1);
        await expect(panel.locator(`[data-counterparty="${parties.a}"]`)).toContainText(supplierName);
        await expect(accountantView.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${VALUES.b}`);
        expect(await documentState(accountantView, ids.b), 'Schválený doklad se nezměnil').toEqual(approvedBefore);

        await linkDocuments(accountantView, ids.b, ids.a1, names.a1);
        const linked = accountantView.locator(`#related-panel [data-related="${ids.a1}"]`);
        const same = linked.locator('.check-chip[data-check="same"]');
        await expect(same).toHaveText('partner sedí');
        await expect(same).toHaveAttribute('title', `Zvolený obchodní partner: ${supplierName}`);
        await expect(accountantView.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${VALUES.b}`);

        await panel.locator('#document-counterparty-restore').click();
        await expect(source).toHaveText('podle dokladu');
        await expect(panel.locator('.counterparty-party')).toHaveCount(1);
        await expect(panel.locator(`[data-counterparty="${parties.b}"]`)).toContainText(`IČO ${VALUES.b}`);
        const different = linked.locator('.check-chip[data-check="different"]');
        await expect(different).toHaveText('jiný partner');
        await expect(different).toHaveAttribute('title', `Tento doklad: IČO ${VALUES.b} · Druhý doklad: IČO ${VALUES.a}`);
        await expect(same).toBeHidden();
        await expect(accountantView.locator('#history-panel li[data-event="document.counterparty_cleared"]')).toHaveCount(1);
        expect(await documentState(accountantView, ids.b)).toEqual(approvedBefore);
    });
});

// SC-144: vlastní typ běhu se zapnutými Protistranami (přes API). Správce je běhový správce (nikdy účet SCENARIO_EMAIL,
// kterému useLocale jazyk nemění), autor je uživatel běhu s rolí scénářů a zakládá všechny čtyři doklady, takže protistranu
// z EIN vidí u vlastního dokladu a smí ji vybrat. Anglická část přepne jazyk jen jim dvěma.
test.describe.serial('Zahraniční identifikátory a sloučení', () => {
    let adminPage: Page | undefined;
    let writerPage: Page | undefined;
    let files = '';
    let ours: OurCompany = { filled: false, ico: '', values: [] };
    let typeId = 0;
    const runAdmin: ScenarioUser = { name: uid('Správce protistran'), email: scenarioEmail('admin') };
    const writer: ScenarioUser = { name: uid('Autor zahraničních faktur'), email: scenarioEmail('autor') };
    const typeName = uid('Faktura zahraniční');
    const department = uid('Středisko zahraničních dodavatelů');
    const englishWord = uid('Supplier');
    const englishName = `${englishWord} Inc.`;
    const names = { companyNo: uid('Faktura britská firma'), gb: uid('Faktura britské DPH'), ein: uid('Faktura americká firma'), bare: uid('Faktura bez čísla dodavatele') };
    const ids: Record<string, number> = {};
    const parties: Record<string, number> = {};
    const invoiceText = (line: string) => ['Invoice', 'Supplier: Northwind Trading', line, 'Total: 1,200.00 GBP'].join('\n');

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUser(writer);
        adminPage = await pageAs(browser, baseURL, runAdmin);
        ours = await ourCompany(adminPage);
        if (!ours.filled) return;
        await assertUnused(adminPage, ours, [VALUES.companyNo, `GB${VALUES.gbVat}`, VALUES.ein]);
        await createDepartment(adminPage, department);
        typeId = await createRunType(adminPage, typeName, code('faktura_zahranicni'), true);
        writerPage = await pageAs(browser, baseURL, writer);
        files = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-counterparties33-'));
    });

    test.afterAll(async () => {
        const restored = await restoreLocales().then(() => null, (error: unknown) => error);
        if (files !== '') fs.rmSync(files, { recursive: true, force: true });
        for (const page of [adminPage, writerPage]) if (page) await page.context().close();
        if (restored !== null) throw restored;
    });

    test('SC-144 zahraniční identifikátory a sloučení: Company No, VAT Reg No a EIN z přílohy dají tři protistrany, sloučení Company No do VAT dá jednu se dvěma čísly; anglicky Company ID a VAT, jméno, štítek Counterparty a „chosen manually“', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(420_000);
        const admin = adminPage!;
        const author = writerPage!;

        ids.companyNo = await withText(author, files, typeName, department, names.companyNo, {}, invoiceText(`Company No: ${VALUES.companyNo}`));
        ids.gb = await withText(author, files, typeName, department, names.gb, {}, invoiceText(`VAT Reg No: ${gbSpaced}`));
        ids.ein = await withText(author, files, typeName, department, names.ein, {}, invoiceText(`EIN: ${einDashed}`));
        ids.bare = await createDocument(author, typeName, department, names.bare, { supplier: 'Northwind Trading' });
        processQueue();
        await settle(author, { [ids.companyNo]: 'auto', [ids.gb]: 'auto', [ids.ein]: 'auto', [ids.bare]: 'none' });

        await author.goto('/counterparties');
        const rows = author.locator('#counterparties-table tbody tr');
        await expect(rows).toHaveCount(3);
        for (const [key, label] of [['companyNo', `IČO ${VALUES.companyNo}`], ['gb', `DIČ GB${VALUES.gbVat}`], ['ein', `IČO ${VALUES.ein}`]] as const) {
            const found = rows.filter({ has: author.getByRole('link', { name: label, exact: true }) });
            await expect(found).toHaveCount(1);
            await expect(found.locator('.unnamed-chip')).toBeVisible();
            await expect(found.locator('a.counterparty-documents')).toHaveText('1');
            parties[key] = Number(await found.getAttribute('data-counterparty'));
        }

        await admin.goto(`/counterparties/${parties.companyNo}`);
        await expect(admin.locator('#counterparty-title')).toHaveText('Bez jména');
        await admin.locator('#counterparty-merge').click();
        const dialog = admin.locator('#counterparty-merge-dialog');
        await expect(dialog).toBeVisible();
        await admin.locator('#counterparty-merge-query').fill(`GB${VALUES.gbVat}`);
        await expect(dialog.locator('[data-hit]')).toHaveCount(1);
        const hit = dialog.locator(`[data-hit="${parties.gb}"]`);
        await expect(hit).toContainText(`DIČ GB${VALUES.gbVat}`);
        await hit.getByRole('button').click();
        const confirm = admin.locator('#confirm-dialog');
        await expect(confirm).toContainText(`Sloučit „IČO ${VALUES.companyNo}“ do „DIČ GB${VALUES.gbVat}“?`);
        await expect(confirm).toHaveAttribute('data-severity', 'danger');
        await confirmDialog(admin);
        await expect(admin.locator('#counterparty-message')).toContainText('Obchodní partneři jsou sloučení.');
        await expect(admin).toHaveURL(new RegExp(`/counterparties/${parties.gb}$`));
        const chips = admin.locator('#counterparty-chips .identifier-chip');
        await expect(chips).toHaveText([`IČO ${VALUES.companyNo}`, `DIČ GB${VALUES.gbVat}`]);
        await expect(admin.locator(`#counterparty-by-type tr[data-document-type="${typeId}"] a`)).toHaveText('2');

        await admin.goto(`/counterparties/${parties.companyNo}`);
        await expect(admin).toHaveURL(new RegExp(`/counterparties/${parties.gb}$`));
        await expect(chips).toHaveText([`IČO ${VALUES.companyNo}`, `DIČ GB${VALUES.gbVat}`]);
        expect((await api<{ data: { id: number; documents_count: number }; meta: { requested_id: number } }>(admin, 'GET', `/counterparties/${parties.companyNo}`)).data)
            .toMatchObject({ data: { id: parties.gb, documents_count: 2 }, meta: { requested_id: parties.companyNo } });

        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('counterparty.');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const merged = admin.locator('#audit-table tbody tr[data-event="counterparty.merged"]').filter({ hasText: runAdmin.name });
        await expect(merged).toHaveCount(1, { timeout: 20_000 });
        await expect(merged).toContainText('sloučení dvou obchodních partnerů');

        const restoreAdmin = await useLocale(admin, 'en');
        await admin.goto('/counterparties');
        await expect(admin.getByRole('heading', { name: 'Business partners', level: 2 })).toBeVisible();
        const register = admin.locator('#counterparties-table tbody tr');
        await searchRegister(admin, VALUES.companyNo);
        await expect(register).toHaveCount(1);
        await expect(register.locator('.counterparty-name a')).toHaveText(`Company ID ${VALUES.companyNo}`);
        await expect(register.locator('.counterparty-identifiers')).toHaveText(`Company ID ${VALUES.companyNo}, VAT GB${VALUES.gbVat}`);
        await expect(register.locator('.unnamed-chip')).toHaveText('no name');
        await searchRegister(admin, einDashed);
        await expect(register).toHaveCount(1);
        await expect(register.locator('.counterparty-name a')).toHaveText(`Company ID ${VALUES.ein}`);

        await register.locator('.counterparty-name a').click();
        await admin.waitForURL(new RegExp(`/counterparties/${parties.ein}$`));
        await expect(admin.locator('#counterparty-title')).toHaveText('No name');
        await admin.locator('#counterparty-name').fill(englishName);
        await expect(admin.locator('#counterparty-name-save')).toHaveText('Save name');
        await admin.locator('#counterparty-name-save').click();
        await expect(admin.locator('#counterparty-message')).toContainText('The name has been saved.');
        await expect(admin.locator('#counterparty-title')).toHaveText(englishName);
        await expect(admin.locator('#counterparty-rename')).toBeVisible();

        await expect(admin.locator('#counterparty-all-documents')).toHaveText('All documents');
        await admin.locator('#counterparty-all-documents').click();
        await admin.waitForURL(new RegExp(`/documents\\?counterparty_id=${parties.ein}$`));
        const chip = admin.locator('#counterparty-filter');
        await expect(chip).toContainText(`Business partner: ${englishName}`);
        await expect(admin.locator('#counterparty-filter-clear')).toHaveAttribute('aria-label', 'Clear the business partner filter');
        await expect(admin.locator('.documents-table tbody tr')).toHaveCount(1);
        await expect(admin.locator('.documents-table tbody tr')).toContainText(names.ein);
        await admin.locator('#counterparty-filter-clear').click();
        await expect(chip).toBeHidden();
        expect(new URL(admin.url()).searchParams.has('counterparty_id')).toBe(false);

        const restoreAuthor = await useLocale(author, 'en');
        await author.goto(`/documents/${ids.bare}`);
        const panel = author.locator('#document-counterparty');
        await expect(panel.locator('h3')).toHaveText('Business partner');
        await expect(panel.locator('#document-counterparty-none')).toHaveText('The document gives no business partner.');
        await chooseCounterparty(author, englishWord, parties.ein);
        await expect(panel.locator('#document-counterparty-source')).toHaveText(new RegExp(`^chosen manually · ${escape(writer.name)} · `));
        await expect(panel.locator(`[data-counterparty="${parties.ein}"]`)).toContainText(englishName);

        await restoreAdmin();
        await restoreAuthor();
        await expect(admin.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(author.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(panel.locator('#document-counterparty-source')).toHaveText(new RegExp(`^vybráno ručně · ${escape(writer.name)} · `));
        for (const page of [admin, author]) expect((await api<{ data: { locale: string | null } }>(page, 'GET', '/me')).data.data.locale).toBeNull();
    });
});

// SC-145: typy A a B se zapnutými Protistranami (přes API); uživatel běhu má roli jen na typ A (vidí všechny doklady typu
// A, žádné typu B). Doklady zakládá správce (účet SCENARIO_EMAIL): X má 2 doklady typu A a 1 typu B, Y jen 1 typu B.
test.describe.serial('Viditelnost protistran', () => {
    let admin: Page;
    let viewerPage: Page | undefined;
    let ours: OurCompany = { filled: false, ico: '', values: [] };
    const types: Record<string, number> = {};
    const typeA = uid('Faktura viditelná');
    const typeB = uid('Smlouva skrytá');
    const department = uid('Středisko viditelnosti protistran');
    const viewer: ScenarioUser = { name: uid('Jen faktury protistran'), email: scenarioEmail('jenfaktury') };
    const roleName = uid('Role jen faktury protistran');
    const named = `${uid('Dodavatel X')} s.r.o.`;
    const parties: Record<string, number> = {};

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        if (!ours.filled) return;
        await assertUnused(admin, ours, [VALUES.x, VALUES.y]);
        await createDepartment(admin, department);
        types.a = await createRunType(admin, typeA, code('faktura_viditelna'), true);
        types.b = await createRunType(admin, typeB, code('smlouva_skryta'), true);
        const role = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)})], ['name' => ${JSON.stringify(roleName)}, 'all_types' => false, 'sees_all_documents' => true]); $role->documentTypes()->sync([${types.a}]);`;
        execFileSync('php', ['artisan', 'tinker', '--execute', `${role} App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(viewer.email)}], ['name' => ${JSON.stringify(viewer.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });

        const customer = ours.ico === '' ? {} : { customer_ico: ours.ico };
        const documents = [
            await createDocument(admin, typeA, department, uid('Faktura X první'), { supplier_ico: VALUES.x, ...customer }),
            await createDocument(admin, typeA, department, uid('Faktura X druhá'), { supplier_ico: VALUES.x, ...customer }),
            await createDocument(admin, typeB, department, uid('Smlouva X'), { supplier_ico: VALUES.x, ...customer }),
            await createDocument(admin, typeB, department, uid('Smlouva Y'), { supplier_ico: VALUES.y, ...customer }),
        ];
        processQueue();
        await settle(admin, Object.fromEntries(documents.map((id) => [id, 'auto'] as const)));
        parties.x = await partyOf(admin, VALUES.x);
        parties.y = await partyOf(admin, VALUES.y);
        expect((await api(admin, 'PUT', `/counterparties/${parties.x}`, { name: named })).status).toBe(200);
        viewerPage = await pageAs(browser, baseURL, viewer);
    });

    test.afterAll(async () => {
        if (viewerPage) await viewerPage.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-145 viditelnost a oprávnění: uživatel s rolí jen na typ A vidí X s 2 doklady, Y ne (stránka i filtr „neexistuje nebo nemáte přístup“, API 404); pojmenovanou X nepřejmenuje ani nesloučí (403); správce vidí u X 3 doklady', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(240_000);
        const viewerView = viewerPage!;
        const missing = 'Obchodní partner neexistuje nebo k němu nemáte přístup.';

        await viewerView.goto('/dashboard');
        await viewerView.locator('#nav-counterparties').click();
        await viewerView.waitForURL(/\/counterparties$/);
        const rows = viewerView.locator('#counterparties-table tbody tr');
        await searchRegister(viewerView, VALUES.x);
        await expect(rows).toHaveCount(1);
        await expect(rows.locator('.counterparty-name a')).toHaveText(named);
        await expect(rows.locator('a.counterparty-documents')).toHaveText('2');
        await searchRegister(viewerView, VALUES.y);
        await expect(rows).toHaveCount(0);
        await expect(viewerView.locator('#counterparties-empty')).toContainText('Nic nenalezeno');
        const register = await api<{ data: Party[] }>(viewerView, 'GET', `/counterparties?q=${VALUES.x}`);
        expect(register.data.data.map((party) => [party.id, party.documents_count])).toEqual([[parties.x, 2]]);
        expect((await api<{ data: Party[] }>(viewerView, 'GET', `/counterparties?q=${VALUES.y}`)).data.data).toEqual([]);

        await viewerView.goto(`/counterparties/${parties.y}`);
        await expect(viewerView.locator('#counterparty-missing')).toContainText(missing);
        expect((await api(viewerView, 'GET', `/counterparties/${parties.y}`)).status).toBe(404);
        await viewerView.goto(`/documents?counterparty_id=${parties.y}`);
        await expect(viewerView.locator('.error').filter({ hasText: missing })).toBeVisible();
        expect((await api(viewerView, 'GET', `/documents?counterparty_id=${parties.y}`)).status).toBe(404);

        await viewerView.goto(`/counterparties/${parties.x}`);
        await expect(viewerView.locator('#counterparty-title')).toHaveText(named);
        await expect(viewerView.locator('#counterparty-by-type tbody tr')).toHaveCount(1);
        await expect(viewerView.locator(`#counterparty-by-type tr[data-document-type="${types.a}"] a`)).toHaveText('2');
        await expect(viewerView.locator('#counterparty-rename')).toBeHidden();
        await expect(viewerView.locator('#counterparty-merge')).toBeHidden();
        await expect(viewerView.locator('#counterparty-naming')).toBeHidden();
        expect((await api(viewerView, 'PUT', `/counterparties/${parties.x}`, { name: `${named} nově` })).status).toBe(403);
        expect((await api(viewerView, 'POST', `/admin/counterparties/${parties.x}/merge`, { into_id: parties.y })).status).toBe(403);
        await viewerView.locator('#counterparty-all-documents').click();
        await viewerView.waitForURL(new RegExp(`/documents\\?counterparty_id=${parties.x}$`));
        await expect(viewerView.locator('#counterparty-filter')).toContainText(`Obchodní partner: ${named}`);
        await expect(viewerView.locator('.documents-table tbody tr')).toHaveCount(2);

        await admin.goto(`/counterparties/${parties.x}`);
        await expect(admin.locator('#counterparty-title')).toHaveText(named);
        await expect(admin.locator(`#counterparty-by-type tr[data-document-type="${types.a}"] a`)).toHaveText('2');
        await expect(admin.locator(`#counterparty-by-type tr[data-document-type="${types.b}"] a`)).toHaveText('1');
        await expect(admin.locator('#counterparty-rename')).toBeVisible();
        expect((await api<{ data: { name: string; documents_count: number } }>(admin, 'GET', `/counterparties/${parties.x}`)).data.data).toMatchObject({ name: named, documents_count: 3 });
    });
});
