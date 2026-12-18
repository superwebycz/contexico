import { test, expect, type Page, type Response } from '@playwright/test';
import { spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
    ROOT, RUN, activateModule, api, code, createDepartment, ensureUser, freePort, guardScenarioModules, login, moduleId, moduleRow, pageAs,
    processQueue, putModule, refreshModules, restoreLocales, restoreSwitches, result, runRole, scenarioEmail, silenceOtherAssistants, uid, useLocale, waitForPort, type ScenarioUser,
} from './support';

// Milník 23 (SC-146 až SC-150): filtry seznamu Dokumenty podle hodnot polí, obchodního partnera a období, AI asistent
// filtrů a pořadí bloků na stránce Hledání. Každý blok si zakládá vlastní osoby, oddělení, role a typy s kódem běhu;
// doklady zakládá pomocník přes API (metadata přímo), typ „Faktura …“ posílá přepínač obchodních partnerů výslovně.
// Data relativně k dnešku počítá scénář v časovém pásmu kontextu prohlížeče (stejném, jaké stránka posílá jako tz).
// Naši firmu scénáře nikdy nemění: kroky s obchodním partnerem jsou samostatné testy, které se při prázdné Naší firmě
// viditelně přeskočí; IČO běhu jsou z času spuštění a scénář před použitím ověří, že je registr instance nezná.
// Angličtina jen přes useLocale na uživatelích běhu, restoreLocales() v afterAll. Asistent filtrů (SC-149) běží na kopii
// AI modulu s poskytovatelem fake; přepínač asistenta ostatních modulů scénář dočasně vypne až po zápisu jejich hodnot
// do storage/scenario-modules/.run34-filter-assistant.json a vrátí je v afterAll (U17; zbylý soubor obnoví začátek
// dalšího běhu nebo úklid scénářů). Modul se zamčeným přepínačem zastaví scénář s důvodem, model uživatele se nevolá.

const SKIP = 'Naše firma instance je prázdná — obchodní partneři se bez ní nepočítají a scénáře Naši firmu nemění.';
const MODULE = path.join(ROOT, 'modules/ai-suggest');

// Company IDs and the variable symbol of the run from the time of day it started (HHMMSS of RUN), so they do not repeat
// in other runs; the leading 8 keeps them apart from the values of the scenarios 30 and 33 of the same run.
const stamp = RUN.slice(-6);
const ICO = { supplier: `8${stamp}1`, netkraj: `8${stamp}2`, alfaStavby: `8${stamp}3`, alfaServis: `8${stamp}4` };
const VS = `${RUN.slice(-8)}34`;

const PRIVACY = {
    cs: 'Otázku a seznam typů, polí (i voleb výběrových polí), oddělení a stavů dostane AI modul. Registr obchodních partnerů se modelu neposílá; jméno, které napíšete do otázky, ano. Obsah dokladů se neposílá. Podle nastavení modulu může model běžet mimo vaši síť.',
    en: 'The AI module receives your question and the list of types, fields (including the options of choice fields), departments and statuses. The register of business partners is not sent to the model; a name you type into the question is. The content of documents is not sent. Depending on the module settings, the model may run outside your network.',
};

type OurCompany = { filled: boolean; values: string[] };
type Settings = { data: { our_company: { ico: string | null; dic: string | null }[] } };
type Party = { id: number; name: string | null };
type ListAnswer = { data: { id: number; name: string }[]; meta: { total: number } };
type ModuleSettingsAnswer = { data: { fields: { key: string }[]; values: Record<string, unknown>; overridden: string[] } };
type Calendar = {
    zone: string; today: string; yesterday: string; daysAgo3: string; daysAgo20: string; inAWeek: string;
    lastMonthFirst: string; lastMonthMiddle: string; lastMonthLast: string;
};
type Labels = { due: string; total: string; vs: string; supplier: string; ico: string; payment: string; added: string };
type Letter = 'a' | 'b' | 'c' | 'd' | 'e' | 'f';
type InvoiceSet = { typeId: number; names: Record<Letter, string>; ids: Record<Letter, number> };

const CZECH: Labels = { due: 'Datum splatnosti', total: 'Celkem k úhradě', vs: 'Variabilní symbol', supplier: 'Dodavatel', ico: 'IČO dodavatele', payment: 'Úhrada', added: 'Poznámka' };
const ENGLISH: Labels = { due: 'Due date', total: 'Total due', vs: 'Variable symbol', supplier: 'Supplier', ico: 'Supplier company ID', payment: 'Payment', added: 'Note' };

const sorted = (...values: string[]): string[] => [...values].sort();
const enDate = (iso: string): string => {
    const [year, month, day] = iso.split('-').map(Number);
    return `${month}/${day}/${year}`;
};
const csDate = (iso: string): string => {
    const [year, month, day] = iso.split('-').map(Number);
    return `${day}\\.\\s*${month}\\.\\s*${year}`;
};

/** Today, yesterday, a few days around and last month in the time zone of the browser context of the page. */
async function calendar(page: Page): Promise<Calendar> {
    return await page.evaluate(() => {
        const iso = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
        const now = new Date();
        const at = (months: number, day: number) => iso(new Date(now.getFullYear(), now.getMonth() + months, day));
        return {
            zone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            today: at(0, now.getDate()), yesterday: at(0, now.getDate() - 1), daysAgo3: at(0, now.getDate() - 3), daysAgo20: at(0, now.getDate() - 20), inAWeek: at(0, now.getDate() + 7),
            lastMonthFirst: at(-1, 1), lastMonthMiddle: at(-1, 15), lastMonthLast: at(0, 0),
        };
    });
}

// Naše firma of the instance, read by an administrator: whether it is filled in and all its numbers.
async function ourCompany(admin: Page): Promise<OurCompany> {
    await admin.goto('/dashboard');
    const answer = await api<Settings>(admin, 'GET', '/admin/settings');
    expect(answer.status).toBe(200);
    const rows = answer.data.data.our_company;
    return { filled: rows.length > 0, values: rows.flatMap((row) => [row.ico, row.dic]).filter((value): value is string => value !== null) };
}

// The register shows an administrator every business partner, also without documents: none may hold a value of the run.
async function assertUnused(admin: Page, ours: OurCompany, values: string[]): Promise<void> {
    await admin.goto('/dashboard');
    for (const value of values) {
        expect(ours.values.map((ourValue) => ourValue.replace(/^CZ/, '')), `Hodnota běhu ${value} je číslo Naší firmy instance.`).not.toContain(value);
        const found = await api<{ data: Party[] }>(admin, 'GET', `/counterparties?q=${encodeURIComponent(value)}`);
        expect(found.status).toBe(200);
        expect(found.data.data.map((party) => party.id), `IČO běhu ${value} už na instanci patří obchodnímu partnerovi — scénář by se spojil s cizími doklady.`).toEqual([]);
    }
}

async function partyOf(admin: Page, value: string): Promise<number> {
    const found = await api<{ data: Party[] }>(admin, 'GET', `/counterparties?q=${encodeURIComponent(value)}`);
    expect(found.status).toBe(200);
    expect(found.data.data, `Obchodní partner s IČO ${value}`).toHaveLength(1);
    return found.data.data[0].id;
}

