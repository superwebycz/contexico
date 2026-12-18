import { test, expect, type Page } from '@playwright/test';
import {
    ROOT, SCENARIO_PASSWORD, activateModule, code, confirmDialog, createDepartment, createDocument, createType, dispatchWebhooks, dropIntoInbox, fillDocument, freePort, guardScenarioInbox, guardScenarioModules,
    login, moduleId, openInboxItem, pageAs, processQueue, putModule, refreshModules, result, scanInbox, scenarioEmail, searchFor, uid, waitForPort, type ScenarioUser,
} from './support';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

// Milník 19 (SC-126 a dál): hledání podle slova typu a „Nalezeno přes souvislost“. Scénář zakládá vlastní typy (Faktura,
// Objednávka, Smlouva s kódem běhu) se slovy pro hledání jen z písmen běhu, takže štítek nikdy nezachytí typy uživatele,
// a doklady s předmětem běhu, který se jinde nevyskytuje. Naši firmu ani nastavení uživatele nemění.

const tag = uid('slovo').split(' ').pop() ?? '';
const letters = tag.replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
const words = { contract: `${letters}smlouva`, otherForm: `${letters}smlouvami`, order: `${letters}objednavka`, invoice: `${letters}faktura`, nothing: `${letters}nic` };
const subject = `kufr${letters}`;
const empty = `prazdno${letters}`;
const number = (prefix: string, suffix: string) => `${prefix}-${tag}-${suffix}`;

type Answer = { data: { id: number }[]; links?: unknown; meta: { links?: unknown; total: number }; type_chips: { words: string[]; document_types: { id: number }[] }[]; type_offers: unknown[]; found_through: { id: number; through: { id: number }[] }[] };
type Settings = { data: { our_company: { ico: string | null; dic: string | null }[] } };

// What the screenshots of milestone 19 (scripts/theme-screenshots.mjs, M19_SCREENS=1) need from this run; every
// describe adds its part and the file storage/e2e/m19-screens.json is written whole after each of them.
const screens: Record<string, unknown> = {};
function saveScreens(part: Record<string, unknown>): void {
    Object.assign(screens, part);
    fs.writeFileSync(path.join(ROOT, 'storage/e2e/m19-screens.json'), JSON.stringify(screens, null, 2));
}

async function api<T>(page: Page, method: string, url: string): Promise<T> {
    return await page.evaluate(async ([m, u]) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: unknown }> } }).dms.request(m, u)).data, [method, url]) as T;
}

// The first IČO of Naše firma of the instance ('' when it is empty); scenarios never change Naše firma.
async function ourIco(page: Page): Promise<string> {
    await page.goto('/dashboard');
    return (await api<Settings>(page, 'GET', '/admin/settings')).data.our_company.find((row) => row.ico !== null)?.ico ?? '';
}

// A document with a text attachment (read like the text of a PDF), so that labels and identifiers in the text count.
async function withText(page: Page, dir: string, typeName: string, department: string, name: string, meta: Record<string, string>, text: string, currency?: { key: string; code: string }): Promise<number> {
    const file = path.join(dir, `${name.replace(/\W+/g, '-')}.txt`);
    fs.writeFileSync(file, text);
    await fillDocument(page, typeName, department, name, meta);
    if (currency) await page.locator(`#meta-${currency.key} + select`).selectOption(currency.code);
    await page.locator('#document-files').setInputFiles(file);
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    return Number(page.url().split('/').pop());
}

async function search(page: Page, q: string): Promise<void> {
    await page.goto('/documents?q=' + encodeURIComponent(q));
    await expect(page.getByText('Načítám…')).toBeHidden();
}

// The answer of the Search page (type words read), without the paging links that repeat the query.
async function ask(page: Page, q: string): Promise<Answer> {
    const answer = await page.evaluate(async (query) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: unknown }> } }).dms.request('GET', '/search?type_words=1&q=' + encodeURIComponent(query))).data, q) as Answer;
    delete answer.links;
    delete answer.meta.links;
    return answer;
}

async function setUpLinking(admin: Page, typeName: string, targets: string[], word: string): Promise<void> {
    await admin.goto('/document-types');
    await admin.locator('tbody tr').filter({ hasText: typeName }).getByRole('link', { name: 'Upravit' }).click();
    const panel = admin.locator('#type-linking');
    await expect(panel).toBeVisible();
    await panel.getByRole('button', { name: 'Předvyplnit doporučené' }).click();
    const rows = panel.locator('.linking-target');
    while ((await rows.count()) > targets.length) {
        await rows.last().getByRole('button', { name: 'Odebrat' }).click();
    }
    for (const [index, target] of targets.entries()) {
        await rows.nth(index).locator('select').selectOption({ label: target });
    }
    await panel.locator('#linking-words').fill(word);
    await panel.locator('#linking-save').click();
    await expect(panel.locator('.success')).toContainText('Propojení uloženo');
}

async function link(admin: Page, from: number, to: number, toName: string): Promise<void> {
    await admin.goto(`/documents/${from}`);
    await admin.locator('#related-add-open').click();
    await admin.locator('#related-add-query').fill(`"${toName}"`);
    await admin.locator('#related-add').getByRole('button', { name: 'Hledat' }).click();
    await admin.locator(`#related-add-hits [data-hit="${to}"]`).getByRole('button', { name: 'Propojit' }).click();
    await expect(admin.locator(`#related-panel [data-related="${to}"]`)).toBeVisible();
}

