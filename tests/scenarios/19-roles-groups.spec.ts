import { test, expect, type Browser, type Page } from '@playwright/test';
import {
    code, confirmDialog, createDepartment, createDocument, createType, decide, dropIntoInbox, ensureUser, guardScenarioInbox, inApprovals, login, openInboxItem, pageAs, result, row,
    scanInbox, scenarioEmail, searchFor, setWorkflow, submitForApproval, uid, usersRow, type ScenarioUser,
} from './support';

// Milník 14 (SC-100 až SC-104; SC-99 patří tlačítku „Zatřídit a odeslat ke schválení“). Scénář si zakládá vlastní
// typy, skupiny, role a uživatele s kódem běhu; nikdy nemění systémové role Správce a Uživatel ani skutečná data.

test.describe.serial('Role a skupiny v menu', () => {
    let admin: Page;
    let baseURL: string;
    let browserRef: Browser;
    const pages: Page[] = [];

    const department = uid('Oddělení rolí');
    const invoiceType = uid('Faktura rolí');
    const creditType = uid('Dobropis rolí');
    const contractType = uid('Smlouva rolí');
    const invoices = uid('Faktury');
    const contracts = uid('Smlouvy');
    const referent = uid('Referent');
    const leader = uid('Vedoucí');
    const mailroom = uid('Podatelna');
    const franta: ScenarioUser = { name: uid('Franta Omáčka'), email: scenarioEmail('franta') };
    const pepa: ScenarioUser = { name: uid('Pepa Novák'), email: scenarioEmail('pepa') };
    const adminInvoice = uid('Faktura od správce');
    const secretContract = uid('Smlouva krokusovník');
    let secretContractId = 0;

    async function as(user: ScenarioUser): Promise<Page> {
        const page = await pageAs(browserRef, baseURL, user);
        pages.push(page);
        return page;
    }

    async function assignGroup(typeName: string, group: string): Promise<void> {
        const typeRow = admin.locator('#types-panel tbody tr').filter({ hasText: typeName });
        await admin.goto('/document-types');
        await typeRow.getByRole('link', { name: 'Upravit' }).click();
        await expect(admin.locator('#type-name')).toHaveValue(typeName);
        await admin.locator('#type-group').selectOption({ label: group });
        await admin.getByRole('button', { name: 'Uložit', exact: true }).click();
        await admin.waitForURL(/\/document-types$/);
        await expect(typeRow).toContainText(group);
    }

    async function createRole(name: string, groups: string[], processesInbox = false): Promise<void> {
        await admin.goto('/roles');
        await admin.locator('#role-new').click();
        await admin.locator('#role-name').fill(name);
        await admin.locator('#role-selected-types').check();
        for (const group of groups) {
            await admin.locator('#role-types .role-type-group').filter({ hasText: group }).getByRole('button', { name: 'Vybrat celou skupinu' }).click();
        }
        if (processesInbox) {
            await admin.locator('#role-inbox').check();
        }
        await expect(admin.locator('#role-menu-preview li li')).toHaveText(groups);
        await admin.locator('#role-editor').getByRole('button', { name: 'Uložit' }).click();
        await expect(admin.locator('.success')).toHaveText('Role byla vytvořena.');
        await expect(row(admin, name)).toContainText(groups.length === 1 ? invoiceType : contractType);
    }

    async function setRole(user: ScenarioUser, role: string): Promise<void> {
        const found = await usersRow(admin, user.name);
        await found.getByRole('button', { name: 'Upravit' }).click();
        await admin.locator('#user-role').selectOption({ label: role });
        await admin.locator('#user-editor').getByRole('button', { name: 'Uložit' }).click();
        await expect(admin.locator('#users-table tbody tr').filter({ hasText: user.name })).toContainText(role);
    }

    async function menuGroups(page: Page): Promise<string[]> {
        await page.goto('/dashboard');
        await expect(page.locator('#nav-documents')).toBeVisible();
        return page.locator('nav.sidebar a.sub').allTextContents();
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        browserRef = browser;
        ensureUser(franta);
        ensureUser(pepa);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        for (const [name, prefix] of [[invoiceType, 'faktura'], [creditType, 'dobropis'], [contractType, 'smlouva']]) {
            await createType(admin, name, code(prefix), [{ name: 'Číslo', key: 'number', type: 'Text', required: true }]);
        }
    });

    test.afterAll(async () => {
        for (const page of [admin, ...pages]) {
            await page.context().close();
        }
    });

    test('SC-100 správce založí skupiny Faktury a Smlouvy, zařadí do nich vlastní typy a roli Referent jen se skupinou Faktury; náhled menu ukáže jen Faktury, Správce nelze upravit', async () => {
        await admin.goto('/document-types?tab=groups');
        for (const group of [invoices, contracts]) {
            await admin.locator('#group-name').fill(group);
            await admin.getByRole('button', { name: 'Přidat skupinu' }).click();
            await expect(admin.locator('#groups-table tbody tr').filter({ hasText: group })).toBeVisible();
        }
        await assignGroup(invoiceType, invoices);
        await assignGroup(creditType, invoices);
        await assignGroup(contractType, contracts);
        await admin.goto('/document-types?tab=groups');
        await expect(admin.locator('#groups-table tbody tr').filter({ hasText: invoices })).toContainText(invoiceType);
        await expect(admin.locator('#groups-table tbody tr').filter({ hasText: invoices })).toContainText(creditType);

        await createRole(referent, [invoices]);
        await createRole(leader, [invoices, contracts]);
        const system = admin.locator('#roles-table tbody tr').filter({ hasText: 'Správce' }).first();
        await expect(system).toContainText('nelze ji upravit ani smazat');
        await expect(system.getByRole('button', { name: 'Upravit' })).toBeHidden();
    });

    test('SC-101 Referent vidí pod Dokumenty jen Faktury (oba typy i doklad jiného autora), smlouvu nenajde v seznamu, hledání ani přímou adresou a nový doklad smlouvu nenabídne', async () => {
        await setRole(franta, referent);
        await createDocument(admin, invoiceType, department, adminInvoice, { number: 'F-101' });
        secretContractId = await createDocument(admin, contractType, department, secretContract, { number: 'S-101' });

        const user = await as(franta);
        expect(await menuGroups(user)).toEqual([invoices]);
        await user.locator('nav.sidebar a.sub', { hasText: invoices }).click();
        await expect(user.locator('#documents-title')).toHaveText(invoices);
        await expect(user.locator('#filter-type option')).toHaveText(['Vše', creditType, invoiceType]);
        await expect(user.locator('tbody tr').filter({ hasText: adminInvoice })).toBeVisible();

        await user.goto('/documents');
        await expect(user.locator('tbody tr').filter({ hasText: adminInvoice })).toBeVisible();
        await expect(user.locator('tbody tr').filter({ hasText: secretContract })).toHaveCount(0);
        await searchFor(user, 'krokusovník');
        await expect(result(user, secretContract)).toHaveCount(0);
        await user.goto(`/documents/${secretContractId}`);
        await expect(user.locator('.error')).toHaveText('Doklad nebyl nalezen.');
        await user.goto('/documents/create');
        await expect(user.locator('#document-type option', { hasText: contractType })).toHaveCount(0);
        await expect(user.locator('#document-type')).toContainText(invoiceType);
    });

    test('SC-102 Vedoucí vidí pod Dokumenty obě skupiny; po změně role na Referent vidí po obnovení stránky jen Faktury, bez odhlášení', async () => {
        await setRole(pepa, leader);
        const user = await as(pepa);
        expect(await menuGroups(user)).toEqual([invoices, contracts]);

        await setRole(pepa, referent);
        await user.reload();
        await expect(user.locator('header .user')).toContainText(pepa.name);
        expect(await menuGroups(user)).toEqual([invoices]);
    });

    test('SC-103 Referent jako schvalovatel smlouvy mimo svou roli ji vidí v Ke schválení a v detailu a schválí ji, v menu skupin ani v hledání ji nevidí', async () => {
        const name = uid('Smlouva ke schválení šafránovník');
        await setWorkflow(admin, department, [{ name: 'Referent', approvers: [franta.name] }]);
        const id = await createDocument(admin, contractType, department, name, { number: 'S-103' });
        await submitForApproval(admin, id);

        const user = await as(franta);
        expect(await inApprovals(user, name)).toBe(true);
        await decide(user, id, 'Schválit');
        await expect(user.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();

        expect(await menuGroups(user)).toEqual([invoices]);
        await user.goto('/documents');
        await expect(user.locator('tbody tr').filter({ hasText: name })).toHaveCount(0);
        await searchFor(user, 'šafránovník');
        await expect(result(user, name)).toHaveCount(0);
    });

    test('SC-104 role s uživatelem nejde smazat, po přesunu ano; bez „Zpracovává příchozí“ není Příchozí v menu a zatřídit lze jen do povoleného typu', async () => {
        await admin.goto('/roles');
        await admin.locator('#roles-table tbody tr').filter({ hasText: referent }).getByRole('button', { name: 'Smazat' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('.error')).toContainText('Roli nelze smazat: má 2 uživatele.');
        await expect(admin.locator('#role-users-link')).toBeVisible();

        await createRole(mailroom, [invoices], true);
        await setRole(franta, mailroom);
        await setRole(pepa, leader);
        await admin.goto('/roles');
        await admin.locator('#roles-table tbody tr').filter({ hasText: referent }).getByRole('button', { name: 'Smazat' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('.success')).toHaveText('Role byla smazána.');
        await expect(admin.locator('#roles-table tbody tr').filter({ hasText: referent })).toHaveCount(0);

        const leaderPage = await as(pepa);
        await leaderPage.goto('/dashboard');
        await expect(leaderPage.locator('#nav-documents')).toBeVisible();
        await expect(leaderPage.locator('#nav-inbox')).toBeHidden();
        expect((await leaderPage.goto('/inbox'))?.status()).toBe(403);

        const file = uid('role-prichozi').replace(/\s+/g, '-') + '.pdf';
        dropIntoInbox(file, 'search-text.pdf');
        await scanInbox(admin, [file]);
        expect(await openInboxItem(admin, file)).toBe(true);
        await admin.locator('#inbox-assign-user').selectOption({ label: pepa.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assign-error')).toHaveText('Role tohoto uživatele nezpracovává příchozí položky — položku by neviděl.');
        await admin.locator('#inbox-assign-user').selectOption({ label: franta.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(franta.name);
        const itemId = Number(admin.url().split('/').pop());

        const clerk = await as(franta);
        await clerk.goto('/dashboard');
        await expect(clerk.locator('#nav-inbox')).toBeVisible();
        expect(await openInboxItem(clerk, file)).toBe(true);
        await expect(clerk.locator('#document-type')).toContainText(invoiceType);
        await expect(clerk.locator('#document-type option', { hasText: contractType })).toHaveCount(0);
        const contractTypeId = await admin.evaluate(async (typeName) => {
            const dms = (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: { data: { id: number; name: string }[] } }> } }).dms;
            return (await dms.request('GET', '/document-types')).data.data.find((type) => type.name === typeName)?.id ?? 0;
        }, contractType);
        const departmentId = await admin.evaluate(async (name) => {
            const dms = (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: { data: { id: number; name: string }[] } }> } }).dms;
            return (await dms.request('GET', '/departments')).data.data.find((d) => d.name === name)?.id ?? 0;
        }, department);
        const refused = await clerk.evaluate(async ([id, typeId, departmentIdArg]) => {
            const dms = (window as unknown as { dms: { request: (m: string, p: string, b: unknown) => Promise<{ status: number; data: { errors?: Record<string, string[]> } }> } }).dms;
            const r = await dms.request('POST', '/inbox/' + id + '/convert', { name: 'Pokus', document_type_id: typeId, department_id: departmentIdArg, metadata: { number: 'X' } });
            return [r.status, (r.data.errors?.document_type_id ?? [''])[0]];
        }, [itemId, contractTypeId, departmentId] as const);
        expect(refused).toEqual([422, 'Tento typ dokumentu vaše role nepovoluje.']);
    });
});
