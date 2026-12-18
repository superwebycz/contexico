import { test, expect, type Page } from '@playwright/test';
import {
    PEOPLE, code, confirmDialog, createDepartment, createRule, createType, deleteRule, dropIntoInbox, ensureUsers, guardScenarioInbox, login, openInboxItem,
    pageAs, processQueue, result, ruleRow, scanInbox, searchFor, setFieldRules, uid,
} from './support';

test.describe.serial('Pravidla zatřídění a návrhy hodnot', () => {
    let admin: Page;
    let author: Page;
    let stranger: Page;
    let deputy: Page;
    let baseURL: string;

    const department = uid('Zatřídění');
    const typeName = uid('Faktura z pravidel');
    const run = uid('k').replace(/\W+/g, '').toLowerCase();
    const marker = (sc: string) => `klas${sc}${run}`;
    const fileName = (sc: string) => `klasifikace-${marker(sc)}.pdf`;
    const rules: string[] = [];

    async function rule(name: string, sc: string, extra: { type?: string; user?: string; enabled?: boolean; textCondition?: { operator: 'contains_any' | 'regex'; value: string } } = {}): Promise<string> {
        rules.push(name);
        await createRule(admin, {
            name,
            conditions: [
                { source: 'filename', operator: 'contains_any', value: marker(sc) },
                { source: 'text', operator: extra.textCondition?.operator ?? 'contains_any', value: extra.textCondition?.value ?? 'daňový doklad' },
            ],
            type: extra.type ?? typeName,
            department,
            user: extra.user,
            enabled: extra.enabled,
        });
        return name;
    }

    async function arrive(name: string, fixtureName: string | null = 'klasifikace-faktura.pdf', content?: string): Promise<void> {
        dropIntoInbox(name, fixtureName, content);
        await scanInbox(admin, [name]);
        processQueue();
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers(Object.values(PEOPLE));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })).newPage();
        await login(admin);
        await guardScenarioInbox(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('pravidla'), [
            { name: 'Číslo faktury', key: 'invoice_number', type: 'Text', required: true },
            { name: 'Datum splatnosti', key: 'due_date', type: 'Datum' },
            { name: 'Celkem', key: 'total', type: 'Částka s měnou' },
        ]);
        [author, stranger, deputy] = await Promise.all([PEOPLE.author, PEOPLE.stranger, PEOPLE.deputy].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const name of rules) await deleteRule(admin, name).catch(() => undefined);
        for (const page of [admin, author, stranger, deputy]) await page.context().close();
    });

    test('SC-50 admin založí pravidlo (název souboru + text) a v nástroji Vyzkoušet vidí vyhovění, vítěze a náhled textu', async () => {
        const name = await rule(uid('Faktury SC-50'), '50', { user: PEOPLE.author.name });
        await arrive(fileName('50'));

        await admin.goto('/classification-rules');
        await admin.locator('#test-item').selectOption({ label: fileName('50') });
        await admin.locator('#test-run').click();
        await expect(admin.locator('#test-winner')).toContainText(name);
        await expect(admin.locator('#test-result tr.winner')).toContainText(name);
        await expect(admin.locator('#test-preview')).toContainText('FV-2026-0042');
    });

    test('SC-51 položka po skenu má upozornění na návrh, je přiřazená určenému uživateli a formulář má předvyplněný typ a oddělení', async () => {
        expect(await openInboxItem(author, fileName('50'))).toBe(true);
        await expect(author.locator('#suggestion-notice')).toContainText('Navrženo pravidlem');
        await expect(author.locator('#inbox-assignee')).toHaveText(PEOPLE.author.name);
        await expect(author.locator('#document-type option:checked')).toHaveText(typeName);
        await expect(author.locator('#document-department option:checked')).toHaveText(department);
    });

    test('SC-52 pravidla pro pole předvyplní hodnoty označené jako navržené; změněná hodnota se uloží, ostatní podle návrhu', async () => {
        await setFieldRules(admin, typeName, [
            { key: 'invoice_number', labels: 'Číslo faktury', read: 'token' },
            { key: 'due_date', labels: 'Datum splatnosti', read: 'line' },
            { key: 'total', labels: 'Celkem k úhradě', read: 'line' },
        ]);

        expect(await openInboxItem(author, fileName('50'))).toBe(true);
        await expect(author.locator('#meta-invoice_number')).toHaveValue('FV-2026-0042');
        await expect(author.locator('#meta-due_date')).toHaveValue('2026-10-15');
        await expect(author.locator('#meta-total')).toHaveValue('12345.5');
        await expect(author.locator('label[for="meta-due_date"] .badge.suggested')).toBeVisible();
        await expect(author.locator('label[for="meta-due_date"] .badge.suggested')).toHaveText('navrženo pravidlem');
        await expect(author.locator('label[for="meta-due_date"] .badge.suggested')).toHaveAttribute('title', /^Hodnotu našlo pravidlo pole typu dokumentu – Nalezeno v textu: /);
        await expect(author.locator('#field-rules-hint'), 'only an administrator gets the link to the field rules').toHaveCount(0);
        await author.locator('#meta-invoice_number').fill('FV-UPRAVENO-52');
        await expect(author.locator('label[for="meta-invoice_number"] .badge.suggested')).toBeHidden();
        await author.locator('#document-name').fill(uid('Faktura SC-52'));
        await author.getByRole('button', { name: 'Zatřídit', exact: true }).click();

        await author.waitForURL(/\/documents\/\d+$/);
        await expect(author.locator('.details-row').filter({ hasText: 'Číslo faktury' }).locator('dd')).toHaveText('FV-UPRAVENO-52');
        await expect(author.locator('.details-row').filter({ hasText: 'Datum splatnosti' }).locator('dd')).not.toHaveText('–');
        await expect(author.locator('.details-row').filter({ hasText: 'Celkem' }).locator('dd')).toContainText('12');
    });

    test('SC-53 bez vyhovujícího pravidla není návrh ani přiřazení; „Navrhnout hodnoty“ nepřepíše pole, která uživatel upravil', async () => {
        await arrive(fileName('53'));
        expect(await openInboxItem(admin, fileName('53'))).toBe(true);
        await expect(admin.locator('#suggestion-notice')).toBeHidden();
        await expect(admin.locator('#inbox-assignee')).toHaveText('Nepřiřazeno');
        await admin.locator('#inbox-assign-user').selectOption({ label: PEOPLE.author.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(PEOPLE.author.name);

        expect(await openInboxItem(author, fileName('53'))).toBe(true);
        await author.locator('#document-type').selectOption({ label: typeName });
        await author.locator('#meta-invoice_number').fill('RUČNĚ-53');
        await author.locator('#suggest-fields').click();
        await expect(author.locator('#meta-due_date')).toHaveValue('2026-10-15');
        await expect(author.locator('#meta-invoice_number')).toHaveValue('RUČNĚ-53');
    });

    test('SC-54 vyhrává pravidlo s vyšší prioritou; po změně pořadí a „Znovu navrhnout“ vyhraje druhé a ruční přiřazení zůstane', async () => {
        const first = await rule(uid('Priorita A SC-54'), '54', { user: PEOPLE.author.name });
        const second = await rule(uid('Priorita B SC-54'), '54');
        await arrive(fileName('54'));

        expect(await openInboxItem(admin, fileName('54'))).toBe(true);
        await expect(admin.locator('#suggestion-notice')).toContainText(first);
        await admin.locator('#inbox-assign-user').selectOption({ label: PEOPLE.deputy.name });
        await admin.getByRole('button', { name: 'Přiřadit' }).click();
        await expect(admin.locator('#inbox-assignee')).toHaveText(PEOPLE.deputy.name);
        const itemUrl = admin.url();

        await admin.goto('/classification-rules');
        await ruleRow(admin, second).getByRole('button', { name: 'Nahoru' }).click();
        await expect.poll(async () => {
            const names = await admin.locator('#rules-table .rule-name').allTextContents();
            return names.indexOf(second) < names.indexOf(first);
        }).toBe(true);
        await admin.goto(itemUrl);
        await admin.locator('#inbox-reclassify').click();
        processQueue();
        await admin.goto(itemUrl);
        await expect(admin.locator('#suggestion-notice')).toContainText(second);
        await expect(admin.locator('#inbox-assignee')).toHaveText(PEOPLE.deputy.name);
    });

    test('SC-55 vypnuté pravidlo se neuplatní; pravidlo s deaktivovaným typem se přeskočí a administrace ukáže důvod', async () => {
        const otherType = uid('Typ k deaktivaci');
        await createType(admin, otherType, code('deaktivace'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        const disabled = await rule(uid('Vypnuté SC-55'), '55', { enabled: false });
        const inactive = await rule(uid('Neaktivní typ SC-55'), '55', { type: otherType });
        await admin.goto('/document-types');
        await admin.locator('tbody tr').filter({ hasText: otherType }).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('tbody tr').filter({ hasText: otherType })).toContainText('Neaktivní');

        await admin.goto('/classification-rules');
        await expect(ruleRow(admin, inactive)).toContainText('Přeskočeno: typ dokumentu je neaktivní.');
        await expect(ruleRow(admin, disabled)).toContainText('Vypnuto.');
        await admin.locator('#test-filename').fill(fileName('55'));
        await admin.locator('#test-text').fill('Faktura – daňový doklad');
        await admin.locator('#test-run').click();
        await expect(admin.locator('#test-result tr').filter({ hasText: disabled })).toContainText('přeskočeno');
        await expect(admin.locator('#test-result tr').filter({ hasText: inactive })).toContainText('přeskočeno');
        await expect(admin.locator('#test-result tr.winner').filter({ hasText: /SC-55/ })).toHaveCount(0);
    });

    test('SC-56 neplatný regulární výraz se neuloží; patologický výraz nad dlouhým textem nezablokuje zpracování', async () => {
        await admin.goto('/classification-rules');
        await admin.locator('#rule-new').click();
        await admin.locator('#rule-name').fill(uid('Neplatný SC-56'));
        await admin.locator('#rule-editor .condition select').nth(1).selectOption('regex');
        await admin.locator('#rule-editor .condition textarea').fill('(neuzavřená');
        await admin.locator('#rule-type').selectOption({ label: typeName });
        await admin.getByRole('button', { name: 'Uložit pravidlo' }).click();
        await expect(admin.locator('#rule-editor .field-error').filter({ hasText: 'Neplatný regulární výraz' })).toContainText('missing closing parenthesis');

        const redos = await rule(uid('ReDoS SC-56'), '56', { textCondition: { operator: 'regex', value: '(a+)+$' } });
        const name = `klasifikace-${marker('56')}.txt`;
        await arrive(name, null, 'a'.repeat(50000) + '!');

        expect(await openInboxItem(admin, name)).toBe(true);
        await expect(admin.locator('#inbox-status-badge')).toHaveText('Nová');
        await admin.goto('/classification-rules');
        await expect(ruleRow(admin, redos)).toContainText('chyba regulárního výrazu');
    });

    test('SC-57 běžný uživatel pravidla nevidí a nástroj Vyzkoušet mu server odmítne; návrh cizí položky nevidí', async () => {
        await stranger.goto('/dashboard');
        await expect(stranger.locator('nav.sidebar').getByRole('link', { name: 'Pravidla zatřídění' })).toHaveCount(0);
        expect((await stranger.goto('/classification-rules'))?.status()).toBe(403);
        await stranger.goto('/dashboard');
        const status = await stranger.evaluate(async () => (await (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ status: number }> } }).dms.request('POST', '/classification/test', { text: 'faktura' })).status);
        expect(status).toBe(403);

        expect(await openInboxItem(admin, fileName('50'), 'converted')).toBe(true);
        const itemId = Number(admin.url().split('/').pop());
        const suggestion = await stranger.evaluate(async (id) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number }> } }).dms.request('GET', `/inbox/${id}/suggestion`)).status, itemId);
        expect(suggestion).toBe(404);
    });

    test('SC-58 zatřídění položky s návrhem: koncept s přílohou je hned zpracovaný (bez druhého OCR) a hledání ho najde', async () => {
        await rule(uid('Faktury SC-58'), '58', { user: PEOPLE.author.name });
        await arrive(fileName('58'));
        const documentName = uid('Faktura SC-58');

        expect(await openInboxItem(author, fileName('58'))).toBe(true);
        await expect(author.locator('#meta-invoice_number')).toHaveValue('FV-2026-0042');
        await author.locator('#document-name').fill(documentName);
        await author.getByRole('button', { name: 'Zatřídit', exact: true }).click();

        await author.waitForURL(/\/documents\/\d+$/);
        await expect(author.locator('.details dd').filter({ hasText: 'Koncept' })).toBeVisible();
        await expect(author.locator('tbody tr').filter({ hasText: fileName('58') }).locator('td.text-status .badge')).toHaveText('Zpracováno');
        await searchFor(author, 'klasifikovník', { department });
        await expect(result(author, documentName)).toBeVisible();
    });
});
