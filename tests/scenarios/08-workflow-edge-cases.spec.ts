import { test, expect, type Page } from '@playwright/test';
import {
    PEOPLE, inApprovals, activeStep, code, createDepartment, createDocument, createType, decide, ensureUsers, login, openDocument, pageAs, row, setFourEyes, setWorkflow, submitForApproval, uid,
} from './support';

// Doplňkové scénáře k 07-workflow-approval.spec.ts (pravidla ze zadání milníku 4).
// Záměrně NENÍ serial: každý scénář si zakládá vlastní oddělení, takže pád jednoho
// neskryje výsledky ostatních. Texty chyb, které nejsou v support.ts ani v SC-20 až SC-27,
// se neasertují (jen viditelnost chyby); `data-status="waiting"` vychází ze zadání.

type Level = { name: string; approvers: string[] };

test.describe('Workflow a schvalování: hraniční případy', () => {
    let admin: Page;
    let fourEyes: boolean | undefined;
    let author: Page;
    let chief: Page;
    let director: Page;
    let deputy: Page;

    const typeName = uid('Smlouva hraniční');

    const newContract = (page: Page, name: string, department: string) => createDocument(page, typeName, department, name, { contract_number: 'HR-1' });

    // setWorkflow() z support.ts předpokládá prázdný editor; tady se nejdřív odeberou stávající úrovně.
    const replaceWorkflow = async (page: Page, department: string, levels: Level[]) => {
        await page.goto('/departments');
        await row(page, department).getByRole('button', { name: 'Workflow' }).click();
        const panel = page.locator('#workflow-panel');
        await expect(panel).toBeVisible();
        while ((await panel.locator('.workflow-level').count()) > 0) {
            await panel.getByRole('button', { name: 'Odebrat úroveň' }).first().click();
        }
        for (const [index, level] of levels.entries()) {
            await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
            const card = panel.locator('.workflow-level').nth(index);
            await card.locator('input[type="text"]').fill(level.name);
            for (const approver of level.approvers) {
                await card.getByLabel(approver).check();
            }
        }
        await panel.getByRole('button', { name: 'Uložit' }).click();
        await expect(panel.getByText('Workflow bylo uloženo.')).toBeVisible();
    };

    test.beforeAll(async ({ browser }, testInfo) => {
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUsers([PEOPLE.author, PEOPLE.chief, PEOPLE.director, PEOPLE.deputy]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        fourEyes = await setFourEyes(admin, true);
        await createType(admin, typeName, code('hranicni'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        [author, chief, director, deputy] = await Promise.all([PEOPLE.author, PEOPLE.chief, PEOPLE.director, PEOPLE.deputy].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        if (fourEyes !== undefined) await setFourEyes(admin, fourEyes);
        for (const page of [admin, author, chief, director, deputy]) {
            await page.context().close();
        }
    });

    test('SC-28 autor uvedený mezi schvalovateli úrovně z ní při odeslání vypadne a doklad nevidí v přehledu Ke schválení', async () => {
        const department = uid('Vlastní doklad');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [
            { name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name, PEOPLE.author.name] },
            { name: 'Ředitel', approvers: [PEOPLE.director.name] },
        ]);
        const name = uid('Smlouva autora');
        const id = await newContract(author, name, department);
        await submitForApproval(author, id);

        await openDocument(admin, id);
        const approvers = activeStep(admin).locator('.approval-approvers');
        await expect(approvers).toContainText(PEOPLE.chief.name);
        await expect(approvers).not.toContainText(PEOPLE.author.name);

        await expect(activeStep(author).getByRole('button', { name: 'Schválit' })).toHaveCount(0);
        expect(await inApprovals(author, name)).toBe(false);
    });

    test('SC-29 odeslání se odmítne, když by po vyloučení autora zůstala úroveň bez schvalovatele', async () => {
        const department = uid('Jen autor');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [{ name: 'Jediná úroveň', approvers: [PEOPLE.author.name] }]);
        const id = await newContract(author, uid('Smlouva bez schvalovatele'), department);

        await openDocument(author, id);
        await author.getByRole('button', { name: 'Odeslat ke schválení' }).click();

        await expect(author.locator('#approval-panel .field-error')).toBeVisible();
        await expect(author.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
        await expect(author.locator('.approval-round')).toHaveCount(0);
    });

    test('SC-30 změna workflow po odeslání nezmění rozpracovaný doklad; nový doklad jde podle nového workflow', async () => {
        const department = uid('Snapshot');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [
            { name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name] },
            { name: 'Ředitel', approvers: [PEOPLE.director.name] },
        ]);
        const oldId = await newContract(author, uid('Starý doklad'), department);
        await submitForApproval(author, oldId);

        await replaceWorkflow(admin, department, [{ name: 'Nová jednoúrovňová', approvers: [PEOPLE.deputy.name] }]);

        await decide(chief, oldId, 'Schválit');
        await expect(activeStep(chief)).toContainText('Ředitel');
        await deputy.goto(`/documents/${oldId}`);
        await expect(deputy.getByText('Doklad nebyl nalezen.')).toBeVisible();

        const newId = await newContract(author, uid('Nový doklad'), department);
        await submitForApproval(author, newId);
        await expect(activeStep(author)).toContainText('Nová jednoúrovňová');
        await expect(author.locator('.approval-step')).toHaveCount(1);
        await chief.goto(`/documents/${newId}`);
        await expect(chief.getByText('Doklad nebyl nalezen.')).toBeVisible();

        await decide(deputy, newId, 'Schválit');
        await expect(deputy.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
    });

    test('SC-31 po zamítnutí na druhé úrovni začíná nové kolo znovu od první úrovně', async () => {
        const department = uid('Nové kolo');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [
            { name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name] },
            { name: 'Ředitel', approvers: [PEOPLE.director.name] },
        ]);
        const name = uid('Smlouva k novému kolu');
        const id = await newContract(author, name, department);
        await submitForApproval(author, id);

        await decide(chief, id, 'Schválit');
        await decide(director, id, 'Zamítnout', 'Chybí podpis jednatele');
        await expect(director.locator('.details dd').filter({ hasText: 'Zamítnuto' })).toBeVisible();

        await openDocument(author, id);
        await author.getByRole('link', { name: 'Upravit' }).click();
        await author.locator('#meta-contract_number').fill('HR-2');
        await author.getByRole('button', { name: 'Uložit' }).click();
        await author.waitForURL(/\/documents\/\d+$/);
        await submitForApproval(author, id);

        await expect(author.locator('.approval-round').first()).toContainText('Kolo 2');
        await expect(activeStep(author)).toContainText('Vedoucí oddělení');
        await expect(author.locator('.approval-step[data-status="waiting"]')).toContainText('Ředitel');

        expect(await inApprovals(chief, name)).toBe(true);
        expect(await inApprovals(director, name)).toBe(false);
    });

    test('SC-32 komentář kratší než 5 znaků zamítnutí zablokuje, pětiznakový projde', async () => {
        const department = uid('Krátký komentář');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [{ name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name] }]);
        const id = await newContract(author, uid('Smlouva ke komentáři'), department);
        await submitForApproval(author, id);

        await decide(chief, id, 'Zamítnout', 'abcd');
        await expect(chief.locator('#approval-panel .field-error')).toBeVisible();
        await expect(chief.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
        await expect(activeStep(chief)).toBeVisible();

        await activeStep(chief).locator('textarea').fill('abcde');
        await activeStep(chief).getByRole('button', { name: 'Zamítnout' }).click();
        await expect(chief.locator('.details dd').filter({ hasText: 'Zamítnuto' })).toBeVisible();
    });

    test('SC-33 admin mimo workflow nemá doklad v přehledu Ke schválení', async () => {
        const department = uid('Admin mimo');
        await createDepartment(admin, department);
        await setWorkflow(admin, department, [{ name: 'Vedoucí oddělení', approvers: [PEOPLE.chief.name] }]);
        const name = uid('Smlouva pro admina');
        const id = await newContract(author, name, department);
        await submitForApproval(author, id);

        expect(await inApprovals(admin, name)).toBe(false);
    });
});
