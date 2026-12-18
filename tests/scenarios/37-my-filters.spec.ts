import { test, expect, type Page, type Response } from '@playwright/test';
import {
    RUN, SCENARIO_PASSWORD, api, code, confirmDialog, ensureUser, login, pageAs, processQueue, restoreLocales, runRole, scenarioEmail, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 26 (SC-167 až SC-174): Moje filtry — Uložit tento filtr na stránce Dokumenty, blok Moje filtry v menu,
// lišta otevřeného filtru, Spravovat filtry, přeškrtnuté štítky problémů a limit 30. Každý blok si zakládá vlastní
// oddělení, role, typy a uživatele běhu; doklady zakládají uživatelé běhu přes API. Filtry ukládají jen uživatelé běhu
// (účet SCENARIO_EMAIL jen zakládá typy, skupiny a role a mění je); každý název filtru, i po přejmenování, vzniká přes
// uid(). Naši firmu scénáře nikdy nemění: podmínky s obchodním partnerem se při prázdné Naší firmě viditelně přeskočí;
// IČO běhu jsou z času spuštění a scénář před použitím ověří, že je registr instance nezná. Angličtina jen přes
// useLocale na uživateli běhu, restoreLocales() v afterAll. SC-173 svých 30 filtrů na konci smaže přes API.

const SKIP = 'Naše firma instance je prázdná — obchodní partneři se bez ní nepočítají a scénáře Naši firmu nemění.';

// Company IDs of the run from the time of day it started (HHMMSS of RUN); the leading 2 keeps them apart from the values
// of the other scenario files of the same run.
const stamp = RUN.slice(-6);
const ICO = { supplier: `2${stamp}7`, other: `2${stamp}8`, roleParty: `2${stamp}9` };

// Words of the searched text: letters only (FULLTEXT takes letters and digits, digits could read as a document number).
const letters = stamp.replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
const subject = `schval${letters}`;

const LIST = /\/api\/documents\?/;

type OurCompany = { filled: boolean; values: string[] };
type Party = { id: number; name: string | null };
type Problem = { key: string; code: string; message: string };
type Saved = { id: number; name: string; criteria: Record<string, unknown>; sort: string | null; problems: Problem[] };
type Item = { id: number; name: string };

const sorted = (...values: string[]): string[] => [...values].sort();

async function ourCompany(admin: Page): Promise<OurCompany> {
    await admin.goto('/dashboard');
    const answer = await api<{ data: { our_company: { ico: string | null; dic: string | null }[] } }>(admin, 'GET', '/admin/settings');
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
        expect(found.data.data.map((party) => party.id), `IČO běhu ${value} už na instanci patří obchodnímu partnerovi.`).toEqual([]);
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

/** A business partner of the run computed from the company ID of a document, named by the administrator. */
async function namedParty(admin: Page, author: Page, documents: number[], ico: string, name: string): Promise<number> {
    processQueue();
    await settle(author, Object.fromEntries(documents.map((id) => [id, 'auto' as const])));
    const party = await partyOf(admin, ico);
    expect((await api(admin, 'PUT', `/counterparties/${party}`, { name })).status).toBe(200);
    return party;
}

// A type of the run created by the administrator through the API; the switch of business partners is sent explicitly.
async function createRunType(admin: Page, name: string, typeCode: string, counterparties: boolean, fields: Record<string, unknown>[], groupId?: number): Promise<number> {
    await admin.goto('/dashboard');
    const created = await api<{ data: { id: number; counterparties: boolean } }>(admin, 'POST', '/document-types', { name, code: typeCode, counterparties, fields, ...(groupId === undefined ? {} : { group_id: groupId }) });
    expect(created.status, JSON.stringify(created.data)).toBe(201);
    expect(created.data.data.counterparties).toBe(counterparties);
    return created.data.data.id;
}

async function newDepartment(admin: Page, name: string): Promise<number> {
    await admin.goto('/dashboard');
    const created = await api<{ data: { id: number } }>(admin, 'POST', '/departments', { name });
    expect(created.status, JSON.stringify(created.data)).toBe(201);
    return created.data.data.id;
}

// A document of the user of the page, with its metadata given directly (POST /api/documents).
async function addDocument(page: Page, typeId: number, department: number, name: string, metadata: Record<string, unknown>): Promise<number> {
    const created = await api<{ data: { id: number } }>(page, 'POST', '/documents', { document_type_id: typeId, department_id: department, name, metadata });
    expect(created.status, `${name}: ${JSON.stringify(created.data)}`).toBe(201);
    return created.data.data.id;
}

async function userId(admin: Page, email: string): Promise<number> {
    const found = await api<{ data: { id: number; email: string }[] }>(admin, 'GET', `/admin/users?q=${encodeURIComponent(email)}`);
    const user = found.data.data.find((item) => item.email === email);
    expect(user, `Uživatel ${email}`).toBeDefined();
    return user!.id;
}

async function stored(page: Page, id: number): Promise<Saved> {
    const answer = await api<{ data: Saved }>(page, 'GET', `/document-filters/${id}`);
    expect(answer.status, JSON.stringify(answer.data)).toBe(200);
    return answer.data.data;
}

/** The names of the documents in the table, sorted. */
async function names(page: Page): Promise<string[]> {
    return (await page.locator('.documents-table tbody tr td.doc-name a').allInnerTexts()).map((text) => text.trim()).sort();
}

async function menuNames(page: Page): Promise<string[]> {
    return (await page.locator('#nav-document-filters a').allInnerTexts()).map((text) => text.trim());
}

async function dialogNames(page: Page): Promise<string[]> {
    return (await page.locator('#filters-manage-list .manage-filter-name').allInnerTexts()).map((text) => text.trim());
}

function menuLink(page: Page, id: number) {
    return page.locator(`#nav-document-filters a[data-filter="${id}"]`);
}

/** The highlighted links under Dokumenty that are visible: documents, group:ID or filter:ID. */
function lit(page: Page): Promise<string[]> {
    return page.locator('nav.sidebar .nav-documents a.active').evaluateAll((links) => links
        .filter((link) => link.getClientRects().length > 0)
        .map((link) => link.id === 'nav-documents' ? 'documents' : ((link as HTMLElement).dataset.group ? `group:${(link as HTMLElement).dataset.group}` : `filter:${(link as HTMLElement).dataset.filter}`)));
}

/** The query of the address of the page as key → value. */
function address(page: Page): Record<string, string> {
    return Object.fromEntries(new URL(page.url()).searchParams.entries());
}

function filterId(page: Page): number {
    return Number(new URL(page.url()).searchParams.get('filter'));
}

function listRequest(response: Response): boolean {
    return LIST.test(response.url()) && response.request().method() === 'GET';
}

/** Runs the action, waits for the request of the list it starts and for the page to finish it; gives the response back. */
async function listed(page: Page, action: () => Promise<unknown>): Promise<Response> {
    const loaded = page.waitForResponse(listRequest);
    await action();
    const response = await loaded;
    await expect(page.locator('#documents-title')).toBeVisible();
    await expect(page.locator('p', { hasText: /^(Načítám|Loading)/ }).first()).toBeHidden();
    return response;
}

/** Records the requests of the list and of the lookups a struck-out condition must never cause. */
function record(page: Page): string[] {
    const calls: string[] = [];
    page.on('request', (request) => {
        if (/\/api\/(documents\?|document-groups\/|counterparties\/|document-types\/\d)/.test(request.url())) calls.push(`${request.method()} ${request.url()}`);
    });
    return calls;
}

function filterButton(page: Page) {
    return page.locator('form.filters button[type="submit"]');
}

async function nameDialog(page: Page, name: string): Promise<void> {
    const dialog = page.locator('#filter-name-dialog');
    await expect(dialog).toBeVisible();
    await page.locator('#filter-name').fill(name);
    await page.locator('#filter-name-save').click();
    await expect(dialog).toBeHidden();
}

/** Saves the list on the page (Uložit tento filtr) under the name and gives the id of the new filter. */
async function saveThis(page: Page, name: string): Promise<number> {
    await page.locator('#documents-save-filter').click();
    return await named(page, name);
}

/** Gives the open dialog of the name of a new filter the name and gives the id of the filter the page switched to. */
async function named(page: Page, name: string): Promise<number> {
    await nameDialog(page, name);
    await expect(page.locator('#documents-title')).toHaveText(name);
    const id = filterId(page);
    expect(id, 'the page switched to the new filter').toBeGreaterThan(0);
    await expect.poll(() => menuNames(page), 'the new filter is in Moje filtry without a reload').toContain(name);
    return id;
}

/** Opens the list set by the address, checks its documents and saves it under the name. */
async function saveFromAddress(page: Page, url: string, name: string, documents: string[]): Promise<number> {
    expect((await listed(page, () => page.goto(url))).status()).toBe(200);
    await expect.poll(() => names(page)).toEqual(sorted(...documents));
    return await saveThis(page, name);
}

/** Opens the filter from Moje filtry on the dashboard while the requests are recorded; the list does not run. */
async function openBlocked(page: Page, id: number, calls: string[]): Promise<void> {
    await page.goto('/dashboard');
    await expect(menuLink(page, id)).toBeVisible();
    calls.length = 0;
    await menuLink(page, id).click();
    await page.waitForURL((url) => url.pathname.endsWith('/documents') && url.searchParams.get('filter') === String(id));
    await expect(page.locator('#saved-filter-problems')).toBeVisible();
    await expect(page.locator('p', { hasText: /^(Načítám|Loading)/ }).first()).toBeHidden();
    await page.waitForTimeout(600);
    expect(calls.filter((call) => LIST.test(call)), 'the list never runs while a struck-out condition is left').toEqual([]);
    for (const empty of ['#documents-empty', '#documents-empty-filtered', '#documents-empty-search']) {
        await expect(page.locator(empty), `${empty} while blocked`).toBeHidden();
    }
}

// SC-167 až SC-170: účetní běhu s vlastní rolí jen na Fakturu běhu s přepínačem partnerů (bez „vidí všechny doklady
// typu“) zakládá své doklady; tři pošle ke schválení v oddělení běhu se schvalovatelem běhu. Dva doklady se propojí
// (Najít související v SC-169).
test.describe.serial('Moje filtry účetní', () => {
    let admin: Page;
    let page: Page;
    let baseURL = '';
    let ours: OurCompany = { filled: false, values: [] };
    let typeId = 0;
    let party = 0;
    const accountant: ScenarioUser = { name: uid('Účetní filtrů'), email: scenarioEmail('ucetnifiltru') };
    const approver: ScenarioUser = { name: uid('Schvalovatel filtrů'), email: scenarioEmail('schvalovatelfiltru') };
    const typeName = uid('Faktura mých filtrů');
    const roleName = uid('Role účetní filtrů');
    const partnerWord = uid('Dodavatel filtrů');
    const partnerName = `${partnerWord} s.r.o.`;
    const docs = { inA: uid(`Faktura ${subject} A`), inB: uid(`Faktura ${subject} B`), draft: uid(`Faktura ${subject} koncept`), other: uid('Faktura jiného dodavatele') };
    const ids: Record<string, number> = {};
    const saved = { first: { id: 0, name: '' }, copy: { id: 0, name: '' }, literal: { id: 0, name: '' } };
    let manual: string[] = [];

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        if (ours.filled) await assertUnused(admin, ours, [ICO.supplier, ICO.other]);
        const department = await newDepartment(admin, uid('Účtárna mých filtrů'));
        ensureUser(approver);
        const workflow = await api(admin, 'PUT', `/departments/${department}/workflow`, { levels: [{ level_order: 1, name: 'Kontrola faktur', approvers: [await userId(admin, approver.email)] }] });
        expect(workflow.status, JSON.stringify(workflow.data)).toBe(200);
        typeId = await createRunType(admin, typeName, code('faktura_filtru'), true, [
            { name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false },
            { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
        ]);
        runRole(accountant, roleName, [typeId]);
        page = await pageAs(browser, baseURL, accountant);
        ids.inA = await addDocument(page, typeId, department, docs.inA, { supplier_ico: ICO.supplier });
        ids.inB = await addDocument(page, typeId, department, docs.inB, { supplier_ico: ICO.supplier });
        ids.draft = await addDocument(page, typeId, department, docs.draft, { supplier_ico: ICO.supplier });
        ids.other = await addDocument(page, typeId, department, docs.other, { supplier_ico: ICO.other });
        const linked = await api(page, 'POST', `/documents/${ids.inA}/related`, { document_id: ids.inB });
        expect(linked.status, JSON.stringify(linked.data)).toBe(201);
        for (const id of [ids.inA, ids.inB, ids.other]) {
            const submitted = await api(page, 'POST', `/documents/${id}/submit`);
            expect(submitted.ok, JSON.stringify(submitted.data)).toBe(true);
        }
        if (ours.filled) {
            party = await namedParty(admin, page, [ids.inA, ids.inB, ids.draft, ids.other], ICO.supplier, partnerName);
        }
    });

    test.afterAll(async () => {
        if (page) await page.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-167 Uložit tento filtr: typ, Ve schvalování a partner z formuláře, filtr v Moje filtry; po odhlášení a novém přihlášení i v jiném prohlížeči ho otevře z menu se stejnými doklady jako ručně nastavený seznam, odkaz svítí a nadpis je název filtru', async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const panel = page.locator('#documents-filters-panel');

        await listed(page, () => page.goto('/documents'));
        await expect(page.locator('#documents-save-filter'), 'bez podmínky se nic neukládá').toBeHidden();
        await page.locator('#filter-type').selectOption({ label: typeName });
        await page.locator('#filter-status').selectOption('in_approval');
        if (ours.filled) {
            if (!(await panel.isVisible())) await page.locator('#documents-more-filters').click();
            await expect(panel).toBeVisible();
            await page.locator('#filter-counterparty').fill(partnerWord);
            const option = page.locator(`#filter-counterparty-options li[data-option="${party}"]`);
            await expect(option).toContainText(partnerName);
            await option.click();
            await expect(page.locator('#filter-counterparty-chosen')).toContainText(partnerName);
        } else {
            testInfo.annotations.push({ type: 'skip', description: `Podmínka obchodního partnera: ${SKIP}` });
        }
        expect((await listed(page, () => filterButton(page).click())).status()).toBe(200);
        const expected = ours.filled ? sorted(docs.inA, docs.inB) : sorted(docs.inA, docs.inB, docs.other);
        await expect.poll(() => names(page), 'ručně nastavený seznam').toEqual(expected);
        manual = await names(page);

        await expect(page.locator('#documents-save-filter')).toHaveText('Uložit tento filtr');
        await page.locator('#documents-save-filter').click();
        await expect(page.locator('#filter-name-title')).toHaveText('Uložit tento filtr');
        await expect(page.locator('#filter-name')).toBeFocused();
        saved.first.name = uid('Faktury ve schvalování');
        saved.first.id = await named(page, saved.first.name);
        await expect(page.locator('#saved-filter-status')).toHaveText(`Filtr „${saved.first.name}“ byl uložen.`);
        await expect(page.locator('#nav-document-filters-title')).toHaveText('Moje filtry');
        expect(await menuNames(page)).toEqual([saved.first.name]);
        await expect(menuLink(page, saved.first.id)).toHaveAttribute('href', new RegExp(`/documents\\?filter=${saved.first.id}$`));
        await expect(menuLink(page, saved.first.id)).toHaveAttribute('title', saved.first.name);
        expect((await stored(page, saved.first.id)).criteria, 'uloží se podmínky, ne doklady').toEqual({ document_type_id: String(typeId), status: 'in_approval', ...(ours.filled ? { counterparty_id: String(party) } : {}) });

        await page.locator('header.topbar a[href$="/logout"]').click();
        await page.waitForURL('**/login');
        await login(page, accountant.email, SCENARIO_PASSWORD);
        const link = menuLink(page, saved.first.id);
        await expect(link).toHaveText(saved.first.name);
        expect((await listed(page, () => link.click())).status()).toBe(200);
        expect(filterId(page)).toBe(saved.first.id);
        await expect.poll(() => names(page), 'stejné doklady jako ručně nastavený seznam').toEqual(manual);
        await expect(page.locator('#documents-title')).toHaveText(saved.first.name);
        await expect(page.locator('nav.breadcrumb [aria-current="page"]')).toHaveText(saved.first.name);
        await expect.poll(() => lit(page), 'svítí jen odkaz otevřeného filtru').toEqual([`filter:${saved.first.id}`]);
        await expect(link).toHaveAttribute('aria-current', 'page');
        await expect(page.locator('#saved-filter-name')).toHaveText(saved.first.name);
        await expect(page.locator('#saved-filter-changed')).toBeHidden();
        await expect(page.locator('#filter-type')).toHaveValue(String(typeId));
        await expect(page.locator('#filter-status')).toHaveValue('in_approval');
        if (ours.filled) await expect(page.locator('#counterparty-filter')).toContainText(`Obchodní partner: ${partnerName}`);

        const elsewhere = await pageAs(browser, baseURL, accountant);
        try {
            const other = menuLink(elsewhere, saved.first.id);
            await expect(other, 'filtr je u účtu, ne v prohlížeči').toHaveText(saved.first.name);
            await listed(elsewhere, () => other.click());
            await expect.poll(() => names(elsewhere)).toEqual(manual);
            await expect(elsewhere.locator('#documents-title')).toHaveText(saved.first.name);
        } finally {
            await elsewhere.context().close();
        }
    });

    test('SC-168 otevřený filtr: text z hlavičky → neuložené změny → Uložit změny; řazení → Uložit jako nový přepne na nový filtr; Přejmenovat změní menu bez obnovení; Zpět z detailu vrátí neuloženou změnu; Zrušit filtry filtr zavře', async () => {
        test.setTimeout(300_000);
        const changed = page.locator('#saved-filter-changed');

        await listed(page, () => page.goto(`/documents?filter=${saved.first.id}`));
        await expect(changed).toBeHidden();
        await page.evaluate(() => { (window as unknown as { sc168: boolean }).sc168 = true; });
        await page.locator('#topsearch-q').fill(subject);
        await listed(page, () => page.locator('#topsearch-q').press('Enter'));
        await expect(changed, 'hledaný text z hlavičky filtr změní').toHaveText('neuložené změny');
        await expect.poll(() => names(page)).toEqual(sorted(docs.inA, docs.inB));
        await expect(page.locator('#saved-filter-update')).toHaveText('Uložit změny');
        await page.locator('#saved-filter-update').click();
        await expect(changed).toBeHidden();
        await expect(page.locator('#saved-filter-status')).toHaveText(`Filtr „${saved.first.name}“ byl uložen.`);
        expect((await stored(page, saved.first.id)).criteria).toMatchObject({ document_type_id: String(typeId), status: 'in_approval', q: subject });

        await listed(page, () => page.locator('#documents-sort').selectOption('created_at'));
        await expect(changed).toBeVisible();
        await page.locator('#saved-filter-save-as').click();
        await expect(page.locator('#filter-name-title')).toHaveText('Uložit jako nový');
        await expect(page.locator('#filter-name')).toHaveValue('');
        saved.copy.name = uid('Nejstarší ve schvalování');
        saved.copy.id = await named(page, saved.copy.name);
        expect(saved.copy.id).not.toBe(saved.first.id);
        await expect(changed).toBeHidden();
        await expect.poll(() => menuNames(page), 'nový filtr na konci menu').toEqual([saved.first.name, saved.copy.name]);
        await expect.poll(() => lit(page), 'stránka se přepnula na nový filtr').toEqual([`filter:${saved.copy.id}`]);
        expect(await stored(page, saved.copy.id)).toMatchObject({ sort: 'created_at', criteria: { q: subject, status: 'in_approval' } });

        await page.locator('#saved-filter-rename').click();
        await expect(page.locator('#filter-name-title')).toHaveText('Přejmenovat filtr');
        await expect(page.locator('#filter-name')).toHaveValue(saved.copy.name);
        saved.copy.name = uid('Přejmenovaný filtr');
        await nameDialog(page, saved.copy.name);
        await expect(page.locator('#documents-title')).toHaveText(saved.copy.name);
        await expect(page.locator('#saved-filter-status')).toHaveText(`Filtr byl přejmenován na „${saved.copy.name}“.`);
        await expect.poll(() => menuNames(page), 'menu se změní bez obnovení stránky').toEqual([saved.first.name, saved.copy.name]);
        await expect(menuLink(page, saved.copy.id)).toHaveAttribute('title', saved.copy.name);
        expect(await page.evaluate(() => (window as unknown as { sc168?: boolean }).sc168), 'stránka se mezitím neobnovila').toBe(true);

        await listed(page, () => page.locator('#documents-sort').selectOption('-created_at'));
        await expect(changed).toBeVisible();
        const unsaved = new URL(page.url()).search;
        await page.getByRole('link', { name: docs.inA, exact: true }).click();
        await page.waitForURL(new RegExp(`/documents/${ids.inA}$`));
        await listed(page, () => page.locator('#document-back').click());
        expect(new URL(page.url()).search, 'Zpět z detailu vrátí filtr i s neuloženou změnou').toBe(unsaved);
        await expect(page.locator('#documents-title')).toHaveText(saved.copy.name);
        await expect(changed).toBeVisible();
        await expect(page.locator('#documents-sort')).toHaveValue('-created_at');
        await expect(page.locator('#topsearch-q')).toHaveValue(subject);

        await listed(page, () => page.getByRole('button', { name: 'Zrušit filtry', exact: true }).click());
        await expect(page.locator('#saved-filter-bar'), 'Zrušit filtry filtr zavře').toBeHidden();
        await expect(page).toHaveURL(/\/documents$/);
        await expect(page.locator('#documents-title')).toHaveText('Dokumenty');
        await expect.poll(() => lit(page)).toEqual(['documents']);
        expect(await menuNames(page), 'zavřený filtr zůstává uložený').toEqual([saved.first.name, saved.copy.name]);
    });

    test('SC-169 seznam z Najít související s textem, Hledat doslovně, řazením Nejstarší a obdobím Tento měsíc: dialog řekne, že se souvislost neuloží; z menu se obnoví text, Hledat doslovně, štítek Tento měsíc a Nejstarší, bez souvislosti', async () => {
        test.setTimeout(300_000);
        const chips = page.locator('#active-filters');

        await page.goto(`/documents/${ids.inA}`);
        await listed(page, () => page.locator('#related-find').click());
        expect(address(page)).toEqual({ related_to: String(ids.inA) });
        await expect(page.locator('#related-to')).toContainText(docs.inA);
        await expect.poll(() => names(page)).toEqual([docs.inB]);

        await page.locator('#topsearch-q').fill(subject);
        await listed(page, () => page.locator('#topsearch-q').press('Enter'));
        await listed(page, () => page.locator('#search-literal').check());
        await listed(page, () => page.locator('#documents-sort').selectOption('created_at'));
        if (!(await page.locator('#documents-filters-panel').isVisible())) await page.locator('#documents-more-filters').click();
        await page.locator('#filter-created').selectOption('this_month');
        expect((await listed(page, () => filterButton(page).click())).status()).toBe(200);
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Tento měsíc');
        expect(address(page)).toMatchObject({ related_to: String(ids.inA), q: subject, literal: '1', sort: 'created_at', created_period: 'this_month' });
        await expect.poll(() => names(page), 'jen doklady související s A').toEqual([docs.inB]);

        await page.locator('#documents-save-filter').click();
        await expect(page.locator('#filter-name-not-stored')).toHaveText(`Neuloží se: Související s ${typeName} – ${docs.inA}.`);
        saved.literal.name = uid('Doslovně tento měsíc');
        saved.literal.id = await named(page, saved.literal.name);
        const kept = await stored(page, saved.literal.id);
        expect(kept.criteria, 'souvislost se neuloží').toEqual({ q: subject, literal: '1', created_period: 'this_month' });
        expect(kept.sort).toBe('created_at');

        await page.goto('/dashboard');
        await listed(page, () => menuLink(page, saved.literal.id).click());
        expect(address(page).related_to, 'bez souvislosti').toBeUndefined();
        await expect(page.locator('#related-to')).toBeHidden();
        await expect(page.locator('#documents-title')).toHaveText(saved.literal.name);
        await expect(page.locator('#topsearch-q')).toHaveValue(subject);
        await expect(page.locator('#search-literal')).toBeChecked();
        await expect(page.locator('#documents-sort')).toHaveValue('created_at');
        await expect(chips.locator('[data-filter="created"]')).toContainText('Založeno: Tento měsíc');
        await expect(page.locator('#saved-filter-changed')).toBeHidden();
        await expect.poll(() => names(page), 'bez souvislosti: všechny doklady s textem z tohoto měsíce').toEqual(sorted(docs.inA, docs.inB, docs.draft));
    });

    test('SC-170 Spravovat filtry: ↑ a ↓ změní pořadí v menu; Smazat otevřený filtr přes potvrzení: zmizí z menu, podmínky zůstanou jako ručně nastavený seznam a stará adresa ukáže „Uložený filtr už neexistuje“', async () => {
        test.setTimeout(300_000);
        const dialog = page.locator('#filters-manage-dialog');

        await listed(page, () => page.goto('/documents'));
        await expect.poll(() => menuNames(page)).toEqual([saved.first.name, saved.copy.name, saved.literal.name]);
        await expect(page.locator('#documents-manage-filters')).toHaveText('Spravovat filtry');
        await page.locator('#documents-manage-filters').click();
        await expect(dialog).toBeVisible();
        await expect(page.locator('#filters-manage-title')).toHaveText('Spravovat filtry');
        await expect.poll(() => dialogNames(page)).toEqual([saved.first.name, saved.copy.name, saved.literal.name]);
        const last = page.locator('#filters-manage-list .manage-filter', { has: page.locator('.manage-filter-name', { hasText: saved.literal.name }) });
        await expect(last.locator('.manage-down'), 'poslední níž nejde').toBeDisabled();
        await last.locator('.manage-up').click();
        await expect.poll(() => dialogNames(page)).toEqual([saved.first.name, saved.literal.name, saved.copy.name]);
        await expect(page.locator('#filters-manage-status')).toHaveText(`Filtr „${saved.literal.name}“ je teď na 2. místě z 3.`);
        const top = page.locator('#filters-manage-list .manage-filter', { has: page.locator('.manage-filter-name', { hasText: saved.first.name }) });
        await expect(top.locator('.manage-up'), 'první výš nejde').toBeDisabled();
        await top.locator('.manage-down').click();
        await expect.poll(() => dialogNames(page)).toEqual([saved.literal.name, saved.first.name, saved.copy.name]);
        await expect(page.locator('#filters-manage-status')).toHaveText(`Filtr „${saved.first.name}“ je teď na 2. místě z 3.`);
        await expect(page.locator('#filters-manage-save')).toHaveText('Uložit pořadí');
        await page.locator('#filters-manage-save').click();
        await expect(dialog).toBeHidden();
        await expect(page.locator('#saved-filter-status')).toHaveText('Pořadí filtrů bylo uloženo.');
        await expect.poll(() => menuNames(page), 'nové pořadí v menu bez obnovení stránky').toEqual([saved.literal.name, saved.first.name, saved.copy.name]);
        expect((await api<{ data: Item[] }>(page, 'GET', '/document-filters')).data.data.map((item) => item.name)).toEqual([saved.literal.name, saved.first.name, saved.copy.name]);

        await listed(page, () => menuLink(page, saved.copy.id).click());
        await expect(page.locator('#documents-title')).toHaveText(saved.copy.name);
        const before = await names(page);
        await page.locator('#saved-filter-delete').click();
        await expect(page.locator('#confirm-dialog-message')).toHaveText(`Smazat uložený filtr „${saved.copy.name}“? Podmínky zůstanou v seznamu.`);
        await confirmDialog(page);
        await expect(page.locator('#saved-filter-bar')).toBeHidden();
        await expect(page.locator('#saved-filter-status')).toHaveText(`Filtr „${saved.copy.name}“ byl smazán.`);
        await expect.poll(() => menuNames(page), 'smazaný filtr zmizí z menu').toEqual([saved.literal.name, saved.first.name]);
        await expect(page.locator('#documents-title')).toHaveText('Dokumenty');
        expect(address(page).filter).toBeUndefined();
        expect(address(page), 'podmínky zůstaly jako ručně nastavený seznam').toMatchObject({ document_type_id: String(typeId), status: 'in_approval', q: subject, sort: 'created_at' });
        await expect(page.locator('#documents-save-filter')).toBeVisible();
        expect(await names(page)).toEqual(before);
        expect((await api(page, 'GET', `/document-filters/${saved.copy.id}`)).status).toBe(404);

        await listed(page, () => page.goto(`/documents?filter=${saved.copy.id}`));
        await expect(page.locator('#saved-filter-note')).toHaveText('Uložený filtr už neexistuje.');
        expect(new URL(page.url()).search, 'filter z adresy zmizí').toBe('');
        await expect(page.locator('#documents-title')).toHaveText('Dokumenty');
    });
});

// SC-171: uživatel běhu s vlastní rolí na tři typy běhu (jeden ve skupině běhu) uloží tři filtry; správce pak vytvoří
// novou verzi typu bez pole, smaže skupinu a deaktivuje třetí typ.
test.describe.serial('Přeškrtnuté štítky uloženého filtru', () => {
    let admin: Page;
    let page: Page;
    let groupId = 0;
    const types = { grouped: 0, fields: 0, inactive: 0 };
    const user: ScenarioUser = { name: uid('Uživatel problémů filtrů'), email: scenarioEmail('problemyfiltru') };
    const fieldsTypeName = uid('Faktura polí filtrů');
    const groupName = uid('Skupina mých filtrů');
    const vs = `VS-${letters}`;
    const fields = [
        { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
        { name: 'Úhrada', key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'nezaplaceno'] },
    ];
    const docs = { grouped: uid('Doklad skupiny filtrů'), paid: uid('Faktura s VS filtrů'), other: uid('Faktura bez VS filtrů'), inactive: uid('Doklad deaktivovaného typu') };

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        const department = await newDepartment(admin, uid('Oddělení problémů filtrů'));
        const group = await api<{ data: { id: number } }>(admin, 'POST', '/admin/document-groups', { name: groupName });
        expect(group.status, JSON.stringify(group.data)).toBe(201);
        groupId = group.data.data.id;
        types.grouped = await createRunType(admin, uid('Smlouva skupiny filtrů'), code('smlouva_skupiny'), false, [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }], groupId);
        types.fields = await createRunType(admin, fieldsTypeName, code('faktura_poli'), false, fields);
        types.inactive = await createRunType(admin, uid('Typ k deaktivaci'), code('typ_deaktivace'), false, [{ name: 'Poznámka', key: 'note', data_type: 'text', required: false }]);
        runRole(user, uid('Role problémů filtrů'), [types.grouped, types.fields, types.inactive]);
        page = await pageAs(browser, baseURL, user);
        await addDocument(page, types.grouped, department, docs.grouped, { contract_number: `SML-${letters}` });
        await addDocument(page, types.fields, department, docs.paid, { vs, payment: 'zaplaceno' });
        await addDocument(page, types.fields, department, docs.other, { vs: 'jiný' });
        await addDocument(page, types.inactive, department, docs.inactive, { note: 'k deaktivaci' });
    });

    test.afterAll(async () => {
        if (page) await page.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-171 problémy: po nové verzi typu bez pole a smazání skupiny přeškrtnuté štítky s vysvětlením a seznam se nespustí; po odebrání štítku se seznam spustí a jde Uložit změny; filtr deaktivovaného typu běží normálně', async () => {
        test.setTimeout(300_000);
        await page.goto('/dashboard');
        const groupLink = page.locator(`nav.sidebar a[data-group="${groupId}"]`);
        await expect(groupLink).toBeVisible();
        await listed(page, () => groupLink.click());
        await page.locator('#filter-status').selectOption('draft');
        expect((await listed(page, () => filterButton(page).click())).status()).toBe(200);
        await expect.poll(() => names(page)).toEqual([docs.grouped]);
        const groupFilter = await saveThis(page, uid('Koncepty skupiny'));
        expect((await stored(page, groupFilter)).criteria).toEqual({ group_id: String(groupId), status: 'draft' });
        const fieldFilter = await saveFromAddress(page, `/documents?document_type_id=${types.fields}&fields[vs][equals]=${encodeURIComponent(vs)}`, uid('Faktury podle VS'), [docs.paid]);
        const inactiveFilter = await saveFromAddress(page, `/documents?document_type_id=${types.inactive}`, uid('Typ před deaktivací'), [docs.inactive]);

        await admin.goto('/dashboard');
        const version = await api(admin, 'PUT', `/document-types/${types.fields}`, { name: fieldsTypeName, counterparties: false, fields: fields.filter((field) => field.key !== 'vs') });
        expect(version.status, JSON.stringify(version.data)).toBe(200);
        expect((await api<{ data: { version: number } }>(admin, 'GET', `/document-types/${types.fields}`)).data.data.version, 'nová verze typu bez pole').toBe(2);
        expect((await api(admin, 'DELETE', `/admin/document-groups/${groupId}`)).status).toBe(204);
        expect((await api(admin, 'POST', `/document-types/${types.inactive}/deactivate`)).ok).toBe(true);

        const calls = record(page);
        const problems = page.locator('#saved-filter-problems');
        await openBlocked(page, groupFilter, calls);
        await expect(problems.locator('h3')).toHaveText('Tento filtr teď nejde použít');
        const group = page.locator('[data-problem="group_id"]');
        await expect(group).toHaveAttribute('data-code', 'group');
        await expect(group.locator('s'), 'štítek bez názvu skupiny').toHaveText('Skupina dokumentů');
        await expect(group.locator('.struck-note')).toHaveText('Tato skupina neexistuje nebo k ní nemáte přístup.');
        await expect(group.locator('.struck-note')).toHaveAttribute('role', 'alert');
        await expect(problems).not.toContainText(groupName);
        await expect(page.locator(`nav.sidebar a[data-group="${groupId}"]`), 'smazaná skupina zmizela z menu').toHaveCount(0);
        await expect(page.locator('#filter-status')).toHaveValue('draft');
        await expect(page.locator('#saved-filter-update')).toBeHidden();
        expect(calls.filter((call) => call.includes('/document-groups/')), 'stránka skupinu problému nenačítá').toEqual([]);
        await listed(page, () => group.locator('button').click());
        await expect(problems).toBeHidden();
        await expect.poll(() => names(page), 'po odebrání štítku se seznam spustí').toEqual(sorted(docs.grouped, docs.paid, docs.other, docs.inactive));
        await expect(page.locator('#saved-filter-changed')).toBeVisible();
        await page.locator('#saved-filter-update').click();
        await expect(page.locator('#saved-filter-changed')).toBeHidden();
        expect(await stored(page, groupFilter)).toMatchObject({ criteria: { status: 'draft' }, problems: [] });

        await openBlocked(page, fieldFilter, calls);
        const field = page.locator('[data-problem="fields.vs"]');
        await expect(field).toHaveAttribute('data-code', 'field');
        await expect(field.locator('s'), 'klíč a hodnota z uloženého filtru').toHaveText(`vs je přesně: ${vs}`);
        await expect(field.locator('.struck-note')).toHaveText('Aktuální verze typu dokumentu tuto podmínku pole nepřijme.');
        await expect(page.locator('#filter-type')).toHaveValue(String(types.fields));
        await listed(page, () => field.locator('button').click());
        await expect(problems).toBeHidden();
        await expect.poll(() => names(page)).toEqual(sorted(docs.paid, docs.other));
        await expect(page.locator('#saved-filter-changed')).toBeVisible();
        await page.locator('#saved-filter-update').click();
        await expect(page.locator('#saved-filter-changed')).toBeHidden();
        expect(await stored(page, fieldFilter)).toMatchObject({ criteria: { document_type_id: String(types.fields) }, problems: [] });

        await page.goto('/dashboard');
        await listed(page, () => menuLink(page, inactiveFilter).click());
        await expect(problems, 'deaktivovaný typ problém není').toBeHidden();
        await expect.poll(() => names(page)).toEqual([docs.inactive]);
        await expect(page.locator('#saved-filter-changed')).toBeHidden();
        await expect(page.locator('#filter-type')).toHaveValue(String(types.inactive));
        expect((await stored(page, inactiveFilter)).problems).toEqual([]);
    });
});

