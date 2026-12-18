import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import path from 'node:path';
import { code, confirmDialog, uid } from './support/ui';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';

// Milník 26, části B1–B4: uložené filtry na stránce Dokumenty proti skutečnému API na contexico_test. Otevření přes
// ?filter= (nejdřív uložený filtr, pak jediný požadavek seznamu), Uložit tento filtr s dialogem názvu, lišta otevřeného
// filtru (neuložené změny, Uložit změny, Uložit jako nový, Přejmenovat, Smazat), přeškrtnuté štítky problémů, poznámka
// Hledat jen, skupina s jedním typem, limit 30 a anglické texty. Každý test své filtry na konci smaže přes API.
// S proměnnou M26_B_SHOTS (adresář) test SF-06 uloží snímky stavů při 1280 a 1024 px.

type Answer<T> = { ok: boolean; status: number; data: T };
type Saved = { id: number; name: string; criteria: Record<string, unknown>; sort: string | null; problems: { key: string; code: string; message: string }[] };
type Detail = { action: string; filter: { id: number; name: string } | null; group?: number | null };

const LIST = /\/api\/documents\?/;
const SHOTS = process.env.M26_B_SHOTS ?? '';

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

/** A letters-only marker: digits could read as a company ID or a date. */
function marker(prefix: string): string {
    return prefix + Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
}

/** Runs the action, waits for the request of the list it starts and for the page to finish it; gives the request back. */
async function listed(page: Page, action: () => Promise<unknown>): Promise<string> {
    const response = page.waitForResponse((r) => r.request().method() === 'GET' && LIST.test(r.url()));
    await action();
    const url = (await response).url();
    await expect(page.locator('#documents-title')).toBeVisible();
    await expect(page.locator('p', { hasText: /^(Načítám|Loading)/ }).first()).toBeHidden();
    return url;
}

async function names(page: Page): Promise<string[]> {
    return (await page.locator('tbody tr td.doc-name a').allInnerTexts()).map((text) => text.trim()).sort();
}

function search(page: Page): string {
    return new URL(page.url()).search;
}

async function noHorizontalScroll(page: Page, label: string): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${label}: no horizontal scroll`).toBeLessThanOrEqual(0);
}

async function shot(page: Page, name: string): Promise<void> {
    if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${name}.png`) });
}

/** Records the requests of the list and of the saved filters, in their order. */
function record(page: Page): string[] {
    const calls: string[] = [];
    page.on('request', (request) => {
        if (/\/api\/(documents\?|document-filters|document-groups\/|counterparties\/|document-types\/\d)/.test(request.url())) calls.push(`${request.method()} ${request.url()}`);
    });
    return calls;
}

/** The window events the page sent while the action ran. */
async function eventsDuring(page: Page, action: () => Promise<unknown>): Promise<Detail[]> {
    const before = (await events(page)).length;
    await action();
    return (await events(page)).slice(before);
}

/** Answers GET /api/document-filters/{id} with a made-up filter, as the server sends the problems of a stored one. */
async function stubFilter(page: Page, filter: Saved): Promise<void> {
    await page.route(`**/api/document-filters/${filter.id}`, (route) => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: filter }) })
        : route.continue());
}

/** Keeps the details of the window events of the page for the menu (B6) in window.__events. */
async function spyEvents(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const events: unknown[] = [];
        (window as unknown as { __events: unknown[] }).__events = events;
        window.addEventListener('dms-document-filters', (event) => events.push((event as CustomEvent).detail));
        window.addEventListener('dms-list-filter', (event) => events.push({ action: 'shown', ...(event as CustomEvent).detail }));
    });
}

function events(page: Page): Promise<Detail[]> {
    return page.evaluate(() => (window as unknown as { __events: Detail[] }).__events);
}

async function saveFilter(page: Page, criteria: Record<string, unknown>, name: string, sort: string | null = null): Promise<Saved> {
    const saved = await api<{ data: Saved }>(page, 'POST', '/document-filters', { name, criteria, sort });
    expect(saved.status, JSON.stringify(saved.data)).toBe(201);
    return saved.data.data;
}

async function forgetFilters(page: Page): Promise<void> {
    if (page.isClosed()) return;
    await page.goto('/dashboard');
    const list = await api<{ data: { id: number }[] }>(page, 'GET', '/document-filters');
    for (const filter of list.data.data) await api(page, 'DELETE', `/document-filters/${filter.id}`);
}

async function nameDialog(page: Page, name: string): Promise<void> {
    const dialog = page.locator('#filter-name-dialog');
    await expect(dialog).toBeVisible();
    await page.locator('#filter-name').fill(name);
    await page.locator('#filter-name-save').click();
    await expect(dialog).toBeHidden();
}

type Field = { name: string; key: string; data_type: string; required: boolean; options?: string[] };

const FIELDS: Field[] = [
    { name: 'Úhrada', key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'nezaplaceno'] },
    { name: 'Množství', key: 'quantity', data_type: 'number', required: false },
    { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
];

