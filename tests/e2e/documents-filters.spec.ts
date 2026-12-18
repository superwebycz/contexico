import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { code, uid } from './support/ui';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';

// Milník 23: filtry seznamu Dokumenty na contexico_test (panel Další filtry, štítky, stav v adrese, tlačítko Zpět
// v detailu, obchodní partner v panelu). Každý test si zakládá vlastní typ, takže filtr typu odděluje jeho doklady
// od ostatních souborů; Naši firmu nastavuje jen test partnera a ve finally ji vrátí na prázdnou (výchozí stav seedu).

type Answer<T> = { ok: boolean; status: number; data: T };

const OUR_COMPANY = [{ ico: '87654321', dic: null }];

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

/** A letters-only marker: digits could read as a company ID or a date. */
function marker(prefix: string): string {
    return prefix + Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
}

type Invoice = { name: string; metadata: Record<string, unknown> };

/** The type of the test (due_date, amount_due, supplier, vs, payment) and its documents, created by the administrator. */
async function invoiceType(admin: Page, typeName: string, documents: Invoice[], counterparties = false): Promise<{ typeId: number; ids: Record<string, number> }> {
    await admin.goto('/dashboard');
    const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', {
        name: typeName, code: code('faktura_filtru'), counterparties,
        fields: [
            { name: 'Datum splatnosti', key: 'due_date', data_type: 'date', required: false },
            { name: 'Celkem k úhradě', key: 'amount_due', data_type: 'amount', required: false },
            { name: 'Dodavatel', key: 'supplier', data_type: 'text', required: false },
            { name: 'Variabilní symbol', key: 'vs', data_type: 'text', required: false },
            { name: 'Úhrada', key: 'payment', data_type: 'select', required: false, options: ['zaplaceno', 'nezaplaceno'] },
            { name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false },
        ],
    });
    expect(type.status).toBe(201);
    const finance = (await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
    const ids: Record<string, number> = {};
    for (const document of documents) {
        const created = await api<{ data: { id: number } }>(admin, 'POST', '/documents', { document_type_id: type.data.data.id, department_id: finance?.id, name: document.name, metadata: document.metadata });
        expect(created.status, document.name).toBe(201);
        ids[document.name] = created.data.data.id;
    }
    return { typeId: type.data.data.id, ids };
}