// SC-172: uživatel běhu s vlastní rolí na tři typy běhu (A s přepínačem partnerů, B a C, jen vlastní doklady) má filtr
// s typem B a filtr jen s partnerem z vlastního dokladu typu A; správce pak roli odebere typy A a B.
test.describe.serial('Typ a partner, které role už nemá', () => {
    let admin: Page;
    let page: Page;
    let ours: OurCompany = { filled: false, values: [] };
    let party = 0;
    let roleName = '';
    const types = { a: 0, b: 0, c: 0 };
    const typeNames = { a: uid('Faktura A role filtrů'), b: uid('Objednávka B role filtrů'), c: uid('Smlouva C role filtrů') };
    const filters = { type: 0, party: 0 };
    const user: ScenarioUser = { name: uid('Uživatel role filtrů'), email: scenarioEmail('rolefiltru') };
    const partnerWord = uid('Partner role filtrů');
    const partnerName = `${partnerWord} a.s.`;
    const docs = { a: uid('Faktura A filtrů'), b: uid('Objednávka B filtrů'), c: uid('Smlouva C filtrů') };
    const ids: Record<string, number> = {};

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourCompany(admin);
        if (ours.filled) await assertUnused(admin, ours, [ICO.roleParty]);
        const department = await newDepartment(admin, uid('Oddělení role filtrů'));
        types.a = await createRunType(admin, typeNames.a, code('faktura_role'), true, [{ name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false }]);
        types.b = await createRunType(admin, typeNames.b, code('objednavka_role'), false, [{ name: 'Číslo objednávky', key: 'order_number', data_type: 'text', required: false }]);
        types.c = await createRunType(admin, typeNames.c, code('smlouva_role'), false, [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }]);
        roleName = uid('Role tří typů filtrů');
        runRole(user, roleName, [types.a, types.b, types.c]);
        page = await pageAs(browser, baseURL, user);
        ids.a = await addDocument(page, types.a, department, docs.a, { supplier_ico: ICO.roleParty });
        ids.b = await addDocument(page, types.b, department, docs.b, { order_number: `OBJ-${letters}` });
        ids.c = await addDocument(page, types.c, department, docs.c, { contract_number: `SML-${letters}` });
        if (ours.filled) party = await namedParty(admin, page, [ids.a], ICO.roleParty, partnerName);
    });

    test.afterAll(async () => {
        if (page) await page.context().close();
        if (admin) await admin.context().close();
    });

    test('SC-172 typ mimo roli: po odebrání typů A a B z role ukáže filtr s typem B přeškrtnutý štítek „typ nemáte“ bez názvu typu a seznam se nespustí', async () => {
        test.setTimeout(300_000);
        filters.type = await saveFromAddress(page, `/documents?document_type_id=${types.b}`, uid('Jen objednávky B'), [docs.b]);
        if (ours.filled) {
            filters.party = await saveFromAddress(page, `/documents?counterparty_id=${party}`, uid('Jen partner role'), [docs.a]);
            expect((await stored(page, filters.party)).criteria, 'jen partner, bez typu').toEqual({ counterparty_id: String(party) });
        }

        await admin.goto('/dashboard');
        const roles = await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/admin/roles');
        const role = roles.data.data.find((item) => item.name === roleName);
        expect(role, `Role ${roleName}`).toBeDefined();
        const changed = await api(admin, 'PUT', `/admin/roles/${role!.id}`, { name: roleName, all_types: false, document_type_ids: [types.c] });
        expect(changed.status, JSON.stringify(changed.data)).toBe(200);

        const calls = record(page);
        await openBlocked(page, filters.type, calls);
        const chip = page.locator('[data-problem="document_type_id"]');
        await expect(chip).toHaveAttribute('data-code', 'type');
        await expect(chip.locator('s'), 'štítek bez názvu typu').toHaveText('Typ dokumentu');
        await expect(chip.locator('.struck-note')).toHaveText('Tento typ dokumentu nemáte k dispozici.');
        await expect(page.locator('#saved-filter-problems')).not.toContainText(typeNames.b);
        await expect(page.locator('#filter-type')).toHaveValue('');
        expect(calls.filter((call) => call.includes(`/document-types/${types.b}`)), 'stránka typ problému nenačítá').toEqual([]);
        const answer = await stored(page, filters.type);
        expect(answer.problems).toEqual([{ key: 'document_type_id', code: 'type', message: 'Tento typ dokumentu nemáte k dispozici.' }]);
        expect(JSON.stringify(answer.problems)).not.toContain(typeNames.b);
    });

    test('SC-172 partner z dokladu typu, který role už nemá: štítek partnera bez jména a seznam se nespustí', async () => {
        test.skip(!ours.filled, SKIP);
        test.setTimeout(240_000);
        const calls = record(page);
        await openBlocked(page, filters.party, calls);
        const chip = page.locator('[data-problem="counterparty_id"]');
        await expect(chip).toHaveAttribute('data-code', 'counterparty');
        await expect(chip.locator('s'), 'štítek bez jména partnera').toHaveText('Obchodní partner');
        await expect(chip.locator('.struck-note')).toHaveText('Tohoto obchodního partnera nevidíte nebo už neexistuje.');
        await expect(page.locator('#saved-filter-problems')).not.toContainText(partnerWord);
        await expect(page.locator('#counterparty-filter')).toBeHidden();
        expect(calls.filter((call) => call.includes('/counterparties/')), 'stránka partnera problému nenačítá').toEqual([]);
        expect(JSON.stringify((await stored(page, filters.party)).problems)).not.toContain(partnerWord);
    });
});

