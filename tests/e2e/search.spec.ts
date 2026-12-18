import { test, expect } from './support/fixtures';
import type { Page, Request } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { code, confirmDialog, createContract, fixture, uid } from './support/ui';

type Answer<T> = { ok: boolean; status: number; data: T };

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

test.describe('Hledání a indexace', () => {
    test('SRCH-01 nahrané PDF se synchronní frontou zpracuje a hledání slovo zvýrazní', async ({ asAlice }) => {
        const name = uid('Hledaná smlouva');
        const id = await createContract(asAlice, name);
        await asAlice.goto(`/documents/${id}`);
        await asAlice.locator('#upload-files').setInputFiles(fixture('search-text.pdf'));
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('tbody tr').filter({ hasText: 'search-text.pdf' }).locator('td.text-status')).toHaveText(/Zpracováno|Ve frontě|Chyba/);

        await asAlice.goto('/documents?q=' + encodeURIComponent(name));
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true })).toBeVisible();
        await expect(asAlice.locator('table.documents-table tbody mark').filter({ visible: true }).first()).toBeVisible();
    });

    test('SRCH-02 značky v názvu dokladu se ve výsledcích vykreslí jako text, ne jako HTML', async ({ asAlice }) => {
        const marker = uid('xssznacka');
        const name = `<img src=x onerror="window.__xss=1"> ${marker}`;
        await createContract(asAlice, name);

        await asAlice.goto('/documents?q=' + encodeURIComponent(marker.split(' ')[0]));
        const hit = asAlice.locator('table.documents-table tbody').filter({ hasText: marker });
        await expect(hit.locator('td.doc-name > a')).toHaveText(name);
        await expect(hit.locator('img')).toHaveCount(0);
        await expect(hit.locator('.snippet')).toContainText('<img src=x');
        expect(await asAlice.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined();
    });

    test('SRCH-03 cizí uživatel doklad nenajde a chyba dotazu je srozumitelná', async ({ asAlice, asBob }) => {
        const name = uid('Alicina tajná');
        await createContract(asAlice, name);

        await asBob.goto('/documents?q=' + encodeURIComponent(name));
        await expect(asBob.locator('#documents-search-total, #documents-empty-search').filter({ visible: true })).toHaveCount(1);
        await expect(asBob.locator('table.documents-table tbody').filter({ has: asBob.getByRole('link', { name, exact: true }) })).toHaveCount(0);
        await asBob.goto('/documents?q=' + encodeURIComponent('"' + name + '"'));
        await expect(asBob.getByText('Hledanému textu neodpovídá žádný doklad')).toBeVisible();
        await asBob.locator('#topsearch-q').fill('ab');
        await asBob.locator('#topsearch-q').press('Enter');
        await expect(asBob.locator('.error')).toHaveText('Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');
    });

    test('SRCH-05 slovo typu dá štítek, Hledat doslovně ho zruší, jiný tvar typ nabídne (Hledat jen = štítek bez slova typu) a smlouva se najde přes objednávku s vlastním číslem', async ({ asAlice, asAdmin, seed }) => {
        const marker = `kufrik${Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)])}`;
        const direct = uid(`Smlouva ${marker}`);
        const linked = uid('Smlouva bez hledaného slova');
        await createContract(asAlice, direct);
        const linkedId = await createContract(asAlice, linked);
        const finance = (await api<{ data: { id: number; name: string }[] }>(asAlice, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
        const invoice = await api<{ data: { id: number } }>(asAlice, 'POST', '/documents', { document_type_id: seed.invoiceType, department_id: finance?.id, name: `Faktura ${marker}`,
            metadata: { invoice_number: `FV-${marker}`, amount_total: { value: 100, currency: 'CZK' }, variable_symbol: '1' } });
        expect(invoice.status).toBe(201);
        await asAdmin.goto('/dashboard');
        const orderTypeName = uid('Objednávka');
        const orderType = await api<{ data: { id: number } }>(asAdmin, 'POST', '/document-types', { name: orderTypeName, code: code('objednavka'),
            fields: [{ name: 'Číslo objednávky', key: 'order_number', data_type: 'text', required: false }], linking: { own_fields: ['order_number'] } });
        expect(orderType.status).toBe(201);
        const orderNumber = `OBJ-2026-${String(Date.now()).slice(-6)}`;
        const order = await api<{ data: { id: number } }>(asAlice, 'POST', '/documents', { document_type_id: orderType.data.data.id, department_id: finance?.id, name: `Objednávka ${marker}`,
            metadata: { order_number: orderNumber } });
        expect(order.status).toBe(201);
        expect((await api(asAlice, 'POST', `/documents/${linkedId}/related`, { document_id: order.data.data.id })).ok).toBe(true);

        await asAlice.goto('/documents?q=' + encodeURIComponent(`smlouva ${marker}`));
        await expect(asAlice.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name: direct, exact: true })).toBeVisible();
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toHaveCount(0);
        const through = asAlice.locator('#search-through');
        await expect(through.getByRole('heading', { name: 'Nalezeno přes souvislost' })).toBeVisible();
        await expect(through.locator('li.related-item')).toHaveCount(1);
        await expect(through.locator('li.related-item').getByRole('link', { name: linked, exact: true })).toBeVisible();
        await expect(through.locator('li.related-item')).toContainText(`přes: ${orderTypeName} ${orderNumber}`);
        await expect(through.locator(`a[data-via="${order.data.data.id}"]`)).toHaveAttribute('title', `Objednávka ${marker}`);

        await asAlice.getByRole('button', { name: 'Hledat doslovně', exact: true }).click();
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toBeVisible();
        await expect(asAlice.locator('.search-type-chip')).toHaveCount(0);
        await expect(asAlice.locator('#search-literal')).toBeChecked();
        expect(asAlice.url()).toContain('literal=1');
        await asAlice.reload();
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toBeVisible();
        await asAlice.locator('#search-literal').uncheck();
        await expect(asAlice.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await asAlice.locator('.search-type-clear').click();
        await expect(asAlice.locator('.search-type-chip')).toHaveCount(0);
        await expect(asAlice.locator('#search-literal')).toBeChecked();

        await asAlice.goto('/documents?q=' + encodeURIComponent(`smlouvami ${marker}`));
        await expect(asAlice.locator('.search-type-chip')).toHaveCount(0);
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toBeVisible();
        await asAlice.getByRole('link', { name: 'Hledat jen: Smlouva' }).click();
        await expect(asAlice.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await expect(asAlice.locator('.search-type-chip span[title]')).toHaveAttribute('title', /smlouvami/);
        await expect(asAlice.locator('#filter-type')).toHaveValue('');
        await expect(asAlice.locator('#topsearch-q')).toHaveValue(`smlouvami ${marker}`);
        await expect(asAlice.locator('#search-type-offers')).toBeHidden();
        expect(asAlice.url()).toContain(`only_type=${seed.contractType}`);
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toHaveCount(0);
        await expect(asAlice.locator('table.documents-table tbody')).toHaveCount(1);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name: direct, exact: true })).toBeVisible();
        await asAlice.locator('.search-type-clear').click();
        await expect(asAlice.locator('.search-type-chip')).toHaveCount(0);
        await expect(asAlice.locator('table.documents-table tbody').filter({ hasText: `Faktura ${marker}` })).toBeVisible();
        expect(asAlice.url()).not.toContain('only_type=');

        await asAlice.goto('/dashboard');
        await asAlice.locator('#topsearch-q').fill('smlouva');
        await asAlice.locator('#topsearch-q').press('Enter');
        await asAlice.waitForURL(/\/documents\?q=smlouva/);
        await expect(asAlice.locator('#search-type-only')).toHaveText('Dotaz obsahuje jen typ dokumentu');
        await expect(asAlice.locator('#documents-search-total')).toBeHidden();
        await expect(asAlice.locator('.search-type-chip')).toHaveText('Typ: Smlouva');
        await expect(asAlice.locator('.error')).toBeHidden();
        await asAlice.getByRole('link', { name: 'Zobrazit všechny doklady typu Smlouva' }).click();
        await asAlice.waitForURL(/\/documents\?document_type_id=/);
        await expect(asAlice.locator('#filter-type')).toHaveValue(String(seed.contractType));
        const rows = asAlice.locator('table.documents-table tbody');
        await expect(rows.filter({ hasText: direct })).toBeVisible();
        const kinds = (await rows.locator('td:nth-child(3)').allTextContents()).map((kind) => kind.trim());
        expect(kinds.length).toBeGreaterThan(1);
        expect([...new Set(kinds)]).toEqual(['Smlouva']);
    });

    test('SRCH-06 nalezený doklad je nad blokem Propojené s, s textem i s číslem dokladu (milník 23, bod 5)', async ({ asAlice, asAdmin }) => {
        const marker = `poradi${Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)])}`;
        const contractId = await createContract(asAlice, uid(`Smlouva ${marker}`));
        const finance = (await api<{ data: { id: number; name: string }[] }>(asAlice, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
        await asAdmin.goto('/dashboard');
        const orderType = await api<{ data: { id: number } }>(asAdmin, 'POST', '/document-types', { name: uid('Objednávka'), code: code('objednavka_poradi'),
            fields: [{ name: 'Číslo objednávky', key: 'order_number', data_type: 'text', required: false }], linking: { own_fields: ['order_number'] } });
        expect(orderType.status).toBe(201);
        const orderNumber = `OBJ-2026-${String(Date.now()).slice(-6)}`;
        const order = await api<{ data: { id: number } }>(asAlice, 'POST', '/documents', { document_type_id: orderType.data.data.id, department_id: finance?.id, name: `Objednávka ${marker}`,
            metadata: { order_number: orderNumber } });
        expect(order.status).toBe(201);
        expect((await api(asAlice, 'POST', `/documents/${contractId}/related`, { document_id: order.data.data.id })).ok).toBe(true);

        await asAlice.goto('/documents?q=' + encodeURIComponent(`${orderNumber} ${marker}`));
        const block = asAlice.locator(`section.search-linked[data-anchor="${order.data.data.id}"]`);
        await expect(asAlice.locator('table.documents-table tbody').first()).toBeVisible();
        await expect(block).toBeVisible();
        expect(await asAlice.evaluate(() => {
            const result = document.querySelector('table.documents-table tbody');
            const linked = document.querySelector('section.search-linked[data-anchor]');
            return result !== null && linked !== null && (result.compareDocumentPosition(linked) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
        }), 'the found document comes before the block Propojené s').toBe(true);

        await asAlice.goto('/documents?q=' + encodeURIComponent(orderNumber));
        await expect(block).toBeVisible();
        const own = asAlice.locator('table.documents-table tbody').filter({ hasText: `Objednávka ${marker}` });
        await expect(own, 'the document with its own number is a result too (verified 2026-11-18, CP-150)').toBeVisible();
        expect(await asAlice.evaluate(() => {
            const result = document.querySelector('table.documents-table tbody');
            const linked = document.querySelector('section.search-linked[data-anchor]');
            return result !== null && linked !== null && (result.compareDocumentPosition(linked) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
        }), 'a number alone: the result first, the block below').toBe(true);
        await expect(asAlice.locator('#documents-search-total'), 'with a result the count is of the results, not of the related documents').toHaveText('Nalezeno dokladů: 1');
    });

    test('SRCH-07 seznam hledá jen polem v hlavičce: v typu i ve skupině z menu bez načtení stránky a s filtry, text drží po obnovení i Zpět, křížek a Zrušit filtry ho smažou, z jiné stránky vede do seznamu (0.24.1)', async ({ asAlice, asAdmin, seed }) => {
        test.setTimeout(90_000);
        const marker = `hlavicka${Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)])}`;
        const name = uid(`Smlouva ${marker}`);
        const id = await createContract(asAlice, name);
        const header = asAlice.locator('#topsearch-q');
        const settled = async (page: Page) => expect(page.getByText('Načítám…')).toBeHidden();
        const stays = async (page: Page) => page.evaluate(() => { (window as unknown as { __sameList?: number }).__sameList = 1; });
        const stayed = async (page: Page) => page.evaluate(() => (window as unknown as { __sameList?: number }).__sameList);

        await asAlice.goto(`/documents?document_type_id=${seed.contractType}&status=draft`);
        await settled(asAlice);
        await expect(asAlice.locator('input[type=search]'), 'the header field is the only search field of the list').toHaveCount(1);
        await expect(asAlice.locator('[role=search]')).toHaveCount(1);
        await expect(asAlice.locator('#documents-q, #documents-search, #documents-search-submit, #documents-q-clear')).toHaveCount(0);
        await expect(header).toHaveAttribute('maxlength', '200');
        await expect(header).toHaveValue('');
        await expect(asAlice.locator('#topsearch-clear')).toBeHidden();
        await expect(asAlice.locator('#search-literal')).toBeHidden();
        await expect(asAlice.locator('#documents-q-hint')).toBeHidden();

        let listLoads = 0;
        const countLoads = (request: Request) => { if (new URL(request.url()).pathname === '/api/documents') listLoads++; };
        asAlice.on('request', countLoads);
        await header.fill(marker);
        await expect(asAlice.locator('#topsearch-clear')).toBeVisible();
        await asAlice.locator('#topsearch-clear').click();
        await expect(header).toHaveValue('');
        await expect(header).toBeFocused();
        await expect(asAlice.locator('#topsearch-clear')).toBeHidden();
        await expect(asAlice.getByText('Načítám…')).toBeHidden();
        asAlice.off('request', countLoads);
        expect(listLoads, 'the cross on text that was not searched yet only empties the field, the list does not load again').toBe(0);
        expect(Object.fromEntries(new URL(asAlice.url()).searchParams)).toEqual({ document_type_id: String(seed.contractType), status: 'draft' });

        await stays(asAlice);
        await header.fill(`  ${marker} `);
        await header.press('Enter');
        await settled(asAlice);
        await expect(asAlice.locator('table.documents-table tbody')).toHaveCount(1);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true })).toBeVisible();
        expect(await stayed(asAlice), 'the search runs inside the open list, without loading the page').toBe(1);
        const typeList = new URL(asAlice.url());
        expect(Object.fromEntries(typeList.searchParams)).toEqual({ document_type_id: String(seed.contractType), status: 'draft', q: marker });
        await expect(asAlice.locator('#filter-type')).toHaveValue(String(seed.contractType));
        await expect(asAlice.locator('#filter-status')).toHaveValue('draft');
        await expect(header, 'the list writes the searched text back, trimmed').toHaveValue(marker);
        await expect(header).toHaveAttribute('aria-describedby', 'documents-q-hint');
        await expect(asAlice.locator('#documents-q-hint')).toBeVisible();
        await expect(asAlice.locator('#search-literal')).toBeVisible();
        await expect(asAlice.locator('#topsearch-clear')).toBeVisible();

        await asAlice.reload();
        await settled(asAlice);
        await expect(header, 'after a reload the header shows the text of the list').toHaveValue(marker);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true })).toBeVisible();
        await asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true }).click();
        await asAlice.waitForURL(new RegExp(`/documents/${id}$`));
        await expect(header, 'on the detail the header is the plain field').toHaveValue('');
        await asAlice.goBack();
        await settled(asAlice);
        expect(asAlice.url()).toContain(`q=${marker}`);
        await expect(header, 'Back to the list shows the text again').toHaveValue(marker);

        await stays(asAlice);
        await asAlice.locator('#topsearch-clear').click();
        await settled(asAlice);
        await expect(header).toHaveValue('');
        await expect(header).toBeFocused();
        await expect(asAlice.locator('#topsearch-clear')).toBeHidden();
        await expect(asAlice.locator('#documents-q-hint')).toBeHidden();
        expect(Object.fromEntries(new URL(asAlice.url()).searchParams), 'the cross clears only the text').toEqual({ document_type_id: String(seed.contractType), status: 'draft' });
        expect(await stayed(asAlice)).toBe(1);

        await header.fill(marker);
        await header.press('Enter');
        await settled(asAlice);
        await asAlice.locator('#search-literal').check();
        await settled(asAlice);
        expect(asAlice.url()).toContain('literal=1');
        await header.fill('   ');
        await header.press('Enter');
        await settled(asAlice);
        await expect(header).toHaveValue('');
        expect(Object.fromEntries(new URL(asAlice.url()).searchParams), 'an empty search clears the text and its options').toEqual({ document_type_id: String(seed.contractType), status: 'draft' });

        await header.fill(marker);
        await header.press('Enter');
        await settled(asAlice);
        await asAlice.getByRole('button', { name: 'Zrušit filtry', exact: true }).click();
        await settled(asAlice);
        await expect(header, 'Zrušit filtry clears the text in the header too').toHaveValue('');
        await expect(asAlice).toHaveURL(/\/documents$/);
        expect(await stayed(asAlice)).toBe(1);

        await asAlice.goto('/dashboard');
        await header.fill(marker);
        await header.press('Enter');
        await asAlice.waitForURL(/\/documents\?q=/);
        await settled(asAlice);
        await expect(header, 'from another page the header leads to the list').toHaveValue(marker);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true })).toBeVisible();
        await asAlice.goto(`/documents/${id}`);
        await header.fill(marker);
        await header.press('Enter');
        await asAlice.waitForURL(/\/documents\?q=/);
        expect(asAlice.url()).toContain(`context_document=${id}`);
        await asAlice.goto('/documents?group=999999999');
        await expect(asAlice.locator('.error')).toBeVisible();
        await header.fill(marker);
        await header.press('Enter');
        await asAlice.waitForURL(new RegExp(`/documents\\?q=${marker}$`));
        await settled(asAlice);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true }), 'a list that cannot search leaves the header to its plain form').toBeVisible();

        await asAlice.setViewportSize({ width: 375, height: 800 });
        await asAlice.goto(`/documents?document_type_id=${seed.contractType}`);
        await settled(asAlice);
        await expect(header).toBeVisible();
        expect((await header.boundingBox())?.width ?? 0, 'on a narrow screen the header field has its own row').toBeGreaterThan(250);
        await header.fill(marker);
        await header.press('Enter');
        await settled(asAlice);
        await expect(asAlice.locator('table.documents-table tbody').getByRole('link', { name, exact: true })).toBeVisible();
        expect(asAlice.url()).toContain(`document_type_id=${seed.contractType}&q=${marker}`);

        await asAdmin.goto('/dashboard');
        const group = await api<{ data: { id: number } }>(asAdmin, 'POST', '/admin/document-groups', { name: uid('Smlouvy hlavičky') });
        expect(group.status).toBe(201);
        try {
            const finance = (await api<{ data: { id: number; name: string }[] }>(asAdmin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
            const inGroup: string[] = [];
            for (const [key, grouped] of [['skupina', true], ['mimo', false]] as const) {
                const type = await api<{ data: { id: number } }>(asAdmin, 'POST', '/document-types', { name: uid(`Typ ${key}`), code: code(`hlavicka_${key}`),
                    fields: [{ name: 'Číslo', key: 'number', data_type: 'text', required: false }], ...(grouped ? { group_id: group.data.data.id } : {}) });
                expect(type.status, JSON.stringify(type.data)).toBe(201);
                const document = await api<{ data: { id: number } }>(asAdmin, 'POST', '/documents', { document_type_id: type.data.data.id, department_id: finance?.id, name: uid(`Doklad ${key} ${marker}`), metadata: {} });
                expect(document.status, JSON.stringify(document.data)).toBe(201);
                if (grouped) inGroup.push(String(document.data.data.id));
            }
            await asAdmin.goto(`/documents?group=${group.data.data.id}&department_id=${finance?.id}`);
            await settled(asAdmin);
            await expect(asAdmin.locator('input[type=search]')).toHaveCount(1);
            await stays(asAdmin);
            await asAdmin.locator('#topsearch-q').fill(marker);
            await asAdmin.locator('#topsearch-q').press('Enter');
            await settled(asAdmin);
            expect(await stayed(asAdmin), 'in a group from the menu too').toBe(1);
            expect(Object.fromEntries(new URL(asAdmin.url()).searchParams)).toEqual({ group: String(group.data.data.id), department_id: String(finance?.id), q: marker });
            await expect(asAdmin.locator('#documents-title')).toHaveText(/Smlouvy hlavičky/);
            const rows = asAdmin.locator('table.documents-table tbody');
            await expect(rows, 'only the type of the group, not the contract nor the type outside it').toHaveCount(1);
            expect(await rows.locator('td.doc-name a').getAttribute('href')).toContain(`/documents/${inGroup[0]}?group=`);
        } finally {
            await api(asAdmin, 'DELETE', `/admin/document-groups/${group.data.data.id}`);
        }
    });

    test('SRCH-08 název typu se znakem $ se ve štítku hledání vypíše beze změny (M34, CP-240)', async ({ asAlice }) => {
        const name = 'Smlouva $$ a $& $1';
        await asAlice.route((url) => url.pathname === '/api/documents' && url.searchParams.has('q'), async (route) => {
            const response = await route.fetch();
            const body = await response.json();
            await route.fulfill({ response, json: { ...body, type_chips: [{ document_types: [{ id: 999999, name }], words: ['smlouva'] }] } });
        });
        await asAlice.goto('/documents?q=' + encodeURIComponent(uid('dolar')));
        await expect(asAlice.locator('.search-type-chip')).toHaveText(`Typ: ${name}`);
        await expect(asAlice.locator('.search-type-chip')).toHaveAttribute('data-types', '999999');
        await asAlice.unrouteAll({ behavior: 'ignoreErrors' });
    });

    test('SRCH-04 indexace je jen pro admina', async ({ asAdmin, asBob }) => {
        await asAdmin.goto('/indexing');
        await expect(asAdmin.getByRole('heading', { name: 'Indexace' })).toBeVisible();
        await expect(asAdmin.getByRole('button', { name: 'Zopakovat neúspěšné' })).toBeVisible();

        await asBob.goto('/dashboard');
        await expect(asBob.locator('nav.sidebar').getByRole('link', { name: 'Indexace' })).toHaveCount(0);
        const response = await asBob.goto('/indexing');
        expect(response?.status()).toBe(403);
    });
});