async function names(page: Page): Promise<string[]> {
    await expect(page.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
    return (await page.locator('tbody tr td.doc-name a').allInnerTexts()).map((text) => text.trim()).sort();
}

async function noHorizontalScroll(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
}

test.describe('Filtry seznamu Dokumenty (milník 23)', () => {
    test('FILT-01 panel a štítky z klávesnice, měna podle U5, adresa po obnovení, Zpět prohlížeče i tlačítko Zpět v detailu, Zrušit filtry', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('filt');
        const typeName = uid('Faktura filtrů');
        const docs = { a: `A ${m}`, b: `B ${m}`, c: `C ${m}`, d: `D ${m}` };
        const { typeId, ids } = await invoiceType(asAdmin, typeName, [
            { name: docs.a, metadata: { due_date: '2026-10-01', amount_due: { value: 1000, currency: 'CZK' }, supplier: 'Netkraj Studio', vs: 'VS-1', payment: 'zaplaceno' } },
            { name: docs.b, metadata: { due_date: '2026-10-31', amount_due: { value: 5000, currency: 'CZK' }, supplier: 'Datavir', payment: 'nezaplaceno' } },
            { name: docs.c, metadata: { due_date: '2026-11-02', amount_due: { value: 2000, currency: 'EUR' } } },
            { name: docs.d, metadata: { amount_due: { value: 3000, currency: 'CZK' } } },
        ]);

        await asAdmin.goto('/documents');
        await asAdmin.locator('#filter-type').selectOption({ label: typeName });
        const more = asAdmin.locator('#documents-more-filters');
        await expect(more).toHaveAttribute('aria-expanded', 'false');
        await more.focus();
        await asAdmin.keyboard.press('Enter');
        await expect(asAdmin.locator('#documents-filters-panel')).toBeVisible();
        await expect(more).toHaveAttribute('aria-expanded', 'true');
        await expect(asAdmin.locator('#filter-created')).toBeFocused();
        await expect(asAdmin.locator('[data-field="amount_due"]')).toBeVisible();
        await expect(asAdmin.locator('#active-filters'), 'opening the panel creates no filter').toBeHidden();

        const currency = asAdmin.locator('#filter-field-amount_due-currency');
        const min = asAdmin.locator('#filter-field-amount_due-min');
        const max = asAdmin.locator('#filter-field-amount_due-max');
        await expect(currency).toHaveValue('');
        await min.fill('1 000');
        await expect(currency, 'min preselects the first currency (U5)').toHaveValue('CZK');
        await min.fill('');
        await expect(currency, 'clearing min and max empties a currency nobody chose').toHaveValue('');

        await asAdmin.locator('#filter-field-due_date').selectOption('custom');
        await asAdmin.locator('#filter-field-due_date-from').fill('2026-10-01');
        await asAdmin.locator('#filter-field-due_date-to').fill('2026-10-31');
        await min.fill('1 000');
        await max.fill('5 000');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.a, docs.b]);
        const chips = asAdmin.locator('#active-filters');
        await expect(chips.locator('[data-filter="field:due_date"]')).toContainText(/Datum splatnosti: 1\.\s*10\.\s*2026 – 31\.\s*10\.\s*2026/);
        await expect(chips.locator('[data-filter="field:amount_due"]')).toContainText(/Celkem k úhradě: 1\s000 – 5\s000 Kč/);
        await expect(chips.locator('[data-filter="field:amount_due"] button')).toHaveAttribute('aria-label', /^Odebrat filtr: Celkem k úhradě/);
        await expect(asAdmin).toHaveURL(/fields\[due_date\]\[from\]=2026-10-01&fields\[due_date\]\[to\]=2026-10-31&fields\[amount_due\]\[currency\]=CZK&fields\[amount_due\]\[min\]=1000&fields\[amount_due\]\[max\]=5000$/);
        await expect(more.locator('.filters-count')).toHaveText('2');

        await asAdmin.reload();
        await expect.poll(() => names(asAdmin), 'a reload keeps the filters').toEqual([docs.a, docs.b]);
        await expect(asAdmin.locator('#documents-filters-panel'), 'the panel is open when the address carries its filter').toBeVisible();
        await expect(asAdmin.locator('#filter-field-amount_due-min')).toHaveValue('1000');
        const filtered = asAdmin.url();

        await asAdmin.getByRole('link', { name: docs.a, exact: true }).click();
        await asAdmin.waitForURL(new RegExp(`/documents/${ids[docs.a]}$`));
        await asAdmin.goBack();
        await expect.poll(() => names(asAdmin), 'the Back button of the browser keeps the filters').toEqual([docs.a, docs.b]);

        await asAdmin.getByRole('link', { name: docs.b, exact: true }).click();
        await asAdmin.waitForURL(new RegExp(`/documents/${ids[docs.b]}$`));
        await expect(asAdmin.locator('#document-back')).toHaveAttribute('href', filtered);
        await asAdmin.locator('#document-back').click();
        await asAdmin.waitForURL(filtered);
        await expect.poll(() => names(asAdmin), 'the Back button of the detail returns to the last filters (U15)').toEqual([docs.a, docs.b]);

        await chips.locator('[data-filter="field:amount_due"] button').click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.a, docs.b]);
        await expect(asAdmin).not.toHaveURL(/amount_due/);
        await expect(chips.locator('[data-filter="field:amount_due"]')).toHaveCount(0);

        await asAdmin.getByRole('button', { name: 'Zrušit filtry' }).click();
        await expect(asAdmin).toHaveURL(/\/documents$/);
        await expect(asAdmin.locator('#active-filters')).toBeHidden();
        await asAdmin.goto(`/documents/${ids[docs.c]}`);
        await expect(asAdmin.locator('#document-back'), 'after Zrušit filtry the Back button leads to the plain list').toHaveAttribute('href', /\/documents$/);

        await asAdmin.goto('/documents?document_type_id=' + typeId);
        await asAdmin.locator('#documents-more-filters').click();
        await asAdmin.locator('#filter-field-amount_due-currency').selectOption('EUR');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.c]);
        await expect(chips.locator('[data-filter="field:amount_due"]')).toContainText('Celkem k úhradě: v EUR');
    });

    test('FILT-02 text, výběr a založeno; neplatný filtr z adresy dá hlášku a štítek; neznámý klíč i ?related_to zůstanou; prázdný výsledek; 1024 px bez posuvu', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('filu');
        const typeName = uid('Faktura textů');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId, ids } = await invoiceType(asAdmin, typeName, [
            { name: docs.a, metadata: { supplier: 'Netkraj Studio s.r.o.', vs: 'VS-1', payment: 'zaplaceno' } },
            { name: docs.b, metadata: { supplier: 'Krajská správa', vs: 'VS-11', payment: 'nezaplaceno' } },
        ]);
        const list = '/documents?document_type_id=' + typeId;

        await asAdmin.goto(list + '&' + new URLSearchParams({ 'fields[supplier][contains]': 'Netkraje' }).toString());
        await expect.poll(() => names(asAdmin), 'contains words with the stem').toEqual([docs.a]);
        await expect(asAdmin.locator('[data-filter="field:supplier"]')).toContainText('Dodavatel obsahuje: Netkraje');
        await expect(asAdmin.locator('#filter-field-supplier')).toHaveValue('Netkraje');

        await asAdmin.locator('#filter-field-supplier-op').selectOption('equals');
        await asAdmin.locator('#filter-field-supplier').fill('');
        await asAdmin.locator('#filter-field-vs-op').selectOption('equals');
        await asAdmin.locator('#filter-field-vs').fill('vs-1');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect.poll(() => names(asAdmin), 'is exactly: VS-1, not VS-11').toEqual([docs.a]);
        await expect(asAdmin.locator('[data-filter="field:vs"]')).toContainText('Variabilní symbol je přesně: vs-1');

        await asAdmin.locator('#filter-field-vs').fill('');
        await asAdmin.locator('#filter-field-payment').selectOption('nezaplaceno');
        await asAdmin.locator('#filter-created').selectOption('this_month');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.b]);
        await expect(asAdmin.locator('[data-filter="field:payment"]')).toContainText('Úhrada: nezaplaceno');
        await expect(asAdmin.locator('[data-filter="created"]')).toContainText('Založeno: Tento měsíc');
        await expect(asAdmin).toHaveURL(/created_period=this_month/);
        expect(asAdmin.url()).not.toContain('tz=');

        await asAdmin.locator('#filter-created').selectOption('last_month');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asAdmin.locator('#documents-empty-filtered')).toBeVisible();
        await expect(asAdmin.locator('#documents-empty-filtered')).toContainText('Filtrům neodpovídá žádný doklad.');
        await expect(asAdmin.locator('#documents-empty')).toBeHidden();
        await asAdmin.locator('#documents-empty-reset').click();
        await expect(asAdmin).toHaveURL(/\/documents$/);

        await asAdmin.goto(list + '&type_words=1&utm_source=mail&' + new URLSearchParams({ 'fields[vs][equals]': 'VS-1' }).toString());
        await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
        expect(asAdmin.url(), 'keys the page does not know survive').toContain('type_words=1');
        expect(asAdmin.url()).toContain('utm_source=mail');

        await asAdmin.goto(list + '&' + new URLSearchParams({ 'fields[nope][equals]': 'x' }).toString());
        await expect(asAdmin.locator('.error').first()).toHaveText(`Typ „${typeName}“ nemá pole „nope“.`);
        await expect(asAdmin.locator('[data-filter="field:nope"]')).toBeVisible();
        await expect(asAdmin.locator('[data-filter="field:nope"] .field-error')).toHaveText(`Typ „${typeName}“ nemá pole „nope“.`);
        await asAdmin.locator('[data-filter="field:nope"] button').click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.a, docs.b]);

        await asAdmin.goto(`/documents?related_to=${ids[docs.a]}`);
        await expect(asAdmin.locator('#related-to')).toBeVisible();
        await expect(asAdmin.locator('p', { hasText: 'Načítám' }).first()).toBeHidden();
        expect(new URL(asAdmin.url()).search, '?related_to=N stays byte for byte').toBe(`?related_to=${ids[docs.a]}`);

        await asAdmin.setViewportSize({ width: 1024, height: 900 });
        await asAdmin.goto(list + '&' + new URLSearchParams({ 'fields[payment][value]': 'zaplaceno', 'created_period': 'this_year' }).toString());
        await expect(asAdmin.locator('#documents-filters-panel')).toBeVisible();
        await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
        await noHorizontalScroll(asAdmin);
        await asAdmin.locator('#documents-view-cards').click();
        await expect(asAdmin.locator('#documents-cards')).toBeVisible();
        await noHorizontalScroll(asAdmin);
        await asAdmin.locator('#documents-view-table').click();
    });

    test('FILT-03 obchodní partner v panelu: našeptávač z klávesnice, Bez obchodního partnera první, ?counterparty_id=N beze změny', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('filp');
        const typeName = uid('Faktura partnerů');
        await asAdmin.goto('/dashboard');
        expect((await api(asAdmin, 'PUT', '/admin/settings', { our_company: OUR_COMPANY })).ok).toBe(true);
        try {
            const docs = { a: `A ${m}`, b: `B ${m}` };
            const { typeId } = await invoiceType(asAdmin, typeName, [
                { name: docs.a, metadata: { supplier_ico: '31415926' } },
                { name: docs.b, metadata: { supplier: 'Bez IČO' } },
            ], true);
            const party = await api<{ data: { id: number }[] }>(asAdmin, 'GET', '/counterparties?q=31415926');
            expect(party.data.data).toHaveLength(1);
            const partyId = party.data.data[0].id;
            expect((await api(asAdmin, 'PUT', `/counterparties/${partyId}`, { name: `Partner ${m} s.r.o.` })).status).toBe(200);

            await asAdmin.goto('/documents?document_type_id=' + typeId);
            await asAdmin.locator('#documents-more-filters').click();
            const input = asAdmin.locator('#filter-counterparty');
            await input.focus();
            await expect(asAdmin.locator('#filter-counterparty-option-0')).toHaveText('Bez obchodního partnera');
            await input.fill(`Partner ${m}`);
            await expect(asAdmin.locator('#filter-counterparty-option-1')).toContainText(`Partner ${m} s.r.o.`);
            await input.press('ArrowDown');
            await input.press('ArrowDown');
            await expect(input).toHaveAttribute('aria-activedescendant', 'filter-counterparty-option-1');
            await input.press('Enter');
            await expect(asAdmin.locator('#filter-counterparty-chosen')).toContainText(`Partner ${m} s.r.o.`);
            await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
            await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
            await expect(asAdmin.locator('#counterparty-filter')).toContainText(`Obchodní partner: Partner ${m} s.r.o.`);

            await asAdmin.locator('#filter-counterparty').focus();
            await asAdmin.locator('#filter-counterparty').press('ArrowDown');
            await asAdmin.locator('#filter-counterparty').press('Enter');
            await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
            await expect.poll(() => names(asAdmin)).toEqual([docs.b]);
            await expect(asAdmin.locator('#counterparty-filter')).toContainText('Bez obchodního partnera');
            await expect(asAdmin).toHaveURL(/counterparty_id=none/);

            await asAdmin.goto(`/documents?counterparty_id=${partyId}`);
            await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
            expect(new URL(asAdmin.url()).search, '?counterparty_id=N stays byte for byte').toBe(`?counterparty_id=${partyId}`);
        } finally {
            await asAdmin.goto('/dashboard');
            await api(asAdmin, 'PUT', '/admin/settings', { our_company: [] });
        }
    });

    test('FILT-05 asistent filtrů: tlačítko jen se zapnutým asistentem, návrh nic nenačte do Použít filtry, Zahodit vrátí stav, partneři, nepoužitá část, chyby a 429', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('fila');
        const typeName = uid('Faktura asistenta');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId } = await invoiceType(asAdmin, typeName, [
            { name: docs.a, metadata: { payment: 'zaplaceno' } },
            { name: docs.b, metadata: { payment: 'nezaplaceno' } },
        ]);
        await asAdmin.goto('/documents');
        await expect(asAdmin.locator('#documents-more-filters')).toBeVisible();
        await expect(asAdmin.locator('#documents-assistant'), 'off by default: no button').toBeHidden();

        await asAdmin.route('**/api/me', async (route) => {
            const response = await route.fetch();
            const json = await response.json();
            json.meta = { ...json.meta, filter_assistant: true, counterparties_available: true };
            await route.fulfill({ response, json });
        });
        let status = 200;
        let reply: unknown = {};
        const asked: string[] = [];
        await asAdmin.route('**/api/documents/filter-assistant', async (route) => {
            asked.push(route.request().postData() ?? '');
            await route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(reply) });
        });
        const lists: string[] = [];
        asAdmin.on('request', (request) => { if (/\/api\/documents\?/.test(request.url())) lists.push(request.url()); });
        const module = { slug: 'ai-suggest', name: 'AI návrhy' };

        await asAdmin.goto('/documents');
        await asAdmin.locator('#documents-assistant').click();
        await expect(asAdmin.locator('#assistant-question')).toBeFocused();
        await expect(asAdmin.locator('#assistant-privacy')).toHaveText('Otázku a seznam typů, polí (i voleb výběrových polí), oddělení a stavů dostane AI modul. Registr obchodních partnerů se modelu neposílá; jméno, které napíšete do otázky, ano. Obsah dokladů se neposílá. Podle nastavení modulu může model běžet mimo vaši síť.');
        await expect(asAdmin.locator('#assistant-question')).toHaveAttribute('maxlength', '300');
        await expect.poll(() => names(asAdmin)).not.toHaveLength(0);
        const url = asAdmin.url();
        const before = lists.length;

        reply = { data: { params: { document_type_id: String(typeId), created_period: 'this_year', fields: { payment: { value: 'zaplaceno' } } }, partner: null, dropped: 1, module } };
        await asAdmin.locator('#assistant-question').fill(`zaplacené faktury ${m} za letošek`);
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-proposal-label')).toHaveText('Návrh asistenta');
        await expect(asAdmin.locator('#assistant-dropped')).toHaveText('Část otázky jsem nepoužil (1).');
        await expect(asAdmin.locator('#filter-type')).toHaveValue(String(typeId));
        await expect(asAdmin.locator('#filter-created')).toHaveValue('this_year');
        await expect(asAdmin.locator('#filter-field-payment')).toHaveValue('zaplaceno');
        await expect(asAdmin.locator('[data-filter="field:payment"]')).toContainText('Úhrada: zaplaceno');
        await expect(asAdmin.locator('[data-filter="created"]')).toContainText('Založeno: Letos');
        expect(JSON.parse(asked[0])).toMatchObject({ question: `zaplacené faktury ${m} za letošek` });
        expect(asAdmin.url(), 'the address does not change before Použít filtry').toBe(url);
        expect(lists.length, 'the list is not loaded before Použít filtry').toBe(before);
        expect(asAdmin.url()).not.toContain('zaplacen');

        await asAdmin.locator('#assistant-discard').click();
        await expect(asAdmin.locator('#assistant-proposal')).toBeHidden();
        await expect(asAdmin.locator('#filter-type'), 'Zahodit returns the previous filters').toHaveValue('');
        await expect(asAdmin.locator('#active-filters')).toBeHidden();

        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-proposal')).toBeVisible();
        await asAdmin.locator('#assistant-apply').click();
        await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
        await expect(asAdmin).toHaveURL(/fields\[payment\]\[value\]=zaplaceno/);
        await expect(asAdmin.locator('#assistant-proposal-label')).toBeHidden();
        expect(asAdmin.url(), 'the question never goes to the address').not.toContain('faktury');

        reply = { data: { params: {}, partner: { query: 'Alfa', state: 'several', more: true, candidates: [{ id: 990001, name: 'Alfa Stavby 1 s.r.o.', identifier: { kind: 'company', value: '52714061' } }, { id: 990002, name: 'Alfa Stavby 2 s.r.o.', identifier: null }] }, dropped: 0, module } };
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-note')).toHaveText('Upřesněte jméno, partnerů je víc.');
        await expect(asAdmin.locator('#filter-counterparty-option-1')).toContainText('Alfa Stavby 1 s.r.o.');
        await expect(asAdmin.locator('#filter-counterparty-option-2')).toContainText('Alfa Stavby 2 s.r.o.');
        await asAdmin.locator('#assistant-discard').click();

        reply = { data: { params: {}, partner: { query: 'Xyzfirma', state: 'none', more: false, candidates: [] }, dropped: 0, module } };
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-note')).toHaveText('Obchodního partnera „Xyzfirma“ jsem nenašel.');
        await expect(asAdmin.locator('#assistant-proposal')).toBeHidden();

        reply = { data: { params: {}, partner: null, dropped: 0, module } };
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-empty')).toHaveText('Z otázky se nepodařilo poznat žádný filtr.');

        status = 422;
        reply = { error: { code: 'request_too_large', message: 'Katalog je pro asistenta příliš velký. Vyberte nejdřív typ.' } };
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-error'), 'the text of the core by the code (the 502 rows take the same path; the e2e guard fails every 5xx)').toHaveText('Katalog je pro asistenta příliš velký. Vyberte nejdřív typ.');
        status = 429;
        reply = { message: 'Too Many Attempts.' };
        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-error')).toHaveText('Příliš mnoho dotazů na asistenta. Zkuste to za minutu, nebo nastavte filtry ručně.');
        await expect.poll(() => names(asAdmin), 'an error leaves the list as it was').toEqual([docs.a]);

        await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        await asAdmin.goto('/documents');
        await expect(asAdmin.locator('html')).toHaveAttribute('lang', 'en');
        await asAdmin.locator('#documents-assistant').click();
        await expect(asAdmin.locator('#assistant-privacy'), 'the privacy sentence of C3 in English').toHaveText('The AI module receives your question and the list of types, fields (including the options of choice fields), departments and statuses. The register of business partners is not sent to the model; a name you type into the question is. The content of documents is not sent. Depending on the module settings, the model may run outside your network.');
    });

    test('FILT-04 tlačítko Zpět: v nové kartě a u jiného uživatele vede na nefiltrovaný seznam', async ({ asAdmin, asAlice }) => {
        const m = marker('filz');
        const typeName = uid('Faktura zpět');
        const { typeId, ids } = await invoiceType(asAdmin, typeName, [{ name: `A ${m}`, metadata: { vs: 'VS-1' } }]);
        await asAdmin.goto('/documents?document_type_id=' + typeId);
        await expect.poll(() => names(asAdmin)).toEqual([`A ${m}`]);
        await asAdmin.goto(`/documents/${ids[`A ${m}`]}`);
        await expect(asAdmin.locator('#document-back')).toHaveAttribute('href', new RegExp(`/documents\\?document_type_id=${typeId}$`));

        const tab = await asAdmin.context().newPage();
        await tab.goto(`/documents/${ids[`A ${m}`]}`);
        await expect(tab.locator('#document-back'), 'a new tab has no last list').toHaveAttribute('href', /\/documents$/);
        await tab.close();

        await asAlice.goto('/documents');
        await asAlice.evaluate(([key]) => window.sessionStorage.setItem(key, '?status=draft'), [`contexico.documents.last-list.${await asAdmin.evaluate(async () => (await (await fetch('/api/me', { headers: { Accept: 'application/json' } })).json()).data.id)}`]);
        const own = await api<{ data: { id: number }[] }>(asAlice, 'GET', '/documents?per_page=1');
        await asAlice.goto(`/documents/${own.data.data[0].id}`);
        await expect(asAlice.locator('#document-back'), 'the filters of another user in the same tab do not count').toHaveAttribute('href', /\/documents$/);
    });

    test('FILT-06 asistent filtrů: Použít filtry a Zahodit počkají, než se návrh doplní o pole typu; po Zahodit nic z návrhu nezůstane', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const m = marker('filr');
        const typeName = uid('Faktura souběhu');
        const docs = { a: `A ${m}`, b: `B ${m}` };
        const { typeId } = await invoiceType(asAdmin, typeName, [
            { name: docs.a, metadata: { payment: 'zaplaceno' } },
            { name: docs.b, metadata: { payment: 'nezaplaceno' } },
        ]);
        await asAdmin.route('**/api/me', async (route) => {
            const response = await route.fetch();
            const json = await response.json();
            json.meta = { ...json.meta, filter_assistant: true, counterparties_available: true };
            await route.fulfill({ response, json });
        });
        const reply = { data: { params: { document_type_id: String(typeId), fields: { payment: { value: 'zaplaceno' } } }, partner: null, dropped: 0, module: { slug: 'ai-suggest', name: 'AI návrhy' } } };
        await asAdmin.route('**/api/documents/filter-assistant', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(reply) }));
        await asAdmin.route('**/api/document-types/*', async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 1500));
            await route.continue();
        });
        const listRequest = () => asAdmin.waitForRequest((request) => /\/api\/documents\?/.test(request.url()));
        await asAdmin.goto('/documents');
        await asAdmin.locator('#documents-assistant').click();
        await expect.poll(() => names(asAdmin)).not.toHaveLength(0);
        await asAdmin.locator('#assistant-question').fill(`zaplacené faktury ${m}`);

        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-proposal')).toBeVisible();
        await expect(asAdmin.locator('#assistant-discard'), 'not until the fields of the type are in').toBeDisabled();
        await expect(asAdmin.locator('#assistant-apply')).toBeDisabled();
        await asAdmin.locator('#assistant-discard').click();
        await expect(asAdmin.locator('#assistant-proposal')).toBeHidden();
        await expect(asAdmin.locator('#filter-type')).toHaveValue('');
        await expect(asAdmin.locator('#assistant-working'), 'the proposal has finished').toBeHidden();
        const [plain] = await Promise.all([listRequest(), asAdmin.getByRole('button', { name: 'Filtrovat' }).click()]);
        expect(decodeURIComponent(plain.url()), 'nothing of the discarded proposal stays in the form').not.toContain('payment');
        await expect(asAdmin.locator('[data-filter^="field:"]')).toHaveCount(0);

        await asAdmin.locator('#assistant-suggest').click();
        await expect(asAdmin.locator('#assistant-proposal')).toBeVisible();
        await expect(asAdmin.locator('#assistant-apply'), 'not until the fields of the type are in').toBeDisabled();
        const [applied] = await Promise.all([listRequest(), asAdmin.locator('#assistant-apply').click()]);
        expect(decodeURIComponent(applied.url())).toContain('fields[payment][value]=zaplaceno');
        await expect.poll(() => names(asAdmin)).toEqual([docs.a]);
        await expect(asAdmin).toHaveURL(/fields\[payment\]\[value\]=zaplaceno/);
    });
});
