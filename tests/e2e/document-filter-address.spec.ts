import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { code, confirmDialog, uid } from './support/ui';

// Milník 26, předpoklad 6: adresa stránky Dokumenty dnes (před částí B). Neznámý klíč filter přežije načtení, Filtrovat,
// hlavičkové hledání i tlačítko Zpět v detailu (tabKeep) a adresa, kterou stránka zapsala, se po obnovení nepřepíše
// pro každý druh pole, pro text s volbami Hledat doslovně / Hledat jen, pro řazení a pro skupinu s jedním typem.

type Answer<T> = { ok: boolean; status: number; data: T };
type Pairs = [string, string][];

const LIST = /\/api\/documents\?/;

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

/** A letters-only marker: digits could read as a company ID or a date. */
function marker(prefix: string): string {
    return prefix + Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
}

/** The pairs sorted by key, as the page compares them (shape() of index.blade.php). */
function sorted(pairs: Pairs): Pairs {
    return [...pairs].sort((a, b) => (a[0] < b[0] ? -1 : (a[0] > b[0] ? 1 : 0)));
}

/** The conditions a request of the list sent, without the paging, the extra data and the time zone of the browser. */
function apiPairs(url: string): Pairs {
    return sorted([...new URL(url).searchParams].filter(([key]) => !['page', 'with', 'tz'].includes(key)));
}

/** The conditions of the address of the page, without the keys the page does not know. */
function addressPairs(url: string): Pairs {
    return sorted([...new URL(url).searchParams].filter(([key]) => !['filter', 'page'].includes(key)));
}

/** Records every rewrite of the address (history.replaceState) of each new document of the page. */
async function spyRewrites(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const rewrites: string[] = [];
        (window as unknown as { __rewrites: string[] }).__rewrites = rewrites;
        const original = window.history.replaceState.bind(window.history);
        window.history.replaceState = (data: unknown, unused: string, url?: string | URL | null) => {
            rewrites.push(String(url));
            original(data, unused, url);
        };
    });
}

function rewrites(page: Page): Promise<string[]> {
    return page.evaluate(() => (window as unknown as { __rewrites: string[] }).__rewrites);
}

