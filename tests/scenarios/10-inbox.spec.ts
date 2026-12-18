import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import {
    PEOPLE, SCENARIO_INBOX, archived, code, confirmDialog, createDepartment, createDocument, createType, dropIntoInbox, ensureUsers, guardScenarioInbox,
    inApprovals, inboxCard, login, openInboxItem, pageAs, processQueue, result, scanInbox, searchFor, setWorkflow, uid,
} from './support';

test.describe.serial('Import z adresáře a příchozí položky', () => {
    let admin: Page;
    let author: Page;
    let stranger: Page;
    let chief: Page;
    let baseURL: string;

    const department = uid('Příchozí');
    const approvalDepartment = uid('Příchozí ke schválení');
    const typeName = uid('Smlouva z adresáře');
    const run = uid('beh').replace(/\W+/g, '-');
    const fileName = (prefix: string, extension = 'pdf') => `${prefix}-${run}.${extension}`;

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers(Object.values(PEOPLE));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        await createDepartment(admin, approvalDepartment);
        await setWorkflow(admin, approvalDepartment, [{ name: 'Vedoucí', approvers: [PEOPLE.chief.name] }]);
        await createType(admin, typeName, code('prichozi'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        [author, stranger, chief] = await Promise.all([PEOPLE.author, PEOPLE.stranger, PEOPLE.chief].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const page of [admin, author, stranger, chief]) {
            await page.context().close();
        }
    });

    async function takeOver(name: string, fixtureName: string | null, content?: string): Promise<void> {
        dropIntoInbox(name, fixtureName, content);
        await scanInbox(admin, [name]);
    }

    async function assignToAuthor(name: string): Promise<void> {
        expect(await openInboxItem(admin, name)).toBe(true);
        await admin.locator('#inbox-assign-user').selectOption({ label: PEOPLE.author.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(PEOPLE.author.name);
    }

    test('SC-42 oprava hledání: slovo z názvu a kontrolní slovo jen z přílohy najdou doklad společně, chybějící druhé slovo v uvozovkách ne', async () => {
        const name = uid('Smlouva hledání napříč');
        await createDocument(author, typeName, department, name, { contract_number: 'N-1' }, ['search-text.pdf']);
        processQueue();

        await searchFor(author, 'Smlouva borůvkovník', { department, literal: true });
        await expect(result(author, name)).toBeVisible();
        await searchFor(author, 'Smlouva "neexistujícíslovozz"', { department });
        await expect(result(author, name)).toHaveCount(0);
    });

    test('SC-43 admin vloží PDF a spustí sken: položka je nová, originál zmizel z kořene a leží v _zpracovano/RRRR/MM', async () => {
        const name = fileName('prichozi');
        await takeOver(name, 'search-text.pdf');

        expect(fs.existsSync(path.join(SCENARIO_INBOX, name))).toBe(false);
        expect(archived('_zpracovano', name)).toHaveLength(1);
        expect(await openInboxItem(admin, name)).toBe(true);
        await expect(admin.locator('#inbox-status-badge')).toHaveText('Nová');
        await expect(admin.locator('#preview-pdf')).toBeVisible();
    });

    test('SC-44 soubor s příponou .pdf, ale jiným obsahem skončí v _odmitnuto a admin vidí srozumitelnou chybu', async () => {
        const name = fileName('spatny');
        await takeOver(name, 'program.exe');

        expect(archived('_odmitnuto', name)).toHaveLength(1);
        expect(archived('_zpracovano', name)).toHaveLength(0);
        const row = admin.locator('#inbox-failed tbody tr').filter({ hasText: name });
        await expect(row).toContainText('Nepovolený typ souboru');
        await expect(row).toContainText('archivu odmítnutých');
        expect(await openInboxItem(admin, name)).toBe(false);
        expect(await openInboxItem(admin, name, 'failed')).toBe(true);
    });

    test('SC-45 přiřazená položka je vidět přiřazenému uživateli a karta mu přičte jedničku; cizí ji nevidí ani přímou adresou', async () => {
        const name = fileName('prirazena');
        await takeOver(name, 'search-text.pdf');
        const before = await inboxCard(author);

        await assignToAuthor(name);
        const itemUrl = admin.url();

        expect(await inboxCard(author)).toBe(before + 1);
        await expect(author.locator('#nav-inbox .count')).toHaveText(String(before + 1));
        expect(await openInboxItem(author, name)).toBe(true);
        expect(await openInboxItem(stranger, name)).toBe(false);
        await stranger.goto(itemUrl);
        await expect(stranger.locator('.error')).toHaveText('Příchozí položka neexistuje nebo k ní nemáte přístup.');
    });

    test('SC-46 přiřazený uživatel položku zatřídí: vznikne koncept s přílohou a hledání najde kontrolní slovo ze souboru', async () => {
        const name = fileName('zatrideni');
        const documentName = uid('Smlouva z příchozí');
        await takeOver(name, 'search-text.pdf');
        await assignToAuthor(name);

        expect(await openInboxItem(author, name)).toBe(true);
        await author.locator('#document-type').selectOption({ label: typeName });
        await author.locator('#document-department').selectOption({ label: department });
        await author.locator('#document-name').fill(documentName);
        await author.locator('#meta-contract_number').fill('PR-46');
        await author.getByRole('button', { name: 'Zatřídit', exact: true }).click();

        await author.waitForURL(/\/documents\/\d+$/);
        await expect(author.getByRole('heading', { name: documentName })).toBeVisible();
        await expect(author.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
        await expect(author.locator('tbody tr').filter({ hasText: name })).toBeVisible();
        expect(await openInboxItem(author, name, 'converted')).toBe(true);
        await expect(author.locator('#inbox-status-badge')).toHaveText('Zatříděná');

        processQueue();
        await searchFor(author, 'borůvkovník', { department });
        await expect(result(author, documentName)).toBeVisible();
    });

    test('SC-47 chybějící povinné metadatum zatřídění zastaví a položka zůstane nová; zahodit smí jen admin', async () => {
        const name = fileName('neuplna');
        await takeOver(name, 'search-text.pdf');
        await assignToAuthor(name);

        expect(await openInboxItem(author, name)).toBe(true);
        await author.locator('#document-type').selectOption({ label: typeName });
        await author.locator('#document-department').selectOption({ label: department });
        await author.locator('#meta-contract_number').evaluate((input: HTMLInputElement) => input.removeAttribute('required'));
        await author.getByRole('button', { name: 'Zatřídit', exact: true }).click();
        await expect(author.locator('.field-error').filter({ hasText: /Číslo smlouvy/ })).toBeVisible();
        await author.reload();
        await expect(author.locator('#inbox-status-badge')).toHaveText('Nová');

        await expect(author.getByRole('button', { name: 'Zahodit' })).toHaveCount(0);
        const itemId = Number(author.url().split('/').pop());
        const status = await author.evaluate(async (id) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number }> } }).dms.request('POST', `/inbox/${id}/discard`)).status, itemId);
        expect(status).toBe(403);

        expect(await openInboxItem(admin, name)).toBe(true);
        await admin.getByRole('button', { name: 'Zahodit' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('#inbox-status-badge')).toHaveText('Zahozená');
        expect(await openInboxItem(admin, name)).toBe(false);
        expect(await openInboxItem(admin, name, 'discarded')).toBe(true);
    });

    test('SC-48 opakovaný sken nic nepřidá; stejný obsah vložený znovu je nová položka s označením pravděpodobný duplikát', async () => {
        const content = `Jedinečný obsah běhu ${run}\nKontrolní text pro duplikát.\n`;
        const first = fileName('original', 'txt');
        await takeOver(first, null, content);
        const counts = async () => (await admin.evaluate(async () => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: { data: { counts: Record<string, number> } } }> } }).dms.request('GET', '/admin/inbox/status')).data.data.counts));
        const before = await counts();

        await scanInbox(admin);
        expect(await counts()).toEqual(before);

        expect(await openInboxItem(admin, first)).toBe(true);
        await expect(admin.locator('.badge.duplicate')).toBeHidden();
        const second = fileName('kopie', 'txt');
        await takeOver(second, null, content);
        expect(await openInboxItem(admin, second)).toBe(true);
        await expect(admin.locator('.badge.duplicate')).toBeVisible();
        await expect(admin.locator('#inbox-status-badge')).toHaveText('Nová');
    });

    test('SC-49 skryté a dočasné soubory i podadresář zůstanou netknuté, běžný soubor vedle nich se převezme', async () => {
        const ignored = [`.skryty-${run}.pdf`, fileName('stahuje', 'pdf.part'), fileName('docasny', 'tmp')];
        const directory = path.join(SCENARIO_INBOX, `podadresar-${run}`);
        for (const name of ignored) dropIntoInbox(name, 'search-text.pdf');
        fs.mkdirSync(directory);
        fs.copyFileSync(path.join(SCENARIO_INBOX, ignored[0]), path.join(directory, 'vnoreny.pdf'));
        const normal = fileName('bezny');

        try {
            await takeOver(normal, 'search-text.pdf');

            for (const name of ignored) expect(fs.existsSync(path.join(SCENARIO_INBOX, name))).toBe(true);
            expect(fs.existsSync(path.join(directory, 'vnoreny.pdf'))).toBe(true);
            expect(await openInboxItem(admin, normal)).toBe(true);
            for (const name of ignored) expect(await openInboxItem(admin, name)).toBe(false);
        } finally {
            for (const name of ignored) fs.rmSync(path.join(SCENARIO_INBOX, name), { force: true });
            fs.rmSync(directory, { recursive: true, force: true });
        }
    });

    test('SC-99 přiřazený uživatel položku zatřídí a rovnou odešle ke schválení: bez workflow oddělení se nezatřídí nic, s workflow je doklad hned u vedoucího v Ke schválení', async () => {
        const name = fileName('ke-schvaleni');
        const documentName = uid('Smlouva rovnou ke schválení');
        await takeOver(name, 'search-text.pdf');
        await assignToAuthor(name);
        await expect(admin.locator('#inbox-assign')).toContainText('Schvalovatele dokladu tím nevybíráte');

        expect(await openInboxItem(author, name)).toBe(true);
        await author.locator('#document-type').selectOption({ label: typeName });
        await author.locator('#document-department').selectOption({ label: department });
        await author.locator('#document-name').fill(documentName);
        await author.locator('#meta-contract_number').fill('PR-99');
        await author.getByRole('button', { name: 'Zatřídit a odeslat ke schválení' }).click();
        await expect(author.locator('#inbox-convert-workflow')).toHaveText('Oddělení dokladu nemá schvalovací workflow, doklad nelze odeslat ke schválení.');
        await expect(author).toHaveURL(/\/inbox\/\d+$/);

        await author.locator('#document-department').selectOption({ label: approvalDepartment });
        await author.getByRole('button', { name: 'Zatřídit a odeslat ke schválení' }).click();
        await expect(author.locator('#inbox-submitted')).toContainText(/Doklad #\d+ je zatříděný a odeslaný ke schválení\./);
        expect(await openInboxItem(author, name, 'converted')).toBe(true);
        await expect(author.locator('#inbox-status-badge')).toHaveText('Zatříděná');

        expect(await inApprovals(chief, documentName)).toBe(true);
        await chief.getByRole('link', { name: documentName, exact: true }).click();
        await expect(chief.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
    });
});