test.describe.serial('Hledání podle typu a nalezeno přes souvislost', () => {
    let admin: Page;
    let baseURL: string;
    const department = uid('Středisko hledání');
    const invoiceType = uid('Faktura hledání');
    const orderType = uid('Objednávka hledání');
    const contractType = uid('Smlouva hledání');
    const names = { contract: uid(`Smlouva ${subject}`), through: uid('Smlouva bez předmětu'), order: uid(`Objednávka ${subject}`), invoice: uid('Faktura bez předmětu') };
    const ids: Record<string, number> = {};
    const invoiceOnly: ScenarioUser = { name: uid('Jen faktury hledání'), email: scenarioEmail('jenfakturyhledani') };
    const roleName = uid('Role jen faktury hledání');

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, invoiceType, code('faktura'), [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }]);
        await createType(admin, orderType, code('objednavka'), [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await createType(admin, contractType, code('smlouva'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [orderType, contractType], words.invoice);
        await setUpLinking(admin, orderType, [contractType], words.order);
        await setUpLinking(admin, contractType, [contractType], words.contract);
        ids.contract = await createDocument(admin, contractType, department, names.contract, { contract_number: number('SML', '1') });
        ids.through = await createDocument(admin, contractType, department, names.through, { contract_number: number('SML', '2') });
        ids.order = await createDocument(admin, orderType, department, names.order, { order_number: number('OBJ', '1') });
        ids.invoice = await createDocument(admin, invoiceType, department, names.invoice, { invoice_number: number('FV', '1') });
        processQueue();
    });

    test.afterAll(async () => {
        await admin.context().close();
        saveScreens({ ids, words, subject, contractType });
    });

    test('SC-126 slovo typu: jen doklady typu se štítkem „Typ: … ×“; × i Hledat doslovně vrátí ostatní typy, uvozovky štítek nemají, jiný tvar nabídne Hledat jen', async () => {
        test.setTimeout(180_000);
        const chip = admin.locator('.search-type-chip');
        const results = admin.locator('table.documents-table tbody');

        await search(admin, `${words.contract} ${subject}`);
        await expect(chip).toHaveText(`Typ: ${contractType}`);
        await expect(results).toHaveCount(1);
        await expect(result(admin, names.contract)).toBeVisible();
        await admin.locator('.search-type-clear').click();
        await expect(chip).toHaveCount(0);
        await expect(admin.locator('#search-literal')).toBeChecked();
        await expect(result(admin, names.order)).toBeVisible();
        await expect(results).toHaveCount(2);
        expect(admin.url()).toContain('literal=1');

        await search(admin, `${words.contract} ${subject}`);
        await expect(chip).toHaveCount(1);
        await admin.locator('#search-literal-now').click();
        await expect(chip).toHaveCount(0);
        await expect(result(admin, names.order)).toBeVisible();

        await search(admin, `${words.contract} "${subject}"`);
        await expect(chip).toHaveCount(0);
        await expect(results).toHaveCount(2);

        await search(admin, `${words.otherForm} ${subject}`);
        await expect(chip).toHaveCount(0);
        await expect(results).toHaveCount(2);
        await admin.getByRole('link', { name: `Hledat jen: ${contractType}` }).click();
        await expect(chip).toHaveText(`Typ: ${contractType}`);
        await expect(admin.locator('#filter-type')).toHaveValue('');
        await expect(results).toHaveCount(1);
        await expect(result(admin, names.contract)).toBeVisible();

        await search(admin, words.contract);
        await expect(chip).toHaveText(`Typ: ${contractType}`);
        await expect(admin.locator('#search-type-only')).toBeVisible();
        await expect(admin.locator('.error')).toBeHidden();
        await admin.getByRole('link', { name: `Zobrazit všechny doklady typu ${contractType}` }).click();
        await admin.waitForURL(/\/documents\?document_type_id=/);
        await expect(admin.locator('#filter-type option:checked')).toHaveText(contractType);
        await expect(admin.locator('tbody tr')).toHaveCount(2);
    });

    test('SC-127 nalezeno přes souvislost: smlouva bez hledaného textu propojená s objednávkou, která ho obsahuje, s odkazem na objednávku', async () => {
        test.setTimeout(180_000);
        await link(admin, ids.through, ids.order, names.order);

        await search(admin, `${words.contract} ${subject}`);
        const through = admin.locator('#search-through');
        await expect(through.getByRole('heading', { name: 'Nalezeno přes souvislost' })).toBeVisible();
        await expect(through.locator('li.related-item')).toHaveCount(1);
        const item = through.locator(`li.related-item[data-through="${ids.through}"]`);
        await expect(item).toContainText(names.through);
        await expect(item).toContainText(`přes: ${orderType} ${number('OBJ', '1')}`);
        await expect(result(admin, names.through)).toHaveCount(0);

        await searchFor(admin, subject, { type: contractType });
        await expect(admin.locator(`#search-through li.related-item[data-through="${ids.through}"]`)).toBeVisible();
        await admin.locator(`#search-through a[data-via="${ids.order}"]`).click();
        await admin.waitForURL(new RegExp(`/documents/${ids.order}$`));

        await search(admin, `${words.contract} ${subject}`);
        await admin.locator('#search-literal-now').click();
        await expect(admin.locator('#search-through')).toBeHidden();
    });

    test('SC-132 viditelnost: uživatel s rolí jen na faktury nevidí skrytou smlouvu ve štítku ani v bloku přes souvislost; odpovědi jako bez ní', async ({ browser }) => {
        test.setTimeout(180_000);
        await link(admin, ids.invoice, ids.contract, names.contract);
        const role = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)})], ['name' => ${JSON.stringify(roleName)}, 'all_types' => false, 'sees_all_documents' => true]); $role->documentTypes()->sync([App\\Models\\DocumentType::query()->where('name', ${JSON.stringify(invoiceType)})->value('id')]);`;
        execFileSync('php', ['artisan', 'tinker', '--execute', `${role} App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(invoiceOnly.email)}], ['name' => ${JSON.stringify(invoiceOnly.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });
        const viewer = await pageAs(browser, baseURL, invoiceOnly);

        await admin.goto('/dashboard');
        expect((await ask(admin, `${words.invoice} ${subject}`)).found_through.map((row) => row.id), 'The administrator finds the invoice through the contract.').toEqual([ids.invoice]);

        const hiddenType = await ask(viewer, `${words.contract} ${subject}`);
        expect(hiddenType.type_chips).toEqual([]);
        expect(hiddenType).toEqual(await ask(viewer, `${words.nothing} ${subject}`));
        expect((await ask(viewer, `${words.otherForm} ${subject}`)).type_offers).toEqual([]);

        const hiddenThrough = await ask(viewer, `${words.invoice} ${subject}`);
        expect(hiddenThrough.type_chips.map((chip) => chip.words)).toEqual([[words.invoice]]);
        expect(hiddenThrough.found_through).toEqual([]);
        expect(hiddenThrough).toEqual(await ask(viewer, `${words.invoice} ${empty}`));

        await search(viewer, `${words.contract} ${subject}`);
        await expect(viewer.locator('.search-type-chip')).toHaveCount(0);
        await expect(viewer.locator('#search-type-offers')).toBeHidden();
        await search(viewer, `${words.invoice} ${subject}`);
        await expect(viewer.locator('.search-type-chip')).toHaveText(`Typ: ${invoiceType}`);
        await expect(viewer.locator('#search-through')).toBeHidden();
        await viewer.context().close();
    });
});