// After processQueue(): the dev instance may run its own queue worker as well, so wait until the business partners of
// every document are computed (auto = from its company ID, none = it gives none).
async function settle(page: Page, expected: Record<number, 'auto' | 'none'>): Promise<void> {
    const ids = Object.keys(expected).map(Number);
    await expect.poll(async () => Object.fromEntries(await Promise.all(ids.map(async (id) => [id, (await api<{ data: { state: string } }>(page, 'GET', `/documents/${id}/counterparty`)).data.data.state]))),
        { timeout: 90_000, intervals: [1000, 2000, 5000], message: 'Obchodní partneři dokladů běhu jsou spočtení' }).toEqual(Object.fromEntries(ids.map((id) => [id, expected[id]])));
}

function invoiceFields(labels: Labels): Record<string, unknown>[] {
    return [
        { name: labels.due, key: 'due_date', data_type: 'date', required: false },
        { name: labels.total, key: 'amount_total', data_type: 'amount', required: false },
        { name: labels.vs, key: 'vs', data_type: 'text', required: false },
        { name: labels.supplier, key: 'supplier', data_type: 'text', required: false },
        { name: labels.ico, key: 'supplier_ico', data_type: 'text', required: false },
        { name: labels.payment, key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'nezaplaceno'] },
    ];
}

// A type of the run created by the administrator through the API; the switch of business partners is sent explicitly,
// because by its fields the default would switch it on.
async function createRunType(admin: Page, name: string, typeCode: string, counterparties: boolean, fields: Record<string, unknown>[], linking?: Record<string, unknown>): Promise<number> {
    await admin.goto('/dashboard');
    const created = await api<{ data: { id: number; counterparties: boolean } }>(admin, 'POST', '/document-types', { name, code: typeCode, counterparties, fields, ...(linking === undefined ? {} : { linking }) });
    expect(created.status, JSON.stringify(created.data)).toBe(201);
    expect(created.data.data.counterparties).toBe(counterparties);
    return created.data.data.id;
}

async function departmentId(page: Page, name: string): Promise<number> {
    const list = await api<{ data: { id: number; name: string }[] }>(page, 'GET', '/departments');
    const found = list.data.data.find((department) => department.name === name);
    expect(found, `Oddělení ${name}`).toBeDefined();
    return found!.id;
}

// A document of the user of the page, with its metadata given directly (POST /api/documents).
async function addDocument(page: Page, typeId: number, department: number, name: string, metadata: Record<string, unknown>): Promise<number> {
    const created = await api<{ data: { id: number } }>(page, 'POST', '/documents', { document_type_id: typeId, department_id: department, name, metadata });
    expect(created.status, `${name}: ${JSON.stringify(created.data)}`).toBe(201);
    return created.data.data.id;
}

/**
 * The set of invoices of SC-146 and SC-148 (each scenario creates its own): A due on the first day of last month for
 * 1 000,00 CZK, B on the last day of last month for 5 000 CZK, C last month for 999,99 CZK, D last month for 2 000 EUR,
 * E this month for 2 000 CZK; then the administrator adds a field to the type (a new version) and the author creates
 * F, last month for 3 000 CZK.
 */
async function setUpInvoices(admin: Page, author: Page, typeName: string, typeCode: string, department: number, labels: Labels): Promise<InvoiceSet> {
    const typeId = await createRunType(admin, typeName, typeCode, true, invoiceFields(labels));
    const days = await calendar(author);
    const names: Record<Letter, string> = { a: uid('Faktura A'), b: uid('Faktura B'), c: uid('Faktura C'), d: uid('Faktura D'), e: uid('Faktura E'), f: uid('Faktura F') };
    const invoice = (letter: Letter, due: string, value: number, currency: string) => addDocument(author, typeId, department, names[letter], { due_date: due, amount_total: { value, currency } });
    const ids = {} as Record<Letter, number>;
    ids.a = await invoice('a', days.lastMonthFirst, 1000, 'CZK');
    ids.b = await invoice('b', days.lastMonthLast, 5000, 'CZK');
    ids.c = await invoice('c', days.lastMonthMiddle, 999.99, 'CZK');
    ids.d = await invoice('d', days.lastMonthMiddle, 2000, 'EUR');
    ids.e = await invoice('e', days.today, 2000, 'CZK');
    const updated = await api(admin, 'PUT', `/document-types/${typeId}`, { name: typeName, counterparties: true, fields: [...invoiceFields(labels), { name: labels.added, key: 'note', data_type: 'text', required: false }] });
    expect(updated.status, JSON.stringify(updated.data)).toBe(200);
    expect((await api<{ data: { version: number } }>(admin, 'GET', `/document-types/${typeId}`)).data.data.version, 'Nové pole dalo typu novou verzi').toBe(2);
    ids.f = await invoice('f', days.lastMonthMiddle, 3000, 'CZK');
    return { typeId, names, ids };
}

/** The names of the documents in the table, sorted. */
async function names(page: Page): Promise<string[]> {
    return (await page.locator('.documents-table tbody tr td.doc-name a').allInnerTexts()).map((text) => text.trim()).sort();
}

/** The query of the address of the page as key → value. */
function address(page: Page): Record<string, string> {
    return Object.fromEntries(new URL(page.url()).searchParams.entries());
}

function listRequest(response: Response): boolean {
    return /\/api\/documents\?/.test(response.url()) && response.request().method() === 'GET';
}

/** Opens the list and waits for its first load, so a later click is not answered by the load of the page. */
async function gotoList(page: Page, url = '/documents'): Promise<void> {
    const loaded = page.waitForResponse(listRequest);
    await page.goto(url);
    await loaded;
}

async function reloadList(page: Page): Promise<void> {
    const loaded = page.waitForResponse(listRequest);
    await page.reload();
    await loaded;
}

/** Runs the action (by default the submit button of the filters, Filtrovat / Filter) and returns the load it caused. */
async function submit(page: Page, action?: () => Promise<void>): Promise<Response> {
    const loaded = page.waitForResponse(listRequest);
    await (action ? action() : page.locator('form.filters button[type="submit"]').click());
    return await loaded;
}

/** Chooses the type in the form and opens Další filtry with the fields of the type. */
async function openPanel(page: Page, typeName: string): Promise<void> {
    await page.locator('#filter-type').selectOption({ label: typeName });
    if (!(await page.locator('#documents-filters-panel').isVisible())) await page.locator('#documents-more-filters').click();
    await expect(page.locator('#documents-filters-panel')).toBeVisible();
    await expect(page.locator('#documents-filters-panel .filter-field').first()).toBeVisible();
}

/** The currency an amount filter preselects (U5): the last one used in this browser when active, else the first active one. */
async function expectedCurrency(page: Page): Promise<string> {
    const last = await page.evaluate(() => window.localStorage.getItem('contexico.documents.currency') ?? '');
    const active = (await api<{ data: { code: string }[] }>(page, 'GET', '/currencies')).data.data.map((currency) => currency.code);
    return active.includes(last) ? last : (active[0] ?? '');
}