// SC-173: uživatel běhu (role scénářů) má 29 filtrů přes API, 30. uloží v prohlížeči a 31. dostane hlášku o limitu;
// na konci svých 30 filtrů smaže přes API.
test.describe.serial('Limit 30 filtrů', () => {
    let page: Page;
    const user: ScenarioUser = { name: uid('Uživatel limitu filtrů'), email: scenarioEmail('limitfiltru') };

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        ensureUser(user);
        page = await pageAs(browser, String(testInfo.project.use.baseURL), user);
    });

    test.afterAll(async () => {
        if (page) await page.context().close();
    });

    test('SC-173 limit: 29 filtrů přes API, 30. uloží v prohlížeči, 31. dostane „Máte už 30 filtrů. Nějaký smažte.“; na konci svých 30 filtrů smaže', async () => {
        test.setTimeout(300_000);
        await page.goto('/dashboard');
        try {
            for (let index = 1; index <= 29; index++) {
                const created = await api(page, 'POST', '/document-filters', { name: uid(`Limit ${index}`), criteria: { status: 'draft' } });
                expect(created.status, JSON.stringify(created.data)).toBe(201);
            }
            await listed(page, () => page.goto('/documents?status=approved'));
            await expect.poll(() => menuNames(page)).toHaveLength(29);
            await saveThis(page, uid('Třicátý filtr'));
            await expect(page.locator('#nav-document-filters a')).toHaveCount(30);

            await page.locator('#filter-status').selectOption('rejected');
            await listed(page, () => filterButton(page).click());
            await page.locator('#saved-filter-save-as').click();
            await page.locator('#filter-name').fill(uid('Jednatřicátý filtr'));
            await page.locator('#filter-name-save').click();
            await expect(page.locator('#filter-name-error')).toHaveText('Máte už 30 filtrů. Nějaký smažte.');
            await expect(page.locator('#filter-name-dialog'), 'dialog zůstane otevřený').toBeVisible();
            await page.locator('#filter-name-cancel').click();
            await expect(page.locator('#filter-name-dialog')).toBeHidden();
            expect((await api<{ data: Item[] }>(page, 'GET', '/document-filters')).data.data).toHaveLength(30);
        } finally {
            await page.goto('/dashboard');
            for (const filter of (await api<{ data: Item[] }>(page, 'GET', '/document-filters')).data.data) {
                expect((await api(page, 'DELETE', `/document-filters/${filter.id}`)).status).toBe(204);
            }
        }
        expect((await api<{ data: Item[] }>(page, 'GET', '/document-filters')).data.data, 'svých 30 filtrů scénář smazal').toEqual([]);
    });
});

