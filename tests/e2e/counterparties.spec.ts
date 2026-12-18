import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { USERS } from './support/env';
import { code, confirmDialog, uid } from './support/ui';

// Milník 22: protistrany na contexico_test. Naši firmu nastavují jen testy, které ji potřebují, a ve finally ji vrátí na
// prázdnou (výchozí stav seedu, se kterým počítají další soubory). Typy s přepínačem Protistrany zakládají testy vlastní.

type Answer<T> = { ok: boolean; status: number; data: T };
type Party = { id: number; name: string | null; identifiers: { kind: string; value: string }[]; documents_count: number };
type DocumentType = { id: number; name: string; counterparties: boolean };

const OUR_COMPANY = [{ ico: '87654321', dic: null }];

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

async function setOurCompany(admin: Page, rows: typeof OUR_COMPANY | []): Promise<void> {
    await admin.goto('/dashboard');
    expect((await api(admin, 'PUT', '/admin/settings', { our_company: rows })).ok).toBe(true);
}

async function typeOf(page: Page, id: number): Promise<DocumentType> {
    const answer = await api<{ data: DocumentType }>(page, 'GET', `/document-types/${id}`);
    expect(answer.status).toBe(200);
    return answer.data.data;
}

/** A letters-only marker: a word of digits and letters could read as a company ID, which the register looks up exactly. */
function marker(prefix: string): string {
    return prefix + Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
}

