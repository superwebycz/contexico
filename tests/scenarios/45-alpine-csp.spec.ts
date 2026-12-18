import { test, expect, type Browser, type Page } from '@playwright/test';
import {
    RUN, api, code, createDepartment, ensureUser, ensureUsers, fixture, loginById, processQueue, restoreLocales, scenarioEmail, setWorkflow, uid, useLocale,
    watchBrowser, type BrowserProblems, type ScenarioUser,
} from './support';

const ADMIN_PAGES = ['/dashboard', '/documents', '/documents/create', `/search?q=${RUN}`, '/approvals', '/inbox', '/inbox/import', '/document-types',
    '/document-types/create', '/departments', '/indexing', '/classification-rules', '/audit', '/users', '/roles', '/modules', '/reports', '/system', '/settings',
    '/password', '/counterparties'];
const USER_PAGES = ['/dashboard', '/documents', '/documents/create', '/approvals', '/inbox', '/counterparties', '/password'];
const stamp = RUN.slice(-6);
const PARTNER_ICO = `4${stamp}5`;

type OurCompany = { filled: boolean; ico: string; values: string[] };
type Settings = { data: { our_company: { ico: string | null; dic: string | null }[] } };
type Paged = { data: { id: number }[]; meta: { per_page: number; total: number; last_page: number } };

async function watchedPage(browser: Browser, baseURL: string, user: ScenarioUser, problems: BrowserProblems): Promise<Page> {
    const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' });
    const page = await context.newPage();
    await watchBrowser(page, problems);
    await loginById(page, user);
    return page;
}

async function walk(page: Page, uris: string[]): Promise<void> {
    for (const uri of uris) {
        const response = await page.goto(uri);
        expect(response?.status(), uri).toBe(200);
        await expect(page.locator('nav.sidebar'), uri).toBeVisible();
        await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => undefined);
        const csp = response?.headers()['content-security-policy'] ?? '';
        expect(csp, uri).not.toContain('unsafe-eval');
        expect(csp, uri).toMatch(/(^|; )script-src 'self' 'nonce-[A-Za-z0-9+/=]+'(;|$)/);
    }
}