/** A type with the fields of FIELDS (in a group when given) and its documents, created by the administrator. */
async function invoiceType(admin: Page, documents: { name: string; metadata: Record<string, unknown> }[], groupId?: number): Promise<{ typeId: number; typeName: string; ids: Record<string, number>; finance: number }> {
    await admin.goto('/dashboard');
    const typeName = uid('Faktura filtru');
    const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', { name: typeName, code: code('faktura_ulozeni'), fields: FIELDS, ...(groupId ? { group_id: groupId } : {}) });
    expect(type.status, JSON.stringify(type.data)).toBe(201);
    const finance = (await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance')?.id ?? 0;
    const ids: Record<string, number> = {};
    for (const document of documents) {
        const created = await api<{ data: { id: number } }>(admin, 'POST', '/documents', { document_type_id: type.data.data.id, department_id: finance, name: document.name, metadata: document.metadata });
        expect(created.status, document.name).toBe(201);
        ids[document.name] = created.data.data.id;
    }
    return { typeId: type.data.data.id, typeName, ids, finance };
}

async function newGroup(admin: Page): Promise<{ id: number; name: string }> {
    await admin.goto('/dashboard');
    const name = uid('Skupina filtrů');
    const group = await api<{ data: { id: number } }>(admin, 'POST', '/admin/document-groups', { name });
    expect(group.status).toBe(201);
    return { id: group.data.data.id, name };
}

test.describe('Uložené filtry na stránce Dokumenty (milník 26, části B1–B4)', () => {
    test('SF-01 Uložit tento filtr: jen s podmínkou a bez chyby, dialog názvu, poznámky, chyba názvu, přepnutí na nový filtr', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('sfa');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId, typeName, ids } = await invoiceType(asAdmin, [{ name: docs.a, metadata: { payment: 'zaplaceno', vs: 'VS-1' } }, { name: docs.b, metadata: { payment: 'nezaplaceno' } }]);
        await spyEvents(asAdmin);
        try {
            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect(asAdmin.locator('#documents-save-filter'), 'nothing to save without a condition').toBeHidden();
            await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}&fields[nope][value]=x`));
            await expect(asAdmin.locator('div.error')).toBeVisible();
            await expect(asAdmin.locator('#documents-save-filter'), 'hidden after an error').toBeHidden();

            await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}&related_to=${ids[docs.a]}`));
            await expect(asAdmin.locator('#documents-save-filter')).toHaveText('Uložit tento filtr');
            await asAdmin.locator('#documents-save-filter').click();
            await expect(asAdmin.locator('#filter-name-title')).toHaveText('Uložit tento filtr');
            await expect(asAdmin.locator('#filter-name'), 'the name field has the focus').toBeFocused();
            await expect(asAdmin.locator('#filter-name-not-stored'), 'related_to is never saved').toHaveText(`Neuloží se: Související s ${typeName} – ${docs.a}.`);
            await expect(asAdmin.locator('#filter-name-pending')).toBeHidden();
            await expect(asAdmin.locator('#filter-name'), 'the hidden warning about the form does not describe the field').toHaveAccessibleDescription(`Neuloží se: Související s ${typeName} – ${docs.a}.`);
            await asAdmin.locator('#filter-name-cancel').click();
            await expect(asAdmin.locator('#filter-name-dialog')).toBeHidden();

            await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}&fields[payment][value]=zaplaceno`));
            await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
            await asAdmin.locator('#filter-status').selectOption('approved');
            await asAdmin.locator('#documents-save-filter').click();
            await expect(asAdmin.locator('#filter-name-pending'), 'a change of the form not applied by Filtrovat is not saved').toHaveText('Změny ve formuláři, které jste nepoužili tlačítkem Filtrovat, se neuloží.');
            await expect(asAdmin.locator('#filter-name-not-stored')).toBeHidden();
            await expect(asAdmin.locator('#filter-name')).toHaveAccessibleDescription('Změny ve formuláři, které jste nepoužili tlačítkem Filtrovat, se neuloží.');
            await asAdmin.locator('#filter-name-save').click();
            await expect(asAdmin.locator('#filter-name-error'), 'the 422 of the name at the field').toHaveText('Pole název filtru je povinné.');
            const name = uid('Zaplacené faktury');
            await nameDialog(asAdmin, name);

            await expect(asAdmin.locator('#saved-filter-name'), 'the button is gone: the focus goes to the name of the new filter').toBeFocused();
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText(`Filtr „${name}“ byl uložen.`);
            await expect(asAdmin.locator('#saved-filter-status')).toHaveAttribute('role', 'status');
            await expect(asAdmin.locator('#documents-title')).toHaveText(name);
            const id = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            expect(search(asAdmin), 'the page switched to the new filter').toBe(`?document_type_id=${typeId}&fields[payment][value]=zaplaceno&filter=${id}`);
            await expect(asAdmin.locator('#saved-filter-name')).toHaveText(name);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            await expect(asAdmin.locator('#documents-save-filter')).toBeHidden();
            await expect(asAdmin.locator('#saved-filter-update')).toBeHidden();
            await expect(asAdmin.locator('#saved-filter-save-as')).toHaveText('Uložit jako nový');
            await expect(asAdmin.locator('nav.breadcrumb [aria-current="page"]')).toHaveText(name);
            const stored = await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${id}`);
            expect(stored.data.data.criteria, 'the last loaded state, never the unapplied form').toEqual({ document_type_id: String(typeId), fields: { payment: { value: 'zaplaceno' } } });
            expect(stored.data.data.sort).toBeNull();
            expect(await events(asAdmin)).toContainEqual({ action: 'created', filter: { id, name } });
            expect(await events(asAdmin)).toContainEqual({ action: 'shown', filter: id, group: null });

            await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}`));
            await asAdmin.locator('#documents-save-filter').click();
            await asAdmin.locator('#filter-name').fill(name.toUpperCase());
            await asAdmin.locator('#filter-name-save').click();
            await expect(asAdmin.locator('#filter-name-error')).toHaveText('Filtr s tímto názvem už máte (velikost písmen a diakritika se nerozlišují).');
            await asAdmin.keyboard.press('Escape');
            await expect(asAdmin.locator('#filter-name-dialog')).toBeHidden();
            expect(search(asAdmin)).toBe(`?document_type_id=${typeId}`);
        } finally {
            await forgetFilters(asAdmin);
        }
    });

    test('SF-02 otevření ?filter= nejdřív načte filtr, změna přežije obnovení i Zpět, Uložit změny, Uložit jako nový, Přejmenovat, Smazat, Zrušit filtry', async ({ asAdmin }) => {
        test.setTimeout(150_000);
        const m = marker('sfb');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId, ids } = await invoiceType(asAdmin, [{ name: docs.a, metadata: { payment: 'zaplaceno', vs: 'VS-1' } }, { name: docs.b, metadata: { payment: 'nezaplaceno' } }]);
        const name = uid('Moje faktury');
        const saved = await saveFilter(asAdmin, { document_type_id: String(typeId), fields: { payment: { value: 'zaplaceno' } } }, name);
        await spyEvents(asAdmin);
        try {
            const calls = record(asAdmin);
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${saved.id}`));
            await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
            const opening = calls.filter((call) => call.includes('/api/document-filters') || LIST.test(call));
            expect(opening[0], 'the saved filter first').toBe(`GET ${BASE_URL}/api/document-filters/${saved.id}`);
            expect(opening.filter((call) => LIST.test(call)), 'one request of the list, never an unfiltered one first').toHaveLength(1);
            expect(opening[1]).toContain(`document_type_id=${typeId}`);
            expect(search(asAdmin), 'the conditions are written and filter stays').toBe(`?document_type_id=${typeId}&fields[payment][value]=zaplaceno&filter=${saved.id}`);
            await expect(asAdmin.locator('#documents-title')).toHaveText(name);
            await expect(asAdmin.locator('nav.breadcrumb')).toHaveText(`Dokumenty${name}`);
            await expect(asAdmin.locator('#saved-filter-name')).toHaveText(name);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            await expect(asAdmin.locator('#filter-type')).toHaveValue(String(typeId));
            await expect(asAdmin.locator('#filter-field-payment')).toHaveValue('zaplaceno');
            await expect(asAdmin.locator('#documents-save-filter')).toBeHidden();

            await asAdmin.locator('#topsearch-q').fill(m);
            await listed(asAdmin, () => asAdmin.locator('#topsearch-q').press('Enter'));
            await expect(asAdmin.locator('#saved-filter-changed'), 'the search field of the header changes the filter').toHaveText('neuložené změny');
            await expect(asAdmin.locator('#saved-filter-update')).toHaveText('Uložit změny');
            await listed(asAdmin, () => asAdmin.locator('#documents-sort').selectOption('created_at'));
            const changed = `?document_type_id=${typeId}&q=${m}&sort=created_at&fields[payment][value]=zaplaceno&filter=${saved.id}`;
            expect(search(asAdmin)).toBe(changed);

            await listed(asAdmin, () => asAdmin.reload());
            expect(search(asAdmin)).toBe(changed);
            await expect(asAdmin.locator('#saved-filter-changed'), 'a reload keeps the unsaved change').toBeVisible();
            await expect(asAdmin.locator('#documents-title')).toHaveText(name);
            await expect(asAdmin.locator('#topsearch-q')).toHaveValue(m);
            await asAdmin.getByRole('link', { name: docs.a, exact: true }).click();
            await asAdmin.waitForURL(new RegExp(`/documents/${ids[docs.a]}$`));
            await listed(asAdmin, () => asAdmin.locator('#document-back').click());
            expect(search(asAdmin), 'Back of the detail brings the filter and its change back').toBe(changed);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeVisible();

            await asAdmin.locator('#filter-status').selectOption('approved');
            await asAdmin.locator('#saved-filter-update').click();
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            await expect(asAdmin.locator('#saved-filter-update')).toBeHidden();
            const updated = (await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${saved.id}`)).data.data;
            expect(updated.criteria, 'Uložit změny saves the last loaded state, never the status chosen without Filtrovat').toEqual({ document_type_id: String(typeId), q: m, fields: { payment: { value: 'zaplaceno' } } });
            expect(updated.sort, 'the sort is saved with the text').toBe('created_at');
            expect(await events(asAdmin)).toContainEqual({ action: 'updated', filter: { id: saved.id, name } });
            await expect(asAdmin.locator('#saved-filter-name'), 'the button is gone: the focus stays in the bar').toBeFocused();
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText(`Filtr „${name}“ byl uložen.`);

            await asAdmin.locator('#filter-status').selectOption('draft');
            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await expect(asAdmin.locator('#saved-filter-changed')).toBeVisible();
            await asAdmin.locator('#filter-linked').selectOption('without');
            await asAdmin.locator('#saved-filter-save-as').click();
            await expect(asAdmin.locator('#filter-name-title')).toHaveText('Uložit jako nový');
            await expect(asAdmin.locator('#filter-name')).toHaveValue('');
            await expect(asAdmin.locator('#filter-name-pending')).toBeVisible();
            const copy = uid('Moje koncepty');
            await nameDialog(asAdmin, copy);
            await expect(asAdmin.locator('#documents-title')).toHaveText(copy);
            const copyId = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            expect(copyId).not.toBe(saved.id);
            expect(search(asAdmin)).toBe(`?document_type_id=${typeId}&status=draft&q=${m}&sort=created_at&fields[payment][value]=zaplaceno&filter=${copyId}`);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            const copied = (await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${copyId}`)).data.data;
            expect(copied.criteria, 'Uložit jako nový saves the last loaded state, never the linking chosen without Filtrovat').toEqual({ document_type_id: String(typeId), status: 'draft', q: m, fields: { payment: { value: 'zaplaceno' } } });
            expect(copied.sort).toBe('created_at');
            await expect(asAdmin.locator('#saved-filter-save-as'), 'the button stays: the focus stays on it').toBeFocused();
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText(`Filtr „${copy}“ byl uložen.`);

            await asAdmin.locator('#saved-filter-rename').click();
            await expect(asAdmin.locator('#filter-name-title')).toHaveText('Přejmenovat filtr');
            await expect(asAdmin.locator('#filter-name')).toHaveValue(copy);
            await expect(asAdmin.locator('#filter-name-pending')).toBeHidden();
            await expect(asAdmin.locator('#filter-name'), 'renaming is never described by the warning about the form').toHaveAccessibleDescription('');
            const renamed = uid('Přejmenované koncepty');
            await nameDialog(asAdmin, renamed);
            await expect(asAdmin.locator('#documents-title')).toHaveText(renamed);
            await expect(asAdmin.locator('nav.breadcrumb [aria-current="page"]')).toHaveText(renamed);
            expect(await events(asAdmin)).toContainEqual({ action: 'renamed', filter: { id: copyId, name: renamed } });
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText(`Filtr byl přejmenován na „${renamed}“.`);

            await asAdmin.locator('#saved-filter-delete').click();
            await expect(asAdmin.locator('#confirm-dialog-message')).toHaveText(`Smazat uložený filtr „${renamed}“? Podmínky zůstanou v seznamu.`);
            await expect(asAdmin.locator('#confirm-dialog')).toHaveAttribute('data-severity', 'danger');
            const deleting = await eventsDuring(asAdmin, async () => {
                await confirmDialog(asAdmin);
                await expect(asAdmin.locator('#saved-filter-bar')).toBeHidden();
            });
            await expect(asAdmin.locator('#documents-title')).toHaveText('Dokumenty');
            await expect(asAdmin.locator('#documents-title'), 'the bar is gone: the focus goes to the title of the page').toBeFocused();
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText(`Filtr „${renamed}“ byl smazán.`);
            expect(search(asAdmin), 'the conditions stay as a list set by hand').toBe(`?document_type_id=${typeId}&status=draft&q=${m}&sort=created_at&fields[payment][value]=zaplaceno`);
            await expect(asAdmin.locator('#documents-save-filter')).toBeVisible();
            expect(deleting, 'the menu learns that no filter is open').toContainEqual({ action: 'shown', filter: null, group: null });
            expect(deleting).toContainEqual({ action: 'deleted', filter: { id: copyId, name: renamed } });
            expect((await api(asAdmin, 'GET', `/document-filters/${copyId}`)).status).toBe(404);

            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${copyId}`));
            await expect(asAdmin.locator('#saved-filter-note')).toHaveText('Uložený filtr už neexistuje.');
            expect(search(asAdmin), 'filter leaves the address').toBe('');
            await expect(asAdmin.locator('#documents-title')).toHaveText('Dokumenty');

            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${saved.id}`));
            await expect(asAdmin.locator('#saved-filter-bar')).toBeVisible();
            await expect(asAdmin.locator('#documents-sort'), 'the saved sort comes back').toHaveValue('created_at');
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            const cleared = await eventsDuring(asAdmin, () => listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Zrušit filtry' }).click()));
            await expect(asAdmin.locator('#saved-filter-bar'), 'Zrušit filtry closes the filter').toBeHidden();
            await expect(asAdmin.locator('#documents-title')).toHaveText('Dokumenty');
            expect(search(asAdmin)).toBe('');
            await expect(asAdmin.locator('#topsearch-q')).toHaveValue('');
            expect(cleared, 'Zrušit filtry tells the menu').toEqual([{ action: 'shown', filter: null, group: null }]);

            const draft = await saveFilter(asAdmin, { status: 'rejected', document_type_id: String(typeId) }, uid('Zamítnuté'));
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${draft.id}`));
            await expect(asAdmin.locator('#documents-empty-filtered')).toBeVisible();
            const all = await eventsDuring(asAdmin, () => listed(asAdmin, () => asAdmin.locator('#documents-empty-reset').click()));
            await expect(asAdmin.locator('#saved-filter-bar'), 'Zrušit všechny filtry closes the filter').toBeHidden();
            expect(search(asAdmin)).toBe('');
            expect(all, 'Zrušit všechny filtry tells the menu').toEqual([{ action: 'shown', filter: null, group: null }]);

            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${draft.id}`));
            await asAdmin.locator('#filter-status').selectOption('');
            await asAdmin.locator('#filter-type').selectOption('');
            const emptied = await eventsDuring(asAdmin, () => listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click()));
            await expect(asAdmin.locator('#saved-filter-bar'), 'no stored condition left: the filter closes').toBeHidden();
            expect(search(asAdmin)).toBe('');
            expect(emptied, 'the closed filter tells the menu').toEqual([{ action: 'shown', filter: null, group: null }]);
        } finally {
            await forgetFilters(asAdmin);
        }
    });

    test('SF-03 přeškrtnuté štítky: smazaná skupina a pole mimo verzi typu, zablokovaný seznam, × spustí seznam, Přejmenovat a Smazat i s problémem', async ({ asAdmin }) => {
        test.setTimeout(150_000);
        const m = marker('sfc');
        const group = await newGroup(asAdmin);
        let groupDeleted = false;
        try {
            await invoiceType(asAdmin, [{ name: `G ${m}`, metadata: { payment: 'zaplaceno' } }], group.id);
            const { typeId, typeName, finance } = await invoiceType(asAdmin, [{ name: `A ${m}`, metadata: { vs: 'VS-1', payment: 'zaplaceno' } }, { name: `B ${m}`, metadata: { vs: 'VS-2' } }]);
            const inGroup = await saveFilter(asAdmin, { group_id: String(group.id), status: 'draft' }, uid('Ve skupině'));
            const withField = await saveFilter(asAdmin, { document_type_id: String(typeId), department_id: String(finance), fields: { vs: { equals: 'VS-1' } } }, uid('S polem'));
            const third = await saveFilter(asAdmin, { group_id: String(group.id), linked: 'without' }, uid('Třetí'));
            expect((await api(asAdmin, 'DELETE', `/admin/document-groups/${group.id}`)).status).toBe(204);
            groupDeleted = true;
            const changedType = await api(asAdmin, 'PUT', `/document-types/${typeId}`, { name: typeName, fields: FIELDS.filter((field) => field.key !== 'vs') });
            expect(changedType.ok, JSON.stringify(changedType.data)).toBe(true);

            const calls = record(asAdmin);
            await asAdmin.goto(`/documents?filter=${inGroup.id}`);
            const chip = asAdmin.locator('[data-problem="group_id"]');
            await expect(asAdmin.locator('#saved-filter-problems h3')).toHaveText('Tento filtr teď nejde použít');
            await expect(chip.locator('s'), 'no name of the group').toHaveText('Skupina dokumentů');
            await expect(chip).toHaveAttribute('data-code', 'group');
            await expect(chip.locator('.struck-note')).toHaveText('Tato skupina neexistuje nebo k ní nemáte přístup.');
            await expect(chip.locator('.struck-note')).toHaveAttribute('role', 'alert');
            await expect(chip.locator('button')).toHaveAttribute('aria-label', 'Odebrat podmínku: Skupina dokumentů');
            await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
            await expect(asAdmin.locator('#documents-title')).toHaveText(inGroup.name);
            await expect(asAdmin.locator('#filter-status')).toHaveValue('draft');
            for (const hidden of ['#documents-empty', '#documents-empty-filtered', '#documents-empty-search', '#documents-save-filter', '#saved-filter-save-as', '#saved-filter-update', '#saved-filter-changed']) {
                await expect(asAdmin.locator(hidden), `${hidden} while blocked`).toBeHidden();
            }
            await expect(asAdmin.locator('#saved-filter-rename')).toBeVisible();
            await expect(asAdmin.locator('#saved-filter-delete')).toBeVisible();
            await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
            await asAdmin.waitForTimeout(400);
            expect(calls.filter((call) => LIST.test(call)), 'the list never runs while a struck-out condition is left').toEqual([]);
            expect(calls.filter((call) => call.includes('/document-groups/')), 'the page never asks for the group of the problem').toEqual([]);

            const request = await listed(asAdmin, () => chip.locator('button').click());
            await expect(asAdmin.locator('#saved-filter-problems')).toBeHidden();
            expect(new URL(request).searchParams.get('status')).toBe('draft');
            expect(new URL(request).searchParams.has('group_id')).toBe(false);
            await expect(asAdmin.locator('#saved-filter-changed'), 'without the struck-out condition the filter is changed').toBeVisible();
            await expect(asAdmin.locator('#saved-filter-update')).toBeVisible();
            expect(search(asAdmin)).toBe(`?status=draft&filter=${inGroup.id}`);
            await listed(asAdmin, () => asAdmin.reload());
            await expect(asAdmin.locator('#saved-filter-problems'), 'a reload follows the address').toBeHidden();
            await expect(asAdmin.locator('#saved-filter-changed')).toBeVisible();
            await asAdmin.locator('#saved-filter-update').click();
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            expect((await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${inGroup.id}`)).data.data).toMatchObject({ criteria: { status: 'draft' }, problems: [] });

            await asAdmin.goto(`/documents?filter=${withField.id}`);
            const field = asAdmin.locator('[data-problem="fields.vs"]');
            await expect(field.locator('s'), 'the key and the value from the saved filter').toHaveText('vs je přesně: VS-1');
            await expect(field.locator('.struck-note')).toHaveText('Aktuální verze typu dokumentu tuto podmínku pole nepřijme.');
            await expect(asAdmin.locator('#filter-type')).toHaveValue(String(typeId));
            await expect(asAdmin.locator('#filter-department')).toHaveValue(String(finance));
            await asAdmin.locator('#topsearch-q').fill(m);
            await asAdmin.locator('#topsearch-q').press('Enter');
            await asAdmin.waitForURL((url) => url.search === `?q=${m}`);
            await expect(asAdmin.locator('#saved-filter-bar'), 'the search field of the header leaves for a new list').toBeHidden();
            await asAdmin.goto(`/documents?filter=${withField.id}`);
            await listed(asAdmin, () => field.locator('button').click());
            await expect.poll(() => names(asAdmin)).toEqual([`A ${m}`, `B ${m}`]);
            expect(search(asAdmin)).toBe(`?document_type_id=${typeId}&department_id=${finance}&filter=${withField.id}`);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeVisible();

            await asAdmin.goto(`/documents?filter=${third.id}`);
            await expect(asAdmin.locator('[data-problem="group_id"]')).toBeVisible();
            await asAdmin.locator('#saved-filter-rename').click();
            const renamed = uid('Třetí přejmenovaný');
            await nameDialog(asAdmin, renamed);
            await expect(asAdmin.locator('#documents-title')).toHaveText(renamed);
            await expect(asAdmin.locator('[data-problem="group_id"]'), 'renaming keeps the problem').toBeVisible();
            await asAdmin.locator('#saved-filter-delete').click();
            await listed(asAdmin, () => confirmDialog(asAdmin));
            await expect(asAdmin.locator('#saved-filter-bar')).toBeHidden();
            await expect(asAdmin.locator('#saved-filter-problems'), 'deleting drops the struck-out conditions and runs the rest').toBeHidden();
            expect(search(asAdmin)).toBe('?linked=without');
        } finally {
            if (!groupDeleted) await api(asAdmin, 'DELETE', `/admin/document-groups/${group.id}`);
            await forgetFilters(asAdmin);
        }
    });

    test('SF-04 poznámka Hledat jen, skupina s jedním typem a čísla bez stavu změněno, chyby akcí u filtru smazaného jinde', async ({ asAdmin, asAlice, seed }) => {
        test.setTimeout(150_000);
        const m = marker('sfd');
        const group = await newGroup(asAdmin);
        await spyEvents(asAdmin);
        try {
            await asAdmin.goto('/dashboard');
            const noted = await saveFilter(asAdmin, { q: `smlouvami ${m}`, only_type: String(seed.invoiceType) }, uid('Hledat jen'));
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${noted.id}`));
            await expect(asAdmin.locator('#saved-filter-only-type')).toHaveText('Hledat jen: Faktura se pro tento text neuplatnilo.');
            await expect(asAdmin.locator('#topsearch-q'), 'the header shows the text of the filter').toHaveValue(`smlouvami ${m}`);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await expect(asAdmin.locator('#saved-filter-only-type'), 'the note stays after the next load').toBeVisible();
            await listed(asAdmin, () => asAdmin.goto(`/documents?q=${encodeURIComponent(`smlouvami ${m}`)}&only_type=${seed.invoiceType}`));
            await expect(asAdmin.locator('#saved-filter-only-type'), 'only with an opened filter').toBeHidden();
            await asAdmin.locator('#documents-save-filter').click();
            await nameDialog(asAdmin, uid('Hledat jen ze stránky'));
            await expect(asAdmin.locator('#saved-filter-only-type'), 'right after saving, as when the filter is opened').toHaveText('Hledat jen: Faktura se pro tento text neuplatnilo.');
            await asAdmin.route(LIST, (route) => route.fulfill({ status: 429, contentType: 'application/json', body: '{"message":"Too Many Attempts."}' }));
            try {
                await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
                await expect(asAdmin.locator('div.error')).toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
                await expect(asAdmin.locator('#saved-filter-only-type'), 'no note of an older list next to the error').toBeHidden();
            } finally {
                await asAdmin.unroute(LIST);
            }

            const { typeId } = await invoiceType(asAdmin, [{ name: `S ${m}`, metadata: { quantity: 1500, payment: 'zaplaceno' } }, { name: `T ${m}`, metadata: { quantity: 10 } }], group.id);
            const numbers = await saveFilter(asAdmin, { group_id: String(group.id), document_type_id: String(typeId), fields: { quantity: { min: '1000.50' } } }, uid('Skupina a číslo'));
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${numbers.id}`));
            await expect.poll(() => names(asAdmin)).toEqual([`S ${m}`]);
            await expect(asAdmin.locator('#saved-filter-changed'), '1000.50 saved through the API equals 1000.5 of the page; the hidden type of the group').toBeHidden();
            await expect(asAdmin.locator('#filter-type')).toBeHidden();
            expect(search(asAdmin)).toBe(`?group=${group.id}&fields[quantity][min]=1000.5&filter=${numbers.id}`);
            await expect(asAdmin.locator('#documents-breadcrumb-group')).toHaveText(group.name);
            await expect(asAdmin.locator('#documents-breadcrumb-group')).toHaveAttribute('href', new RegExp(`/documents\\?group=${group.id}$`));
            await expect(asAdmin.locator('nav.breadcrumb')).toHaveText(`Dokumenty${group.name}${numbers.name}`);
            expect(await events(asAdmin), 'the menu gets the filter and its group').toContainEqual({ action: 'shown', filter: numbers.id, group: group.id });
            await listed(asAdmin, () => asAdmin.reload());
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            const cleared = await eventsDuring(asAdmin, () => listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Zrušit filtry' }).click()));
            expect(cleared, 'closed, the group stays for the menu').toEqual([{ action: 'shown', filter: null, group: group.id }]);
            await expect(asAdmin.locator('#saved-filter-bar')).toBeHidden();
            expect(search(asAdmin), 'Zrušit filtry closes the filter, the group stays').toBe(`?group=${group.id}`);
            await expect(asAdmin.locator('#documents-title')).toHaveText(group.name);
            await expect(asAdmin.locator('nav.breadcrumb')).toHaveText(`Dokumenty${group.name}`);

            const typeOnly = await saveFilter(asAdmin, { group_id: String(group.id), document_type_id: String(typeId) }, uid('Skupina a typ'));
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${typeOnly.id}`));
            await expect(asAdmin.locator('#saved-filter-changed'), 'the type of a group with one type, without fields').toBeHidden();
            expect(search(asAdmin)).toBe(`?group=${group.id}&filter=${typeOnly.id}`);

            await listed(asAdmin, () => asAdmin.goto(`/documents?group=${group.id}`));
            await asAdmin.locator('#documents-more-filters').click();
            await asAdmin.locator('#filter-field-payment').selectOption('zaplaceno');
            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await asAdmin.locator('#documents-save-filter').click();
            const fromPage = uid('Ze stránky');
            await nameDialog(asAdmin, fromPage);
            await expect(asAdmin.locator('#documents-title')).toHaveText(fromPage);
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            const pageId = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            expect((await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${pageId}`)).data.data.criteria, 'group_id and the hidden type').toEqual({ document_type_id: String(typeId), group_id: String(group.id), fields: { payment: { value: 'zaplaceno' } } });
            await listed(asAdmin, () => asAdmin.reload());
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();

            await asAlice.goto('/dashboard');
            const gone = await saveFilter(asAlice, { status: 'draft' }, uid('Alice koncepty'));
            await listed(asAlice, () => asAlice.goto(`/documents?filter=${gone.id}`));
            await asAlice.locator('#filter-status').selectOption('approved');
            await listed(asAlice, () => asAlice.getByRole('button', { name: 'Filtrovat' }).click());
            expect((await api(asAlice, 'DELETE', `/document-filters/${gone.id}`)).status).toBe(204);
            await asAlice.locator('#saved-filter-update').click();
            await expect(asAlice.locator('#saved-filter-error')).toHaveText('Filtr mezitím zmizel. Uložte ho jako nový.');
            await asAlice.locator('#saved-filter-rename').click();
            await asAlice.locator('#filter-name').fill(uid('Jiný název'));
            await asAlice.locator('#filter-name-save').click();
            await expect(asAlice.locator('#filter-name-error')).toHaveText('Filtr mezitím zmizel.');
            await asAlice.locator('#filter-name-cancel').click();
            await asAlice.locator('#saved-filter-save-as').click();
            const again = uid('Alice znovu');
            await nameDialog(asAlice, again);
            await expect(asAlice.locator('#documents-title')).toHaveText(again);
            await expect(asAlice.locator('#saved-filter-error')).toBeHidden();
            expect(search(asAlice)).toMatch(/^\?status=approved&filter=\d+$/);
        } finally {
            await api(asAdmin, 'DELETE', `/admin/document-groups/${group.id}`);
            await forgetFilters(asAdmin);
            await forgetFilters(asAlice);
        }
    });

    test('SF-05 limit 30 filtrů: hláška u pole názvu', async ({ asFrank }) => {
        test.setTimeout(90_000);
        const m = marker('sfl');
        await asFrank.goto('/dashboard');
        try {
            for (let index = 0; index < 30; index++) await saveFilter(asFrank, { status: 'draft' }, `Limit ${index} ${m}`);
            await listed(asFrank, () => asFrank.goto('/documents?status=approved'));
            await asFrank.locator('#documents-save-filter').click();
            await asFrank.locator('#filter-name').fill(`Limit 31 ${m}`);
            await asFrank.locator('#filter-name-save').click();
            await expect(asFrank.locator('#filter-name-error')).toHaveText('Máte už 30 filtrů. Nějaký smažte.');
            await expect(asFrank.locator('#filter-name-dialog')).toBeVisible();
        } finally {
            await forgetFilters(asFrank);
        }
    });

    test('SF-07 jiná chyba než 404 při načtení filtru: hláška, seznam se nespustí a filter v adrese zůstane; s podmínkami v adrese seznam běží', async ({ asErin }) => {
        test.setTimeout(60_000);
        await asErin.goto('/dashboard');
        const saved = await saveFilter(asErin, { status: 'draft' }, uid('Erin koncepty'));
        try {
            await asErin.route(`**/api/document-filters/${saved.id}`, (route) => route.fulfill({ status: 429, contentType: 'application/json', body: '{"message":"Too Many Attempts."}' }));
            const calls = record(asErin);
            await asErin.goto(`/documents?filter=${saved.id}`);
            await expect(asErin.locator('#saved-filter-note')).toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
            await expect(asErin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
            await asErin.waitForTimeout(400);
            expect(calls.filter((call) => LIST.test(call)), 'the list does not run').toEqual([]);
            expect(search(asErin)).toBe(`?filter=${saved.id}`);
            await expect(asErin.locator('#saved-filter-bar')).toBeHidden();
            for (const empty of ['#documents-empty', '#documents-empty-filtered', '#documents-empty-search']) {
                await expect(asErin.locator(empty), `${empty}: an unread filter is no empty list`).toBeHidden();
            }

            await asErin.goto(`/documents?filter=${saved.id}&created_after=2026-01-01`);
            await expect(asErin.locator('#saved-filter-note')).toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
            await expect(asErin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
            await asErin.waitForTimeout(400);
            expect(calls.filter((call) => LIST.test(call)), 'created_after is no stored condition: the list does not run').toEqual([]);
            for (const empty of ['#documents-empty', '#documents-empty-filtered', '#documents-empty-search']) {
                await expect(asErin.locator(empty), `${empty} with a key that is not stored`).toBeHidden();
            }

            await listed(asErin, () => asErin.goto(`/documents?status=draft&filter=${saved.id}`));
            await expect(asErin.locator('#saved-filter-note')).toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
            expect(search(asErin), 'the address with conditions runs like a list set by hand and keeps filter').toBe(`?status=draft&filter=${saved.id}`);
            await expect(asErin.locator('#filter-status')).toHaveValue('draft');
            await asErin.unroute(`**/api/document-filters/${saved.id}`);

            await listed(asErin, () => asErin.goto('/documents?status=draft&filter=abc'));
            expect(search(asErin), 'an invalid value of filter is dropped').toBe('?status=draft');
            await listed(asErin, () => asErin.goto(`/documents?status=draft&filter=${saved.id}&filter=${saved.id}`));
            expect(search(asErin), 'a doubled filter is dropped').toBe('?status=draft');
            await expect(asErin.locator('#saved-filter-bar')).toBeHidden();
            await listed(asErin, () => asErin.goto(`/documents?status=draft&filter=00${saved.id}`));
            expect(search(asErin), 'digits only, as the other ids of the page').toBe(`?status=draft&filter=${saved.id}`);
            await expect(asErin.locator('#saved-filter-name')).toHaveText(saved.name);
        } finally {
            await forgetFilters(asErin);
        }
    });

    test('SF-08 přeškrtnutý typ, partner, autor, Hledat jen, text, datum, bez partnera a pole (podvržená odpověď): bez názvů a dotazů, formulář bez nich, × nechá platný seznam, fokus', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('sfg');
        const { typeId, finance } = await invoiceType(asAdmin, [{ name: `A ${m}`, metadata: { payment: 'zaplaceno', vs: 'VS-1' } }, { name: `B ${m}`, metadata: { payment: 'nezaplaceno' } }]);
        const blocked: Saved = {
            id: 9_100_001, name: uid('Podvržený filtr'), sort: null,
            criteria: { document_type_id: '999999', fields: { vs: { equals: 'VS-1' } }, counterparty_id: '999999', created_by: '999999', q: m, only_type: '999998', department_id: String(finance) },
            problems: [
                { key: 'document_type_id', code: 'type', message: 'Tento typ dokumentu nemáte k dispozici.' },
                { key: 'counterparty_id', code: 'counterparty', message: 'Tohoto obchodního partnera nevidíte nebo už neexistuje.' },
                { key: 'created_by', code: 'author', message: 'Filtrovat podle autora může jen správce.' },
                { key: 'only_type', code: 'only_type', message: 'Typ v Hledat jen nemáte k dispozici.' },
            ],
        };
        const typed: Saved = {
            id: 9_100_002, name: uid('Podvržený s polem'), sort: '-created_at',
            criteria: { document_type_id: String(typeId), fields: { vs: { equals: 'a$&b' }, payment: { value: 'zaplaceno' } }, q: 'cokoli', literal: '1', only_type: '999998', created_from: '2026-01-01', created_to: '2026-12-31', counterparty_id: 'none' },
            problems: [
                { key: 'fields.vs', code: 'field', message: 'Aktuální verze typu dokumentu tuto podmínku pole nepřijme.' },
                { key: 'q', code: 'other', message: 'Tuto podmínku teď nejde použít.' },
                { key: 'created_from', code: 'other', message: 'Tuto podmínku teď nejde použít.' },
                { key: 'counterparty_id', code: 'counterparties_off', message: 'Obchodní partneři nejsou zapnutí, podmínku bez obchodního partnera nejde použít.' },
            ],
        };
        const grouped: Saved = { id: 9_100_003, name: uid('Podvržená skupina'), sort: null, criteria: { group_id: '999999' }, problems: [{ key: 'group_id', code: 'group', message: 'Tato skupina neexistuje nebo k ní nemáte přístup.' }] };
        for (const filter of [blocked, typed, grouped]) await stubFilter(asAdmin, filter);
        const calls = record(asAdmin);
        const lookups = () => calls.filter((call) => /\/api\/(counterparties|document-types|document-groups)\/\d/.test(call));
        const conditions = (request: string) => [...new URL(request).searchParams].filter(([key]) => !['page', 'with', 'tz'].includes(key)).sort((a, b) => (a[0] < b[0] ? -1 : 1));
        const empties = ['#documents-empty', '#documents-empty-filtered', '#documents-empty-search'];

        await asAdmin.goto(`/documents?filter=${blocked.id}`);
        await expect(asAdmin.locator('#documents-title')).toHaveText(blocked.name);
        const labels: Record<string, string> = { document_type_id: 'Typ dokumentu a podmínky jeho polí', counterparty_id: 'Obchodní partner', created_by: 'Autor', only_type: 'Hledat jen' };
        for (const [key, label] of Object.entries(labels)) await expect(asAdmin.locator(`[data-problem="${key}"] s`), `${key}: no name`).toHaveText(label);
        await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
        await expect(asAdmin.locator('#filter-type'), 'the struck type and its fields stay out of the form').toHaveValue('');
        await expect(asAdmin.locator('[data-field]')).toHaveCount(0);
        await expect(asAdmin.locator('#filter-author')).toHaveValue('');
        await expect(asAdmin.locator('#counterparty-filter')).toBeHidden();
        await expect(asAdmin.locator('#filter-department')).toHaveValue(String(finance));
        await expect(asAdmin.locator('#topsearch-q'), 'the text has no problem: it stays').toHaveValue(m);
        for (const empty of empties) await expect(asAdmin.locator(empty), `${empty} while blocked`).toBeHidden();
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await asAdmin.waitForTimeout(400);
        expect(calls.filter((call) => LIST.test(call)), 'no list while a struck-out condition is left').toEqual([]);
        expect(lookups(), 'the page never asks for the type or the partner of a problem').toEqual([]);

        await asAdmin.locator('[data-problem="document_type_id"] button').focus();
        await asAdmin.keyboard.press('Enter');
        await expect(asAdmin.locator('[data-problem="document_type_id"]')).toHaveCount(0);
        await expect(asAdmin.locator('[data-problem="counterparty_id"] button'), 'the focus goes to the next struck-out condition').toBeFocused();
        await asAdmin.locator('[data-problem="counterparty_id"] button').click();
        await asAdmin.locator('[data-problem="created_by"] button').click();
        await expect(asAdmin.locator('[data-problem="only_type"] button')).toBeFocused();
        const request = await listed(asAdmin, () => asAdmin.locator('[data-problem="only_type"] button').click());
        await expect(asAdmin.locator('#saved-filter-name'), 'the last one is gone: the focus goes to the bar').toBeFocused();
        expect(conditions(request), 'only the conditions without a problem').toEqual([['department_id', String(finance)], ['q', m]]);
        await expect(asAdmin.locator('div.error')).toBeHidden();
        await expect.poll(() => names(asAdmin), 'a valid list').toEqual([`A ${m}`, `B ${m}`]);
        await expect(asAdmin.locator('#saved-filter-changed')).toBeVisible();
        expect(lookups()).toEqual([]);

        await asAdmin.goto(`/documents?filter=${typed.id}`);
        await expect(asAdmin.locator('[data-problem="fields.vs"] s'), 'the key and the value of the stored filter, "$&" stays text').toHaveText('vs je přesně: a$&b');
        await expect(asAdmin.locator('[data-problem="fields.vs"] button')).toHaveAttribute('aria-label', 'Odebrat podmínku: vs je přesně: a$&b');
        await expect(asAdmin.locator('[data-problem="q"] s')).toHaveText('Hledaný text');
        await expect(asAdmin.locator('[data-problem="created_from"] s')).toHaveText('Založeno');
        await expect(asAdmin.locator('[data-problem="counterparty_id"] s')).toHaveText('Bez obchodního partnera');
        await expect(asAdmin.locator('#filter-type')).toHaveValue(String(typeId));
        await expect(asAdmin.locator('#filter-field-payment')).toHaveValue('zaplaceno');
        await expect(asAdmin.locator('#filter-field-vs'), 'the struck field stays out of the form').toHaveValue('');
        await expect(asAdmin.locator('#filter-created')).toHaveValue('');
        await expect(asAdmin.locator('#topsearch-q'), 'the struck text stays out with its options').toHaveValue('');
        await expect(asAdmin.locator('#documents-search-options')).toBeHidden();
        for (const key of ['fields.vs', 'q', 'created_from']) await asAdmin.locator(`[data-problem="${key}"] button`).click();
        const typedRequest = await listed(asAdmin, () => asAdmin.locator('[data-problem="counterparty_id"] button').click());
        expect(conditions(typedRequest), 'the type and the field without a problem, nothing struck out').toEqual([['document_type_id', String(typeId)], ['fields[payment][value]', 'zaplaceno']]);
        await expect(asAdmin.locator('div.error')).toBeHidden();
        await expect.poll(() => names(asAdmin)).toEqual([`A ${m}`]);
        expect(calls.filter((call) => call.includes('/counterparties/'))).toEqual([]);

        await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}&fields[vs][contains]=${encodeURIComponent('a$&b')}`));
        await expect(asAdmin.locator('[data-filter="field:vs"] .filter-chip'), 'a chip of the list puts "$&" in as text too').toHaveText('Variabilní symbol obsahuje: a$&b');
        await expect(asAdmin.locator('[data-filter="field:vs"] button')).toHaveAttribute('aria-label', 'Odebrat filtr: Variabilní symbol obsahuje: a$&b');

        await asAdmin.goto(`/documents?filter=${grouped.id}`);
        await expect(asAdmin.locator('[data-problem="group_id"] s')).toHaveText('Skupina dokumentů');
        await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
        await expect(asAdmin.locator('#documents-title')).toHaveText(grouped.name);
        for (const empty of empties) await expect(asAdmin.locator(empty), `${empty}: the only condition is struck out`).toBeHidden();
        expect(calls.filter((call) => call.includes('/document-groups/'))).toEqual([]);
    });

    test('SF-09 tlačítka uložení skrytá při návrhu asistenta, během načítání a při missing; událost pro menu i při chybějící kotvě a partnerovi', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('sfh');
        const { finance } = await invoiceType(asAdmin, [{ name: `A ${m}`, metadata: { payment: 'zaplaceno' } }]);
        const saved = await saveFilter(asAdmin, { department_id: String(finance) }, uid('Finance'));
        await spyEvents(asAdmin);
        await asAdmin.route('**/api/me', async (route) => {
            const response = await route.fetch();
            const json = await response.json();
            json.meta = { ...json.meta, filter_assistant: true };
            await route.fulfill({ response, json });
        });
        await asAdmin.route('**/api/documents/filter-assistant', (route) => route.fulfill({ status: 200, contentType: 'application/json',
            body: JSON.stringify({ data: { params: { status: 'approved' }, partner: null, dropped: 0, module: { slug: 'ai-suggest', name: 'AI návrhy' } } }) }));
        const propose = async () => {
            if (!(await asAdmin.locator('#assistant-question').isVisible())) await asAdmin.locator('#documents-assistant').click();
            await asAdmin.locator('#assistant-question').fill(`schválené ${m}`);
            await asAdmin.locator('#assistant-suggest').click();
            await expect(asAdmin.locator('#assistant-proposal')).toBeVisible();
        };
        const buttons = ['#documents-save-filter', '#saved-filter-update', '#saved-filter-save-as'];
        try {
            await listed(asAdmin, () => asAdmin.goto(`/documents?department_id=${finance}`));
            await expect(asAdmin.locator('#documents-save-filter')).toBeVisible();
            await propose();
            await expect(asAdmin.locator('#filter-status')).toHaveValue('approved');
            await expect(asAdmin.locator('#documents-save-filter'), 'never with an open proposal of the assistant').toBeHidden();
            await asAdmin.locator('#assistant-discard').click();
            await expect(asAdmin.locator('#documents-save-filter')).toBeVisible();

            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${saved.id}`));
            await asAdmin.locator('#filter-status').selectOption('draft');
            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await expect(asAdmin.locator('#saved-filter-update')).toBeVisible();
            await expect(asAdmin.locator('#saved-filter-save-as')).toBeVisible();
            await propose();
            for (const button of buttons) await expect(asAdmin.locator(button), `${button} with an open proposal`).toBeHidden();
            await expect(asAdmin.locator('#saved-filter-rename')).toBeVisible();
            await asAdmin.locator('#assistant-discard').click();
            await expect(asAdmin.locator('#saved-filter-update')).toBeVisible();

            let release = () => {};
            const gate = new Promise<void>((resolve) => { release = resolve; });
            await asAdmin.route(LIST, async (route) => { await gate; await route.continue(); });
            try {
                await asAdmin.locator('#filter-status').selectOption('');
                const response = asAdmin.waitForResponse((r) => LIST.test(r.url()));
                await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
                await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeVisible();
                for (const button of buttons) await expect(asAdmin.locator(button), `${button} while loading`).toBeHidden();
                release();
                await response;
                await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
                await expect(asAdmin.locator('#saved-filter-save-as')).toBeVisible();
            } finally {
                release();
                await asAdmin.unroute(LIST);
            }

            await asAdmin.goto(`/documents?filter=${saved.id}&counterparty_id=999999`);
            await expect(asAdmin.locator('div.error')).toBeVisible();
            await expect(asAdmin.locator('#documents-title')).toHaveText(saved.name);
            for (const button of buttons) await expect(asAdmin.locator(button), `${button} with a missing partner`).toBeHidden();
            await expect.poll(() => events(asAdmin), 'the menu marks the filter of the title').toContainEqual({ action: 'shown', filter: saved.id, group: null });

            await asAdmin.goto(`/documents?filter=${saved.id}&department_id=${finance}&related_to=999999`);
            await expect(asAdmin.locator('div.error')).toHaveText('Doklad nenalezen nebo k němu nemáte přístup.');
            await expect(asAdmin.locator('#documents-title')).toHaveText(saved.name);
            for (const button of buttons) await expect(asAdmin.locator(button), `${button} with a missing document`).toBeHidden();
            await expect.poll(() => events(asAdmin)).toContainEqual({ action: 'shown', filter: saved.id, group: null });

            await asAdmin.goto(`/documents?filter=${saved.id}&group=999999&status=draft`);
            await expect(asAdmin.locator('div.error')).toBeVisible();
            for (const button of buttons) await expect(asAdmin.locator(button), `${button} with a missing group`).toBeHidden();
            await expect.poll(() => events(asAdmin)).toContainEqual({ action: 'shown', filter: saved.id, group: null });
        } finally {
            await asAdmin.unroute('**/api/me');
            await forgetFilters(asAdmin);
        }
    });

    test('SF-10 textové pole s mezerami na okrajích: uložený i znovu otevřený filtr bez neuložených změn, seznam i adresa s oříznutou hodnotou', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('sfm');
        const value = `Netkraj ${m}`;
        const { typeId } = await invoiceType(asAdmin, [{ name: `V ${m}`, metadata: { vs: value } }, { name: `W ${m}`, metadata: { vs: 'jiný' } }]);
        const more = asAdmin.locator('#documents-more-filters');
        const field = asAdmin.locator('#filter-field-vs');
        const filterBy = () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        const sent = (url: string) => new URL(url).searchParams.get('fields[vs][contains]');
        try {
            await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}`));
            await more.click();
            await field.fill(`  ${value} `);
            expect(sent(await listed(asAdmin, filterBy)), 'the list asks with the value the server keeps').toBe(value);
            await expect.poll(() => names(asAdmin)).toEqual([`V ${m}`]);
            expect(sent(asAdmin.url()), 'the address carries the trimmed value').toBe(value);

            await asAdmin.locator('#documents-save-filter').click();
            const name = uid('Mezery na okrajích');
            await nameDialog(asAdmin, name);
            await expect(asAdmin.locator('#documents-title')).toHaveText(name);
            await expect(asAdmin.locator('#saved-filter-changed'), 'right after saving: no unsaved changes').toBeHidden();
            await expect(asAdmin.locator('#saved-filter-update')).toBeHidden();
            const id = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            expect((await api<{ data: Saved }>(asAdmin, 'GET', `/document-filters/${id}`)).data.data.criteria).toEqual({ document_type_id: String(typeId), fields: { vs: { contains: value } } });
            const address = search(asAdmin);
            await listed(asAdmin, () => asAdmin.reload());
            await expect(asAdmin.locator('#saved-filter-changed'), 'after a reload').toBeHidden();
            expect(search(asAdmin), 'a reload keeps the address').toBe(address);

            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${id}`));
            await expect(asAdmin.locator('#saved-filter-changed')).toBeHidden();
            if ((await more.getAttribute('aria-expanded')) !== 'true') await more.click();
            await expect(field).toHaveValue(value);
            await field.fill(`${value}   `);
            await asAdmin.locator('#saved-filter-save-as').click();
            await expect(asAdmin.locator('#filter-name-dialog')).toBeVisible();
            await expect(asAdmin.locator('#filter-name-pending'), 'spaces typed at the edges are no unapplied change of the form').toBeHidden();
            await asAdmin.locator('#filter-name-cancel').click();
            await expect(asAdmin.locator('#filter-name-dialog')).toBeHidden();
            expect(sent(await listed(asAdmin, filterBy))).toBe(value);
            await expect(asAdmin.locator('#saved-filter-changed'), 'reopened: spaces at the edges are no change').toBeHidden();
            await expect(asAdmin.locator('#saved-filter-update')).toBeHidden();
            expect(search(asAdmin)).toBe(address);
            await expect.poll(() => names(asAdmin)).toEqual([`V ${m}`]);
        } finally {
            await forgetFilters(asAdmin);
        }
    });

    test('SF-06 anglické texty a bez vodorovného posuvu při 1280 a 1024 px (cs i en): lišta, dialog, přeškrtnuté štítky, Uložit tento filtr', async ({ asAdmin }) => {
        test.setTimeout(180_000);
        const m = marker('sfe');
        const { typeId, typeName } = await invoiceType(asAdmin, [{ name: `A ${m}`, metadata: { vs: 'VS-1', payment: 'zaplaceno' } }]);
        const long = `Faktury ve schvalování od dodavatele Netkraj ${m}`.slice(0, 60);
        const plain = await saveFilter(asAdmin, { document_type_id: String(typeId), status: 'draft' }, long);
        const struck = await saveFilter(asAdmin, { document_type_id: String(typeId), status: 'draft', fields: { vs: { equals: 'VS-1' }, payment: { value: 'zaplaceno' } } }, uid('Pole zmizelo'));
        expect((await api(asAdmin, 'PUT', `/document-types/${typeId}`, { name: typeName, fields: FIELDS.filter((field) => field.key !== 'vs') })).ok).toBe(true);
        const texts = {
            cs: { saveAs: 'Uložit jako nový', rename: 'Přejmenovat', remove: 'Smazat', update: 'Uložit změny', unsaved: 'neuložené změny', problems: 'Tento filtr teď nejde použít', label: 'vs je přesně: VS-1', note: 'Aktuální verze typu dokumentu tuto podmínku pole nepřijme.', save: 'Uložit tento filtr', title: 'Uložit jako nový', field: 'Název', pending: 'Změny ve formuláři, které jste nepoužili tlačítkem Filtrovat, se neuloží.', filter: 'Filtrovat' },
            en: { saveAs: 'Save as new', rename: 'Rename', remove: 'Delete', update: 'Save changes', unsaved: 'unsaved changes', problems: 'This filter cannot be used now', label: 'vs is exactly: VS-1', note: 'The current version of the document type does not accept this field condition.', save: 'Save this filter', title: 'Save as new', field: 'Name', pending: 'Changes in the form you have not applied with Filter are not saved.', filter: 'Filter' },
        };
        try {
            for (const locale of ['en', 'cs'] as const) {
                const text = texts[locale];
                await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
                for (const width of [1280, 1024]) {
                    const label = `${locale} ${width}`;
                    await asAdmin.setViewportSize({ width, height: 900 });
                    await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${plain.id}`));
                    await expect(asAdmin.locator('html')).toHaveAttribute('lang', locale);
                    await expect(asAdmin.locator('#saved-filter-save-as')).toHaveText(text.saveAs);
                    await expect(asAdmin.locator('#saved-filter-rename')).toHaveText(text.rename);
                    await expect(asAdmin.locator('#saved-filter-delete')).toHaveText(text.remove);
                    await expect(asAdmin.locator('#documents-title')).toHaveText(long);
                    await noHorizontalScroll(asAdmin, `${label} opened`);
                    await shot(asAdmin, `${locale}-${width}-1-opened`);
                    await asAdmin.locator('#filter-status').selectOption('approved');
                    await listed(asAdmin, () => asAdmin.getByRole('button', { name: text.filter, exact: true }).click());
                    await expect(asAdmin.locator('#saved-filter-changed')).toHaveText(text.unsaved);
                    await expect(asAdmin.locator('#saved-filter-update')).toHaveText(text.update);
                    await noHorizontalScroll(asAdmin, `${label} changed`);
                    await shot(asAdmin, `${locale}-${width}-2-changed`);
                    await asAdmin.locator('#filter-status').selectOption('draft');
                    await asAdmin.locator('#saved-filter-save-as').click();
                    await expect(asAdmin.locator('#filter-name-title')).toHaveText(text.title);
                    await expect(asAdmin.locator('label[for="filter-name"]')).toHaveText(text.field);
                    await expect(asAdmin.locator('#filter-name-pending')).toHaveText(text.pending);
                    await shot(asAdmin, `${locale}-${width}-3-dialog`);
                    await asAdmin.locator('#filter-name-cancel').click();

                    await asAdmin.goto(`/documents?filter=${struck.id}`);
                    await expect(asAdmin.locator('#saved-filter-problems h3')).toHaveText(text.problems);
                    await expect(asAdmin.locator('[data-problem="fields.vs"] s')).toHaveText(text.label);
                    await expect(asAdmin.locator('[data-problem="fields.vs"] .struck-note')).toHaveText(text.note);
                    await expect(asAdmin.locator('p', { hasText: /^(Načítám|Loading)/ }).first()).toBeHidden();
                    await expect(asAdmin.locator('#filter-type')).toHaveValue(String(typeId));
                    await expect(asAdmin.locator('#filter-field-payment')).toHaveValue('zaplaceno');
                    await noHorizontalScroll(asAdmin, `${label} struck`);
                    await shot(asAdmin, `${locale}-${width}-4-struck`);

                    await listed(asAdmin, () => asAdmin.goto(`/documents?document_type_id=${typeId}&status=draft`));
                    await expect(asAdmin.locator('#documents-save-filter')).toHaveText(text.save);
                    await noHorizontalScroll(asAdmin, `${label} save this filter`);
                    await shot(asAdmin, `${locale}-${width}-5-save-this`);
                }
            }
        } finally {
            await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'cs', url: BASE_URL }]);
            await forgetFilters(asAdmin);
        }
    });
});