/** Runs the action, waits for the request of the list it starts and for the page to finish it; gives the request back. */
async function listed(page: Page, action: () => Promise<unknown>): Promise<string> {
    const response = page.waitForResponse((r) => r.request().method() === 'GET' && LIST.test(r.url()));
    await action();
    const url = (await response).url();
    await expect(page.locator('#documents-title')).toBeVisible();
    await expect(page.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
    return url;
}

async function names(page: Page): Promise<string[]> {
    return (await page.locator('tbody tr td.doc-name a').allInnerTexts()).map((text) => text.trim()).sort();
}

function search(page: Page): string {
    return new URL(page.url()).search;
}

/** A reload of the address the page wrote: the same address, no rewrite and the same request of the list. */
async function reloadKeeps(page: Page, label: string, request: string): Promise<void> {
    const address = page.url();
    const again = await listed(page, () => page.reload());
    expect(page.url(), `${label}: the address after a reload`).toBe(address);
    expect(await rewrites(page), `${label}: the page found the address equal to its state and did not rewrite it`).toEqual([]);
    expect(apiPairs(again), `${label}: the request of the list after a reload`).toEqual(apiPairs(request));
}

type Field = { name: string; key: string; data_type: string; required: boolean; options?: string[] };

const FIELDS: Field[] = [
    { name: 'Datum splatnosti', key: 'due_date', data_type: 'date', required: false },
    { name: 'Množství', key: 'quantity', data_type: 'number', required: false },
    { name: 'Celkem k úhradě', key: 'amount_due', data_type: 'amount', required: false },
    { name: 'Úhrada', key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'částečně zaplaceno'] },
    { name: 'Dodavatel', key: 'supplier', data_type: 'text', required: false },
    { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
];

/** A type with a field of every kind the list filters (in a group when given) and its documents, created by the administrator. */
async function fieldType(admin: Page, documents: { name: string; metadata: Record<string, unknown> }[], groupId?: number): Promise<{ typeId: number; ids: Record<string, number> }> {
    await admin.goto('/dashboard');
    const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', { name: uid('Faktura adresy'), code: code('faktura_adresy'), fields: FIELDS, ...(groupId ? { group_id: groupId } : {}) });
    expect(type.status, JSON.stringify(type.data)).toBe(201);
    const finance = (await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
    const ids: Record<string, number> = {};
    for (const document of documents) {
        const created = await api<{ data: { id: number } }>(admin, 'POST', '/documents', { document_type_id: type.data.data.id, department_id: finance?.id, name: document.name, metadata: document.metadata });
        expect(created.status, document.name).toBe(201);
        ids[document.name] = created.data.data.id;
    }
    return { typeId: type.data.data.id, ids };
}

async function savedFilter(admin: Page, criteria: Record<string, unknown>): Promise<number> {
    const saved = await api<{ data: { id: number } }>(admin, 'POST', '/document-filters', { name: uid('Filtr adresy'), criteria });
    expect(saved.status, JSON.stringify(saved.data)).toBe(201);
    return saved.data.data.id;
}

test.describe('Adresa seznamu Dokumenty před uloženými filtry (milník 26, předpoklad 6)', () => {
    test.afterEach(async ({ asAdmin }) => {
        if (asAdmin.isClosed()) return;
        await asAdmin.goto('/dashboard');
        for (const filter of (await api<{ data: { id: number }[] }>(asAdmin, 'GET', '/document-filters')).data.data) await api(asAdmin, 'DELETE', `/document-filters/${filter.id}`);
    });

    test('FADR-01 klíč filter uloženého filtru zůstane po načtení, po Filtrovat a po hlavičkovém hledání a tlačítko Zpět v detailu ho vrátí', async ({ asAdmin }) => {
        test.setTimeout(90_000);
        const m = marker('fadra');
        const name = `A ${m}`;
        const { typeId, ids } = await fieldType(asAdmin, [{ name, metadata: { vs: 'VS-1' } }]);
        const filterId = await savedFilter(asAdmin, { status: 'draft' });
        await spyRewrites(asAdmin);

        await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${filterId}&status=draft`));
        expect(search(asAdmin), 'after loading the address stays byte for byte').toBe(`?filter=${filterId}&status=draft`);
        expect(await rewrites(asAdmin), 'the state equals the address: no rewrite').toEqual([]);
        await expect(asAdmin.locator('#filter-status')).toHaveValue('draft');

        await asAdmin.locator('#filter-type').selectOption(String(typeId));
        await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
        await expect.poll(() => names(asAdmin)).toEqual([name]);
        expect(search(asAdmin), 'a change of the filters keeps filter, after the conditions').toBe(`?document_type_id=${typeId}&status=draft&filter=${filterId}`);
        const filtered = asAdmin.url();
        expect(await rewrites(asAdmin), 'the change is the one rewrite of the address').toEqual([filtered]);

        await asAdmin.getByRole('link', { name, exact: true }).click();
        await asAdmin.waitForURL(new RegExp(`/documents/${ids[name]}$`));
        await expect(asAdmin.locator('#document-back'), 'tabKeep keeps the whole address, filter too').toHaveAttribute('href', filtered);
        await listed(asAdmin, () => asAdmin.locator('#document-back').click());
        expect(asAdmin.url(), 'the Back button of the detail brings filter back').toBe(filtered);
        await expect.poll(() => names(asAdmin)).toEqual([name]);
        expect(await rewrites(asAdmin)).toEqual([]);

        await asAdmin.locator('#topsearch-q').fill(m);
        await listed(asAdmin, () => asAdmin.locator('#topsearch-q').press('Enter'));
        await expect.poll(() => names(asAdmin)).toEqual([name]);
        expect(search(asAdmin), 'the search field of the header keeps filter').toBe(`?document_type_id=${typeId}&status=draft&q=${m}&filter=${filterId}`);
    });

    test('FADR-02 adresa zapsaná stránkou se po obnovení nezmění pro datum, číslo, částku, výběr i text a požadavek seznamu je stejný', async ({ asAdmin }) => {
        test.setTimeout(180_000);
        const m = marker('fadrb');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId } = await fieldType(asAdmin, [
            { name: docs.a, metadata: { due_date: '2026-10-15', quantity: 1500, amount_due: { value: 1000, currency: 'CZK' }, payment: 'částečně zaplaceno', supplier: 'Netkraj Studio', vs: 'VS-1' } },
            { name: docs.b, metadata: { due_date: '2026-11-05', quantity: 50, amount_due: { value: 2000, currency: 'EUR' }, payment: 'zaplaceno', supplier: 'Datavir', vs: 'VS-11' } },
        ]);
        const filterId = await savedFilter(asAdmin, { document_type_id: String(typeId) });
        await spyRewrites(asAdmin);
        const start = `/documents?document_type_id=${typeId}&filter=${filterId}`;

        const cases: { label: string; set: () => Promise<void>; address: string; shown?: string[] }[] = [
            { label: 'date, period', set: () => asAdmin.locator('#filter-field-due_date').selectOption('this_year').then(() => undefined),
                address: 'fields[due_date][period]=this_year' },
            { label: 'date, range', set: async () => {
                await asAdmin.locator('#filter-field-due_date').selectOption('custom');
                await asAdmin.locator('#filter-field-due_date-from').fill('2026-10-01');
                await asAdmin.locator('#filter-field-due_date-to').fill('2026-10-31');
            }, address: 'fields[due_date][from]=2026-10-01&fields[due_date][to]=2026-10-31', shown: [docs.a] },
            { label: 'date, from only', set: async () => {
                await asAdmin.locator('#filter-field-due_date').selectOption('custom');
                await asAdmin.locator('#filter-field-due_date-from').fill('2026-11-01');
            }, address: 'fields[due_date][from]=2026-11-01', shown: [docs.b] },
            { label: 'number', set: async () => {
                await asAdmin.locator('#filter-field-quantity-min').fill('1 000,5');
                await asAdmin.locator('#filter-field-quantity-max').fill('2 000');
            }, address: 'fields[quantity][min]=1000.5&fields[quantity][max]=2000', shown: [docs.a] },
            { label: 'amount, range with the preselected currency', set: async () => {
                await asAdmin.locator('#filter-field-amount_due-min').fill('1 000');
                await asAdmin.locator('#filter-field-amount_due-max').fill('1 500,25');
            }, address: 'fields[amount_due][currency]=CZK&fields[amount_due][min]=1000&fields[amount_due][max]=1500.25', shown: [docs.a] },
            { label: 'amount, currency only', set: () => asAdmin.locator('#filter-field-amount_due-currency').selectOption('EUR').then(() => undefined),
                address: 'fields[amount_due][currency]=EUR', shown: [docs.b] },
            { label: 'select', set: () => asAdmin.locator('#filter-field-payment').selectOption('částečně zaplaceno').then(() => undefined),
                address: 'fields[payment][value]=' + encodeURIComponent('částečně zaplaceno'), shown: [docs.a] },
            { label: 'text, contains', set: () => asAdmin.locator('#filter-field-supplier').fill('Netkraj studio'),
                address: 'fields[supplier][contains]=' + encodeURIComponent('Netkraj studio'), shown: [docs.a] },
            { label: 'text, is exactly', set: async () => {
                await asAdmin.locator('#filter-field-vs-op').selectOption('equals');
                await asAdmin.locator('#filter-field-vs').fill('vs-1');
            }, address: 'fields[vs][equals]=vs-1', shown: [docs.a] },
        ];

        for (const item of cases) {
            await listed(asAdmin, () => asAdmin.goto(start));
            await asAdmin.locator('#documents-more-filters').click();
            await expect(asAdmin.locator('[data-field="due_date"]')).toBeVisible();
            await item.set();
            const request = await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            if (item.shown) await expect.poll(() => names(asAdmin), item.label).toEqual(item.shown);
            expect(search(asAdmin), `${item.label}: the address the page wrote`).toBe(`?document_type_id=${typeId}&${item.address}&filter=${filterId}`);
            expect(apiPairs(request), `${item.label}: the list got the conditions of the address`).toEqual(addressPairs(asAdmin.url()));
            await reloadKeeps(asAdmin, item.label, request);
        }

        await listed(asAdmin, () => asAdmin.goto(start));
        await asAdmin.locator('#filter-status').selectOption('draft');
        await asAdmin.locator('#filter-department').selectOption({ label: 'Finance' });
        await asAdmin.locator('#filter-linked').selectOption('without');
        await asAdmin.locator('#documents-more-filters').click();
        await asAdmin.locator('#filter-created').selectOption('custom');
        await asAdmin.locator('#filter-created-from').fill('2026-01-01');
        await asAdmin.locator('#filter-field-due_date').selectOption('custom');
        await asAdmin.locator('#filter-field-due_date-to').fill('2026-10-31');
        await asAdmin.locator('#filter-field-quantity-min').fill('1000');
        await asAdmin.locator('#filter-field-amount_due-currency').selectOption('CZK');
        await asAdmin.locator('#filter-field-amount_due-max').fill('1000');
        await asAdmin.locator('#filter-field-payment').selectOption('částečně zaplaceno');
        await asAdmin.locator('#filter-field-supplier').fill('Netkraj');
        await asAdmin.locator('#filter-field-vs-op').selectOption('equals');
        await asAdmin.locator('#filter-field-vs').fill('VS-1');
        const request = await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
        await expect.poll(() => names(asAdmin), 'all kinds at once').toEqual([docs.a]);
        expect(apiPairs(request), 'all kinds at once: the list got the conditions of the address').toEqual(addressPairs(asAdmin.url()));
        expect(apiPairs(request).map(([key]) => key)).toEqual(['created_from', 'department_id', 'document_type_id', 'fields[amount_due][currency]', 'fields[amount_due][max]', 'fields[due_date][to]',
            'fields[payment][value]', 'fields[quantity][min]', 'fields[supplier][contains]', 'fields[vs][equals]', 'linked', 'status']);
        await reloadKeeps(asAdmin, 'all kinds at once', request);
        await expect(asAdmin.locator('#filter-field-quantity-min'), 'the number comes back in the format of the language').toHaveValue('1000');
        await expect(asAdmin.locator('#filter-field-vs-op')).toHaveValue('equals');
    });

    test('FADR-03 hledaný text s volbami Hledat doslovně a Hledat jen a řazení se po obnovení nezmění', async ({ asAdmin, seed }) => {
        test.setTimeout(120_000);
        const m = marker('fadrc');
        const older = `Smlouva ${m} starší`;
        const newer = `Smlouva ${m} novější`;
        await asAdmin.goto('/dashboard');
        const finance = (await api<{ data: { id: number; name: string }[] }>(asAdmin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
        for (const name of [older, newer]) {
            const created = await api(asAdmin, 'POST', '/documents', { document_type_id: seed.contractType, department_id: finance?.id, name, metadata: { contract_number: `S-${m}` } });
            expect(created.status, name).toBe(201);
        }
        const filterId = await savedFilter(asAdmin, { q: `smlouva ${m}` });
        await spyRewrites(asAdmin);
        const sortBy = (value: string) => listed(asAdmin, () => asAdmin.locator('#documents-sort').selectOption(value));

        await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${filterId}`));
        await asAdmin.locator('#topsearch-q').fill(`smlouva ${m}`);
        await listed(asAdmin, () => asAdmin.locator('#topsearch-q').press('Enter'));
        await expect(asAdmin.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        let request = await sortBy('-created_at');
        expect(search(asAdmin), 'text read with the words of the type, the newest first').toBe(`?q=${encodeURIComponent(`smlouva ${m}`)}&sort=-created_at&filter=${filterId}`);
        expect(apiPairs(request)).toEqual(addressPairs(asAdmin.url()));
        await reloadKeeps(asAdmin, 'text with the words of the type and the sort', request);
        await expect(asAdmin.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await expect(asAdmin.locator('#documents-sort')).toHaveValue('-created_at');

        await asAdmin.locator('#topsearch-q').fill(m);
        await listed(asAdmin, () => asAdmin.locator('#topsearch-q').press('Enter'));
        await listed(asAdmin, () => asAdmin.locator('#search-literal').check());
        request = await sortBy('created_at');
        expect(search(asAdmin), 'Hledat doslovně and the oldest first').toBe(`?q=${m}&literal=1&sort=created_at&filter=${filterId}`);
        await expect.poll(() => asAdmin.locator('tbody tr td.doc-name a').allInnerTexts()).toEqual([older, newer]);
        expect(apiPairs(request)).toEqual(addressPairs(asAdmin.url()));
        await reloadKeeps(asAdmin, 'Hledat doslovně with the sort', request);
        await expect(asAdmin.locator('#search-literal')).toBeChecked();
        await expect(asAdmin.locator('#documents-sort')).toHaveValue('created_at');

        await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${filterId}`));
        await asAdmin.locator('#topsearch-q').fill(`smlouvami ${m}`);
        await listed(asAdmin, () => asAdmin.locator('#topsearch-q').press('Enter'));
        await listed(asAdmin, () => asAdmin.getByRole('link', { name: 'Hledat jen: Smlouva', exact: true }).click());
        request = await sortBy('-created_at');
        expect(search(asAdmin), 'Hledat jen and the newest first').toBe(`?q=${encodeURIComponent(`smlouvami ${m}`)}&only_type=${seed.contractType}&sort=-created_at&filter=${filterId}`);
        await expect.poll(() => asAdmin.locator('tbody tr td.doc-name a').allInnerTexts()).toEqual([newer, older]);
        expect(apiPairs(request)).toEqual(addressPairs(asAdmin.url()));
        await reloadKeeps(asAdmin, 'Hledat jen with the sort', request);
        await expect(asAdmin.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await expect(asAdmin.locator('#documents-sort')).toHaveValue('-created_at');
    });

    test('FADR-04 skupina s jedním typem: adresa nese group bez typu, seznam dostane group_id a skrytý document_type_id; po obnovení beze změny', async ({ asAdmin }) => {
        test.setTimeout(90_000);
        const m = marker('fadrd');
        await asAdmin.goto('/dashboard');
        const group = await api<{ data: { id: number } }>(asAdmin, 'POST', '/admin/document-groups', { name: uid('Skupina adresy') });
        expect(group.status).toBe(201);
        const groupId = group.data.data.id;
        try {
            const { typeId } = await fieldType(asAdmin, [{ name: `A ${m}`, metadata: { payment: 'zaplaceno' } }, { name: `B ${m}`, metadata: { payment: 'částečně zaplaceno' } }], groupId);
            const filterId = await savedFilter(asAdmin, { group_id: String(groupId) });
            await spyRewrites(asAdmin);
            await listed(asAdmin, () => asAdmin.goto(`/documents?group=${groupId}&filter=${filterId}`));
            await expect(asAdmin.locator('#filter-type'), 'one type in the group: no choice of the type').toBeHidden();
            await asAdmin.locator('#documents-more-filters').click();
            await asAdmin.locator('#filter-field-payment').selectOption('zaplaceno');
            const request = await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await expect.poll(() => names(asAdmin)).toEqual([`A ${m}`]);
            expect(search(asAdmin), 'the address carries the group, not the type').toBe(`?group=${groupId}&fields[payment][value]=zaplaceno&filter=${filterId}`);
            expect(apiPairs(request), 'the list gets group_id and the hidden type').toEqual(sorted([['document_type_id', String(typeId)], ['fields[payment][value]', 'zaplaceno'], ['group_id', String(groupId)]]));
            await reloadKeeps(asAdmin, 'a group with one type and a field', request);
            await expect(asAdmin.locator('#filter-field-payment')).toHaveValue('zaplaceno');
        } finally {
            await api(asAdmin, 'DELETE', `/admin/document-groups/${groupId}`);
        }
    });

    test('FADR-05 neznámý klíč vedle filter: podmínky, pak filter, pak neznámé klíče po otevření, po Uložit tento filtr, po Zrušit filtry i po Smazat', async ({ asAdmin }) => {
        test.setTimeout(90_000);
        await asAdmin.goto('/dashboard');
        const filterId = await savedFilter(asAdmin, { status: 'draft' });

        await listed(asAdmin, () => asAdmin.goto(`/documents?utm_source=mail&filter=${filterId}`));
        expect(search(asAdmin), 'opened: the conditions, then filter, then the unknown key').toBe(`?status=draft&filter=${filterId}&utm_source=mail`);
        await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Zrušit filtry' }).click());
        expect(search(asAdmin), 'Zrušit filtry drops filter, the unknown key stays').toBe('?utm_source=mail');

        await listed(asAdmin, () => asAdmin.goto('/documents?utm_source=mail&status=approved'));
        await asAdmin.locator('#documents-save-filter').click();
        await asAdmin.locator('#filter-name').fill(uid('Filtr adresy ze stránky'));
        await asAdmin.locator('#filter-name-save').click();
        await expect(asAdmin.locator('#filter-name-dialog')).toBeHidden();
        await asAdmin.waitForURL(/[?&]filter=\d+/);
        const created = new URL(asAdmin.url()).searchParams.get('filter');
        expect(search(asAdmin), 'saved: filter after the conditions, before the unknown key').toBe(`?status=approved&filter=${created}&utm_source=mail`);

        await asAdmin.locator('#saved-filter-delete').click();
        await confirmDialog(asAdmin);
        await expect(asAdmin.locator('#saved-filter-bar')).toBeHidden();
        expect(search(asAdmin), 'deleted: the conditions and the unknown key stay').toBe('?status=approved&utm_source=mail');
    });
});