test.describe('Protistrany (milník 22)', () => {
    test('PROT-01 bez Naší firmy: správce v Protistranách vidí výzvu s odkazem do Nastavení, běžný uživatel položku menu nemá a výzvu vidí bez odkazu', async ({ asAdmin, asAlice }) => {
        await asAdmin.goto('/dashboard');
        expect((await api<{ data: { our_company: unknown[] } }>(asAdmin, 'GET', '/admin/settings')).data.data.our_company, 'výchozí stav seedu: Naše firma je prázdná').toEqual([]);
        await expect(asAdmin.locator('#nav-counterparties')).toBeVisible();
        await asAdmin.locator('#nav-counterparties').click();
        await asAdmin.waitForURL(/\/counterparties$/);
        const prompt = asAdmin.locator('#counterparties-our-company');
        await expect(prompt).toBeVisible();
        await expect(prompt.locator('.empty-title')).toHaveText('Obchodní partneři se počítají, až bude v Nastavení vyplněná Naše firma.');
        await expect(asAdmin.locator('#counterparties-our-company-link')).toHaveAttribute('href', /\/settings#setting-our-company$/);
        await expect(asAdmin.locator('#counterparties-q')).toBeHidden();
        await expect(asAdmin.locator('#counterparties-table')).toBeHidden();
        await expect(asAdmin.locator('#counterparties-no-types')).toBeHidden();
        await asAdmin.locator('#counterparties-our-company-link').click();
        await asAdmin.waitForURL(/\/settings#setting-our-company$/);
        await expect(asAdmin.locator('#setting-our-company')).toBeVisible();

        await asAlice.goto('/dashboard');
        await expect(asAlice.locator('#nav-documents')).toBeVisible();
        await expect(asAlice.locator('#nav-counterparties')).toBeHidden();
        expect((await api<{ meta: { counterparties_available: boolean } }>(asAlice, 'GET', '/me')).data.meta.counterparties_available).toBe(false);
        await asAlice.goto('/counterparties');
        await expect(asAlice.locator('#counterparties-our-company')).toBeVisible();
        await expect(asAlice.locator('#counterparties-our-company-link')).toBeHidden();
        await expect(asAlice.locator('#counterparties-q')).toBeHidden();
    });

    test('PROT-02 s Naší firmou, ale bez typu s přepínačem: správce dostane výzvu s odkazem na Typy dokumentů, běžný uživatel položku menu dál nemá', async ({ asAdmin, asAlice }) => {
        await setOurCompany(asAdmin, OUR_COMPANY);
        try {
            const types = (await api<{ data: DocumentType[] }>(asAdmin, 'GET', '/document-types')).data.data;
            expect(types.filter((type) => type.counterparties).map((type) => type.name), 'předpoklad: žádný typ nemá zapnuté Protistrany').toEqual([]);
            await asAdmin.goto('/counterparties');
            const prompt = asAdmin.locator('#counterparties-no-types');
            await expect(prompt).toBeVisible();
            await expect(prompt.locator('.empty-title')).toHaveText('Žádný typ dokumentu nemá zapnuté obchodní partnery.');
            await expect(asAdmin.locator('#counterparties-no-types-link')).toHaveAttribute('href', /\/document-types$/);
            await expect(asAdmin.locator('#counterparties-our-company')).toBeHidden();
            await expect(asAdmin.locator('#counterparties-empty')).toBeHidden();

            await asAlice.goto('/dashboard');
            await expect(asAlice.locator('#nav-documents')).toBeVisible();
            await expect(asAlice.locator('#nav-counterparties')).toBeHidden();
            expect((await api<{ meta: { counterparties_available: boolean } }>(asAlice, 'GET', '/me')).data.meta.counterparties_available).toBe(false);
        } finally {
            await setOurCompany(asAdmin, []);
        }
    });

    test('PROT-03 přepínač Protistrany u typu: nový typ s polem IČO ho má předškrtnutý, bez takového pole ne; vypnutí potvrzuje dialog, Zrušit nic neuloží; Přepočítat existující doklady i bez Propojení', async ({ asAdmin }) => {
        const toggle = asAdmin.locator('#type-counterparties');
        const created: { id: number; name: string }[] = [];
        const save = async (): Promise<void> => {
            await asAdmin.getByRole('button', { name: 'Uložit', exact: true }).click();
            await asAdmin.waitForURL(/\/document-types$/);
        };
        const createdId = async (name: string): Promise<number> => {
            const id = (await api<{ data: DocumentType[] }>(asAdmin, 'GET', '/document-types')).data.data.find((type) => type.name === name)?.id;
            expect(id, `typ ${name} je uložený`).toBeDefined();
            created.push({ id: id!, name });
            return id!;
        };
        // Before the type is loaded the hidden checkbox is unchecked and uncheck() would return at once without a click.
        const openEdit = async (id: number, name: string): Promise<void> => {
            await asAdmin.goto(`/document-types/${id}/edit`);
            await expect(asAdmin.locator('#type-name')).toHaveValue(name);
        };
        const addField = async (name: string, key: string): Promise<void> => {
            await asAdmin.getByRole('button', { name: 'Přidat pole' }).click();
            const field = asAdmin.locator('.field-row').last();
            await field.getByLabel('Název pole').fill(name);
            await field.getByLabel('Klíč pole').fill(key);
        };

        const withIco = uid('Faktura s IČO');
        await asAdmin.goto('/document-types/create');
        await asAdmin.locator('#type-name').fill(withIco);
        await asAdmin.locator('#type-code').fill(code('faktura_ico'));
        await expect(toggle).not.toBeChecked();
        await addField('Číslo faktury', 'invoice_number');
        await expect(toggle).not.toBeChecked();
        await addField('IČO dodavatele', 'supplier_ico');
        await expect(toggle).toBeChecked();
        await save();
        const withIcoId = await createdId(withIco);
        expect((await typeOf(asAdmin, withIcoId)).counterparties).toBe(true);

        const plain = uid('Objednávka bez IČO');
        await asAdmin.goto('/document-types/create');
        await asAdmin.locator('#type-name').fill(plain);
        await asAdmin.locator('#type-code').fill(code('objednavka_bez'));
        await addField('Číslo objednávky', 'order_number');
        await expect(toggle).not.toBeChecked();
        await save();
        const plainId = await createdId(plain);
        expect((await typeOf(asAdmin, plainId)).counterparties).toBe(false);

        await openEdit(withIcoId, withIco);
        await expect(toggle).toBeChecked();
        await toggle.uncheck();
        await asAdmin.getByRole('button', { name: 'Uložit', exact: true }).click();
        const dialog = asAdmin.locator('#confirm-dialog');
        await expect(dialog).toContainText('Vypnout obchodní partnery u tohoto typu?');
        await confirmDialog(asAdmin, false);
        await expect(asAdmin).toHaveURL(new RegExp(`/document-types/${withIcoId}/edit$`));
        expect((await typeOf(asAdmin, withIcoId)).counterparties, 'Zrušit v dialogu nic neuložilo').toBe(true);
        await asAdmin.getByRole('button', { name: 'Uložit', exact: true }).click();
        await confirmDialog(asAdmin);
        await asAdmin.waitForURL(/\/document-types$/);
        expect((await typeOf(asAdmin, withIcoId)).counterparties).toBe(false);

        await openEdit(withIcoId, withIco);
        await expect(toggle).not.toBeChecked();
        await toggle.check();
        await save();
        expect((await typeOf(asAdmin, withIcoId)).counterparties).toBe(true);

        await openEdit(plainId, plain);
        await expect(toggle).not.toBeChecked();
        await toggle.check();
        await save();
        expect((await typeOf(asAdmin, plainId)).counterparties, 'správce zapne Protistrany i typu bez pole IČO').toBe(true);
        await openEdit(plainId, plain);
        await expect(toggle).toBeChecked();
        await expect(asAdmin.locator('#type-linking')).toBeVisible();
        await expect(asAdmin.locator('#linking-recompute')).toBeVisible();
        await expect(asAdmin.locator('#linking-recompute')).toHaveText(/Přepočítat existující doklady/);

        await asAdmin.goto('/audit');
        await asAdmin.locator('#audit-event').fill('document_type.updated');
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asAdmin.locator('#audit-table tbody tr[data-event="document_type.updated"]').first()).toBeVisible();

        // Typy zůstanou s vypnutým přepínačem, aby další soubory e2e nedostaly typ s Protistranami navíc.
        for (const { id, name } of created) {
            await openEdit(id, name);
            await expect(toggle).toBeChecked();
            await toggle.uncheck();
            await asAdmin.getByRole('button', { name: 'Uložit', exact: true }).click();
            await confirmDialog(asAdmin);
            await asAdmin.waitForURL(/\/document-types$/);
            expect((await typeOf(asAdmin, id)).counterparties).toBe(false);
        }
    });

    test('PROT-04 našeptávač protistrany z klávesnice: od 3 znaků, šipky, Enter vybere, Escape zavře seznam, smaže dotaz a zavře editor; Uložit = vybráno ručně, Vrátit automatiku vrátí stav', async ({ asAdmin, asFrank }) => {
        test.setTimeout(90_000);
        const word = marker('kx');
        const values = { alfa: '31415926', beta: '27182818' };
        await setOurCompany(asAdmin, OUR_COMPANY);
        const typeName = uid('Faktura našeptávače');
        let typeId = 0;
        try {
            const type = await api<{ data: { id: number } }>(asAdmin, 'POST', '/document-types', {
                name: typeName, code: code('faktura_naseptavac'), counterparties: true,
                fields: [{ name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false }, { name: 'Dodavatel', key: 'supplier', data_type: 'text', required: false }],
            });
            expect(type.status).toBe(201);
            typeId = type.data.data.id;

            await asFrank.goto('/dashboard');
            await expect(asFrank.locator('#nav-counterparties'), 'běžný uživatel má položku, když jsou protistrany k dispozici').toBeVisible();
            const finance = (await api<{ data: { id: number; name: string }[] }>(asFrank, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
            const create = async (name: string, metadata: Record<string, string>): Promise<number> => {
                const created = await api<{ data: { id: number } }>(asFrank, 'POST', '/documents', { document_type_id: typeId, department_id: finance?.id, name, metadata });
                expect(created.status).toBe(201);
                return created.data.data.id;
            };
            await create(uid('Faktura Alfa'), { supplier_ico: values.alfa });
            await create(uid('Faktura Beta'), { supplier_ico: values.beta });
            const without = await create(uid('Faktura bez IČO'), { supplier: 'Neznámý dodavatel' });

            const ids: Record<string, number> = {};
            for (const [key, value] of Object.entries(values)) {
                const found = await api<{ data: Party[] }>(asFrank, 'GET', `/counterparties?q=${value}`);
                expect(found.data.data.map((party) => party.identifiers)).toEqual([[{ kind: 'company', value }]]);
                ids[key] = found.data.data[0].id;
                expect((await api(asFrank, 'PUT', `/counterparties/${ids[key]}`, { name: `${key === 'alfa' ? 'Alfa' : 'Beta'} ${word} s.r.o.` })).status).toBe(200);
            }

            await asFrank.goto(`/documents/${without}`);
            const panel = asFrank.locator('#document-counterparty');
            await expect(panel.locator('#document-counterparty-none')).toHaveText('Doklad obchodního partnera neuvádí.');
            const change = panel.locator('#document-counterparty-change');
            await expect(change, 'the text is in the page before the panel has loaded; only a visible button takes the focus').toBeVisible();
            await change.focus();
            await asFrank.keyboard.press('Enter');
            const input = asFrank.locator('#document-counterparty-query');
            await expect(input).toBeFocused();
            await expect(input).toHaveAttribute('role', 'combobox');
            await expect(input).toHaveAttribute('aria-expanded', 'false');

            const asked: string[] = [];
            asFrank.on('request', (request) => {
                const url = new URL(request.url());
                if (url.pathname === '/api/counterparties') asked.push(url.searchParams.get('q') ?? '');
            });
            await asFrank.keyboard.type(word.slice(0, 2));
            await asFrank.waitForTimeout(800);
            expect(asked, 'pod 3 znaky se našeptávač neptá').toEqual([]);
            const listbox = asFrank.locator('#document-counterparty-options');
            await expect(listbox).toBeHidden();

            await asFrank.keyboard.type(word.slice(2));
            const options = listbox.locator('[role="option"]');
            await expect(options).toHaveCount(2);
            await expect(input).toHaveAttribute('aria-expanded', 'true');
            await expect(options).toContainText([`Alfa ${word} s.r.o.`, `Beta ${word} s.r.o.`]);
            await expect(options.nth(0)).toContainText(`IČO ${values.alfa}`);
            expect(asked).toEqual([word]);
            await asFrank.keyboard.press('ArrowDown');
            await expect(input).toHaveAttribute('aria-activedescendant', 'document-counterparty-option-0');
            await expect(options.nth(0)).toHaveAttribute('aria-selected', 'true');
            await asFrank.keyboard.press('ArrowDown');
            await expect(input).toHaveAttribute('aria-activedescendant', 'document-counterparty-option-1');
            await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true');
            await expect(options.nth(0)).toHaveAttribute('aria-selected', 'false');
            await asFrank.keyboard.press('ArrowDown');
            await expect(options.nth(0), 'šipka dolů z posledního jde na první').toHaveAttribute('aria-selected', 'true');
            await asFrank.keyboard.press('ArrowUp');
            await expect(options.nth(1), 'šipka nahoru z prvního jde na poslední').toHaveAttribute('aria-selected', 'true');
            await asFrank.keyboard.press('ArrowUp');
            await expect(options.nth(0)).toHaveAttribute('aria-selected', 'true');
            await asFrank.keyboard.press('Enter');
            const chosen = asFrank.locator('#document-counterparty-chosen li');
            await expect(chosen).toHaveCount(1);
            await expect(asFrank.locator(`#document-counterparty-chosen [data-chosen="${ids.alfa}"]`)).toBeVisible();
            await expect(input).toBeFocused();
            await expect(input).toHaveValue('');
            await expect(listbox).toBeHidden();

            await asFrank.keyboard.type(word);
            await expect(options, 'vybraná protistrana se znovu nenabízí').toHaveCount(1);
            await expect(options.nth(0)).toContainText(`Beta ${word} s.r.o.`);
            await asFrank.keyboard.press('Escape');
            await expect(listbox).toBeHidden();
            await expect(input).toHaveAttribute('aria-expanded', 'false');
            await expect(input).toHaveValue(word);
            await expect(panel.locator('#document-counterparty-editor')).toBeVisible();
            await asFrank.keyboard.press('Escape');
            await expect(input).toHaveValue('');
            await expect(panel.locator('#document-counterparty-editor')).toBeVisible();
            await asFrank.keyboard.type(word);
            await expect(options).toHaveCount(1);
            await asFrank.keyboard.press('ArrowDown');
            await asFrank.keyboard.press('Enter');
            await expect(chosen).toHaveCount(2);
            await asFrank.keyboard.press('Tab');
            const saveButton = panel.locator('#document-counterparty-save');
            await expect(saveButton).toBeFocused();
            const saved = asFrank.waitForResponse((response) => response.url().endsWith(`/api/documents/${without}/counterparty`) && response.request().method() === 'PUT');
            await asFrank.keyboard.press('Enter');
            expect((await saved).status()).toBe(200);

            await expect(panel.locator('#document-counterparty-editor')).toBeHidden();
            await expect(panel.locator('#document-counterparty-source')).toHaveText(new RegExp(`^vybráno ručně · ${USERS.frank.name} · `));
            await expect(panel.locator('.counterparty-party')).toHaveCount(2);
            await expect(panel.locator(`[data-counterparty="${ids.alfa}"] a`)).toHaveAttribute('href', new RegExp(`/counterparties/${ids.alfa}$`));
            await expect(panel.locator(`[data-counterparty="${ids.beta}"] a`)).toHaveText(`Beta ${word} s.r.o.`);
            await expect(panel).toBeFocused();
            const manual = await api<{ data: { state: string; counterparties: { id: number }[]; set_by: { name: string } } }>(asFrank, 'GET', `/documents/${without}/counterparty`);
            expect(manual.data.data.state).toBe('manual');
            expect(manual.data.data.counterparties.map((party) => party.id).sort()).toEqual([ids.alfa, ids.beta].sort());
            await expect(asFrank.locator('#history-panel li[data-event="document.counterparty_set"]')).toHaveCount(1);

            await change.focus();
            await asFrank.keyboard.press('Enter');
            await expect(input).toBeFocused();
            await expect(asFrank.locator('#document-counterparty-chosen li'), 'editor začne z uložených protistran').toHaveCount(2);
            await asFrank.keyboard.press('Escape');
            await expect(panel.locator('#document-counterparty-editor')).toBeHidden();
            await expect(change).toBeFocused();
            await expect(panel.locator('#document-counterparty-source')).toHaveText(/^vybráno ručně · /);

            const restore = panel.locator('#document-counterparty-restore');
            await restore.focus();
            await asFrank.keyboard.press('Enter');
            await expect(panel.locator('#document-counterparty-none')).toHaveText('Doklad obchodního partnera neuvádí.');
            await expect(restore).toBeHidden();
            expect((await api<{ data: { state: string } }>(asFrank, 'GET', `/documents/${without}/counterparty`)).data.data.state).toBe('none');
            await expect(asFrank.locator('#history-panel li[data-event="document.counterparty_cleared"]')).toHaveCount(1);
        } finally {
            await setOurCompany(asAdmin, []);
            if (typeId > 0) expect((await api(asAdmin, 'PUT', `/document-types/${typeId}`, { name: typeName, counterparties: false })).ok).toBe(true);
        }
    });
});
