import { test, expect, type Browser, type Page } from '@playwright/test';
import {
    PEOPLE, SCENARIO_PASSWORD, confirmDeactivation, createDepartment, createDocument, createRule, createType, code, deactivateUser, decide, deleteRule, dropIntoInbox, ensureUser,
    ensureUsers, guardScenarioInbox, login, openDocument, openInboxItem, pageAs, processQueue, scanInbox, scenarioEmail, setFieldRules, setFourEyes, setWorkflow, submitForApproval,
    uid, usersRow, type ScenarioUser,
} from './support';

// Milník 8 (SC-60 až SC-72). Scénáře zakládají vlastní uživatele scenario.<běh>.<jméno>@example.test
// a nikdy nedeaktivují ani nemění skutečné účty (zadání M8, A4).

async function freshPage(browser: Browser, baseURL: string): Promise<Page> {
    return (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' })).newPage();
}

async function loginFails(page: Page, email: string, password: string, message: string): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Přihlásit' }).click();
    await expect(page.locator('.error')).toHaveText(message);
}

test.describe.serial('Uživatelé a audit', () => {
    let admin: Page;
    let author: Page;
    let baseURL: string;

    const newcomer: ScenarioUser = { name: uid('Nováček'), email: scenarioEmail('novacek') };
    const leaving: ScenarioUser = { name: uid('Odcházející'), email: scenarioEmail('odchazejici') };
    const helper: ScenarioUser = { name: uid('Pomocník'), email: scenarioEmail('pomocnik') };
    const secondAdmin: ScenarioUser = { name: uid('Druhý správce'), email: scenarioEmail('spravce') };
    const department = uid('Oddělení uživatelů');
    const typeName = uid('Smlouva uživatelů');
    const newPassword = 'Vlastni-heslo-2026';

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.stranger, leaving, helper]);
        ensureUser(secondAdmin, 'admin');
        admin = await freshPage(browser, baseURL);
        await login(admin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('uzivatele'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
    });

    test.afterAll(async () => {
        for (const page of [admin, author]) await page.context().close();
    });

    test('SC-60 správce vytvoří uživatele, dočasné heslo se ukáže jednou, uživatel si ho musí změnit a staré pak nefunguje', async ({ browser }) => {
        await admin.goto('/users');
        await admin.locator('#user-new').click();
        await admin.locator('#user-name').fill(newcomer.name);
        await admin.locator('#user-email').fill(newcomer.email);
        await admin.getByRole('button', { name: 'Uložit' }).click();
        const shown = admin.locator('#temporary-password-value');
        await expect(shown).toHaveText(/^[A-Za-z0-9]{16}$/);
        const temporary = (await shown.textContent()) ?? '';
        await admin.reload();
        await expect(admin.getByText(temporary)).toHaveCount(0);

        const person = await freshPage(browser, baseURL);
        await person.goto('/login');
        await person.locator('#email').fill(newcomer.email);
        await person.locator('#password').fill(temporary);
        await person.getByRole('button', { name: 'Přihlásit' }).click();
        await person.waitForURL('**/password');
        await expect(person.locator('#password-forced')).toBeVisible();
        await person.goto('/documents');
        await person.waitForURL('**/password');
        await person.locator('#current-password').fill(temporary);
        await person.locator('#new-password').fill(newPassword);
        await person.locator('#confirm-password').fill(newPassword);
        await person.getByRole('button', { name: 'Změnit heslo' }).click();
        await person.waitForURL('**/dashboard');

        const other = await freshPage(browser, baseURL);
        await loginFails(other, newcomer.email, temporary, 'Nesprávný e-mail nebo heslo.');
        await login(other, newcomer.email, newPassword);
        for (const page of [person, other]) await page.context().close();
    });

    test('SC-61 validace: duplicitní e-mail i v jiné velikosti písmen, slabé heslo, špatné současné heslo', async () => {
        await admin.goto('/users');
        await admin.locator('#user-new').click();
        await admin.locator('#user-name').fill(uid('Duplicita'));
        await admin.locator('#user-email').fill(newcomer.email.toUpperCase());
        await admin.locator('#user-password').fill('kratke1');
        await admin.getByRole('button', { name: 'Uložit' }).click();
        const editor = admin.locator('#user-editor');
        await expect(editor.locator('.field-error').filter({ hasText: 'už je použita' })).toBeVisible();
        await expect(editor.locator('.field-error').filter({ hasText: 'heslo' })).toBeVisible();

        await author.goto('/password');
        await author.locator('#current-password').fill('spatne-heslo-1');
        await author.locator('#new-password').fill(newPassword);
        await author.locator('#confirm-password').fill(newPassword);
        await author.getByRole('button', { name: 'Změnit heslo' }).click();
        await expect(author.locator('.field-error').filter({ hasText: 'Současné heslo není správné.' })).toBeVisible();
    });

    test('SC-62 deaktivace ukáže dopad, uživatel se nepřihlásí a jeho otevřená relace přestane fungovat', async ({ browser }) => {
        await setWorkflow(admin, department, [{ name: 'Jediná', approvers: [leaving.name] }]);
        const id = await createDocument(author, typeName, department, uid('Smlouva odcházejícího'), { contract_number: 'SC-62' });
        await submitForApproval(author, id);
        const item = `odchazejici-${uid('p').replace(/\W+/g, '').toLowerCase()}.pdf`;
        await guardScenarioInbox(admin);
        dropIntoInbox(item, 'klasifikace-faktura.pdf');
        await scanInbox(admin, [item]);
        expect(await openInboxItem(admin, item)).toBe(true);
        await admin.locator('#inbox-assign-user').selectOption({ label: leaving.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(leaving.name);
        const session = await pageAs(browser, baseURL, leaving);

        const dialog = await deactivateUser(admin, leaving.name);
        await expect(dialog.locator('[data-impact="sole_approver_steps"] dd')).toHaveText('1');
        await expect(dialog.locator('[data-impact="workflow_levels_without_approver"] dd')).toHaveText('1');
        await expect(dialog.locator('[data-impact="inbox_items"] dd')).toHaveText('1');
        await confirmDeactivation(admin);
        expect(await openInboxItem(admin, item)).toBe(true);
        await expect(admin.locator('#inbox-assignee')).toHaveText('Nepřiřazeno');

        await session.goto('/documents');
        await session.waitForURL('**/login');
        await loginFails(session, leaving.email, SCENARIO_PASSWORD, 'Účet je deaktivován. Obraťte se na správce.');
        await session.context().close();
    });

    test('SC-63 doklad nelze odeslat k jedinému neaktivnímu schvalovateli; zaseknuté schválení správce dořeší', async () => {
        const refused = await createDocument(author, typeName, department, uid('Smlouva bez schvalovatele'), { contract_number: 'SC-63' });
        await openDocument(author, refused);
        await author.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(author.locator('#approval-panel .field-error')).toContainText('Úroveň 1');

        await admin.goto('/users');
        const stuck = admin.locator('#stuck-approvals tbody tr').filter({ hasText: 'Smlouva odcházejícího' });
        await expect(stuck).toHaveCount(1);
        await stuck.getByRole('link').click();
        await admin.waitForURL(/\/documents\/\d+$/);
        const id = Number(admin.url().split('/').pop());
        await admin.locator('.approval-step[data-status="active"] select').selectOption({ label: helper.name });
        await admin.getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await expect(admin.locator('.approval-step[data-status="active"] .approval-approvers')).toContainText(helper.name);

        const helperPage = await pageAs(admin.context().browser() as Browser, baseURL, helper);
        await decide(helperPage, id, 'Schválit');
        await expect(helperPage.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        await helperPage.context().close();
    });

    test('SC-64 správce založený scénářem sám sebe deaktivovat nemůže, jiný správce ano', async ({ browser }) => {
        const other = await pageAs(browser, baseURL, secondAdmin);
        const own = await usersRow(other, secondAdmin.name);
        await expect(own.getByRole('button', { name: 'Deaktivovat' })).toBeHidden();
        await expect(own.getByRole('button', { name: 'Resetovat heslo' })).toBeHidden();

        await deactivateUser(admin, secondAdmin.name);
        await confirmDeactivation(admin);
        await other.goto('/users');
        await other.waitForURL('**/login');
        await other.context().close();
    });

    test('SC-65 reaktivovaný uživatel se znovu přihlásí a znovu se nabízí ve výběrech', async ({ browser }) => {
        await admin.goto('/departments');
        await admin.locator('tbody tr').filter({ hasText: department }).getByRole('button', { name: 'Workflow' }).click();
        await expect(admin.locator('#workflow-panel').getByText(`${leaving.name} (neaktivní)`)).toBeVisible();

        const found = await usersRow(admin, leaving.name);
        await found.getByRole('button', { name: 'Reaktivovat' }).click();
        await expect(admin.locator('.success').filter({ hasText: 'Uživatel byl reaktivován.' })).toBeVisible();

        await admin.goto('/departments');
        await admin.locator('tbody tr').filter({ hasText: department }).getByRole('button', { name: 'Workflow' }).click();
        await expect(admin.locator('#workflow-panel').getByText(`${leaving.name} (neaktivní)`)).toHaveCount(0);
        await expect(admin.locator('#workflow-panel').getByLabel(leaving.name).first()).toBeVisible();
        const back = await pageAs(browser, baseURL, leaving);
        await back.context().close();
    });
});

test.describe.serial('Audit v rozhraní a přesnější návrhy hodnot', () => {
    let admin: Page;
    let author: Page;
    let stranger: Page;
    let baseURL: string;
    let fourEyes: boolean | undefined;
    let documentId = 0;

    const department = uid('Oddělení auditu');
    const typeName = uid('Smlouva auditu');
    const invoiceType = uid('Faktura dvou sloupců');
    const run = uid('a').replace(/\W+/g, '').toLowerCase();
    const ruleName = uid('Dvousloupcové doklady');
    const documentName = uid('Smlouva s historií');
    const invoiceFile = `dvasloupce-${run}.pdf`;
    const contractFile = `dvestrany-${run}.pdf`;

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.chief, PEOPLE.stranger]);
        admin = await freshPage(browser, baseURL);
        await login(admin);
        fourEyes = await setFourEyes(admin, true);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('audit'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        await setWorkflow(admin, department, [{ name: 'Vedoucí', approvers: [PEOPLE.chief.name] }]);
        [author, stranger] = await Promise.all([PEOPLE.author, PEOPLE.stranger].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        await deleteRule(admin, ruleName).catch(() => undefined);
        if (fourEyes !== undefined) await setFourEyes(admin, fourEyes);
        for (const page of [admin, author, stranger]) await page.context().close();
    });

    test('SC-67 historie dokladu: autor vidí vznik, odeslání a schválení se jmény a časem, bez IP; cizí doklad nenajde', async ({ browser }) => {
        documentId = await createDocument(author, typeName, department, documentName, { contract_number: 'SC-67' });
        await submitForApproval(author, documentId);
        const chief = await pageAs(browser, baseURL, PEOPLE.chief);
        await decide(chief, documentId, 'Schválit');
        await chief.context().close();

        await openDocument(author, documentId);
        const history = author.locator('#history-panel');
        await expect(history.locator('li[data-event="document.created"]')).toContainText(PEOPLE.author.name);
        await expect(history.locator('li[data-event="document.submitted"]')).toContainText('odeslání dokladu');
        await expect(history.locator('li[data-event="document.approved"]')).toContainText(PEOPLE.chief.name);
        await expect(history).not.toContainText('127.0.0.1');

        await stranger.goto(`/documents/${documentId}`);
        await expect(stranger.getByText('Doklad nebyl nalezen.')).toBeVisible();
    });

    test('SC-68 Poslední aktivita: uživatel vidí své akce a své doklady, ne cizí; správce vidí i správcovské události', async () => {
        await author.goto('/dashboard');
        const own = author.locator('#recent-activity li').filter({ hasText: documentName });
        await expect(own.first()).toBeVisible();
        await stranger.goto('/dashboard');
        await expect(stranger.locator('#recent-activity')).not.toContainText(documentName);

        await admin.goto('/dashboard');
        await expect(admin.locator('#recent-activity li[data-event^="settings."], #recent-activity li[data-event^="user."], #recent-activity li[data-event^="document."]').first()).toBeVisible();
    });

    test('SC-66 audit správce: filtr podle uživatele a typu, IP v detailu, „Načíst starší“ bez duplicit; běžný uživatel audit nevidí', async () => {
        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('user.');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const rows = admin.locator('#audit-table tbody tr');
        await expect(rows.first()).toBeVisible();
        await expect(admin.locator('#audit-table tbody tr[data-event="user.created"], #audit-table tbody tr[data-event="user.deactivated"]').first()).toBeVisible();
        await rows.first().getByRole('button', { name: 'Podrobnosti' }).click();
        await expect(rows.first().locator('.audit-details')).toContainText('IP adresa');

        await admin.locator('#audit-event').fill('');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(rows.first()).toBeVisible();
        if (await admin.locator('#audit-older').isVisible()) {
            const before = await rows.count();
            await admin.locator('#audit-older').click();
            await expect.poll(() => rows.count()).toBeGreaterThan(before);
            const ids = await rows.evaluateAll((list) => list.map((row) => row.getAttribute('data-audit')));
            expect(new Set(ids).size).toBe(ids.length);
        }

        await author.goto('/dashboard');
        await expect(author.locator('#nav-audit')).toHaveCount(0);
        const response = await author.goto('/audit');
        expect(response?.status()).toBe(403);
    });

    test('SC-69 návrhy z dvousloupcové faktury a smlouvy dvou stran: řádek do hranice sloupce, pořadí štítků, rozsah a poslední výskyt', async () => {
        await createType(admin, invoiceType, code('dvasloupce'), [
            { name: 'Číslo faktury', key: 'invoice_number', type: 'Text', required: true },
            { name: 'Datum splatnosti', key: 'due_date', type: 'Datum' },
            { name: 'Celkem', key: 'total', type: 'Částka s měnou' },
            { name: 'IČO dodavatele', key: 'supplier_ico', type: 'Text' },
            { name: 'IČO odběratele', key: 'customer_ico', type: 'Text' },
            { name: 'Poslední IČO', key: 'last_ico', type: 'Text' },
        ]);
        await setFieldRules(admin, invoiceType, [
            { key: 'invoice_number', labels: 'Číslo faktury', read: 'line' },
            { key: 'due_date', labels: 'Datum splatnosti', read: 'line' },
            { key: 'total', labels: 'Celkem k úhradě\nCelkem', read: 'line' },
            { key: 'supplier_ico', labels: 'IČO', read: 'token', scopeAfter: 'Dodavatel', scopeBefore: 'Odběratel' },
            { key: 'customer_ico', labels: 'IČO', read: 'token', scopeAfter: 'Odběratel' },
            { key: 'last_ico', labels: 'IČO', read: 'token', occurrence: 'last' },
        ]);
        await createRule(admin, { name: ruleName, conditions: [{ source: 'filename', operator: 'contains_any', value: run }], type: invoiceType, department });
        dropIntoInbox(invoiceFile, 'klasifikace-faktura-dvasloupce.pdf');
        dropIntoInbox(contractFile, 'klasifikace-smlouva-dve-strany.pdf');
        await admin.goto('/inbox/import');
        await admin.locator('#inbox-scan').click();
        processQueue();
        processQueue();

        expect(await openInboxItem(admin, invoiceFile)).toBe(true);
        await expect(admin.locator('#meta-invoice_number')).toHaveValue('FV-2026-0907');
        await expect(admin.locator('#meta-due_date')).toHaveValue('2026-10-15');
        await expect(admin.locator('#meta-total')).toHaveValue('12345.5');

        expect(await openInboxItem(admin, contractFile)).toBe(true);
        await expect(admin.locator('#meta-supplier_ico')).toHaveValue('12345678');
        await expect(admin.locator('#meta-customer_ico')).toHaveValue('87654321');
        await expect(admin.locator('#meta-last_ico')).toHaveValue('87654321');
    });

    test('SC-70 ruční sken vrátí hned a běží ve frontě: stránka ukáže průběh a výsledek, položka se objeví', async () => {
        const name = `sken-${run}.pdf`;
        dropIntoInbox(name, 'klasifikace-faktura.pdf');
        const deadline = Date.now() + 120_000;
        for (;;) {
            await admin.goto('/inbox/import');
            await admin.locator('#inbox-scan').click();
            const answer = admin.locator('.success').filter({ hasText: /Sken byl spuštěn|Sken už běží/ });
            await expect(answer).toBeVisible();
            if ((await answer.innerText()).includes('Sken byl spuštěn')) break;
            expect(Date.now(), 'Sken, který běží bez stránky (plánovač dev instance), do 2 minut skončí a ruční sken se spustí').toBeLessThan(deadline);
            processQueue();
            await admin.waitForTimeout(5_000);
        }
        processQueue();
        await expect(admin.locator('.success').filter({ hasText: 'Sken je dokončený.' })).toBeVisible({ timeout: 20_000 });
        expect(await openInboxItem(admin, name)).toBe(true);
    });

    test('SC-72 správce otevře v detailu dokladu Audit a vidí, co autor u kterého pole změnil, doplnil a smazal; autor tlačítko nemá', async () => {
        const name = uid('Smlouva pro audit');
        const id = await createDocument(author, typeName, department, name, { contract_number: 'PŮVODNÍ-72' });
        await author.goto(`/documents/${id}/edit`);
        await author.locator('#document-name').fill(name + ' opravená');
        await author.locator('#meta-contract_number').fill('OPRAVENO-72');
        await author.getByRole('button', { name: 'Uložit' }).click();
        await author.waitForURL(new RegExp(`/documents/${id}$`));
        await expect(author.locator('#document-audit-open')).toHaveCount(0);

        await admin.goto(`/documents/${id}`);
        await admin.locator('#document-audit-open').click();
        const popup = admin.locator('#document-audit');
        await expect(popup).toBeVisible();
        const updated = popup.locator('.audit-entry[data-event="document.updated"]');
        await expect(updated.locator('tr[data-field="Číslo smlouvy"]')).toContainText('změněno');
        await expect(updated.locator('tr[data-field="Číslo smlouvy"] del')).toHaveText('PŮVODNÍ-72');
        await expect(updated.locator('tr[data-field="Číslo smlouvy"]')).toContainText('OPRAVENO-72');
        await expect(updated.locator('tr[data-field="Název dokladu"]')).toContainText(name + ' opravená');
        await expect(updated).toContainText(PEOPLE.author.name);
        await expect(popup.locator('.audit-entry[data-event="document.created"] tr[data-field="Číslo smlouvy"]')).toContainText('doplněno');
        await admin.locator('#document-audit-close').click();
        await expect(popup).toBeHidden();
    });

    test('SC-71 přepnutí pravidla čtyř očí se zapíše do auditu se starou a novou hodnotou; nastavení se na konci vrátí', async () => {
        await setFourEyes(admin, false);
        await setFourEyes(admin, true);
        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('settings.updated');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(admin.locator('#audit-table tbody tr').first()).toContainText('z „ne“ na „ano“');
        await expect(admin.locator('#audit-table tbody tr').nth(1)).toContainText('z „ano“ na „ne“');
    });
});
