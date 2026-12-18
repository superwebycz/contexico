import { test, expect, type Browser, type Page } from '@playwright/test';
import {
    PEOPLE, ROOT, SCENARIO_PASSWORD, activateModule, code, createDepartment, createDocument, createType, dispatchWebhooks, dropIntoInbox, ensureUsers, freePort, guardScenarioInbox,
    guardScenarioModules, login, moduleId, openInboxItem, pageAs, processQueue, putModule, refreshModules, scanInbox, scenarioEmail, uid, waitForPort, type ScenarioUser,
} from './support';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

// Milník 18 (SC-119 až SC-125): propojení faktur, smluv a objednávek. Scénář zakládá vlastní typy (Faktura, Objednávka,
// Smlouva s kódem běhu), oddělení a doklady s čísly s kódem běhu, takže se nikdy nepropojí s doklady uživatele;
// Propojení nastaví u vlastních typů předvyplněním s výslovně vybranými cílovými typy. Přepočet jen pro doklady běhu.

const tag = uid('cislo').split(' ').pop() ?? '';
const number = (prefix: string, suffix: string) => `${prefix}-${tag}-${suffix}`;

async function setUpLinking(admin: Page, typeName: string, targets: string[]): Promise<void> {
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
    await panel.locator('#linking-save').click();
    await expect(panel.locator('.success')).toContainText('Propojení uloženo');
}

function linkDocuments(ids: number[]): void {
    execFileSync('php', ['artisan', 'contexico:link-documents', ...ids.map((id) => '--document=' + id)], { cwd: ROOT, stdio: 'pipe' });
}

async function relatedIds(page: Page, id: number): Promise<number[]> {
    await page.goto(`/documents/${id}`);
    await expect(page.locator('#related-panel')).toBeVisible();
    return (await page.locator('#related-panel .related-item[data-related]').evaluateAll((items) => items.map((item) => Number(item.getAttribute('data-related'))))).sort((a, b) => a - b);
}