// SC-146: autor běhu (role scénářů, jen vlastní doklady) filtruje vlastní sadu faktur; správce (účet SCENARIO_EMAIL)
// zakládá typ a přidává mu pole.
test.describe.serial('Filtry polí, štítky a adresa', () => {
    let admin: Page;
    let authorPage: Page | undefined;
    let set: InvoiceSet | undefined;
    const author: ScenarioUser = { name: uid('Autor filtrů'), email: scenarioEmail('autorfiltru') };
    const department = uid('Účtárna filtrů');
    const typeName = uid('Faktura filtrů');

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        ensureUser(author);
        authorPage = await pageAs(browser, baseURL, author);
        set = await setUpInvoices(admin, authorPage, typeName, code('faktura_filtru'), await departmentId(admin, department), CZECH);
    });

    test.afterAll(async () => {
        if (authorPage) await authorPage.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-146 filtry polí, štítky a adresa: Minulý měsíc a částka 1 000–5 000 Kč najdou A, B a F z nové verze typu; × u částky, obnovení, Zpět prohlížeče i Zpět v detailu drží filtry; Zrušit filtry; samotná měna EUR najde D', async () => {
        test.setTimeout(300_000);
        const page = authorPage!;
        const { typeId, names: n, ids } = set!;
        const panel = page.locator('#documents-filters-panel');
        const chips = page.locator('#active-filters');
        const currency = page.locator('#filter-field-amount_total-currency');
        const min = page.locator('#filter-field-amount_total-min');
        const max = page.locator('#filter-field-amount_total-max');
        const lastMonth = { document_type_id: String(typeId), 'fields[due_date][period]': 'last_month' };
        const lastMonthAll = sorted(n.a, n.b, n.c, n.d, n.f);

        await gotoList(page);
        await openPanel(page, typeName);
        await expect(panel.locator('[data-field="amount_total"]')).toBeVisible();
        await expect(currency, 'Výběr měny začíná prázdný').toHaveValue('');
        await expect(chips, 'Otevření panelu ani pole částky filtr nevytvoří').toBeHidden();

        await page.locator('#filter-field-due_date').selectOption('last_month');
        const preselected = await expectedCurrency(page);
        await min.fill('1 000');
        await expect(currency, 'Vyplněné min předvybere naposledy použitou, jinak první měnu číselníku (U5)').toHaveValue(preselected);
        if (preselected !== 'CZK') await currency.selectOption('CZK');
        await max.fill('5 000');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(sorted(n.a, n.b, n.f));
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText('Datum splatnosti: Minulý měsíc');
        await expect(chips.locator('[data-filter="field:amount_total"]')).toContainText(/Celkem k úhradě: 1\s000 – 5\s000 Kč/);
        await expect(chips.locator('[data-filter="field:amount_total"] button')).toHaveAttribute('aria-label', /^Odebrat filtr: Celkem k úhradě/);
        await expect.poll(() => address(page)).toEqual({ ...lastMonth, 'fields[amount_total][currency]': 'CZK', 'fields[amount_total][min]': '1000', 'fields[amount_total][max]': '5000' });

        expect((await submit(page, () => chips.locator('[data-filter="field:amount_total"] button').click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(lastMonthAll);
        await expect(chips.locator('[data-filter="field:amount_total"]')).toHaveCount(0);
        await expect.poll(() => address(page), 'Adresa bez částky').toEqual(lastMonth);

        await reloadList(page);
        await expect.poll(() => names(page), 'Obnovení stránky drží filtry').toEqual(lastMonthAll);
        await expect(panel, 'Panel je otevřený, když adresa nese jeho filtr').toBeVisible();
        await expect(page.locator('#filter-field-due_date')).toHaveValue('last_month');
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText('Datum splatnosti: Minulý měsíc');
        expect(address(page)).toEqual(lastMonth);
        const filtered = new URL(page.url()).search;

        await page.getByRole('link', { name: n.a, exact: true }).click();
        await page.waitForURL(new RegExp(`/documents/${ids.a}$`));
        await page.goBack();
        await expect.poll(() => names(page), 'Zpět prohlížeče drží filtry').toEqual(lastMonthAll);
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText('Datum splatnosti: Minulý měsíc');
        expect(address(page)).toEqual(lastMonth);

        await page.getByRole('link', { name: n.b, exact: true }).click();
        await page.waitForURL(new RegExp(`/documents/${ids.b}$`));
        const back = page.locator('#document-back');
        await expect.poll(async () => new URL(String(await back.getAttribute('href')), page.url()).search, 'Zpět v detailu vede na seznam s posledními filtry (U15)').toBe(filtered);
        await back.click();
        await page.waitForURL((url) => url.pathname.endsWith('/documents') && url.search === filtered);
        await expect.poll(() => names(page)).toEqual(lastMonthAll);
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText('Datum splatnosti: Minulý měsíc');
        await expect(page.locator('#filter-field-due_date')).toHaveValue('last_month');
        expect(address(page)).toEqual(lastMonth);

        expect((await submit(page, () => page.getByRole('button', { name: 'Zrušit filtry', exact: true }).click())).status()).toBe(200);
        await expect(page).toHaveURL(/\/documents$/);
        await expect(chips).toBeHidden();
        await expect(page.locator('#filter-type')).toHaveValue('');
        await expect(page.locator('#filter-created')).toHaveValue('');
        await expect(panel.locator('.filter-field'), 'Panel bez polí a bez hodnot').toHaveCount(0);
        await expect.poll(() => names(page)).toEqual(sorted(n.a, n.b, n.c, n.d, n.e, n.f));

        await openPanel(page, typeName);
        await expect(currency).toHaveValue('');
        await currency.selectOption('EUR');
        await expect(min).toHaveValue('');
        await expect(max).toHaveValue('');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([n.d]);
        await expect(chips.locator('[data-filter="field:amount_total"]')).toContainText('Celkem k úhradě: v EUR');
        await expect.poll(() => address(page)).toEqual({ document_type_id: String(typeId), 'fields[amount_total][currency]': 'EUR' });
    });
});

// SC-147: autor běhu (role scénářů) zakládá faktury s dodavateli, variabilním symbolem a úhradou; uživatel s vlastní rolí
// běhu jen na Fakturu bez „vidí všechny doklady typu“ zakládá jednu vlastní. Kroky s obchodním partnerem dělá třetí
// uživatel běhu se svými doklady (dvě faktury s IČO běhu, jedna bez IČO a smlouva typu s vypnutým přepínačem).
test.describe.serial('Text, výběr, obchodní partner, založeno a viditelnost', () => {
    let admin: Page;
    let authorPage: Page | undefined;
    let viewerPage: Page | undefined;
    let partnerPage: Page | undefined;
    let ours: OurCompany = { filled: false, values: [] };
    let typeId = 0;
    let contractTypeId = 0;
    let department = 0;
    const tag = uid('filtr').split(' ').pop() ?? '';
    const departmentName = uid('Účtárna textových filtrů');
    const typeName = uid('Faktura textových filtrů');
    const contractType = uid('Smlouva textových filtrů');
    const author: ScenarioUser = { name: uid('Autor textových filtrů'), email: scenarioEmail('autortextu') };
    const viewer: ScenarioUser = { name: uid('Jen vlastní faktury'), email: scenarioEmail('jenvlastni') };
    const partnerAuthor: ScenarioUser = { name: uid('Autor partnerů'), email: scenarioEmail('autorpartneru') };
    const roleName = uid('Role jen faktury filtrů');
    const partnerWord = uid('Dodavatel');
    const partnerName = `${partnerWord} s.r.o.`;
    const docs = { n1: uid('Faktura Netkraj'), n2: uid('Faktura NETKRÁJ'), k: uid('Faktura Krajská'), own: uid('Faktura vlastní'), x1: uid('Faktura X první'), x2: uid('Faktura X druhá'), bare: uid('Faktura bez IČO'), contract: uid('Smlouva bez partnera') };
    const ids: Record<string, number> = {};

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        await createDepartment(admin, departmentName);
        department = await departmentId(admin, departmentName);
        typeId = await createRunType(admin, typeName, code('faktura_textu'), true, invoiceFields(CZECH));
        contractTypeId = await createRunType(admin, contractType, code('smlouva_textu'), false, [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }]);
        ensureUser(author);
        ensureUser(partnerAuthor);
        runRole(viewer, roleName, [typeId]);
        authorPage = await pageAs(browser, baseURL, author);
        viewerPage = await pageAs(browser, baseURL, viewer);
        partnerPage = await pageAs(browser, baseURL, partnerAuthor);
        ids.n1 = await addDocument(authorPage, typeId, department, docs.n1, { supplier: `Netkraj Studio ${tag}`, vs: VS, payment: 'zaplaceno' });
        ids.n2 = await addDocument(authorPage, typeId, department, docs.n2, { supplier: `NETKRÁJ ${tag} s.r.o.`, vs: `${VS}1`, payment: 'nezaplaceno' });
        ids.k = await addDocument(authorPage, typeId, department, docs.k, { supplier: `Krajská správa ${tag}`, payment: 'nezaplaceno' });
        ids.own = await addDocument(viewerPage, typeId, department, docs.own, { supplier: `Netkraj vlastní ${tag}`, payment: 'zaplaceno' });
    });

    test.afterAll(async () => {
        for (const page of [authorPage, viewerPage, partnerPage]) if (page) await page.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-147 text, výběr a založeno: obsahuje „netkraj“ i kmen „Netkraje“ najdou Netkraj i NETKRÁJ bez Krajské, je přesně najde jen VS běhu, „ab“ dá hlášku, Úhrada zaplaceno, Tento a Minulý měsíc; uživatel s rolí jen na Fakturu vidí se stejnými filtry jen svůj doklad i v počtu', async () => {
        test.setTimeout(300_000);
        const page = authorPage!;
        const panel = page.locator('#documents-filters-panel');
        const chips = page.locator('#active-filters');
        const supplier = page.locator('#filter-field-supplier');
        const vs = page.locator('#filter-field-vs');

        await gotoList(page);
        await openPanel(page, typeName);
        await expect(page.locator('#filter-field-supplier-op')).toHaveValue('contains');
        await supplier.fill('netkraj');
        const contains = await submit(page);
        expect(contains.status()).toBe(200);
        expect(((await contains.json()) as ListAnswer).meta.total).toBe(2);
        await expect.poll(() => names(page)).toEqual(sorted(docs.n1, docs.n2));
        await expect(chips.locator('[data-filter="field:supplier"]')).toContainText('Dodavatel obsahuje: netkraj');

        await supplier.fill('Netkraje');
        expect((await submit(page)).status()).toBe(200);
        await expect(chips.locator('[data-filter="field:supplier"]')).toContainText('Dodavatel obsahuje: Netkraje');
        await expect.poll(() => names(page), 'Kmen „Netkraje“ najde totéž').toEqual(sorted(docs.n1, docs.n2));

        await supplier.fill('');
        await page.locator('#filter-field-vs-op').selectOption('equals');
        await vs.fill(VS);
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page), `Je přesně ${VS}, ne ${VS}1`).toEqual([docs.n1]);
        await expect(chips.locator('[data-filter="field:vs"]')).toContainText(`Variabilní symbol je přesně: ${VS}`);

        await vs.fill('');
        await supplier.fill('ab');
        expect((await submit(page)).status()).toBe(422);
        await expect(panel.locator('[data-field="supplier"] .field-error')).toHaveText('Zadejte slovo aspoň o 3 znacích, nebo použijte Je přesně.');

        await supplier.fill('');
        await page.locator('#filter-field-payment').selectOption('zaplaceno');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([docs.n1]);
        await expect(chips.locator('[data-filter="field:payment"]')).toContainText('Úhrada: zaplaceno');

        await page.locator('#filter-field-payment').selectOption('');
        await page.locator('#filter-created').selectOption('this_month');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page), 'Založeno tento měsíc: všechny doklady běhu').toEqual(sorted(docs.n1, docs.n2, docs.k));
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Tento měsíc');
        await expect.poll(() => address(page)).toEqual({ document_type_id: String(typeId), created_period: 'this_month' });

        await page.locator('#filter-created').selectOption('last_month');
        expect((await submit(page)).status()).toBe(200);
        await expect(page.locator('#documents-empty-filtered')).toBeVisible();
        await expect(page.locator('#documents-empty-filtered')).toContainText('Filtrům neodpovídá žádný doklad.');
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Minulý měsíc');

        const restricted = viewerPage!;
        await gotoList(restricted);
        await openPanel(restricted, typeName);
        await restricted.locator('#filter-field-supplier').fill('netkraj');
        const own = await submit(restricted);
        expect(own.status()).toBe(200);
        const answer = (await own.json()) as ListAnswer;
        expect(answer.data.map((item) => item.id), 'Jen vlastní doklad, doklady jiného autora ne').toEqual([ids.own]);
        expect(answer.meta.total, 'Počet ve stránkování odpovídá jen vlastním dokladům').toBe(1);
        await expect.poll(() => names(restricted)).toEqual([docs.own]);
        await expect(restricted.locator('#active-filters [data-filter="field:supplier"]')).toContainText('Dodavatel obsahuje: netkraj');
    });

    test('SC-147 obchodní partner v panelu: našeptávač najde Dodavatele běhu se 2 doklady a štítkem, u typu Smlouva věta „nesleduje obchodní partnery“, Bez obchodního partnera vrátí jen fakturu bez IČO a smlouvu ne', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(360_000);
        const page = partnerPage!;
        await assertUnused(admin, ours, [ICO.supplier]);
        ids.x1 = await addDocument(page, typeId, department, docs.x1, { supplier_ico: ICO.supplier });
        ids.x2 = await addDocument(page, typeId, department, docs.x2, { supplier_ico: ICO.supplier });
        ids.bare = await addDocument(page, typeId, department, docs.bare, { supplier: `Bez IČO ${tag}` });
        ids.contract = await addDocument(page, contractTypeId, department, docs.contract, { contract_number: `SML-${tag}` });
        processQueue();
        await settle(page, { [ids.x1]: 'auto', [ids.x2]: 'auto', [ids.bare]: 'none' });
        const party = await partyOf(admin, ICO.supplier);
        expect((await api(admin, 'PUT', `/counterparties/${party}`, { name: partnerName })).status).toBe(200);

        const input = page.locator('#filter-counterparty');
        await gotoList(page);
        await openPanel(page, typeName);
        await expect(input).toBeVisible();
        await input.fill(partnerWord);
        const option = page.locator(`#filter-counterparty-options li[data-option="${party}"]`);
        await expect(option).toContainText(partnerName);
        await option.click();
        await expect(page.locator('#filter-counterparty-chosen')).toContainText(partnerName);
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(sorted(docs.x1, docs.x2));
        await expect(page.locator('#counterparty-filter')).toContainText(`Obchodní partner: ${partnerName}`);
        await expect.poll(() => address(page)).toEqual({ document_type_id: String(typeId), counterparty_id: String(party) });

        await page.locator('#filter-type').selectOption({ label: contractType });
        await expect(page.locator('#filter-counterparty-untracked')).toHaveText(`Typ „${contractType}“ nesleduje obchodní partnery.`);
        await expect(input).toBeHidden();
        expect((await submit(page)).status(), 'Partner s typem bez přepínače: 422 (U4)').toBe(422);
        await expect(page.locator('.error').first()).toHaveText(`Typ „${contractType}“ nesleduje obchodní partnery.`);

        await page.locator('#filter-type').selectOption('');
        await expect(input).toBeVisible();
        await input.click();
        const none = page.locator('#filter-counterparty-option-0');
        await expect(none).toHaveText('Bez obchodního partnera');
        await none.click();
        await expect(page.locator('#filter-counterparty-chosen')).toContainText('Bez obchodního partnera');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page), 'Jen faktura bez IČO; smlouva typu bez přepínače ne').toEqual([docs.bare]);
        await expect(page.locator('#counterparty-filter')).toContainText('Bez obchodního partnera');
        await expect.poll(() => address(page)).toEqual({ counterparty_id: 'none' });
    });
});

