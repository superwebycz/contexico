import { test, expect, type Page } from '@playwright/test';
import {
    PEOPLE, inApprovals, activeStep, code, createDepartment, createDocument, createType, decide, detail, documentsTotal, ensureUsers, login, openDocument, pageAs, row, setFourEyes, setWorkflow, submitForApproval, uid,
} from './support';

test.describe.serial('Workflow a schvalování dokladů', () => {
    let admin: Page;
    let fourEyes: boolean | undefined;
    let author: Page;
    let chief: Page;
    let director: Page;
    let deputy: Page;
    let stranger: Page;
    let baseURL: string;

    const department = uid('Schvalování');
    const emptyDepartment = uid('Bez workflow');
    const typeName = uid('Smlouva ke schválení');

    const newContract = (page: Page, name: string, dept = department) => createDocument(page, typeName, dept, name, { contract_number: 'SCH-1' });

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers(Object.values(PEOPLE));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })).newPage();
        await login(admin);
        fourEyes = await setFourEyes(admin, true);
        await createDepartment(admin, department);
        await createDepartment(admin, emptyDepartment);
        await createType(admin, typeName, code('schvalovana'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        [author, chief, director, deputy, stranger] = await Promise.all([PEOPLE.author, PEOPLE.chief, PEOPLE.director, PEOPLE.deputy, PEOPLE.stranger].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        if (fourEyes !== undefined) await setFourEyes(admin, fourEyes);
        for (const page of [admin, author, chief, director, deputy, stranger]) {
            await page.context().close();
        }
    });

    test('SC-20 admin sestaví dvouúrovňové workflow oddělení; po obnovení stránky je uložené', async () => {
        await setWorkflow(admin, department, [
            { name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name] },
            { name: 'Ředitel', approvers: [PEOPLE.director.name] },
        ]);

        await admin.reload();
        await row(admin, department).getByRole('button', { name: 'Workflow' }).click();
        const panel = admin.locator('#workflow-panel');
        await expect(panel.locator('.workflow-level')).toHaveCount(2);
        await expect(panel.locator('input[type="text"]').nth(0)).toHaveValue('Vedoucí oddělení');
        await expect(panel.locator('.workflow-level').nth(1).getByLabel(PEOPLE.director.name)).toBeChecked();
        await expect(panel.locator('.workflow-level').nth(0).getByLabel(PEOPLE.director.name)).not.toBeChecked();
    });

    test('SC-21 editor workflow: změna pořadí, odebrání úrovně a chyba u prázdného názvu', async () => {
        await admin.goto('/departments');
        await row(admin, emptyDepartment).getByRole('button', { name: 'Workflow' }).click();
        const panel = admin.locator('#workflow-panel');
        await expect(panel.getByText('Oddělení nemá workflow')).toBeVisible();
        await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
        await panel.getByRole('button', { name: 'Uložit' }).click();
        await expect(panel.locator('.field-error')).toBeVisible();

        await panel.getByRole('button', { name: 'Odebrat úroveň' }).click();
        await panel.getByRole('button', { name: 'Uložit' }).click();
        await expect(panel.getByText('Workflow bylo uloženo.')).toBeVisible();
    });

    test('SC-22 doklad oddělení bez workflow nelze odeslat ke schválení', async () => {
        const id = await newContract(author, uid('Bez workflow'), emptyDepartment);
        await openDocument(author, id);
        await author.getByRole('button', { name: 'Odeslat ke schválení' }).click();

        await expect(author.locator('#approval-panel .field-error')).toContainText('nemá schvalovací workflow');
        await expect(detail(author, 'Číslo smlouvy')).toHaveText('SCH-1');
        await expect(author.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
    });

    test('SC-23 celé schválení: autor odešle, vedoucí a ředitel schválí, schválený doklad je neměnný', async () => {
        const name = uid('Smlouva ke schválení');
        const id = await newContract(author, name);
        await submitForApproval(author, id);
        await expect(author.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(author.locator('#upload-files')).toBeHidden();
        await expect(activeStep(author)).toContainText('Vedoucí oddělení');

        expect(await inApprovals(chief, name)).toBe(true);
        expect(await inApprovals(director, name)).toBe(false);

        await decide(chief, id, 'Schválit', 'Souhlasím, pokračujte.');
        await expect(chief.locator('.approval-step[data-status="approved"]')).toContainText('Souhlasím, pokračujte.');
        expect(await inApprovals(director, name)).toBe(true);

        await decide(director, id, 'Schválit');
        await expect(director.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();

        await openDocument(author, id);
        await expect(author.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        await expect(author.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(author.getByText('V tomto stavu nelze doklad upravovat ani měnit jeho přílohy.')).toBeVisible();
        await author.goto(`/documents/${id}/edit`);
        await author.getByRole('button', { name: 'Uložit' }).click();
        await expect(author.locator('.error').first()).toContainText('Doklad v tomto stavu už nelze měnit.');
    });

    test('SC-24 zamítnutí: komentář je povinný, autor doklad opraví a pošle znovu, historie kol zůstane', async () => {
        const id = await newContract(author, uid('Smlouva k zamítnutí'));
        await submitForApproval(author, id);

        await decide(chief, id, 'Zamítnout');
        await expect(chief.locator('#approval-panel .field-error')).toContainText('komentář');
        await activeStep(chief).locator('textarea').fill('Chybí příloha');
        await activeStep(chief).getByRole('button', { name: 'Zamítnout' }).click();
        await expect(chief.locator('.details dd').filter({ hasText: 'Zamítnuto' })).toBeVisible();
        await expect(chief.locator('.approval-step[data-status="cancelled"]')).toHaveCount(1);

        await openDocument(author, id);
        await author.getByRole('link', { name: 'Upravit' }).click();
        await author.locator('#meta-contract_number').fill('SCH-2');
        await author.getByRole('button', { name: 'Uložit' }).click();
        await author.waitForURL(/\/documents\/\d+$/);
        await expect(detail(author, 'Číslo smlouvy')).toHaveText('SCH-2');

        await author.locator('#upload-files').setInputFiles(['tests/Fixtures/files/sample.pdf']);
        await author.getByRole('button', { name: 'Nahrát' }).click();
        await expect(author.locator('.form-panel').filter({ hasText: 'Přílohy' }).locator('tbody tr')).toHaveCount(1);

        await author.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(author.locator('.approval-round')).toHaveCount(2);
        await expect(author.locator('.approval-round').first()).toContainText('Kolo 2');
        await expect(author.getByText('Historie předchozích kol')).toBeVisible();
        await expect(author.locator('.approval-round').nth(1)).toContainText('Chybí příloha');
    });

    test('SC-25 viditelnost: cizí uživatel doklad nevidí, schvalovatel ho nemůže upravit', async () => {
        const id = await newContract(author, uid('Soukromá smlouva'));
        await stranger.goto(`/documents/${id}`);
        await expect(stranger.getByText('Doklad nebyl nalezen.')).toBeVisible();

        await chief.goto(`/documents/${id}`);
        await expect(chief.getByText('Doklad nebyl nalezen.')).toBeVisible();

        await submitForApproval(author, id);
        await openDocument(chief, id);
        await expect(chief.getByRole('link', { name: 'Upravit' })).toBeHidden();
        await expect(chief.locator('#upload-files')).toBeHidden();
        await expect(activeStep(chief).getByRole('button', { name: 'Schválit' })).toBeVisible();

        await stranger.goto(`/documents/${id}`);
        await expect(stranger.getByText('Doklad nebyl nalezen.')).toBeVisible();
        await stranger.goto('/documents');
        await expect(stranger.getByRole('link', { name: 'Soukromá smlouva' })).toHaveCount(0);
    });

    test('SC-26 admin sám neschvaluje, ale doplní schvalovatele do aktivního kroku a ten rozhodne', async () => {
        const id = await newContract(author, uid('Smlouva se zástupem'));
        await submitForApproval(author, id);

        await openDocument(admin, id);
        await expect(admin.getByRole('button', { name: 'Schválit' })).toBeHidden();
        await activeStep(admin).locator('select').selectOption({ label: PEOPLE.author.name });
        await activeStep(admin).getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await expect(admin.locator('#approval-panel .field-error')).toContainText('Autor ani odesílatel');

        await activeStep(admin).locator('select').selectOption({ label: PEOPLE.deputy.name });
        await activeStep(admin).getByRole('button', { name: 'Doplnit schvalovatele' }).click();
        await expect(activeStep(admin).locator('.approval-approvers')).toContainText(PEOPLE.deputy.name);

        await decide(deputy, id, 'Schválit', 'Schvaluji za vedoucí.');
        await expect(deputy.locator('.approval-step[data-status="approved"]')).toHaveCount(1);
        await expect(deputy.locator('.approval-step[data-status="active"]')).toContainText('Ředitel');
    });

    test('SC-27 dashboard a přehled Ke schválení ukazují skutečný počet úkolů přihlášeného uživatele', async () => {
        const id = await newContract(author, uid('Smlouva do přehledu'));
        const count = async (page: Page) => {
            await page.goto('/dashboard');
            const card = page.locator('[data-card="approvals-pending"]');
            await expect(card).toHaveText(/^\d+$/);
            return Number(await card.innerText());
        };
        const before = await count(chief);
        const total = await documentsTotal(author);

        await submitForApproval(author, id);
        expect(await count(chief)).toBe(before + 1);
        expect(await count(author)).toBe(0);
        expect(await documentsTotal(author)).toBe(total);

        await decide(chief, id, 'Zamítnout', 'Do přehledu už ne');
        expect(await count(chief)).toBe(before);
    });
});