test.describe('Zapamatovaná protistrana (milník 19, B3)', () => {
    test('REM-01 odpověď Propojit nabídne autorovi jméno protistrany, návrh čeká na správce, po schválení doklad dostane protistranu a po smazání ji ztratí', async ({ asAlice, asAdmin }) => {
        test.setTimeout(90_000);
        const marker = `lambda${Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)])}`;
        const supplier = `${marker} Facility`;
        const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-rem01-'));
        await asAdmin.goto('/dashboard');
        expect((await api(asAdmin, 'PUT', '/admin/settings', { our_company: [{ ico: '87654321', dic: null }] })).ok).toBe(true);
        try {
            const types: number[] = [];
            for (const [name, prefix] of [['Faktura jména', 'fakturajmena'], ['Objednávka jména', 'objednavkajmena']]) {
                const created = await api<{ data: { id: number } }>(asAdmin, 'POST', '/document-types', { name: uid(name), code: code(prefix),
                    fields: [{ name: 'Číslo', key: 'number', data_type: 'text', required: false }], linking: { own_fields: ['number'] } });
                expect(created.status).toBe(201);
                types.push(created.data.data.id);
            }
            await asAlice.goto('/dashboard');
            const finance = (await api<{ data: { id: number; name: string }[] }>(asAlice, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
            const create = async (type: number, name: string, text: string): Promise<number> => {
                await asAlice.goto('/dashboard');
                const document = await api<{ data: { id: number } }>(asAlice, 'POST', '/documents', { document_type_id: type, department_id: finance?.id, name, metadata: {} });
                expect(document.status).toBe(201);
                const file = path.join(dir, `${document.data.data.id}.txt`);
                fs.writeFileSync(file, text);
                await asAlice.goto(`/documents/${document.data.data.id}`);
                await asAlice.locator('#upload-files').setInputFiles(file);
                await asAlice.getByRole('button', { name: 'Nahrát' }).click();
                await expect(asAlice.locator('tbody tr').filter({ hasText: path.basename(file) }).locator('td.text-status')).toHaveText(/Zpracováno/);
                return document.data.data.id;
            };
            const invoiceText = `Faktura\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\nDodavatel: ${supplier} s.r.o.\nRevize hasicích přístrojů\n`;
            const invoice = await create(types[0], uid('Faktura revize'), invoiceText);
            const second = await create(types[0], uid('Faktura revize druhá'), invoiceText);
            const orderName = uid('Objednávka revize');
            const order = await create(types[1], orderName, `Objednávka\nDodavatel: ${supplier} s.r.o., IČO: 49261735\n`);

            await asAlice.goto(`/documents/${invoice}`);
            await expect(asAlice.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');
            await asAlice.locator('#related-add-open').click();
            await asAlice.locator('#related-add-query').fill(`"${orderName}"`);
            await asAlice.locator('#related-add').getByRole('button', { name: 'Hledat' }).click();
            await asAlice.locator(`#related-add-hits [data-hit="${order}"]`).getByRole('button', { name: 'Propojit' }).click();
            const offer = asAlice.locator('#related-remember');
            await expect(offer).toBeVisible();
            await expect(offer).toContainText(`propojený doklad „${orderName}“ ano (IČO 49261735)`);
            await offer.locator('#related-remember-name').fill(`${supplier} a.s.`);
            await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
            await expect(offer.locator('.field-error')).toHaveText('Text tohoto dokladu takové jméno neobsahuje. Zapište ho přesně tak, jak je v dokladu.');
            await offer.locator('#related-remember-name').fill(supplier.toUpperCase());
            await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
            await expect(asAlice.locator('#related-remember-done')).toBeVisible();
            await expect(offer).toBeHidden();
            await asAlice.reload();
            await expect(asAlice.locator(`#related-panel [data-related="${order}"]`)).toBeVisible();
            await expect(asAlice.locator('#related-remember')).toBeHidden();
            await expect(asAlice.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');

            await asAdmin.goto('/settings');
            const row = asAdmin.locator('#setting-remembered-names li.remembered-name').filter({ hasText: supplier.toUpperCase() });
            await expect(row).toHaveAttribute('data-state', 'proposed');
            await expect(row).toContainText('IČO 49261735');
            await expect(row.locator('.remembered-name-documents')).toHaveText('Jméno je v textu dokladů: 3');
            await row.getByRole('button', { name: 'Schválit' }).click();
            await expect(row).toHaveAttribute('data-state', 'approved');
            await expect(row.locator('.remembered-name-documents')).toHaveText('Obchodní partner podle jména u dokladů: 2');

            await asAlice.goto(`/documents/${second}`);
            await expect(asAlice.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: IČO 49261735');
            await asAlice.goto(`/documents/${invoice}`);
            await expect(asAlice.locator(`#related-panel [data-related="${order}"] .check-chip[data-check="same"]`)).toBeVisible();

            await row.getByRole('button', { name: 'Smazat' }).click();
            await confirmDialog(asAdmin);
            await expect(row).toHaveCount(0);
            await asAlice.goto(`/documents/${second}`);
            await expect(asAlice.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');
        } finally {
            await asAdmin.goto('/dashboard');
            await api(asAdmin, 'PUT', '/admin/settings', { our_company: [] });
            fs.rmSync(dir, { recursive: true, force: true });
        }
    });
});