// SC-128 a SC-129 (části A4 a A5): kontrola souladu vazby a důvod ruční vazby. Doklady běhu nesou jako odběratele první
// IČO z Naší firmy instance (GET /api/admin/settings, scénář ji nikdy nemění); je-li Naše firma prázdná, SC-128 se
// přeskočí. Dodavatelé mají smyšlená IČO z kódu běhu. Faktura FV-11 ukazuje všechny odznaky najednou a pro snímky
// zůstává bez Ponechat; Ponechat se zkouší u faktury FV-12. Čísla dokladů s kódem běhu.
test.describe.serial('Kontrola souladu a důvod ruční vazby', () => {
    let admin: Page;
    let ours = '';
    let files = '';
    const department = uid('Středisko souladu');
    const invoiceType = uid('Faktura souladu');
    const orderType = uid('Objednávka souladu');
    const contractType = uid('Smlouva souladu');
    const ico = { sigma: `6${tag.slice(-7)}`, tau: `5${tag.slice(-7)}`, ypsilon: `4${tag.slice(-7)}` };
    const names = {
        invoice: uid('Faktura Sigma kontrola'), kept: uid('Faktura Sigma ponechat'), manual: uid('Faktura Sigma výběr'), same: uid('Objednávka Sigma regály'), other: uid('Objednávka Tau'),
        keptOrder: uid('Objednávka Ypsilon'), contract: uid('Smlouva Sigma v eurech'), choiceA: uid('Objednávka Sigma první'), choiceB: uid('Objednávka Sigma druhá'),
    };
    const ids: Record<string, number> = {};
    const party = (supplier: string, value: string) => [`Dodavatel: ${supplier} s.r.o., IČO: ${value}`, ...(ours === '' ? [] : [`Odběratel: Naše firma, IČO: ${ours}`])];
    const invoiceText = (invoice: string, cites: string[]) => ['Faktura – daňový doklad', `Číslo faktury: ${invoice}`, ...party('Sigma Dodávky', ico.sigma), ...cites, 'Celkem k úhradě: 12 100,00 Kč'].join('\n');
    const orderText = (order: string, supplier: string, value: string) => [`Objednávka č. ${order}`, ...party(supplier, value), 'Předmět: regály'].join('\n');
    const linkRow = (id: number) => admin.locator(`#related-panel [data-related="${id}"]`);

    async function reviewList(expected: number[]): Promise<void> {
        await admin.goto('/documents');
        await admin.locator('#filter-department').selectOption({ label: department });
        await admin.locator('#filter-linked').selectOption({ label: 'k ověření' });
        const loaded = admin.waitForResponse((r) => r.url().includes('/api/documents?') && r.url().includes('linked=review'));
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        await loaded;
        await expect(admin.getByText('Načítám…')).toBeHidden();
        await expect(admin.locator('tbody tr')).toHaveCount(expected.length);
        for (const id of expected) await expect(admin.locator(`tbody tr a[href$="/documents/${id}"]`).first()).toBeVisible();
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(360_000);
        admin = await (await browser.newContext({ baseURL: String(testInfo.project.use.baseURL), viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourIco(admin);
        files = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-checks30-'));
        await createDepartment(admin, department);
        await createType(admin, invoiceType, code('faktura_souladu'), [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }, { name: 'Částka celkem', key: 'amount_total', type: 'Částka s měnou' }]);
        await createType(admin, orderType, code('objednavka_souladu'), [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await createType(admin, contractType, code('smlouva_souladu'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }, { name: 'Hodnota smlouvy', key: 'contract_value', type: 'Částka s měnou' }]);
        await setUpLinking(admin, invoiceType, [orderType, contractType], `${letters}fakturasouladu`);
        await setUpLinking(admin, orderType, [contractType], `${letters}objednavkasouladu`);
        await setUpLinking(admin, contractType, [], `${letters}smlouvasouladu`);

        ids.choiceA = await withText(admin, files, orderType, department, names.choiceA, { order_number: number('OBJ', '14') }, orderText(number('OBJ', '14'), 'Sigma Dodávky', ico.sigma));
        ids.choiceB = await withText(admin, files, orderType, department, names.choiceB, { order_number: number('OBJ', '14') }, orderText(number('OBJ', '14'), 'Sigma Dodávky', ico.sigma));
        ids.manual = await withText(admin, files, invoiceType, department, names.manual, { invoice_number: number('FV', '13'), amount_total: '12100' }, invoiceText(number('FV', '13'), [`Číslo objednávky: ${number('OBJ', '14')}`]));
        if (ours !== '') {
            ids.same = await withText(admin, files, orderType, department, names.same, { order_number: number('OBJ', '11') }, orderText(number('OBJ', '11'), 'Sigma Dodávky', ico.sigma));
            ids.other = await withText(admin, files, orderType, department, names.other, { order_number: number('OBJ', '12') }, orderText(number('OBJ', '12'), 'Tau Obchod', ico.tau));
            ids.keptOrder = await withText(admin, files, orderType, department, names.keptOrder, { order_number: number('OBJ', '13') }, orderText(number('OBJ', '13'), 'Ypsilon Trade', ico.ypsilon));
            ids.contract = await withText(admin, files, contractType, department, names.contract, { contract_number: number('SML', '11'), contract_value: '1000' },
                [`Smlouva č. ${number('SML', '11')}`, ...party('Sigma Dodávky', ico.sigma), 'Předmět: dodávky regálů'].join('\n'), { key: 'contract_value', code: 'EUR' });
            ids.invoice = await withText(admin, files, invoiceType, department, names.invoice, { invoice_number: number('FV', '11'), amount_total: '12100' },
                invoiceText(number('FV', '11'), [`Číslo objednávky: ${number('OBJ', '11')}`, `Vaše objednávka č.: ${number('OBJ', '12')}`, `Dle smlouvy č. ${number('SML', '11')}`]));
            ids.kept = await withText(admin, files, invoiceType, department, names.kept, { invoice_number: number('FV', '12'), amount_total: '12100' }, invoiceText(number('FV', '12'), [`Číslo objednávky: ${number('OBJ', '13')}`]));
        }
        processQueue();
    });

    test.afterAll(async () => {
        if (files !== '') fs.rmSync(files, { recursive: true, force: true });
        await admin.context().close();
        saveScreens({ checks: { invoice: ids.invoice ?? null, manual: ids.manual ?? null, department } });
    });

    test('SC-128 rozpor protistrany: vazba s jinou protistranou je k ověření a ve filtru, Ponechat označení zruší; shodná protistrana sedí, jiná měna je jen informace; detail ukáže Protistranu', async () => {
        test.skip(ours === '', 'Naše firma instance je prázdná — SC-128 potřebuje IČO odběratele z Naší firmy, kterou scénáře nemění.');
        test.setTimeout(240_000);
        await admin.goto(`/documents/${ids.invoice}`);
        await expect(admin.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${ico.sigma}`);
        await expect(linkRow(ids.same).locator('.check-chip[data-check="same"]')).toHaveText('partner sedí');
        await expect(linkRow(ids.same).locator('.counterparty-review')).toBeHidden();
        const other = linkRow(ids.other);
        await expect(other.locator('.check-chip[data-check="different"]')).toHaveText('jiný partner');
        await expect(other.locator('.check-chip[data-check="different"]')).toHaveAttribute('title', `Tento doklad: IČO ${ico.sigma} · Druhý doklad: IČO ${ico.tau}`);
        await expect(other.locator('.counterparty-review')).toHaveText('k ověření (jiný partner)');
        await expect(other.getByRole('button', { name: 'Ponechat (jiný partner)' })).toBeVisible();
        const contract = linkRow(ids.contract);
        await expect(contract.locator('.check-chip[data-check="currency"]')).toHaveText('jiná měna');
        await expect(contract.locator('.check-chip[data-check="same"]')).toBeVisible();
        await expect(contract.locator('.counterparty-review')).toBeHidden();
        await admin.goto(`/documents/${ids.other}`);
        await expect(admin.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${ico.tau}`);
        await expect(linkRow(ids.invoice).locator('.counterparty-review')).toBeVisible();

        await reviewList([ids.invoice, ids.other, ids.kept, ids.keptOrder]);

        await admin.goto(`/documents/${ids.kept}`);
        const kept = linkRow(ids.keptOrder);
        await expect(kept.locator('.counterparty-review')).toBeVisible();
        await kept.getByRole('button', { name: 'Ponechat (jiný partner)' }).click();
        await expect(kept.locator('.counterparty-review')).toBeHidden();
        await expect(kept.getByRole('button', { name: 'Ponechat (jiný partner)' })).toBeHidden();
        await expect(kept.locator('.check-chip[data-check="different"]')).toBeVisible();
        await admin.reload();
        await expect(kept).toBeVisible();
        await expect(kept.locator('.counterparty-review')).toBeHidden();

        await reviewList([ids.invoice, ids.other]);
    });

    test('SC-129 důvod ruční vazby: Propojit u kandidáta odkazu ukáže „ručně podle čísla …“ v detailu i po přepočtu', async () => {
        test.setTimeout(240_000);
        await admin.goto(`/documents/${ids.manual}`);
        const reference = admin.locator(`#related-references [data-reference="${number('OBJ', '14')}"]`);
        await expect(reference).toHaveAttribute('data-state', 'ambiguous');
        await expect(reference.locator('.related-candidate')).toHaveCount(2);
        await reference.locator(`[data-candidate="${ids.choiceA}"]`).getByRole('button', { name: 'Propojit' }).click();
        const linked = linkRow(ids.choiceA);
        await expect(linked.locator('.related-origin')).toContainText(`ručně podle čísla ${number('OBJ', '14')}, přidal(a) `);

        execFileSync('php', ['artisan', 'contexico:link-documents', '--all', ...[ids.manual, ids.choiceA, ids.choiceB].map((id) => '--document=' + id)], { cwd: ROOT, stdio: 'pipe' });
        await admin.reload();
        await expect(linked.locator('.related-origin')).toContainText(`ručně podle čísla ${number('OBJ', '14')}, přidal(a) `);
        await expect(linkRow(ids.choiceB)).toHaveCount(0);
        await admin.goto(`/documents/${ids.choiceA}`);
        await expect(linkRow(ids.manual).locator('.related-origin')).toContainText(`ručně podle čísla ${number('OBJ', '14')}`);
    });
});

// SC-130: skutečný AI modul z modules/ai-suggest s poskytovatelem fake (jako SC-125) a zapnutými Návrhy souvislostí. Text
// faktur zmiňuje smlouvu běhu jen datem a předmětem (bez čísla a bez IČO, takže kandidáty jsou podle data a slov předmětu
// bez ohledu na Naši firmu instance, kterou scénář nemění). Kandidáty hledá jádro; vazbu vytvoří jen člověk.
test.describe.serial('Návrh AI bez čísla', () => {
    const MODULE = path.join(ROOT, 'modules/ai-suggest');
    let admin: Page;
    let env: Record<string, string> = {};
    const processes: ChildProcess[] = [];
    let data = '';
    const id = moduleId('ai30');
    const moduleName = `AI souvislosti ${id}`;
    const department = uid('Středisko návrhů AI');
    const invoiceType = uid('Faktura návrhy AI');
    const invoiceCode = code('faktura_navrhy');
    const contractType = uid('Smlouva návrhy AI');
    const contractCode = code('smlouva_navrhy');
    const hintSubject = `skrin${letters}`;
    const quotes = {
        framework: `rámcové smlouvy ${hintSubject} ze dne 3. 2. 2027`, service: `smlouvy o servisu ${hintSubject} ze dne 4. 2. 2027`,
        two: `rámcové smlouvy ${hintSubject} ze dne 5. 2. 2027`, none: `smlouvy o pronájmu ${hintSubject} ze dne 9. 9. 2027`,
    };
    const contracts: Record<string, number> = {};
    const contractNames = {
        framework: uid(`Rámcová smlouva ${hintSubject} ze dne 3. 2. 2027`), service: uid(`Smlouva o servisu ${hintSubject} ze dne 4. 2. 2027`),
        supply: uid(`Rámcová smlouva o dodávce ${hintSubject} ze dne 5. 2. 2027`), assembly: uid(`Rámcová smlouva o montáži ${hintSubject} ze dne 5. 2. 2027`),
    };
    const invoices: Record<string, number> = {};

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        const baseURL = String(testInfo.project.use.baseURL);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-ai30-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await guardScenarioModules(admin);
        await createDepartment(admin, department);
        await createType(admin, invoiceType, invoiceCode, [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }]);
        await createType(admin, contractType, contractCode, [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [contractType], `${letters}fakturanavrh`);
        await setUpLinking(admin, contractType, [], `${letters}smlouvanavrh`);
        contracts.framework = await createDocument(admin, contractType, department, contractNames.framework, { contract_number: number('SML', '81') });
        contracts.service = await createDocument(admin, contractType, department, contractNames.service, { contract_number: number('SML', '82') });
        contracts.supply = await createDocument(admin, contractType, department, contractNames.supply, { contract_number: number('SML', '84') });
        contracts.assembly = await createDocument(admin, contractType, department, contractNames.assembly, { contract_number: number('SML', '85') });
        processQueue();

        const answer = (invoice: string, quote: string) => ({
            contains: number('FV', invoice),
            output: {
                document_type_code: invoiceCode, department, overall_confidence: 'high', reason: 'Hlavička Faktura a číslo faktury.', summary: '',
                fields: [{ key: 'invoice_number', value: number('FV', invoice), evidence: `Číslo faktury: ${number('FV', invoice)}`, confidence: 'high' }],
                references: [],
                relations: [{ type_code: contractCode, quote }, { type_code: contractCode, quote: `smlouvy, kterou text nezmiňuje ${hintSubject}` }],
            },
        });
        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({ rules: [
            answer('81', quotes.framework), answer('82', quotes.service), answer('83', quotes.service), answer('84', quotes.two), answer('85', quotes.none), answer('86', quotes.framework),
        ] }));
        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        env = { AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data, AI_RELATION_HINTS: '1', CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        for (const args of [['serve', '--port', String(port)], ['worker', '--sleep', '1']]) {
            processes.push(spawn('php', ['bin/ai-suggest', ...args], { cwd: MODULE, env: { PATH: String(process.env.PATH), ...env }, stdio: 'ignore' }));
        }
        await waitForPort(port);
    });

    test.afterAll(async () => {
        await Promise.all(processes.map((child) => new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) { resolve(null); return; }
            child.once('exit', resolve);
            child.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        })));
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
        await admin.context().close();
        saveScreens({ hints: { linked: invoices.linked ?? null, one: invoices.one ?? null, two: invoices.two ?? null, none: invoices.none ?? null, inbox: `${tag}-faktura-navrh-86.txt`, invoiceType } });
    });

    function dropInvoice(invoice: string, line: string): string {
        const file = `${tag}-faktura-navrh-${invoice}.txt`;
        dropIntoInbox(file, null, ['Faktura – daňový doklad', `Číslo faktury: ${number('FV', invoice)}`, line, 'Celkem k úhradě: 1 210,00 Kč'].join('\n'));
        return file;
    }

    async function fileWithHint(invoice: string, line: string): Promise<void> {
        const file = dropInvoice(invoice, line);
        await scanInbox(admin, [file]);
        await suggested(file);
        await admin.locator('#document-department').selectOption({ label: department });
        await admin.locator('#document-name').fill(uid(`Faktura s návrhem ${invoice}`));
    }

    // Opens the item once the module suggested it (webhooks delivered now, the module worker answers asynchronously).
    async function suggested(file: string): Promise<void> {
        await expect.poll(async () => {
            await dispatchWebhooks();
            processQueue();
            expect(await openInboxItem(admin, file)).toBe(true);
            const notice = admin.locator('#suggestion-notice');
            return notice.waitFor({ state: 'visible', timeout: 5_000 }).then(() => notice.innerText(), () => '');
        }, { timeout: 180_000, intervals: [3000] }).toContain(`Navrženo modulem ${moduleName}`);
        await expect(admin.locator('#document-type option:checked')).toHaveText(invoiceType);
    }

    async function convert(): Promise<number> {
        await admin.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        const documentId = Number(admin.url().split('/').pop());
        processQueue();
        await admin.reload();
        await expect(admin.locator('#related-panel')).toBeVisible();
        return documentId;
    }

    test('SC-130 návrh AI bez čísla: Příchozí ukážou řádek AI zmiňuje, detail nabídne smlouvu běhu; Propojit vytvoří vazbu z návrhu AI s citátem, Není to ono blok trvale skryje', async () => {
        test.setTimeout(420_000);
        await fileWithHint('81', `Dodávka skříní podle ${quotes.framework}.`);
        const row = admin.locator('#inbox-hints .inbox-hint');
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('návrh AI');
        await expect(row).toContainText(`AI zmiňuje: ${contractType} „${quotes.framework}“ — možní kandidáti: ${contractNames.framework}`);
        await expect(row).toHaveAttribute('data-hint-candidates', String(contracts.framework));
        await expect(admin.locator('#inbox-hints')).not.toContainText('nezmiňuje');

        const invoiceId = await convert();
        invoices.linked = invoiceId;
        const hint = admin.locator('#related-hints .related-hint');
        await expect(hint).toHaveCount(1);
        await expect(hint).toContainText('Možná souvisí (návrh AI)');
        await expect(hint.locator('.related-hint-quote')).toHaveText(`Text zmiňuje: „${quotes.framework}“`);
        await expect(hint).toContainText('Obchodního partnera dokladu neznáme');
        const candidate = hint.locator(`[data-hint-candidate="${contracts.framework}"]`);
        await expect(candidate).toContainText(contractNames.framework);
        await expect(hint.locator('[data-hint-candidate]')).toHaveCount(1);
        await candidate.getByRole('button', { name: 'Propojit' }).click();

        const linked = admin.locator(`#related-panel [data-related="${contracts.framework}"]`);
        await expect(linked).toBeVisible();
        await expect(linked.locator('.related-origin')).toContainText(`ručně z návrhu AI: „${quotes.framework}“`);
        await expect(admin.locator('#related-hints')).toBeHidden();
        await admin.reload();
        await expect(linked).toBeVisible();
        await expect(admin.locator('#related-hints')).toBeHidden();
        expect(invoiceId).toBeGreaterThan(0);

        await fileWithHint('82', `Servis podle ${quotes.service}.`);
        await expect(admin.locator('#inbox-hints .inbox-hint')).toContainText(contractNames.service);
        const secondId = await convert();
        const second = admin.locator('#related-hints .related-hint');
        await expect(second.locator('[data-hint-candidate]')).toHaveCount(1);
        await second.locator(`[data-hint-candidate="${contracts.service}"]`).getByRole('button', { name: 'Není to ono' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('#related-hints')).toBeHidden();
        await expect(admin.locator(`#related-panel [data-related="${contracts.service}"]`)).toHaveCount(0);
        await admin.reload();
        await expect(admin.locator('#related-panel')).toBeVisible();
        await expect(admin.locator('#related-hints')).toBeHidden();
        expect(secondId).not.toBe(invoiceId);
    });

    // The states of the block for the screenshots: one candidate (a rejection holds only for its own document), two
    // candidates of the same day, none (a neutral sentence), and an item left in Příchozí with its row.
    test('SC-130 návrh AI s jedním, dvěma a žádným kandidátem; položka v Příchozích ukáže řádek AI zmiňuje', async () => {
        test.setTimeout(600_000);
        const files = { one: dropInvoice('83', `Servis podle ${quotes.service}.`), two: dropInvoice('84', `Dodávka a montáž podle ${quotes.two}.`), none: dropInvoice('85', `Nájem podle ${quotes.none}.`), inbox: dropInvoice('86', `Dodávka skříní podle ${quotes.framework}.`) };
        await scanInbox(admin, Object.values(files));
        const hint = admin.locator('#related-hints .related-hint');
        for (const [key, file] of [['one', files.one], ['two', files.two], ['none', files.none]] as const) {
            await suggested(file);
            await admin.locator('#document-department').selectOption({ label: department });
            await admin.locator('#document-name').fill(uid(`Faktura s návrhem ${key}`));
            invoices[key] = await convert();
            await expect(hint).toHaveCount(1);
            await expect(hint).toContainText('Možná souvisí (návrh AI)');
        }

        await admin.goto(`/documents/${invoices.one}`);
        await expect(hint.locator('[data-hint-candidate]')).toHaveCount(1);
        await expect(hint.locator(`[data-hint-candidate="${contracts.service}"]`)).toContainText(contractNames.service);
        await expect(hint.locator('.related-hint-unknown')).toBeVisible();

        await admin.goto(`/documents/${invoices.two}`);
        await expect(hint.locator('.related-hint-quote')).toHaveText(`Text zmiňuje: „${quotes.two}“`);
        await expect(hint.locator('[data-hint-candidate]')).toHaveCount(2);
        for (const id of [contracts.supply, contracts.assembly]) await expect(hint.locator(`[data-hint-candidate="${id}"]`)).toBeVisible();
        await expect(hint.locator('.related-hint-unknown')).toBeVisible();

        await admin.goto(`/documents/${invoices.none}`);
        await expect(hint).toHaveAttribute('data-state', 'not_found');
        await expect(hint).toContainText('Doklad, který text zmiňuje, v archivu nenacházíme nebo k němu nemáte přístup.');
        await expect(hint.locator('[data-hint-candidate]')).toHaveCount(0);
        await expect(hint.locator('.related-hint-unknown')).toBeHidden();

        await suggested(files.inbox);
        const row = admin.locator('#inbox-hints .inbox-hint');
        await expect(row).toContainText(`AI zmiňuje: ${contractType} „${quotes.framework}“ — možní kandidáti: ${contractNames.framework}`);
    });
});