test.describe.serial('Obrazovky na CSP buildu Alpine.js bez chyb', () => {
    const problems: BrowserProblems = { list: [] };
    const runAdmin: ScenarioUser = { name: uid('Správce CSP'), email: scenarioEmail('admin') };
    const englishAdmin: ScenarioUser = { name: uid('Administrator CSP'), email: scenarioEmail('admin-en') };
    const approver: ScenarioUser = { name: uid('Schvalovatel CSP'), email: scenarioEmail('schvalovatel') };
    const department = uid('Oddělení CSP');
    const typeName = uid('Faktura CSP');
    const roleName = uid('Role CSP');
    let adminPage: Page;
    let englishPage: Page;
    let approverPage: Page;
    let typeId = 0;
    let departmentId = 0;
    let firstDocument = 0;
    let submitted = 0;
    let ours: OurCompany = { filled: false, ico: '', values: [] };

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin', { locale: 'cs' });
        ensureUser(englishAdmin, 'admin', { locale: 'cs' });
        ensureUsers([approver], { locale: 'cs' });
        adminPage = await watchedPage(browser, baseURL, runAdmin, problems);
        englishPage = await watchedPage(browser, baseURL, englishAdmin, problems);
        approverPage = await watchedPage(browser, baseURL, approver, problems);

        const settings = await api<Settings>(adminPage, 'GET', '/admin/settings');
        expect(settings.status, 'GET /api/admin/settings').toBe(200);
        const rows = settings.data.data.our_company;
        ours = {
            filled: rows.length > 0,
            ico: rows.find((row) => row.ico !== null)?.ico ?? '',
            values: rows.flatMap((row) => [row.ico, row.dic]).filter((value): value is string => value !== null),
        };
        expect(ours.values.map((value) => value.replace(/^CZ/, '')), `IČO běhu ${PARTNER_ICO} je číslo Naší firmy instance.`).not.toContain(PARTNER_ICO);
        const taken = await api<{ data: { id: number }[] }>(adminPage, 'GET', `/counterparties?q=${PARTNER_ICO}`);
        expect(taken.status).toBe(200);
        expect(taken.data.data, `IČO běhu ${PARTNER_ICO} už na instanci patří protistraně.`).toEqual([]);

        await createDepartment(adminPage, department);
        await setWorkflow(adminPage, department, [{ name: uid('Schválení CSP'), approvers: [approver.name] }]);
        const departments = await api<{ data: { id: number; name: string }[] }>(adminPage, 'GET', '/departments');
        departmentId = departments.data.data.find((item) => item.name === department)?.id ?? 0;
        expect(departmentId, department).toBeGreaterThan(0);
        const type = await api<{ data: { id: number } }>(adminPage, 'POST', '/document-types', {
            name: typeName, code: code('faktura_csp'), counterparties: true,
            fields: [
                { name: 'Číslo faktury', key: 'invoice_number', data_type: 'text', required: false },
                { name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false },
                { name: 'IČO odběratele', key: 'customer_ico', data_type: 'text', required: false },
            ],
        });
        expect(type.status, `POST /api/document-types: ${JSON.stringify(type.data)}`).toBe(201);
        typeId = type.data.data.id;
        expect(problems.list, 'chyby Alpine, porušení CSP, chyby skriptů nebo serveru při přípravě').toEqual([]);
    });

    test.beforeEach(() => {
        problems.list.length = 0;
    });

    test.afterEach(() => {
        expect(problems.list, 'chyby Alpine, porušení CSP, chyby skriptů nebo serveru').toEqual([]);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        for (const page of [approverPage, englishPage, adminPage]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-227 správce projde všechny obrazovky česky a anglicky; hlavička bez unsafe-eval, žádná chyba Alpine ani porušení CSP', async () => {
        test.setTimeout(300_000);
        await walk(adminPage, ADMIN_PAGES);
        await useLocale(englishPage, 'en');
        await expect(englishPage.locator('html')).toHaveAttribute('lang', 'en');
        await walk(englishPage, ADMIN_PAGES);
    });

    test('SC-228 doklad běhu: formulář s poli, detail s náhledem PDF a dialogem souvisejících, úprava; seznam s filtrem, stránkováním a výběrem', async () => {
        test.setTimeout(300_000);
        const page = adminPage;
        await page.goto('/documents/create');
        await page.locator('#document-type').selectOption({ label: typeName });
        await page.locator('#document-name').fill(uid('Doklad CSP'));
        await page.locator('#document-department').selectOption({ label: department });
        await page.locator('#meta-invoice_number').fill(`FV-${stamp}`);
        await page.locator('#meta-supplier_ico').fill(PARTNER_ICO);
        if (ours.ico !== '') await page.locator('#meta-customer_ico').fill(ours.ico);
        await page.locator('#document-files').setInputFiles(fixture('sample.pdf'));
        await page.getByRole('button', { name: 'Uložit' }).click();
        await page.waitForURL(/\/documents\/\d+$/);
        firstDocument = Number(page.url().split('/').pop());
        await expect(page.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/, { timeout: 30_000 });

        await page.locator('#related-add-open').click();
        await expect(page.locator('#related-add')).toBeVisible();
        await page.locator('#related-add-query').fill(`zzz${stamp}`);
        await page.locator('#related-add').getByRole('button', { name: 'Zavřít' }).click();
        await expect(page.locator('#related-add')).toBeHidden();

        await page.goto(`/documents/${firstDocument}/edit`);
        await expect(page.locator('#meta-invoice_number')).toHaveValue(`FV-${stamp}`);
        await page.locator('#meta-invoice_number').fill(`FV-${stamp}-A`);
        await page.getByRole('button', { name: 'Uložit' }).click();
        await page.waitForURL(/\/documents\/\d+$/);

        const listed = await api<Paged>(page, 'GET', `/documents?document_type_id=${typeId}`);
        const pending = await api<Paged>(approverPage, 'GET', '/approvals/pending');
        expect(listed.status).toBe(200);
        expect(pending.status).toBe(200);
        submitted = Math.max(listed.data.meta.per_page, pending.data.meta.per_page) + 1;
        for (let index = 1; index <= submitted; index += 1) {
            const created = await api<{ data: { id: number } }>(page, 'POST', '/documents', {
                document_type_id: typeId, department_id: departmentId, name: uid('Doklad CSP ke schválení'), metadata: { invoice_number: `FV-${stamp}-${index}` },
            });
            expect(created.status, `POST /api/documents: ${JSON.stringify(created.data)}`).toBe(201);
            const answer = await api(page, 'POST', `/documents/${created.data.data.id}/submit`);
            expect(answer.status, `POST /api/documents/${created.data.data.id}/submit: ${JSON.stringify(answer.data)}`).toBe(200);
        }

        await page.goto('/documents');
        await page.locator('#filter-type').selectOption({ label: typeName });
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        const pager = page.locator('.pager').last();
        await expect(pager).toContainText('Strana 1 z 2');
        await pager.getByRole('button', { name: 'Další' }).click();
        await expect(pager).toContainText('Strana 2 z 2');
        await pager.getByRole('button', { name: 'Předchozí' }).click();
        await expect(pager).toContainText('Strana 1 z 2');
        await page.locator('#documents-select-page').check();
        await page.locator('#documents-batch-department').click();
        await expect(page.locator('#batch-dialog')).toBeVisible();
        await page.locator('#batch-dialog-close').click();
        await expect(page.locator('#batch-dialog')).toBeHidden();
        await page.locator('#documents-select-page').uncheck();
    });

    test('SC-229 schvalovatel otevře z Přehledu dlaždici Ke schválení a listuje stránkami', async () => {
        const page = approverPage;
        await page.goto('/dashboard');
        const card = page.locator('a.card[href$="/approvals"]');
        await expect(card).toContainText(String(submitted));
        await card.click();
        await page.waitForURL(/\/approvals$/);
        const pager = page.locator('.pager');
        await expect(pager).toContainText('Strana 1 z 2');
        await pager.getByRole('button', { name: 'Další' }).click();
        await expect(pager).toContainText('Strana 2 z 2');
        await pager.getByRole('button', { name: 'Předchozí' }).click();
        await expect(pager).toContainText('Strana 1 z 2');
    });

    test('SC-230 správce v Uživatelích a Rolích: filtry a dialogy bez uložení, nová role běhu', async () => {
        const page = adminPage;
        await page.goto('/users');
        await page.locator('#users-q').fill(approver.name);
        const row = page.locator('#users-table tbody tr').filter({ hasText: approver.name });
        await expect(row).toHaveCount(1);
        await page.locator('#users-active').selectOption('1');
        await expect(row).toHaveCount(1);
        await page.locator('#users-role').selectOption({ label: 'Scénáře – jen vlastní doklady' });
        await expect(row).toHaveCount(1);
        await row.getByRole('button', { name: 'Upravit uživatele' }).click();
        await expect(page.locator('#user-editor')).toBeVisible();
        await page.locator('#user-editor').getByRole('button', { name: 'Zrušit' }).click();
        await expect(page.locator('#user-editor')).toBeHidden();
        await row.getByRole('button', { name: 'Deaktivovat' }).click();
        await expect(page.locator('#deactivate-submit')).toBeVisible();
        await page.locator('#deactivate-submit ~ button.secondary').click();
        await expect(page.locator('#deactivate-submit')).toBeHidden();
        await expect(row.locator('.badge')).toHaveText('Aktivní');
        await page.locator('#user-new').click();
        await expect(page.locator('#user-editor')).toBeVisible();
        await page.locator('#user-editor').getByRole('button', { name: 'Zrušit' }).click();
        await expect(page.locator('#user-editor')).toBeHidden();

        await page.goto('/roles');
        await page.locator('#role-new').click();
        await expect(page.locator('#role-editor')).toBeVisible();
        await page.locator('#role-name').fill(roleName);
        await page.locator('#role-selected-types').check();
        await page.locator(`#role-types label[data-type="${typeId}"] input`).check();
        await page.locator('#role-editor').getByRole('button', { name: 'Uložit' }).click();
        await expect(page.locator('#role-editor')).toBeHidden();
        const roleRow = page.locator('tr').filter({ hasText: roleName });
        await expect(roleRow).toHaveCount(1);
        await roleRow.getByRole('button', { name: 'Upravit roli' }).click();
        await expect(page.locator('#role-name')).toHaveValue(roleName);
        await page.locator('#role-editor').getByRole('button', { name: 'Zrušit' }).click();
        await expect(page.locator('#role-editor')).toBeHidden();
    });

    test('SC-231 protistrana běhu: hledání v registru, pojmenování, přejmenování a dialog sloučení bez sloučení', async () => {
        test.skip(!ours.filled, 'Naše firma instance je prázdná — protistrany se bez ní nepočítají a scénář Naši firmu nemění.');
        test.setTimeout(240_000);
        const page = adminPage;
        processQueue();
        let partyId = 0;
        await expect.poll(async () => {
            const found = await api<{ data: { id: number }[] }>(page, 'GET', `/counterparties?q=${PARTNER_ICO}`);
            partyId = found.data.data.length === 1 ? found.data.data[0].id : 0;
            return partyId;
        }, { timeout: 90_000, intervals: [1000, 2000, 5000], message: `protistrana s IČO běhu ${PARTNER_ICO}` }).toBeGreaterThan(0);

        await page.goto('/counterparties');
        await page.locator('#counterparties-q').fill(PARTNER_ICO);
        const row = page.locator(`#counterparties-table tr[data-counterparty="${partyId}"]`);
        await expect(row).toHaveCount(1);
        await page.locator('#counterparties-without-documents').check();
        await expect(row).toHaveCount(0);
        await page.locator('#counterparties-without-documents').uncheck();
        await expect(row).toHaveCount(1);

        await page.goto(`/counterparties/${partyId}`);
        const partner = uid('Partner CSP');
        await expect(page.locator('#counterparty-naming')).toBeVisible();
        await page.locator('#counterparty-name').fill(partner);
        await page.locator('#counterparty-name-save').click();
        await expect(page.locator('#counterparty-title')).toHaveText(partner);
        await page.locator('#counterparty-rename').click();
        await expect(page.locator('#counterparty-naming')).toBeVisible();
        await page.locator('#counterparty-name-cancel').click();
        await expect(page.locator('#counterparty-naming')).toBeHidden();
        await page.locator('#counterparty-merge').click();
        await expect(page.locator('#counterparty-merge-dialog')).toBeVisible();
        await page.locator('#counterparty-merge-query').fill(`zzz${stamp}`);
        await page.locator('#counterparty-merge-dialog').getByRole('button', { name: 'Zrušit' }).click();
        await expect(page.locator('#counterparty-merge-dialog')).toBeHidden();
    });

    test('SC-232 schvalovatel: obrazovky uživatele, změna hesla s chybným heslem a odhlášení', async () => {
        const page = approverPage;
        await walk(page, USER_PAGES);
        await page.goto('/password');
        await page.locator('#current-password').fill('nespravne-heslo');
        await page.locator('#new-password').fill('Nove-heslo-CSP-2026');
        await page.locator('#confirm-password').fill('Nove-heslo-CSP-2026');
        await page.getByRole('button', { name: 'Změnit heslo' }).click();
        await expect(page.locator('#password-form .field-error').first()).toBeVisible();
        await page.goto('/dashboard');
        await page.getByRole('link', { name: 'Odhlásit' }).click();
        await page.waitForURL(/\/login/);
        await expect(page.locator('#login-submit')).toBeVisible();
    });
});