// SC-174: anglicky (přepínač jazyka M21) na uživateli běhu s vlastní rolí na typ běhu; jazyk se mu na konci vrátí.
test.describe.serial('Moje filtry anglicky', () => {
    let admin: Page;
    let page: Page;
    let typeId = 0;
    const typeName = uid('Faktura anglických filtrů');
    const user: ScenarioUser = { name: uid('Anglický uživatel filtrů'), email: scenarioEmail('anglickefiltry') };
    const fields = [
        { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
        { name: 'Úhrada', key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'nezaplaceno'] },
    ];
    const vs = `VS-${letters}`;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        const baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        const department = await newDepartment(admin, uid('Oddělení anglických filtrů'));
        typeId = await createRunType(admin, typeName, code('faktura_anglicky'), false, fields);
        runRole(user, uid('Role anglických filtrů'), [typeId]);
        page = await pageAs(browser, baseURL, user);
        await addDocument(page, typeId, department, uid('Invoice of the run'), { vs, payment: 'zaplaceno' });
    });

    test.afterAll(async () => {
        const restored = await restoreLocales().then(() => null, (error: unknown) => error);
        if (page) await page.context().close();
        if (admin) await admin.context().close();
        if (restored !== null) throw restored;
    });

    test('SC-174 anglicky: Save this filter, My filters, dialogy názvu, Manage filters a smazání, přeškrtnutý štítek a poznámky; jazyk účtu se vrátí', async () => {
        test.setTimeout(300_000);
        const restore = await useLocale(page, 'en');
        const save = page.locator('#documents-save-filter');

        await listed(page, () => page.goto(`/documents?document_type_id=${typeId}`));
        await expect(save).toHaveText('Save this filter');
        await page.locator('#filter-status').selectOption('approved');
        await save.click();
        await expect(page.locator('#filter-name-title')).toHaveText('Save this filter');
        await expect(page.locator('label[for="filter-name"]')).toHaveText('Name');
        await expect(page.locator('#filter-name-pending')).toHaveText('Changes in the form you have not applied with Filter are not saved.');
        await expect(page.locator('#filter-name-save')).toHaveText('Save');
        await expect(page.locator('#filter-name-cancel')).toHaveText('Cancel');
        const first = uid('Invoices of the run');
        await nameDialog(page, first);
        await expect(page.locator('#documents-title')).toHaveText(first);
        await expect(page.locator('#saved-filter-status')).toHaveText(`The filter “${first}” has been saved.`);
        await expect(page.locator('#nav-document-filters-title')).toHaveText('My filters');
        await expect.poll(() => menuNames(page)).toEqual([first]);
        await expect(page.locator('#saved-filter-save-as')).toHaveText('Save as new');
        await expect(page.locator('#saved-filter-rename')).toHaveText('Rename');
        await expect(page.locator('#saved-filter-delete')).toHaveText('Delete');

        await page.locator('#filter-status').selectOption('approved');
        await listed(page, () => page.getByRole('button', { name: 'Filter', exact: true }).click());
        await expect(page.locator('#saved-filter-changed')).toHaveText('unsaved changes');
        await expect(page.locator('#saved-filter-update')).toHaveText('Save changes');
        await page.locator('#saved-filter-save-as').click();
        await expect(page.locator('#filter-name-title')).toHaveText('Save as new');
        const second = uid('Approved invoices');
        await nameDialog(page, second);
        const secondId = filterId(page);
        await expect.poll(() => menuNames(page)).toEqual([first, second]);

        await expect(page.locator('#documents-manage-filters')).toHaveText('Manage filters');
        await page.locator('#documents-manage-filters').click();
        await expect(page.locator('#filters-manage-title')).toHaveText('Manage filters');
        await expect(page.locator('#filters-manage-hint')).toHaveText('The order of the filters applies to the My filters menu. Move a filter with the arrows and save the order.');
        await expect(page.locator('#filters-manage-save')).toHaveText('Save order');
        await expect(page.locator('#filters-manage-list .manage-up').last()).toHaveAccessibleName(`Move up: ${second}`);
        await page.locator('#filters-manage-cancel').click();
        await expect(page.locator('#filters-manage-dialog')).toBeHidden();

        await page.locator('#saved-filter-rename').click();
        await expect(page.locator('#filter-name-title')).toHaveText('Rename the filter');
        await page.locator('#filter-name-cancel').click();
        await expect(page.locator('#filter-name-dialog')).toBeHidden();

        await page.locator('#saved-filter-delete').click();
        await expect(page.locator('#confirm-dialog-message')).toHaveText(`Delete the saved filter “${second}”? The conditions stay in the list.`);
        await confirmDialog(page);
        await expect(page.locator('#saved-filter-status')).toHaveText(`The filter “${second}” has been deleted.`);
        await expect.poll(() => menuNames(page)).toEqual([first]);
        await listed(page, () => page.goto(`/documents?filter=${secondId}`));
        await expect(page.locator('#saved-filter-note')).toHaveText('The saved filter no longer exists.');

        const struck = await api<{ data: Saved }>(page, 'POST', '/document-filters', { name: uid('Invoice by variable symbol'), criteria: { document_type_id: String(typeId), fields: { vs: { equals: vs } } } });
        expect(struck.status, JSON.stringify(struck.data)).toBe(201);
        const onlyType = await api<{ data: Saved }>(page, 'POST', '/document-filters', { name: uid('Search only'), criteria: { q: `zprava${letters}`, only_type: String(typeId) } });
        expect(onlyType.status, JSON.stringify(onlyType.data)).toBe(201);
        await admin.goto('/dashboard');
        const version = await api(admin, 'PUT', `/document-types/${typeId}`, { name: typeName, counterparties: false, fields: fields.filter((field) => field.key !== 'vs') });
        expect(version.status, JSON.stringify(version.data)).toBe(200);

        await openBlocked(page, struck.data.data.id, record(page));
        await expect(page.locator('#saved-filter-problems h3')).toHaveText('This filter cannot be used now');
        await expect(page.locator('#saved-filter-problems p.hint')).toHaveText('The list runs once you remove all struck-out conditions. You can then save the filter again.');
        const field = page.locator('[data-problem="fields.vs"]');
        await expect(field.locator('s')).toHaveText(`vs is exactly: ${vs}`);
        await expect(field.locator('.struck-note')).toHaveText('The current version of the document type does not accept this field condition.');
        await expect(field.locator('button')).toHaveAttribute('aria-label', `Remove the condition: vs is exactly: ${vs}`);

        await page.goto('/dashboard');
        await listed(page, () => menuLink(page, onlyType.data.data.id).click());
        await expect(page.locator('#saved-filter-only-type')).toHaveText(`Search only: ${typeName} was not applied to this text.`);

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
        expect((await api<{ data: { locale: string | null } }>(page, 'GET', '/me')).data.data.locale).toBeNull();
    });
});