// SC-131: skutečný AI modul z modules/ai-suggest s poskytovatelem fake (jako SC-125 a SC-130), jen příjem dotazů (serve).
// Správce v Propojení typu běhu výslovně vybere modul běhu a nechá si navrhnout slova a štítky; testovací poskytovatel
// odpoví podle pravidla „linking_words“ pro kód typu běhu. Nic se neuloží, dokud správce Propojení neuloží; potom typ
// najde hledání podle navrženého slova. Model dostane jen popis typu — žádné doklady.
test.describe.serial('Návrh slov pro typ', () => {
    const MODULE = path.join(ROOT, 'modules/ai-suggest');
    let admin: Page;
    let serve: ChildProcess | null = null;
    let data = '';
    const id = moduleId('ai31');
    const moduleName = `AI slova ${id}`;
    const invoiceType = uid('Faktura návrh slov');
    const invoiceCode = code('faktura_slova');
    const orderType = uid('Objednávka návrh slov');
    const orderCode = code('objednavka_slova');
    const today = `${letters}fakturadnes`;
    const proposed = { word: `${letters}fakturaslovo`, own: `Faktura ${letters} č.`, cited: `Objednávka ${letters} č.` };
    const ending = (line: string) => new RegExp('\\n' + line.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$');
    // For the screenshot of the proposals after this run: words and labels the type does not have yet (never saved).
    const screenOutput = { search_words: ['vyúčtování', 'daňový doklad', 'tax invoice'], own_labels: ['Daňový doklad číslo', 'Tax invoice No.'], targets: [{ code: orderCode, labels: ['Číslo vaší objednávky', 'Customer PO'] }] };

    async function openLinking(): Promise<void> {
        await admin.goto('/document-types');
        await admin.locator('tbody tr').filter({ hasText: invoiceType }).getByRole('link', { name: 'Upravit' }).click();
        await expect(admin.locator('#type-linking')).toBeVisible();
    }

    async function propose(): Promise<void> {
        const panel = admin.locator('#type-linking');
        await expect(panel.locator('#linking-words-ask')).toBeVisible();
        await panel.locator('#linking-words-module').selectOption({ label: moduleName });
        await panel.getByRole('button', { name: 'Navrhnout pomocí AI' }).click();
        await expect(panel.locator('#linking-proposals')).toBeVisible({ timeout: 40_000 });
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        const baseURL = String(testInfo.project.use.baseURL);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-ai31-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioModules(admin);
        await createType(admin, invoiceType, invoiceCode, [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }]);
        await createType(admin, orderType, orderCode, [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [orderType], today);

        const output = { search_words: [proposed.word, today, 'x'], own_labels: [proposed.own], targets: [{ code: orderCode, labels: [proposed.cited] }, { code: 'neexistuje', labels: ['Cizí č.'] }] };
        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({ linking_words: { rules: [{ contains: invoiceCode, output }] } }));
        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        const env = { AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data, CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        serve = spawn('php', ['bin/ai-suggest', 'serve', '--port', String(port)], { cwd: MODULE, env: { PATH: String(process.env.PATH), ...env }, stdio: 'ignore' });
        await waitForPort(port);
    });

    test.afterAll(async () => {
        await new Promise((resolve) => {
            if (serve === null || serve.exitCode !== null || serve.signalCode !== null) { resolve(null); return; }
            serve.once('exit', resolve);
            serve.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        });
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
        await admin.context().close();
        saveScreens({ words_module: { module: id, moduleName, invoiceType, fixture: { linking_words: { rules: [{ contains: invoiceCode, output: screenOutput }] } } } });
    });

    test('SC-131 návrh slov: správce vybere modul běhu, návrhy se předvyplní, bez uložení se nic nezmění, po uložení typ najde hledání', async () => {
        test.setTimeout(240_000);
        const panel = admin.locator('#type-linking');
        const proposals = panel.locator('#linking-proposals');
        const cited = panel.locator('.linking-target textarea');

        await openLinking();
        await propose();
        await expect(proposals.locator('h4')).toContainText('návrh AI');
        await expect(proposals.locator('[data-proposals="search_words"] label')).toHaveText([proposed.word]);
        await expect(proposals.locator('[data-proposals="own_labels"] label')).toHaveText([proposed.own]);
        await expect(proposals.locator('[data-proposals^="target-"] label')).toHaveText([proposed.cited]);
        await expect(proposals.locator('input[type="checkbox"]:checked')).toHaveCount(3);
        await expect(panel.locator('#linking-words')).toHaveValue(`${today}\n${proposed.word}`);
        await expect(panel.locator('#linking-own-labels')).toHaveValue(ending(proposed.own));
        await expect(cited).toHaveValue(ending(proposed.cited));
        await proposals.locator('[data-proposals="own_labels"] input').uncheck();
        await expect(panel.locator('#linking-own-labels')).not.toHaveValue(ending(proposed.own));

        await admin.reload();
        await expect(panel).toBeVisible();
        await expect(panel.locator('#linking-words')).toHaveValue(today);
        await expect(cited).not.toHaveValue(ending(proposed.cited));
        await search(admin, proposed.word);
        await expect(admin.locator('.search-type-chip')).toHaveCount(0);

        await openLinking();
        await propose();
        await panel.locator('#linking-save').click();
        await expect(panel.locator('.success')).toContainText('Propojení uloženo');
        await expect(proposals).toBeHidden();
        await admin.reload();
        await expect(panel.locator('#linking-words')).toHaveValue(`${today}\n${proposed.word}`);
        await expect(cited).toHaveValue(ending(proposed.cited));

        await search(admin, proposed.word);
        await expect(admin.locator('.search-type-chip')).toHaveText(`Typ: ${invoiceType}`);
    });
});