// SC-148: totéž jako SC-146 anglicky na vlastní sadě faktur s anglickými názvy polí; jazyk mění jen uživateli běhu.
test.describe.serial('Filtry polí anglicky', () => {
    let admin: Page;
    let englishPage: Page | undefined;
    let set: InvoiceSet | undefined;
    let ours: OurCompany = { filled: false, values: [] };
    const english: ScenarioUser = { name: uid('Anglický autor filtrů'), email: scenarioEmail('anglickyautor') };
    const department = uid('Účtárna anglických filtrů');
    const typeName = uid('Faktura anglických filtrů');

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        await createDepartment(admin, department);
        ensureUser(english);
        englishPage = await pageAs(browser, baseURL, english);
        set = await setUpInvoices(admin, englishPage, typeName, code('faktura_anglicky'), await departmentId(admin, department), ENGLISH);
    });

    test.afterAll(async () => {
        const restored = await restoreLocales().then(() => null, (error: unknown) => error);
        if (englishPage) await englishPage.context().close();
        if (admin) await admin.context().close();
        if (restored !== null) throw restored;
    });

    test('SC-148 totéž anglicky: More filters bez měny a štítku, Due date Last month a Total due 1,000.00–5,000 se štítky „Due date: Last month“ a „Total due: 1,000 – 5,000 CZK“, samotné EUR „in EUR“, vlastní rozsah ve tvaru n/j/Y; jazyk účtu se vrátí', async () => {
        test.setTimeout(300_000);
        const page = englishPage!;
        const { names: n } = set!;
        const panel = page.locator('#documents-filters-panel');
        const chips = page.locator('#active-filters');
        const currency = page.locator('#filter-field-amount_total-currency');
        const min = page.locator('#filter-field-amount_total-min');
        const max = page.locator('#filter-field-amount_total-max');
        const days = await calendar(page);

        const restore = await useLocale(page, 'en');
        await gotoList(page);
        await expect(page.locator('#documents-more-filters')).toContainText('More filters');
        await openPanel(page, typeName);
        await expect(panel.locator('#filters-created-title')).toHaveText('Created');
        await expect(currency).toHaveValue('');
        await expect(currency.locator('option[value=""]')).toHaveText('Currency');
        await expect(chips).toBeHidden();

        await page.locator('#filter-field-due_date').selectOption('last_month');
        const preselected = await expectedCurrency(page);
        await min.fill('1,000.00');
        await expect(currency, 'Vyplněné min předvybere měnu (U5)').toHaveValue(preselected);
        if (preselected !== 'CZK') await currency.selectOption('CZK');
        await max.fill('5,000');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page), 'Stejné doklady jako SC-146').toEqual(sorted(n.a, n.b, n.f));
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText('Due date: Last month');
        await expect(chips.locator('[data-filter="field:amount_total"]')).toContainText('Total due: 1,000 – 5,000 CZK');
        await expect(chips.locator('[data-filter="field:amount_total"] button')).toHaveAttribute('aria-label', /^Remove filter: Total due/);

        await min.fill('');
        await max.fill('');
        await currency.selectOption('EUR');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([n.d]);
        await expect(chips.locator('[data-filter="field:amount_total"]')).toContainText('Total due: in EUR');

        await currency.selectOption('');
        await page.locator('#filter-field-due_date').selectOption('custom');
        await page.locator('#filter-field-due_date-from').fill(days.lastMonthFirst);
        await page.locator('#filter-field-due_date-to').fill(days.lastMonthLast);
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(sorted(n.a, n.b, n.c, n.d, n.f));
        await expect(chips.locator('[data-filter="field:due_date"]'), 'Datum ve štítku ve tvaru n/j/Y').toContainText(`Due date: ${enDate(days.lastMonthFirst)} – ${enDate(days.lastMonthLast)}`);
        await expect(chips.locator('[data-filter="field:amount_total"]')).toHaveCount(0);

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText(new RegExp(`Due date: ${csDate(days.lastMonthFirst)} – ${csDate(days.lastMonthLast)}`));
        expect((await api<{ data: { locale: string | null } }>(page, 'GET', '/me')).data.data.locale).toBeNull();
    });

    test('SC-148 anglicky „No business partner“ v nabídce obchodního partnera vrátí doklady sady bez partnera', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(240_000);
        const page = englishPage!;
        const { names: n, ids } = set!;
        processQueue();
        await settle(page, Object.fromEntries(Object.values(ids).map((id) => [id, 'none' as const])));

        const restore = await useLocale(page, 'en');
        await gotoList(page);
        await openPanel(page, typeName);
        await expect(page.locator('#filters-counterparty-title')).toHaveText('Business partner');
        const input = page.locator('#filter-counterparty');
        await input.click();
        const none = page.locator('#filter-counterparty-option-0');
        await expect(none).toHaveText('No business partner');
        await none.click();
        await expect(page.locator('#filter-counterparty-chosen')).toContainText('No business partner');
        expect((await submit(page)).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(sorted(n.a, n.b, n.c, n.d, n.e, n.f));
        await expect(page.locator('#counterparty-filter')).toContainText('No business partner');

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        await expect(page.locator('#counterparty-filter')).toContainText('Bez obchodního partnera');
    });
});