test.describe.serial('Propojení faktur, smluv a objednávek', () => {
    let admin: Page;
    let author: Page;
    let baseURL: string;
    const department = uid('Středisko propojení');
    const invoiceType = uid('Faktura propojení');
    const orderType = uid('Objednávka propojení');
    const contractType = uid('Smlouva propojení');
    const ids: Record<string, number> = {};
    const invoiceOnly: ScenarioUser = { name: uid('Jen faktury'), email: scenarioEmail('jenfaktury') };
    const roleName = uid('Role jen faktury');

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        await createType(admin, invoiceType, code('faktura'), [
            { name: 'Číslo faktury', key: 'invoice_number', type: 'Text' },
            { name: 'Číslo objednávky', key: 'order_number', type: 'Text' },
        ]);
        await createType(admin, orderType, code('objednavka'), [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await createType(admin, contractType, code('smlouva'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [orderType, contractType, invoiceType]);
        await setUpLinking(admin, orderType, [contractType]);
        await setUpLinking(admin, contractType, [contractType]);
        author = await pageAs(browser, baseURL, PEOPLE.author);
    });

    test.afterAll(async () => {
        for (const page of [admin, author]) await page.context().close();
        fs.writeFileSync(path.join(ROOT, 'storage/e2e/m18-screens.json'), JSON.stringify({ ids, invoiceType, department, inboxPreview: `${tag}-faktura-nahled.txt` }, null, 2));
    });

    test('SC-119 faktura z Příchozích se sama propojí s objednávkou a smlouvou; detail, proklik oběma směry, sloupec a filtr', async () => {
        test.setTimeout(240_000);
        ids.order = await createDocument(admin, orderType, department, uid('Objednávka kancelářských židlí'), { order_number: number('OBJ', '1') });
        ids.contract = await createDocument(admin, contractType, department, uid('Rámcová smlouva Alfa'), { contract_number: number('SML', '1') });
        ids.plain = await createDocument(admin, orderType, department, uid('Objednávka bez vazby'), { order_number: number('OBJ', '9') });
        processQueue();

        const file = `${tag}-faktura.txt`;
        const waiting = `${tag}-faktura-nahled.txt`;
        dropIntoInbox(file, null, ['Faktura – daňový doklad', `Číslo faktury: ${number('FV', '1')}`, `Číslo objednávky: ${number('OBJ', '1')}`, `Dle smlouvy č. ${number('SML', '1')}`, 'Celkem k úhradě: 12 100,00 Kč'].join('\n'));
        dropIntoInbox(waiting, null, ['Faktura – daňový doklad', `Číslo faktury: ${number('FV', '5')}`, `Číslo objednávky: ${number('OBJ', '1')}`, `Vaše objednávka č.: ${number('OBJ', '8')}`, 'Celkem k úhradě: 2 420,00 Kč'].join('\n'));
        await scanInbox(admin, [file, waiting]);
        expect(await openInboxItem(admin, file)).toBe(true);
        await admin.locator('#document-type').selectOption({ label: invoiceType });
        await admin.locator('#document-department').selectOption({ label: department });
        const preview = admin.locator('#inbox-related');
        await expect(preview).toContainText('Po zatřídění se propojí s:');
        await expect(preview.locator(`[data-related="${ids.order}"]`)).toBeVisible();
        await expect(preview.locator(`[data-related="${ids.contract}"]`)).toBeVisible();
        const invoiceName = uid('Faktura kancelářské židle');
        await admin.locator('#document-name').fill(invoiceName);
        await admin.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        ids.invoice = Number(admin.url().split('/').pop());
        processQueue();

        expect(await relatedIds(admin, ids.invoice)).toEqual([ids.order, ids.contract].sort((a, b) => a - b));
        await expect(admin.locator('#related-chip')).toHaveText('2 související');
        const toOrder = admin.locator(`#related-panel [data-related="${ids.order}"]`);
        await expect(toOrder).toContainText('tento doklad na něj odkazuje');
        await expect(toOrder).toContainText(number('OBJ', '1'));
        await expect(toOrder.locator('.related-origin')).toContainText('automaticky podle');
        await toOrder.locator('.related-name').click();
        await admin.waitForURL(new RegExp(`/documents/${ids.order}$`));
        const back = admin.locator(`#related-panel [data-related="${ids.invoice}"]`);
        await expect(back).toContainText('odkazuje na tento doklad');
        await back.locator('.related-name').click();
        await admin.waitForURL(new RegExp(`/documents/${ids.invoice}$`));
        expect(await relatedIds(admin, ids.contract)).toEqual([ids.invoice]);

        await admin.goto('/documents');
        await admin.locator('#filter-type').selectOption({ label: invoiceType });
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const row = admin.locator('tbody tr').filter({ hasText: invoiceName });
        await expect(row.locator('.related-cell .related-count')).toHaveCount(2);
        await expect(row.locator(`.related-cell .related-count[aria-label="${orderType}: 1"]`)).toBeVisible();
        await row.locator('.related-cell .related-count').first().click();
        await admin.waitForURL(new RegExp(`related_to=${ids.invoice}`));
        await expect(admin.locator('#related-to')).toContainText(invoiceName);
        await expect(admin.locator('tbody tr')).toHaveCount(2);
        await admin.locator('#related-to-clear').click();
        await expect(admin.locator('#related-to')).toBeHidden();

        for (const [filter, expected] of [['s propojením', [ids.invoice, ids.order, ids.contract]], ['bez propojení', [ids.plain]]] as const) {
            await admin.goto('/documents');
            await admin.locator('#filter-department').selectOption({ label: department });
            await admin.locator('#filter-linked').selectOption({ label: filter });
            await admin.getByRole('button', { name: 'Filtrovat' }).click();
            await expect(admin.locator('tbody tr')).toHaveCount(expected.length);
            for (const id of expected) await expect(admin.locator(`tbody tr a[href$="/documents/${id}"]`).first()).toBeVisible();
        }

        await admin.goto(`/documents/${ids.plain}`);
        await expect(admin.getByRole('heading', { level: 2 })).toBeVisible();
        await expect(admin.locator('#related-chip')).toBeHidden();
    });

    test('SC-120 faktura odkazuje na objednávku, která ještě není; filtr nevyřešených ji ukáže, po založení objednávky se propojí sama', async () => {
        test.setTimeout(180_000);
        const name = uid('Faktura na pozdní objednávku');
        ids.late = await createDocument(admin, invoiceType, department, name, { invoice_number: number('FV', '2'), order_number: number('OBJ', '2') });
        processQueue();
        await admin.goto(`/documents/${ids.late}`);
        const reference = admin.locator(`#related-references [data-reference="${number('OBJ', '2')}"]`);
        await expect(reference).toHaveAttribute('data-state', 'not_found');
        await expect(reference).toContainText('nenacházíme nebo k němu nemáte přístup');

        const unresolved = async () => {
            await admin.goto('/documents');
            await admin.locator('#filter-department').selectOption({ label: department });
            await admin.locator('#filter-linked').selectOption({ label: 's nevyřešeným odkazem' });
            await admin.getByRole('button', { name: 'Filtrovat' }).click();
            await expect(admin.getByText('Načítám…')).toBeHidden();
            return admin.locator(`tbody tr a[href$="/documents/${ids.late}"]`).count();
        };
        expect(await unresolved()).toBeGreaterThan(0);

        ids.lateOrder = await createDocument(admin, orderType, department, uid('Pozdní objednávka'), { order_number: number('OBJ', '2') });
        processQueue();
        expect(await relatedIds(admin, ids.late)).toEqual([ids.lateOrder]);
        expect(await unresolved()).toBe(0);

        ids.missing = await createDocument(admin, invoiceType, department, uid('Faktura s nenalezenou objednávkou'), { invoice_number: number('FV', '6'), order_number: number('OBJ', '7') });
        processQueue();
        await admin.goto(`/documents/${ids.missing}`);
        await expect(admin.locator(`#related-references [data-reference="${number('OBJ', '7')}"]`)).toHaveAttribute('data-state', 'not_found');
        expect(await unresolved()).toBe(0);
    });

    test('SC-123 hledání: číslo vcelku, věty o souvislosti česky i anglicky, „k této faktuře“ z detailu a Najít související', async () => {
        test.setTimeout(180_000);
        const block = (page: Page) => page.locator('.search-linked .related-item[data-related]');
        const blockIds = async (page: Page) => (await block(page).evaluateAll((items) => items.map((item) => Number(item.getAttribute('data-related'))))).sort((a, b) => a - b);
        const both = [ids.order, ids.contract].sort((a, b) => a - b);
        const search = async (q: string) => {
            await admin.goto('/documents?q=' + encodeURIComponent(q));
            await expect(admin.getByText('Načítám…')).toBeHidden();
        };

        await search(number('FV', '1'));
        await expect(admin.locator('table.documents-table tbody')).toHaveCount(1);
        await expect(admin.locator('table.documents-table tbody')).toContainText('číslo dokladu');
        expect(await blockIds(admin)).toEqual(both);
        for (const q of [`smlouva k faktuře ${number('FV', '1')}`, `smlouva k faktuře č. ${number('FV', '1')}`, `contract for invoice no. ${number('FV', '1')}`]) {
            await search(q);
            expect(await blockIds(admin), q).toEqual([ids.contract]);
            await expect(admin.locator('#documents-search-total')).toHaveText('1 související doklad');
        }

        for (const q of ['Chci najít k této faktuře smlouvu, objednávku', 'find the contract and order for this invoice']) {
            await admin.goto(`/documents/${ids.invoice}`);
            await expect(admin.getByRole('heading', { level: 2 })).toBeVisible();
            await admin.locator('#topsearch-q').fill(q);
            await admin.locator('#topsearch-q').press('Enter');
            await admin.waitForURL(/\/documents\?/);
            await expect(admin.locator('#search-context')).toContainText('V souvislosti s:');
            await expect(admin.locator('#search-context')).toContainText(number('FV', '1'));
            await expect(block(admin)).toHaveCount(2);
            expect(await blockIds(admin), q).toEqual(both);
            await expect(admin.locator('#documents-search-total')).toHaveText('2 související doklady');
        }

        await admin.goto('/documents');
        await admin.locator('#topsearch-q').fill('Chci najít k této faktuře smlouvu, objednávku');
        await admin.locator('#topsearch-q').press('Enter');
        await admin.waitForURL(/\/documents\?/);
        await expect(admin.locator('#search-context-needed')).toBeVisible();
        await expect(block(admin)).toHaveCount(0);

        await admin.goto(`/documents/${ids.invoice}`);
        await admin.locator('#related-find').click();
        await admin.waitForURL(/related_to=/);
        await expect(admin.getByText('Načítám…')).toBeHidden();
        await expect(admin.locator('#related-to'), 'milestone 24: Najít související is the filter of the list').toBeVisible();
        const rows = admin.locator('table.documents-table tbody tr');
        await expect(rows).toHaveCount(2);
        for (const id of both) await expect(rows.locator(`a[href$="/documents/${id}"]`)).toHaveCount(1);
        await admin.locator('#related-to-clear').click();
        await expect(admin.locator('#related-to')).toBeHidden();
    });

    test('SC-121 dvě objednávky se stejným číslem: vazba nevznikne, člověk vybere; ručně odebraná vazba se po přepočtu nevrátí', async () => {
        test.setTimeout(180_000);
        ids.dupA = await createDocument(admin, orderType, department, uid('Objednávka Beta'), { order_number: number('OBJ', '3') });
        ids.dupB = await createDocument(admin, orderType, department, uid('Objednávka Gama'), { order_number: number('OBJ', '3') });
        ids.ambiguous = await createDocument(admin, invoiceType, department, uid('Faktura s nejasnou objednávkou'), { order_number: number('OBJ', '3') });
        processQueue();
        await admin.goto(`/documents/${ids.ambiguous}`);
        const reference = admin.locator(`#related-references [data-reference="${number('OBJ', '3')}"]`);
        await expect(reference).toHaveAttribute('data-state', 'ambiguous');
        await expect(reference.locator('.related-candidate')).toHaveCount(2);
        await reference.locator(`[data-candidate="${ids.dupA}"]`).getByRole('button', { name: 'Propojit' }).click();
        await expect(admin.locator(`#related-panel [data-related="${ids.dupA}"]`)).toContainText('přidal(a)');
        ids.ambiguousOpen = await createDocument(admin, invoiceType, department, uid('Faktura čekající na výběr objednávky'), { order_number: number('OBJ', '3') });
        processQueue();
        await admin.goto(`/documents/${ids.ambiguousOpen}`);
        await expect(admin.locator(`#related-references [data-reference="${number('OBJ', '3')}"] .related-candidate`)).toHaveCount(2);

        await admin.goto(`/documents/${ids.invoice}`);
        await admin.locator(`#related-panel [data-related="${ids.order}"]`).getByRole('button', { name: 'Odebrat' }).click();
        await admin.locator('#confirm-dialog-ok').click();
        await expect(admin.locator(`#related-panel [data-related="${ids.order}"]`)).toHaveCount(0);
        linkDocuments([ids.invoice, ids.order]);
        expect(await relatedIds(admin, ids.invoice)).toEqual([ids.contract]);
    });

    test('SC-122 uživatel s rolí jen na faktury nepozná, že k faktuře existuje smlouva', async ({ browser }) => {
        test.setTimeout(180_000);
        const role = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)})], ['name' => ${JSON.stringify(roleName)}, 'all_types' => false, 'sees_all_documents' => true]); $role->documentTypes()->sync([App\\Models\\DocumentType::query()->where('name', ${JSON.stringify(invoiceType)})->value('id')]);`;
        execFileSync('php', ['artisan', 'tinker', '--execute', `${role} App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(invoiceOnly.email)}], ['name' => ${JSON.stringify(invoiceOnly.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });
        const viewer = await pageAs(browser, baseURL, invoiceOnly);
        const linked = await viewer.evaluate(async (id) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number; data: unknown }> } }).dms.request('GET', `/documents/${id}/related`)).data, ids.invoice);
        const plain = await viewer.evaluate(async (id) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number; data: unknown }> } }).dms.request('GET', `/documents/${id}/related`)).data, ids.late);
        expect(linked).toEqual(plain);
        await viewer.goto(`/documents/${ids.invoice}`);
        await expect(viewer.getByRole('heading', { level: 2 })).toBeVisible();
        await expect(viewer.locator('#related-chip')).toBeHidden();
        await expect(viewer.locator('#history-panel')).not.toContainText('propojení');
        const anchor = await viewer.evaluate(async (id) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number }> } }).dms.request('GET', `/documents?related_to=${id}`)).status, ids.contract);
        const missing = await viewer.evaluate(async () => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number }> } }).dms.request('GET', '/documents?related_to=999999999')).status);
        expect([anchor, missing]).toEqual([404, 404]);
        await viewer.context().close();
    });

    test('SC-124 autor přidá k faktuře související doklad dialogem a odebere ho s potvrzením; historie obou dokladů to ukazuje', async ({ browser }: { browser: Browser }) => {
        test.setTimeout(180_000);
        const invoice = await createDocument(author, invoiceType, department, uid('Faktura autora'), { invoice_number: number('FV', '4') });
        const orderName = uid('Objednávka autora');
        const order = await createDocument(author, orderType, department, orderName, { order_number: number('OBJ', '4') });
        await author.goto(`/documents/${invoice}`);
        await author.locator('#related-add-open').click();
        await author.locator('#related-add-query').fill(`"${orderName}"`);
        await author.locator('#related-add').getByRole('button', { name: 'Hledat' }).click();
        await author.locator(`#related-add-hits [data-hit="${order}"]`).getByRole('button', { name: 'Propojit' }).click();
        await expect(author.locator(`#related-panel [data-related="${order}"]`)).toBeVisible();
        await expect(author.locator('#history-panel')).toContainText('propojení dokladu');

        await author.locator(`#related-panel [data-related="${order}"]`).getByRole('button', { name: 'Odebrat' }).click();
        await expect(author.locator('#confirm-dialog')).toHaveAttribute('data-severity', 'warning');
        await author.locator('#confirm-dialog-ok').click();
        await expect(author.locator(`#related-panel [data-related="${order}"]`)).toHaveCount(0);
        await expect(author.locator('#history-panel')).toContainText('odebrání vazby');
        await author.goto(`/documents/${order}`);
        await expect(author.locator('#history-panel')).toContainText('propojení dokladu');
        await expect(author.locator('#history-panel')).toContainText('odebrání vazby');
        void browser;
    });
});

