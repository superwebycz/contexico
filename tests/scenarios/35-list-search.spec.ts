import { test, expect, type Page } from '@playwright/test';
import { RUN, code, createDepartment, ensureUser, login, pageAs, restoreLocales, results, result, scenarioEmail, uid, useLocale, type ScenarioUser } from './support';

// Milník 24 (SC-151 až SC-158): hledání v seznamu Dokumenty. Blok si zakládá vlastní oddělení, skupinu, tři typy se
// slovy typu běhu a doklady s kódem běhu přes API (doklady založí správce instance). Slovo předmětu a slova typu jsou
// z písmen času běhu, aby se v jiném běhu neopakovala; FULLTEXT bere jen písmena a číslice.

type Answer<T> = { ok: boolean; status: number; data: T };

const letters = RUN.slice(-6).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
const subject = `netkraj${letters}`;
const words = { invoice: `fakturka${letters}`, contract: `smlouvka${letters}`, missing: `nicneni${letters}` };

async function api<T>(page: Page, method: string, url: string, body?: unknown): Promise<Answer<T>> {
    return await page.evaluate(async ([m, u, b]) => {
        const answer = await (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms.request(m as string, u as string, b);
        return { ok: answer.ok, status: answer.status, data: answer.data };
    }, [method, url, body] as const) as Answer<T>;
}

async function settled(page: Page): Promise<void> {
    await expect(page.getByText('Načítám…')).toBeHidden();
}

async function searchIn(page: Page, q: string): Promise<void> {
    await page.locator('#topsearch-q').fill(q);
    await page.locator('#topsearch-q').press('Enter');
    await settled(page);
}

test.describe('Milník 24 — hledání v seznamu Dokumenty', () => {
    let admin: Page;
    let baseURL = '';
    const types = { invoice: uid('Faktura hledání'), contract: uid('Smlouva hledání'), order: uid('Objednávka hledání') };
    const names = {
        chairs: uid(`Faktura ${subject} kancelářské židle`), service: uid(`Faktura ${subject} servis`),
        contract: uid(`Smlouva ${subject} rámcová`), order: uid(`Objednávka ${subject} židle`),
    };
    const ids: Record<string, number> = {};
    const typeIds: Record<string, number> = {};
    let group = 0;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        const departmentName = uid('Hledání v seznamu');
        await createDepartment(admin, departmentName);
        await admin.goto('/dashboard');
        const departments = await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/departments');
        const department = departments.data.data.find((item) => item.name === departmentName)!.id;
        const created = await api<{ data: { id: number } }>(admin, 'POST', '/admin/document-groups', { name: uid('Nákup') });
        expect(created.status, JSON.stringify(created.data)).toBe(201);
        group = created.data.data.id;
        for (const [key, name, word, inGroup, fields] of [
            ['invoice', types.invoice, words.invoice, true, [{ name: 'Číslo faktury', key: 'invoice_number', data_type: 'text', required: false }]],
            ['contract', types.contract, words.contract, false, [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }]],
            ['order', types.order, null, true, [{ name: 'Číslo objednávky', key: 'order_number', data_type: 'text', required: false }]],
        ] as const) {
            const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', {
                name, code: code(`hledani_${key}`), fields, ...(inGroup ? { group_id: group } : {}),
                linking: { own_fields: [fields[0].key], ...(word === null ? {} : { search_words: [word] }) },
            });
            expect(type.status, JSON.stringify(type.data)).toBe(201);
            typeIds[key] = type.data.data.id;
        }
        for (const [key, type, name, metadata] of [
            ['chairs', 'invoice', names.chairs, { invoice_number: `FV-${letters}-1` }],
            ['contract', 'contract', names.contract, { contract_number: `SML-${letters}` }],
            ['order', 'order', names.order, { order_number: `OBJ-${letters}` }],
            ['service', 'invoice', names.service, { invoice_number: `FV-${letters}-2` }],
        ] as const) {
            const document = await api<{ data: { id: number } }>(admin, 'POST', '/documents', { document_type_id: typeIds[type], department_id: department, name, metadata });
            expect(document.status, JSON.stringify(document.data)).toBe(201);
            ids[key] = document.data.data.id;
        }
        expect((await api(admin, 'POST', `/documents/${ids.contract}/related`, { document_id: ids.chairs })).ok).toBe(true);
    });

    test.afterAll(async () => {
        await restoreLocales();
        await admin.context().close();
    });

    test('SC-151 skupina z menu: pole Hledat hledá jen v typech skupiny, ukáže „Nalezeno v“, počet a filtr typu ho zúží', async () => {
        await admin.goto('/dashboard');
        await expect(admin.locator(`nav.sidebar a[data-group="${group}"]`)).toHaveAttribute('href', new RegExp(`/documents\\?group=${group}$`));
        await admin.goto(`/documents?group=${group}`);
        await settled(admin);
        await searchIn(admin, subject);
        expect(admin.url()).toContain(`q=${subject}`);
        await expect(admin.locator('#documents-search-total')).toHaveText('Nalezeno dokladů: 3');
        await expect(result(admin, names.chairs)).toBeVisible();
        await expect(result(admin, names.order)).toBeVisible();
        await expect(result(admin, names.contract), 'the contract is not a type of the group').toHaveCount(0);
        await expect(result(admin, names.chairs).locator('.search-found')).toContainText('Nalezeno v: název');
        await expect(result(admin, names.chairs).locator('.search-found mark').filter({ visible: true }).first()).toHaveText(new RegExp(subject, 'i'));

        await admin.locator('#filter-type').selectOption({ label: types.invoice });
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        await settled(admin);
        await expect(results(admin)).toHaveCount(2);
        await expect(admin.locator('#topsearch-q')).toHaveValue(subject);
    });

    test('SC-152 slovo typu dá štítek; × hledá doslovně; ve skupině z menu se slovo typu mimo skupinu nečte', async () => {
        await admin.goto('/documents?q=' + encodeURIComponent(`${words.contract} ${subject}`));
        await settled(admin);
        await expect(admin.locator('.search-type-chip')).toHaveText(`Typ: ${types.contract}`);
        await expect(results(admin)).toHaveCount(1);
        await expect(result(admin, names.contract)).toBeVisible();
        await admin.locator('.search-type-clear').click();
        await settled(admin);
        await expect(admin.locator('.search-type-chip')).toHaveCount(0);
        await expect(admin.locator('#search-literal')).toBeChecked();
        await expect(results(admin)).toHaveCount(4);
        expect(admin.url()).toContain('literal=1');

        await admin.goto(`/documents?group=${group}&q=` + encodeURIComponent(`${words.contract} ${subject}`));
        await settled(admin);
        await expect(admin.locator('.search-type-chip')).toHaveCount(0);
        await expect(results(admin)).toHaveCount(3);

        await admin.goto(`/documents?group=${group}&q=` + encodeURIComponent(`${words.invoice} ${subject}`));
        await settled(admin);
        await expect(admin.locator('.search-type-chip')).toHaveText(`Typ: ${types.invoice}`);
        await expect(results(admin)).toHaveCount(2);
    });

    test('SC-153 řazení s textem: podle shody, pak Nejnovější; volba zůstane v adrese i po obnovení', async () => {
        await admin.goto(`/documents?document_type_id=${typeIds.invoice}&q=` + encodeURIComponent(`${subject} kancelářské židle`));
        await settled(admin);
        await expect(admin.locator('#documents-sort')).toHaveValue('');
        await expect(results(admin).first()).toContainText(names.chairs);
        await admin.locator('#documents-sort').selectOption({ label: 'Nejnovější' });
        await settled(admin);
        await expect(results(admin).first()).toContainText(names.service);
        expect(admin.url()).toContain('sort=-created_at');
        await admin.reload();
        await settled(admin);
        await expect(admin.locator('#documents-sort')).toHaveValue('-created_at');
        await expect(results(admin).first()).toContainText(names.service);
    });

    test('SC-154 Najít související: seznam propojených, text hledá jen mezi nimi a blok Propojené s je pod výsledky', async () => {
        await admin.goto(`/documents/${ids.contract}`);
        await admin.locator('#related-find').click();
        await admin.waitForURL(new RegExp(`/documents\\?related_to=${ids.contract}`));
        await settled(admin);
        await expect(admin.locator('#related-to')).toBeVisible();
        await expect(result(admin, names.chairs)).toBeVisible();
        await expect(results(admin)).toHaveCount(1);

        await searchIn(admin, subject);
        await expect(results(admin)).toHaveCount(1);
        await expect(result(admin, names.chairs)).toBeVisible();
        const block = admin.locator(`section.search-linked[data-anchor="${ids.contract}"]`);
        await expect(block).toBeVisible();
        await expect(block.locator(`li.related-item[data-related="${ids.chairs}"]`)).toBeVisible();
        expect(await admin.evaluate(() => {
            const row = document.querySelector('table.documents-table tbody tr');
            const linked = document.querySelector('section.search-linked[data-anchor]');
            return row !== null && linked !== null && (row.compareDocumentPosition(linked) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
        }), 'the results first, the block below').toBe(true);

        await admin.goto(`/documents?related_to=999999999&q=${subject}`);
        await settled(admin);
        await expect(admin.locator('#documents-related-missing')).toHaveText('Doklad nebyl nalezen nebo k němu nemáte přístup; hledá se v celém archivu.');
        await expect(admin.locator('#related-to')).toBeHidden();
        await expect(results(admin)).toHaveCount(4);
        await expect(admin.locator('#documents-search-total')).toHaveText('Nalezeno dokladů: 4');
        await expect.poll(() => admin.url()).not.toContain('related_to');
    });

    test('SC-155 pole v hlavičce z detailu hledá v seznamu se souvislostí; stará záložka /search vede do seznamu se stejným výsledkem', async () => {
        await admin.goto(`/documents/${ids.chairs}`);
        await admin.locator('#topsearch-q').fill(subject);
        await admin.locator('#topsearch-q').press('Enter');
        await admin.waitForURL(/\/documents\?q=/);
        await settled(admin);
        expect(admin.url()).toContain(`context_document=${ids.chairs}`);
        await expect(results(admin)).toHaveCount(4);

        await admin.goto(`/search?q=${subject}&document_type_id=${typeIds.invoice}&type_words=1`);
        await admin.waitForURL(/\/documents\?q=/);
        await settled(admin);
        expect(admin.url()).toContain(`document_type_id=${typeIds.invoice}`);
        expect(admin.url()).not.toContain('type_words');
        await expect(admin.locator('#topsearch-q')).toHaveValue(subject);
        await expect(admin.locator('#filter-type')).toHaveValue(String(typeIds.invoice));
        await expect(results(admin)).toHaveCount(2);
        await expect(admin.locator('nav.sidebar').getByRole('link', { name: 'Hledání', exact: true })).toHaveCount(0);
    });

    test('SC-156 nic nenalezeno: vlastní prázdný stav a Zrušit všechny filtry vrátí celý seznam bez textu', async () => {
        const literal = `/documents?document_type_id=${typeIds.invoice}&q=${subject}&literal=1&sort=-created_at`;
        await admin.goto(literal);
        await settled(admin);
        await admin.locator('#topsearch-q').fill('   ');
        await admin.locator('#topsearch-q').press('Enter');
        await settled(admin);
        await admin.locator('#topsearch-q').fill(subject);
        await admin.locator('#topsearch-q').press('Enter');
        await settled(admin);
        expect(admin.url(), 'a blank search keeps no hidden Hledat doslovně or order').not.toMatch(/[?&](literal|sort)=/);

        await admin.goto(literal);
        await settled(admin);
        await admin.locator('#topsearch-clear').click();
        await settled(admin);
        await expect(admin.locator('#topsearch-q')).toHaveValue('');
        await expect(admin.locator('#filter-type')).toHaveValue(String(typeIds.invoice));
        await expect(admin.locator('#documents-sort')).toBeHidden();
        expect(admin.url()).toContain(`document_type_id=${typeIds.invoice}`);
        expect(admin.url()).not.toMatch(/[?&](q|literal|sort)=/);

        await admin.goto(`/documents?document_type_id=${typeIds.invoice}&q=${words.missing}`);
        await settled(admin);
        await expect(admin.locator('#documents-empty-search')).toContainText('Hledanému textu neodpovídá žádný doklad');
        await expect(admin.locator('#documents-empty-filtered')).toBeHidden();
        await admin.locator('#documents-empty-search-reset').click();
        await settled(admin);
        await expect(admin).toHaveURL(/\/documents$/);
        await expect(admin.locator('#topsearch-q')).toHaveValue('');
        await expect(admin.locator('#documents-empty-search')).toBeHidden();
    });

    test('SC-157 karty: i v kartách je „Nalezeno v“ s úryvkem', async () => {
        await admin.goto('/documents?q=' + encodeURIComponent(subject));
        await settled(admin);
        await admin.locator('#documents-view-cards').click();
        try {
            const card = admin.locator(`#documents-cards article.doc-card[data-document="${ids.order}"]`);
            await expect(card.locator('.search-found')).toContainText('Nalezeno v');
            await expect(card.locator('.search-found mark').filter({ visible: true }).first()).toBeVisible();
        } finally {
            await admin.locator('#documents-view-table').click();
        }
    });

    test('SC-158 anglicky: počet, štítek typu a prázdný stav hledání', async ({ browser }) => {
        const user: ScenarioUser = { name: uid('Hledání EN'), email: scenarioEmail('hledanien') };
        ensureUser(user, 'admin');
        const english = await pageAs(browser, baseURL, user);
        await useLocale(english, 'en');
        try {
            await english.goto('/documents?q=' + encodeURIComponent(`${words.contract} ${subject}`));
            await settled(english);
            await expect(english.locator('html')).toHaveAttribute('lang', 'en');
            await expect(english.locator('.search-type-chip')).toHaveText(`Type: ${types.contract}`);
            await expect(english.locator('#documents-search-total')).toHaveText('Documents found: 1');
            await english.goto(`/documents?q=${words.missing}`);
            await settled(english);
            await expect(english.locator('#documents-empty-search')).toContainText('No document matches the search text');
        } finally {
            await restoreLocales();
            await english.context().close();
        }
    });
});