// SC-133: zapamatovaná protistrana (část B3). Faktury běhu nesou jako odběratele první IČO z Naší firmy instance
// (přečtené přes GET /api/admin/settings, scénář ji nikdy nemění); je-li Naše firma prázdná, scénář se přeskočí. Autor
// běhu (vlastní role se všemi typy) ručně propojí fakturu, která uvádí jen naše IČO a jméno dodavatele s kódem běhu,
// s objednávkou, která IČO dodavatele uvádí; odpověď Propojit nabídne Zapamatovat jméno protistrany a autor jméno navrhne.
// Správce ho schválí v Nastavení, druhá faktura běhu s tím jménem dostane protistranu a vazba první faktury odznak
// „protistrana sedí“. Kandidáty návrhu AI s protistranou podle jména ověřuje RememberedNamesTest (modul AI by scénář
// potřeboval jen kvůli tomu). Schválené jméno scénář smaže; po úspěchu ho autor znovu navrhne a navržené (neplatné) jméno
// zůstane pro snímek Nastavení, při selhání se smaže vše (úklid maže jména s kódem běhu také).
test.describe.serial('Zapamatovaná protistrana', () => {
    let admin: Page;
    let author: Page;
    let baseURL = '';
    let ours = '';
    let files = '';
    const department = uid('Středisko jména');
    const invoiceType = uid('Faktura jména');
    const orderType = uid('Objednávka jména');
    const supplier = uid('Lambda Servis');
    const supplierIco = `7${tag.slice(-7).padStart(7, '1')}`;
    const writer: ScenarioUser = { name: uid('Autor jména'), email: scenarioEmail('autorjmena') };
    const roleName = uid('Role jména');
    const names = { first: uid('Faktura revize'), second: uid('Faktura revize druhá'), order: uid('Objednávka revize') };
    const ids: Record<string, number> = {};
    let keepProposed = false;

    type Names = { data: { id: number; name: string }[] };

    async function removeName(): Promise<void> {
        await admin.goto('/dashboard');
        for (const row of (await api<Names>(admin, 'GET', '/admin/remembered-names')).data.filter((item) => item.name === supplier)) {
            await api(admin, 'DELETE', `/admin/remembered-names/${row.id}`);
        }
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        baseURL = String(testInfo.project.use.baseURL);
        files = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-names30-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        ours = await ourIco(admin);
        if (ours === '') return;
        await createDepartment(admin, department);
        await createType(admin, invoiceType, code('faktura_jmena'), [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }]);
        await createType(admin, orderType, code('objednavka_jmena'), [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [orderType], `${letters}fakturajmeno`);
        await setUpLinking(admin, orderType, [], `${letters}objednavkajmeno`);
        const role = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)})], ['name' => ${JSON.stringify(roleName)}, 'all_types' => true, 'sees_all_documents' => true]);`;
        execFileSync('php', ['artisan', 'tinker', '--execute', `${role} App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(writer.email)}], ['name' => ${JSON.stringify(writer.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });
        author = await pageAs(browser, baseURL, writer);
    });

    test.afterAll(async () => {
        if (ours !== '') {
            if (!keepProposed) await removeName();
            await author.context().close();
        }
        if (files !== '') fs.rmSync(files, { recursive: true, force: true });
        await admin.context().close();
    });

    test('SC-133 zapamatovaná protistrana: autor po ruční vazbě navrhne jméno dodavatele, správce ho schválí, další doklad běhu s tím jménem dostane protistranu', async () => {
        test.skip(ours === '', 'Naše firma instance je prázdná — SC-133 potřebuje IČO odběratele z Naší firmy, kterou scénáře nemění.');
        test.setTimeout(360_000);
        const invoiceText = (number: string) => ['Faktura – daňový doklad', `Číslo faktury: ${number}`, `Odběratel: Naše firma, IČO: ${ours}`, `Dodavatel: ${supplier} s.r.o.`, 'Revize hasicích přístrojů', 'Celkem k úhradě: 8 712,00 Kč'].join('\n');
        ids.first = await withText(author, files, invoiceType, department, names.first, { invoice_number: number('FV', '91') }, invoiceText(number('FV', '91')));
        ids.second = await withText(author, files, invoiceType, department, names.second, { invoice_number: number('FV', '92') }, invoiceText(number('FV', '92')));
        ids.order = await withText(author, files, orderType, department, names.order, { order_number: number('OBJ', '91') }, [`Objednávka č. ${number('OBJ', '91')}`, `Dodavatel: ${supplier} s.r.o., IČO: ${supplierIco}`, 'Předmět: revize hasicích přístrojů'].join('\n'));
        processQueue();

        await author.goto(`/documents/${ids.second}`);
        await expect(author.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');
        await author.goto(`/documents/${ids.order}`);
        await expect(author.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${supplierIco}`);

        await link(author, ids.first, ids.order, names.order);
        const offer = author.locator('#related-remember');
        await expect(offer).toBeVisible();
        await expect(offer).toContainText('Zapamatovat jméno obchodního partnera');
        await expect(offer).toContainText(`IČO ${supplierIco}`);
        await offer.locator('#related-remember-name').fill('Lamb');
        await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
        await expect(offer.locator('.field-error')).toContainText('Jméno musí mít aspoň dvě slova');
        await offer.locator('#related-remember-name').fill(`${supplier} a.s.`);
        await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
        await expect(offer.locator('.field-error')).toContainText('Text tohoto dokladu takové jméno neobsahuje');
        await offer.locator('#related-remember-name').fill(supplier);
        await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
        await expect(author.locator('#related-remember-done')).toHaveText('Jméno jsme předali správci ke schválení. Platí až po schválení.');
        await expect(offer).toBeHidden();
        await author.reload();
        await expect(author.locator(`#related-panel [data-related="${ids.order}"]`)).toBeVisible();
        await expect(author.locator('#related-remember')).toBeHidden();
        await author.goto(`/documents/${ids.second}`);
        await expect(author.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');

        await admin.goto('/settings');
        const row = admin.locator('#setting-remembered-names li.remembered-name').filter({ hasText: supplier });
        await expect(row).toHaveAttribute('data-state', 'proposed');
        await expect(row).toContainText('čeká na schválení');
        await expect(row).toContainText(`IČO ${supplierIco}`);
        await expect(row).toContainText(`navrhl(a) ${writer.name}`);
        await expect(row.locator('.remembered-name-documents')).toHaveText('Jméno je v textu dokladů: 3');
        await row.getByRole('button', { name: 'Schválit' }).click();
        await expect(row).toHaveAttribute('data-state', 'approved');
        processQueue();

        await author.goto(`/documents/${ids.second}`);
        await expect(author.locator('#related-counterparty')).toHaveText(`Obchodní partner podle dokladu: IČO ${supplierIco}`);
        await author.goto(`/documents/${ids.first}`);
        await expect(author.locator(`#related-panel [data-related="${ids.order}"] .check-chip[data-check="same"]`)).toBeVisible();

        await admin.reload();
        await expect(row.locator('.remembered-name-documents')).toHaveText('Obchodní partner podle jména u dokladů: 2');
        await row.getByRole('button', { name: 'Smazat' }).click();
        await confirmDialog(admin);
        await expect(row).toHaveCount(0);
        processQueue();
        await author.goto(`/documents/${ids.second}`);
        await expect(author.locator('#related-counterparty')).toHaveText('Obchodní partner podle dokladu: doklad neuvádí IČO ani DIČ obchodního partnera.');

        // For the screenshot of Nastavení: the author removes the link, adds it again and proposes the name once more;
        // a proposed name gives no counterparty until approved. It stays until the scenario cleanup (run code in the name).
        await author.goto(`/documents/${ids.first}`);
        await author.locator(`#related-panel [data-related="${ids.order}"]`).getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(author);
        await expect(author.locator(`#related-panel [data-related="${ids.order}"]`)).toHaveCount(0);
        await link(author, ids.first, ids.order, names.order);
        await expect(offer).toBeVisible();
        await offer.locator('#related-remember-name').fill(supplier);
        await offer.getByRole('button', { name: 'Navrhnout správci' }).click();
        await expect(author.locator('#related-remember-done')).toBeVisible();
        await admin.reload();
        await expect(row).toHaveAttribute('data-state', 'proposed');
        keepProposed = true;
    });
});
