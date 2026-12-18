import { test, expect, type Page } from '@playwright/test';
import { PEOPLE, code, createDepartment, createDocument, createType, decide, ensureUsers, login, pageAs, setFourEyes, setWorkflow, submitForApproval, uid } from './support';

test.describe.serial('Nastavení: pravidlo čtyř očí', () => {
    let admin: Page;
    let author: Page;
    let baseURL: string;
    let original: boolean | undefined;

    const department = uid('Sám sobě');
    const typeName = uid('Smlouva bez čtyř očí');
    const newContract = (name: string) => createDocument(author, typeName, department, name, { contract_number: 'CO-1' });

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers(Object.values(PEOPLE));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })).newPage();
        await login(admin);
        original = await setFourEyes(admin, true);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('bez_ctyr_oci'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        await setWorkflow(admin, department, [{ name: 'Úroveň 1', approvers: [PEOPLE.author.name] }]);
        author = await pageAs(browser, baseURL, PEOPLE.author);
    });

    test.afterAll(async () => {
        if (original !== undefined) await setFourEyes(admin, original);
        for (const page of [admin, author]) await page.context().close();
    });

    test('SC-59 se zapnutým pravidlem autor jako jediný schvalovatel doklad neodešle; po vypnutí ho odešle a sám schválí', async () => {
        await setFourEyes(admin, true);
        const blocked = await newContract(uid('Smlouva se čtyřmi očima'));
        await author.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(author.locator('#approval-panel .field-error')).toContainText('pravidlo čtyř očí');
        expect(blocked).toBeGreaterThan(0);

        await setFourEyes(admin, false);
        const id = await newContract(uid('Smlouva bez čtyř očí'));
        await submitForApproval(author, id);
        await decide(author, id, 'Schválit', 'Schvaluji sám.');
        await expect(author.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
    });
});