// SC-149: kopie AI modulu běhu (id s kódem běhu, poskytovatel fake, jen serve). Tazatel je uživatel běhu s vlastní rolí
// jen na fakturu běhu (jen vlastní doklady), takže katalog pro model obsahuje jen typ běhu. Testovací pravidla
// filter_assistant odpovídají podle textu otázky a nesou id typu a klíče polí běhu.
test.describe.serial('AI asistent filtrů', () => {
    let admin: Page | undefined;
    let askerPage: Page | undefined;
    let baseURL = '';
    let serve: ChildProcess | null = null;
    let data = '';
    let activated = false;
    let ours: OurCompany = { filled: false, values: [] };
    let typeId = 0;
    let department = 0;
    let days: Calendar | undefined;
    const id = moduleId('ai34');
    const moduleName = `AI asistent filtrů ${id}`;
    const moduleNameEn = `AI filter assistant ${id}`;
    const tag = uid('asistent').split(' ').pop() ?? '';
    const departmentName = uid('Účtárna asistenta');
    const typeName = uid('Faktura asistenta');
    const asker: ScenarioUser = { name: uid('Tazatel asistenta'), email: scenarioEmail('tazatel') };
    const roleName = uid('Role asistenta filtrů');
    const docs = {
        overdueYesterday: uid('Faktura splatná včera'), overdueOld: uid('Faktura dávno po splatnosti'), dueToday: uid('Faktura splatná dnes'), dueLater: uid('Faktura splatná za týden'),
        undated: uid('Faktura bez splatnosti'), netkraj: uid('Faktura Netkraj'), alfaStavby: uid('Faktura Alfa Stavby'), alfaServis: uid('Faktura Alfa Servis'),
    };
    const partners = { netkraj: `Netkraj ${tag} s.r.o.`, alfaStavby: `Alfa ${tag} Stavby s.r.o.`, alfaServis: `Alfa ${tag} Servis s.r.o.` };
    const questions = {
        cs: `faktury ${tag} po splatnosti za letošek`, foreign: `faktury ${tag} s cizím polem`, en: `invoices ${tag} overdue this year`,
        partner: `faktury od Netkraje ${tag} po splatnosti za letošek`, several: `faktury od Alfy ${tag}`, unknown: `faktury od Omegy ${tag}`, partnerEn: `invoices from Netkraj ${tag} overdue this year`,
    };
    const ids: Record<string, number> = {};

    /** Asks the assistant from the open list page and returns the HTTP status of its answer. */
    async function ask(page: Page, question: string): Promise<number> {
        const field = page.locator('#assistant-question');
        if (!(await field.isVisible())) {
            await expect(page.locator('#documents-assistant')).toBeVisible();
            await page.locator('#documents-assistant').click();
        }
        await expect(field).toBeVisible();
        await field.fill(question);
        const answered = page.waitForResponse((response) => response.url().endsWith('/api/documents/filter-assistant') && response.request().method() === 'POST');
        await page.locator('#assistant-suggest').click();
        const response = await answered;
        await expect(page.locator('#assistant-working')).toBeHidden();
        return response.status();
    }

    async function stopServe(): Promise<void> {
        await new Promise((resolve) => {
            if (serve === null || serve.exitCode !== null || serve.signalCode !== null) { resolve(null); return; }
            serve.once('exit', resolve);
            serve.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        });
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(420_000);
        if (!fs.existsSync(path.join(MODULE, 'vendor/autoload.php'))) {
            throw new Error('Run composer install in modules/ai-suggest first.');
        }
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioModules(admin);
        await restoreSwitches(admin, 'filter_assistant');
        ours = await ourCompany(admin);

        await createDepartment(admin, departmentName);
        department = await departmentId(admin, departmentName);
        typeId = await createRunType(admin, typeName, code('faktura_asistenta'), true, invoiceFields(CZECH));
        runRole(asker, roleName, [typeId]);
        askerPage = await pageAs(browser, baseURL, asker);
        days = await calendar(askerPage);
        ids.overdueYesterday = await addDocument(askerPage, typeId, department, docs.overdueYesterday, { due_date: days.yesterday, payment: 'nezaplaceno' });
        ids.overdueOld = await addDocument(askerPage, typeId, department, docs.overdueOld, { due_date: days.daysAgo20, payment: 'nezaplaceno' });
        ids.dueToday = await addDocument(askerPage, typeId, department, docs.dueToday, { due_date: days.today, payment: 'nezaplaceno' });
        ids.dueLater = await addDocument(askerPage, typeId, department, docs.dueLater, { due_date: days.inAWeek, payment: 'zaplaceno' });
        ids.undated = await addDocument(askerPage, typeId, department, docs.undated, { payment: 'zaplaceno' });

        // The rules of the test provider, written once the type of the run exists (its id and the keys of its fields).
        const unset = { period: '', from: '', to: '', min: '', max: '', currency: '', value: '', contains: '', equals: '' };
        const proposal = (type: number, partner: string, period: string, fields: Record<string, string>[]) => ({
            document_type_id: type, department_id: 0, status: '', partner, without_partner: false, created: { period, from: '', to: '' }, fields: fields.map((field) => ({ ...unset, ...field })),
        });
        const overdue = (partner: string) => proposal(typeId, partner, 'this_year', [{ key: 'due_date', to: days!.yesterday }]);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-ai34-'));
        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({ filter_assistant: { rules: [
            { contains: `od Netkraje ${tag}`, output: overdue(`Netkraj ${tag}`) },
            { contains: `from Netkraj ${tag}`, output: overdue(`Netkraj ${tag}`) },
            { contains: `od Alfy ${tag}`, output: proposal(typeId, `Alfa ${tag}`, '', []) },
            { contains: `od Omegy ${tag}`, output: proposal(0, `Omega ${tag}`, '', []) },
            { contains: questions.foreign, output: proposal(typeId, '', '', [{ key: 'payment', value: 'zaplaceno' }, { key: 'cizi_pole', contains: 'sleva' }]) },
            { contains: `faktury ${tag} po splatnosti`, output: overdue('') },
            { contains: `invoices ${tag} overdue`, output: overdue('') },
        ] } }));

        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, name_en: moduleNameEn, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        activated = true;
        const env = { PATH: String(process.env.PATH), AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_MODEL: 'fake-small', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data,
            CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        serve = spawn('php', ['bin/ai-suggest', 'serve', '--port', String(port)], { cwd: MODULE, env, stdio: 'ignore' });
        await waitForPort(port);

        await silenceOtherAssistants(admin, 'filter_assistant', id, /^ai34-\d+$/);
        await askerPage.goto('/dashboard');
        const me = await api<{ meta: { filter_assistant?: boolean } }>(askerPage, 'GET', '/me');
        if (me.data.meta.filter_assistant === true) {
            throw new Error('Asistenta filtrů nabízí i po dočasném vypnutí přepínačů jiný aktivní modul (schopnost bez přepínače nebo s jiným nastavením): scénář by volal cizí model, proto končí.');
        }
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        const attempt = async (step: () => Promise<unknown>): Promise<void> => {
            try {
                await step();
            } catch (error) {
                errors.push(error);
            }
        };
        await attempt(() => restoreLocales());
        const page = admin;
        if (page) {
            if (activated) {
                await attempt(async () => {
                    await page.goto('/dashboard');
                    const off = await api(page, 'PUT', `/admin/modules/${id}/settings`, { values: { filter_assistant: false }, only: ['filter_assistant'] });
                    if (off.status !== 200) throw new Error(`Asistent filtrů u kopie ${id} se nevypnul (PUT ${off.status}).`);
                });
            }
            await attempt(() => restoreSwitches(page, 'filter_assistant'));
            if (activated) {
                await attempt(async () => {
                    const deactivated = await api(page, 'POST', `/admin/modules/${id}/deactivate`);
                    if (deactivated.status !== 200) throw new Error(`Kopie modulu ${id} se nedeaktivovala (POST ${deactivated.status}).`);
                });
            }
        }
        await stopServe();
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
        if (askerPage) await askerPage.context().close();
        if (admin) await admin.context().close();
        if (errors.length > 0) throw errors[0];
    });

    test('SC-149 asistent filtrů: ve výchozím stavu skrytý, správce ho zapne u kopie modulu; česká otázka předvyplní typ, splatnost do včerejška a Letos bez načtení seznamu a změny adresy, Použít filtry; cizí pole „nepoužil (1)“, Zahodit vrátí filtry; anglicky stejný návrh', async () => {
        test.setTimeout(420_000);
        const page = askerPage!;
        const settingsPage = admin!;
        const calendarDays = days!;
        const panel = page.locator('#documents-filters-panel');
        const chips = page.locator('#active-filters');
        const label = page.locator('#assistant-proposal-label');
        const overdue = sorted(docs.overdueYesterday, docs.overdueOld);
        const applied = { document_type_id: String(typeId), created_period: 'this_year', 'fields[due_date][to]': calendarDays.yesterday };
        const lists: string[] = [];
        page.on('request', (request) => { if (/\/api\/documents\?/.test(request.url())) lists.push(request.url()); });

        await gotoList(page);
        await expect(page.locator('#documents-more-filters')).toBeVisible();
        await expect(page.locator('#documents-assistant'), 'Ve výchozím stavu je asistent vypnutý').toBeHidden();

        await settingsPage.goto('/modules');
        await moduleRow(settingsPage, id).getByRole('button', { name: 'Nastavení' }).click();
        const settings = settingsPage.locator('#module-settings');
        await expect(settings).toBeVisible();
        await expect(settings.locator('.setting[data-field="model"] [data-locked]'), 'AI_MODEL v prostředí kopie: Administrace ukáže Model zamčený a povinnost odpadne (předpoklad 6)').toBeVisible({ timeout: 30_000 });
        const toggle = settingsPage.locator('#setting-filter_assistant');
        await expect(toggle, 'Přepínač Asistent filtrů kopie není zamčený (AI_FILTER_ASSISTANT scénář do prostředí nedává)').toBeVisible();
        await expect(settings.locator('.setting[data-field="filter_assistant"]')).toContainText('Asistent filtrů');
        await expect(toggle).not.toBeChecked();
        await toggle.check();
        await settingsPage.locator('#module-settings-save').click();
        await expect(settingsPage.locator('#modules-message')).toHaveText('Nastavení je uložené.');
        expect((await api<ModuleSettingsAnswer>(settingsPage, 'GET', `/admin/modules/${id}/settings`)).data.data.values.filter_assistant).toBe(true);

        await reloadList(page);
        const button = page.locator('#documents-assistant');
        await expect(button, 'Po obnovení stránky uživatel tlačítko vidí').toBeVisible();
        await expect(button).toContainText('Asistent filtrů');
        await button.click();
        await expect(page.locator('#assistant-question')).toBeFocused();
        await expect(page.locator('#assistant-privacy')).toHaveText(PRIVACY.cs);

        const url = page.url();
        const before = lists.length;
        expect(await ask(page, questions.cs)).toBe(200);
        await expect(label).toHaveText('Návrh asistenta');
        await expect(panel).toBeVisible();
        await expect(page.locator('#filter-type')).toHaveValue(String(typeId));
        await expect(page.locator('#filter-field-due_date')).toHaveValue('custom');
        await expect(page.locator('#filter-field-due_date-from')).toHaveValue('');
        await expect(page.locator('#filter-field-due_date-to')).toHaveValue(calendarDays.yesterday);
        await expect(page.locator('#filter-created')).toHaveValue('this_year');
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Letos');
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText(new RegExp(`Datum splatnosti: do ${csDate(calendarDays.yesterday)}`));
        await expect(page.locator('#assistant-dropped')).toBeHidden();
        expect(page.url(), 'Adresa se do Použít filtry nezmění').toBe(url);
        expect(lists.length, 'Seznam se do Použít filtry nenačte').toBe(before);

        expect((await submit(page, () => page.locator('#assistant-apply').click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual(overdue);
        await expect.poll(() => address(page)).toEqual(applied);
        await expect(label).toBeHidden();
        expect(page.url(), 'Otázka nikdy nejde do adresy').not.toContain('splatnosti');
        const appliedUrl = page.url();

        const listed = lists.length;
        expect(await ask(page, questions.foreign)).toBe(200);
        await expect(page.locator('#assistant-dropped')).toHaveText('Část otázky jsem nepoužil (1).');
        await expect(label).toBeVisible();
        await expect(page.locator('#filter-field-payment')).toHaveValue('zaplaceno');
        await expect(page.locator('#filter-created')).toHaveValue('');
        expect(page.url()).toBe(appliedUrl);
        expect(lists.length).toBe(listed);
        await page.locator('#assistant-discard').click();
        await expect(page.locator('#assistant-proposal')).toBeHidden();
        await expect(label).toBeHidden();
        await expect(page.locator('#filter-field-payment'), 'Zahodit vrátí předchozí filtry').toHaveValue('');
        await expect(page.locator('#filter-field-due_date-to')).toHaveValue(calendarDays.yesterday);
        await expect(page.locator('#filter-created')).toHaveValue('this_year');
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Letos');
        await expect(chips.locator('[data-filter="field:payment"]')).toHaveCount(0);
        expect(page.url()).toBe(appliedUrl);
        expect(lists.length).toBe(listed);
        await expect.poll(() => names(page)).toEqual(overdue);

        const restore = await useLocale(page, 'en');
        await gotoList(page);
        await expect(button).toContainText('Filter assistant');
        await button.click();
        await expect(page.locator('#assistant-privacy')).toHaveText(PRIVACY.en);
        await expect(page.locator('#assistant-suggest')).toContainText('Suggest filters');
        expect(await ask(page, questions.en)).toBe(200);
        await expect(label).toHaveText('Assistant’s proposal');
        await expect(page.locator('#filter-type')).toHaveValue(String(typeId));
        await expect(page.locator('#filter-field-due_date-to')).toHaveValue(calendarDays.yesterday);
        await expect(page.locator('#filter-created')).toHaveValue('this_year');
        await expect(chips.locator('[data-filter="created"]')).toContainText('Created: This year');
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText(`Datum splatnosti: to ${enDate(calendarDays.yesterday)}`);
        await expect(page.locator('#assistant-apply')).toContainText('Apply filters');
        await expect(page.locator('#assistant-discard')).toContainText('Discard');
        expect((await submit(page, () => page.locator('#assistant-apply').click())).status()).toBe(200);
        await expect.poll(() => names(page), 'Stejný návrh jako česky').toEqual(overdue);
        await expect.poll(() => address(page)).toEqual(applied);

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
    });

    test('SC-149 asistent s obchodním partnerem: jeden partner dá štítek a Použít filtry jeho doklad, jméno dvou partnerů výběr ze dvou kandidátů, neznámé jméno větu „jsem nenašel“; anglicky štítek Business partner', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(420_000);
        const page = askerPage!;
        const adminPage = admin!;
        const calendarDays = days!;
        const label = page.locator('#assistant-proposal-label');
        const chip = page.locator('#counterparty-filter');
        await assertUnused(adminPage, ours, [ICO.netkraj, ICO.alfaStavby, ICO.alfaServis]);
        // Run alone (--grep) the switch of the copy is still off: the administrator switches it on like Administrace does.
        if ((await api<ModuleSettingsAnswer>(adminPage, 'GET', `/admin/modules/${id}/settings`)).data.data.values.filter_assistant !== true) {
            expect((await api(adminPage, 'PUT', `/admin/modules/${id}/settings`, { values: { filter_assistant: true }, only: ['filter_assistant'] })).status).toBe(200);
        }

        await page.goto('/dashboard');
        ids.netkraj = await addDocument(page, typeId, department, docs.netkraj, { due_date: calendarDays.daysAgo3, supplier_ico: ICO.netkraj });
        ids.alfaStavby = await addDocument(page, typeId, department, docs.alfaStavby, { due_date: calendarDays.today, supplier_ico: ICO.alfaStavby });
        ids.alfaServis = await addDocument(page, typeId, department, docs.alfaServis, { due_date: calendarDays.today, supplier_ico: ICO.alfaServis });
        processQueue();
        await settle(page, { [ids.netkraj]: 'auto', [ids.alfaStavby]: 'auto', [ids.alfaServis]: 'auto' });
        const parties = { netkraj: await partyOf(adminPage, ICO.netkraj), alfaStavby: await partyOf(adminPage, ICO.alfaStavby), alfaServis: await partyOf(adminPage, ICO.alfaServis) };
        for (const key of ['netkraj', 'alfaStavby', 'alfaServis'] as const) {
            expect((await api(adminPage, 'PUT', `/counterparties/${parties[key]}`, { name: partners[key] })).status).toBe(200);
        }

        await gotoList(page);
        expect(await ask(page, questions.partner)).toBe(200);
        await expect(label).toHaveText('Návrh asistenta');
        await expect(chip).toContainText(`Obchodní partner: ${partners.netkraj}`);
        await expect(page.locator('#filter-field-due_date-to')).toHaveValue(calendarDays.yesterday);
        await expect(page.locator('#filter-created')).toHaveValue('this_year');
        await expect(page.locator('#assistant-note')).toBeHidden();
        expect((await submit(page, () => page.locator('#assistant-apply').click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([docs.netkraj]);
        await expect.poll(() => address(page)).toEqual({ document_type_id: String(typeId), counterparty_id: String(parties.netkraj), created_period: 'this_year', 'fields[due_date][to]': calendarDays.yesterday });

        await gotoList(page);
        expect(await ask(page, questions.several)).toBe(200);
        await expect(label).toBeVisible();
        const options = page.locator('#filter-counterparty-options');
        await expect(options.locator(`li[data-option="${parties.alfaStavby}"]`)).toContainText(partners.alfaStavby);
        await expect(options.locator(`li[data-option="${parties.alfaServis}"]`)).toContainText(partners.alfaServis);
        await expect(options.locator('li[data-option]'), 'Bez obchodního partnera a dva kandidáti').toHaveCount(3);
        await expect(page.locator('#assistant-note')).toBeHidden();
        await expect(chip).toBeHidden();
        await options.locator(`li[data-option="${parties.alfaStavby}"]`).click();
        await expect(page.locator('#filter-counterparty-chosen')).toContainText(partners.alfaStavby);
        await expect(chip).toContainText(`Obchodní partner: ${partners.alfaStavby}`);
        expect((await submit(page, () => page.locator('#assistant-apply').click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([docs.alfaStavby]);

        await gotoList(page);
        const before = page.url();
        expect(await ask(page, questions.unknown)).toBe(200);
        await expect(page.locator('#assistant-note')).toHaveText(`Obchodního partnera „Omega ${tag}“ jsem nenašel.`);
        await expect(page.locator('#assistant-proposal')).toBeHidden();
        await expect(chip).toBeHidden();
        expect(page.url(), 'Bez návrhu se adresa nezmění').toBe(before);

        const restore = await useLocale(page, 'en');
        await gotoList(page);
        expect(await ask(page, questions.partnerEn)).toBe(200);
        await expect(label).toHaveText('Assistant’s proposal');
        await expect(chip).toContainText(`Business partner: ${partners.netkraj}`);
        expect((await submit(page, () => page.locator('#assistant-apply').click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([docs.netkraj]);

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
    });
});

// SC-150: faktura a smlouva běhu propojené číslem (Propojení typů běhu nastavené přes API: faktura cituje číslo smlouvy
// v poli Číslo smlouvy). Hledání ve tvaru nadpisu bloku „Faktura <číslo> – <název>“ ukáže fakturu ve výsledcích
// a pod nimi blok „Propojené s“ se smlouvou (U16).
test.describe.serial('Hledání: nalezený doklad nad blokem Propojené s', () => {
    let admin: Page;
    let authorPage: Page | undefined;
    const tag = uid('poradi').split(' ').pop() ?? '';
    const numbers = { invoice: `FV-${tag}-1`, contract: `SML-${tag}-1` };
    const departmentName = uid('Středisko pořadí');
    const invoiceType = uid('Faktura pořadí');
    const contractType = uid('Smlouva pořadí');
    const author: ScenarioUser = { name: uid('Autor pořadí'), email: scenarioEmail('autorporadi') };
    const names = { invoice: uid('Faktura pořadí Netkraj'), contract: uid('Smlouva pořadí Netkraj') };
    const ids: Record<string, number> = {};

    async function search(page: Page, q: string): Promise<void> {
        await page.goto('/documents?q=' + encodeURIComponent(q));
        await expect(page.getByText('Načítám…')).toBeHidden();
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await createDepartment(admin, departmentName);
        const department = await departmentId(admin, departmentName);
        const contractTypeId = await createRunType(admin, contractType, code('smlouva_poradi'), false, [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }],
            { own_fields: ['contract_number'] });
        const invoiceTypeId = await createRunType(admin, invoiceType, code('faktura_poradi'), false, [
            { name: 'Číslo faktury', key: 'invoice_number', data_type: 'text', required: false },
            { name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false },
        ], { own_fields: ['invoice_number'], targets: [{ target_type_id: contractTypeId, fields: ['contract_number'] }] });
        ensureUser(author);
        authorPage = await pageAs(browser, baseURL, author);
        ids.contract = await addDocument(authorPage, contractTypeId, department, names.contract, { contract_number: numbers.contract });
        ids.invoice = await addDocument(authorPage, invoiceTypeId, department, names.invoice, { invoice_number: numbers.invoice, contract_number: numbers.contract });
        processQueue();
    });

    test.afterAll(async () => {
        if (authorPage) await authorPage.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-150 Hledání „Faktura <číslo> – <název>“: nalezená faktura je v DOM před blokem „Propojené s“ se smlouvou propojenou číslem, obojí viditelné', async () => {
        test.setTimeout(240_000);
        const page = authorPage!;
        const query = `Faktura ${numbers.invoice} – ${names.invoice}`;
        const block = page.locator(`section.search-linked[data-anchor="${ids.invoice}"]`);
        const linked = block.locator(`li.related-item[data-related="${ids.contract}"]`);

        await expect.poll(async () => {
            await search(page, query);
            return await linked.count();
        }, { timeout: 120_000, intervals: [3000], message: 'Faktura a smlouva běhu jsou propojené číslem' }).toBe(1);
        const found = result(page, names.invoice);
        await expect(found).toBeVisible();
        await expect(block).toBeVisible();
        await expect(block.locator('h3')).toContainText('Propojené s:');
        await expect(block.locator('h3')).toContainText(names.invoice);
        await expect(linked).toBeVisible();
        await expect(linked).toContainText(names.contract);
        expect(await found.evaluate((item, anchor) => {
            const section = document.querySelector(`section.search-linked[data-anchor="${anchor}"]`);
            return section !== null && (item.compareDocumentPosition(section) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
        }, ids.invoice), 'Nalezená faktura je v DOM před blokem Propojené s').toBe(true);
    });
});