// SC-125: skutečný AI modul z modules/ai-suggest s poskytovatelem fake (jako SC-86..SC-88). Text faktury cituje objednávku
// bez štítku, který znají pravidla — odkaz najde jen modul; druhý odkaz modelu nemá oporu v textu a modul ho zahodí.
test.describe.serial('Odkazy z AI modulu', () => {
    const MODULE = path.join(ROOT, 'modules/ai-suggest');
    let admin: Page;
    let env: Record<string, string> = {};
    const processes: ChildProcess[] = [];
    let data = '';
    const id = moduleId('ai29');
    const moduleName = `AI odkazy ${id}`;
    const department = uid('Středisko AI odkazů');
    const invoiceType = uid('Faktura AI odkazy');
    const invoiceCode = code('faktura_odkazy');
    const orderType = uid('Objednávka AI odkazy');
    const orderCode = code('objednavka_odkazy');
    let orderId = 0;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        const baseURL = String(testInfo.project.use.baseURL);
        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-ai29-'));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await guardScenarioModules(admin);
        await createDepartment(admin, department);
        await createType(admin, invoiceType, invoiceCode, [{ name: 'Číslo faktury', key: 'invoice_number', type: 'Text' }]);
        await createType(admin, orderType, orderCode, [{ name: 'Číslo objednávky', key: 'order_number', type: 'Text' }]);
        await setUpLinking(admin, invoiceType, [orderType]);
        await setUpLinking(admin, orderType, []);
        orderId = await createDocument(admin, orderType, department, uid('Objednávka tonerů'), { order_number: number('OBJ', '71') });
        processQueue();

        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({ rules: [{
            contains: number('FV', '71'),
            output: {
                document_type_code: invoiceCode, department, overall_confidence: 'high', reason: 'Hlavička Faktura a číslo faktury.', summary: '',
                fields: [{ key: 'invoice_number', value: number('FV', '71'), evidence: `Číslo faktury: ${number('FV', '71')}`, confidence: 'high' }],
                references: [
                    { type_code: orderCode, number: number('OBJ', '71'), evidence: `potvrzené objednávky ${number('OBJ', '71')}` },
                    { type_code: orderCode, number: number('OBJ', '79'), evidence: `objednávky ${number('OBJ', '79')}` },
                ],
            },
        }] }));
        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        env = { AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data, CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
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
    });

    test('SC-125 AI modul najde odkaz s oporou v textu, po zatřídění vznikne vazba s původem AI modul; odkaz bez opory modul zahodí', async () => {
        test.setTimeout(300_000);
        const file = `${tag}-faktura-ai.txt`;
        dropIntoInbox(file, null, ['Faktura – daňový doklad', `Číslo faktury: ${number('FV', '71')}`, `Dodáváme na základě Vaší potvrzené objednávky ${number('OBJ', '71')} ze dne 2. 10. 2026.`, 'Celkem k úhradě: 1 210,00 Kč'].join('\n'));
        await scanInbox(admin, [file]);
        await expect.poll(async () => {
            await dispatchWebhooks();
            processQueue();
            expect(await openInboxItem(admin, file)).toBe(true);
            const notice = admin.locator('#suggestion-notice');
            return notice.waitFor({ state: 'visible', timeout: 5_000 }).then(() => notice.innerText(), () => '');
        }, { timeout: 180_000, intervals: [3000] }).toContain(`Navrženo modulem ${moduleName}`);

        await expect(admin.locator('#document-type option:checked')).toHaveText(invoiceType);
        const preview = admin.locator('#inbox-related');
        await expect(preview).toContainText('Po zatřídění se propojí s:');
        await expect(preview.locator(`[data-related="${orderId}"]`)).toBeVisible();
        await expect(preview).toContainText('které našel modul');
        await expect(preview).not.toContainText(number('OBJ', '79'));

        await admin.locator('#document-department').selectOption({ label: department });
        await admin.locator('#document-name').fill(uid('Faktura za tonery'));
        await admin.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        const invoiceId = Number(admin.url().split('/').pop());
        processQueue();

        expect(await relatedIds(admin, invoiceId)).toEqual([orderId]);
        const toOrder = admin.locator(`#related-panel [data-related="${orderId}"]`);
        await expect(toOrder.locator('.related-origin')).toContainText(`automaticky — ${moduleName}`);
        await expect(admin.locator('#related-panel')).not.toContainText(number('OBJ', '79'));
        await expect(admin.locator('#history-panel')).toContainText(`Modul ${moduleName}`);
    });
});
