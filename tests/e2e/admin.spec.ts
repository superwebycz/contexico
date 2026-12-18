import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { code, confirmDialog, row, uid } from './support/ui';

type FieldSpec = { name: string; key: string; type: string; required?: boolean; options?: string };

async function addField(page: Page, field: FieldSpec): Promise<void> {
    await page.getByRole('button', { name: 'Přidat pole' }).click();
    const fieldRow = page.locator('.field-row').last();
    await fieldRow.getByLabel('Název pole').fill(field.name);
    await fieldRow.getByLabel('Klíč pole').fill(field.key);
    await fieldRow.getByLabel('Datový typ').selectOption({ label: field.type });
    if (field.required) {
        await fieldRow.getByLabel('Povinné').check();
    }
    if (field.options !== undefined) {
        await fieldRow.getByLabel('Možnosti (jedna na řádek)').fill(field.options);
    }
}

async function newType(page: Page, name: string, typeCode: string, fields: FieldSpec[] = []): Promise<void> {
    await page.goto('/document-types/create');
    await page.locator('#type-name').fill(name);
    await page.locator('#type-code').fill(typeCode);
    for (const field of fields) {
        await addField(page, field);
    }
}

async function save(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Uložit', exact: true }).click();
}

async function saveAndReturn(page: Page): Promise<void> {
    await save(page);
    await page.waitForURL(/\/document-types$/);
}

async function openEdit(page: Page, name: string): Promise<void> {
    await page.goto('/document-types');
    await row(page, name).getByRole('link', { name: 'Upravit' }).click();
    await expect(page.locator('#type-name')).toHaveValue(name);
}

test.describe('Administrace typů dokumentů', () => {
    test('TYPE-01 admin založí typ se všemi sedmi datovými typy a typ je v seznamu ve verzi 1', async ({ asAdmin }) => {
        const name = uid('Typ všech polí');
        await newType(asAdmin, name, code('all'), [
            { name: 'Text', key: 'f_text', type: 'Text', required: true },
            { name: 'Číslo', key: 'f_number', type: 'Číslo' },
            { name: 'Datum', key: 'f_date', type: 'Datum' },
            { name: 'Částka', key: 'f_amount', type: 'Částka s měnou' },
            { name: 'Výběr', key: 'f_select', type: 'Výběr ze seznamu', options: 'A\nB\nC' },
            { name: 'Oddělení', key: 'f_department', type: 'Odkaz na oddělení' },
            { name: 'Uživatel', key: 'f_user', type: 'Odkaz na uživatele' },
        ]);
        await saveAndReturn(asAdmin);

        await expect(asAdmin).toHaveURL(/\/document-types$/);
        await expect(row(asAdmin, name)).toContainText('1');
        await expect(row(asAdmin, name)).toContainText('Aktivní');
    });

    test('TYPE-02 povinné údaje a formát kódu hlídá prohlížeč, nic se neuloží', async ({ asAdmin }) => {
        let posts = 0;
        asAdmin.on('request', (request) => { if (request.method() === 'POST' && request.url().endsWith('/api/document-types')) posts += 1; });
        await asAdmin.goto('/document-types/create');

        await save(asAdmin);
        await asAdmin.locator('#type-name').fill('Bez kódu');
        await save(asAdmin);
        await asAdmin.locator('#type-code').fill('Neplatný Kód');
        await save(asAdmin);

        expect(posts).toBe(0);
        await expect(asAdmin).toHaveURL(/\/document-types\/create$/);
    });

    test('TYPE-03 duplicitní kód typu zobrazí chybu u pole Kód', async ({ asAdmin }) => {
        await newType(asAdmin, uid('Duplicitní'), 'invoice');
        await save(asAdmin);

        await expect(asAdmin.locator('#type-code ~ .field-error').first()).toHaveText(/už je použita/);
        await expect(asAdmin.locator('.error').first()).toBeVisible();
    });

    test('TYPE-04 výběr bez možností a duplicitní klíče polí vrátí chyby u konkrétních polí', async ({ asAdmin }) => {
        await newType(asAdmin, uid('Chybná pole'), code('bad'), [
            { name: 'Výběr', key: 'choice', type: 'Výběr ze seznamu', options: '' },
            { name: 'Druhé', key: 'dup', type: 'Text' },
            { name: 'Třetí', key: 'dup', type: 'Číslo' },
        ]);
        await save(asAdmin);

        await expect(asAdmin.locator('.field-row').nth(0).locator('.field-error:visible')).toContainText('alespoň jednu možnost');
        await expect(asAdmin.locator('.field-row').nth(2).locator('.field-error:visible')).toContainText('duplicitní');
        await expect(asAdmin).toHaveURL(/\/create$/);
    });

    test('TYPE-05 při úpravě je kód jen pro čtení, přejmenování pole nezvýší verzi, přidání pole ano', async ({ asAdmin }) => {
        const name = uid('Verzovaný');
        await newType(asAdmin, name, code('ver'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        await saveAndReturn(asAdmin);

        await openEdit(asAdmin, name);
        await expect(asAdmin.locator('#type-code')).not.toBeEditable();
        await expect(asAdmin.getByText('Kód nelze po vytvoření měnit.')).toBeVisible();
        await asAdmin.locator('.field-row').first().getByLabel('Název pole').fill('Poznámka přejmenovaná');
        await saveAndReturn(asAdmin);
        await expect(row(asAdmin, name).locator('td').nth(2)).toHaveText('1');

        await openEdit(asAdmin, name);
        await addField(asAdmin, { name: 'Nové', key: 'added', type: 'Datum' });
        await saveAndReturn(asAdmin);
        await expect(row(asAdmin, name).locator('td').nth(2)).toHaveText('2');
    });

    test('TYPE-06 pořadí polí lze měnit tlačítky Nahoru a Dolů a uloží se', async ({ asAdmin }) => {
        const name = uid('Pořadí');
        await newType(asAdmin, name, code('ord'), [
            { name: 'První', key: 'first', type: 'Text' },
            { name: 'Druhé', key: 'second', type: 'Text' },
        ]);
        const rows = asAdmin.locator('.field-row');
        await expect(rows.first().getByRole('button', { name: 'Nahoru' })).toBeDisabled();
        await expect(rows.last().getByRole('button', { name: 'Dolů' })).toBeDisabled();
        await rows.last().getByRole('button', { name: 'Nahoru' }).click();
        await saveAndReturn(asAdmin);

        await openEdit(asAdmin, name);
        await expect(asAdmin.locator('.field-row').first().getByLabel('Název pole')).toHaveValue('Druhé');
    });

    test('TYPE-07 odebrání pole vytvoří novou verzi', async ({ asAdmin }) => {
        const name = uid('Odebrání');
        await newType(asAdmin, name, code('rem'), [
            { name: 'Zůstane', key: 'keep', type: 'Text' },
            { name: 'Zmizí', key: 'drop', type: 'Text' },
        ]);
        await saveAndReturn(asAdmin);
        await openEdit(asAdmin, name);
        await asAdmin.locator('.field-row').last().getByRole('button', { name: 'Odebrat' }).click();
        await expect(asAdmin.locator('.field-row')).toHaveCount(1);
        await saveAndReturn(asAdmin);

        await expect(row(asAdmin, name).locator('td').nth(2)).toHaveText('2');
    });

    test('TYPE-08 deaktivace: zrušení potvrzení nic nezmění, potvrzení typ deaktivuje', async ({ asAdmin }) => {
        const name = uid('Deaktivace');
        await newType(asAdmin, name, code('deact'));
        await saveAndReturn(asAdmin);

        await row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(asAdmin, false);
        await expect(row(asAdmin, name)).toContainText('Aktivní');

        await row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(asAdmin);
        await expect(row(asAdmin, name)).toContainText('Neaktivní');
        await expect(row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' })).toBeHidden();
    });

    test('TYPE-09 deaktivovaný typ se nenabízí při zakládání dokladu', async ({ asAdmin, asAlice }) => {
        const name = uid('Skrytý typ');
        await newType(asAdmin, name, code('hidden'));
        await saveAndReturn(asAdmin);
        await asAlice.goto('/documents/create');
        await expect(asAlice.locator('#document-type option', { hasText: name })).toHaveCount(1);

        await row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(asAdmin);
        await expect(row(asAdmin, name)).toContainText('Neaktivní');

        await asAlice.reload();
        await expect(asAlice.locator('#document-type option', { hasText: 'Faktura' })).toHaveCount(1);
        await expect(asAlice.locator('#document-type option', { hasText: name })).toHaveCount(0);
        await expect(asAlice.locator('#document-type option', { hasText: 'Starý typ' })).toHaveCount(0);
    });

    test('TYPE-10 název typu s HTML se zobrazí jako text', async ({ asAdmin }) => {
        let dialogs = 0;
        asAdmin.on('dialog', async (dialog) => { dialogs += 1; await dialog.dismiss(); });
        const name = `<img src=x onerror=alert(1)> ${uid('XSS')}`;
        await newType(asAdmin, name, code('xss'));
        await saveAndReturn(asAdmin);

        await expect(row(asAdmin, name)).toBeVisible();
        expect(dialogs).toBe(0);
    });
});

test.describe('Administrace oddělení', () => {
    async function createDepartment(page: Page, name: string): Promise<void> {
        await page.goto('/departments');
        await page.getByRole('button', { name: 'Nové oddělení' }).click();
        await page.locator('#department-name').fill(name);
        await page.getByRole('button', { name: 'Uložit' }).click();
    }

    test('DEP-01 admin založí oddělení a objeví se v seznamu jako aktivní', async ({ asAdmin }) => {
        const name = uid('Oddělení');
        await createDepartment(asAdmin, name);

        await expect(row(asAdmin, name)).toContainText('Aktivní');
        await expect(asAdmin.locator('#department-name')).toBeHidden();
    });

    test('DEP-02 název, který už existuje (i s jinou velikostí písmen), vrátí chybu', async ({ asAdmin }) => {
        await createDepartment(asAdmin, 'FINANCE');

        await expect(asAdmin.locator('.form-panel .field-error')).toHaveText(/už je použita/);
        await expect(asAdmin.locator('tbody td', { hasText: /^FINANCE$/ })).toHaveCount(0);
    });

    test('DEP-03 prázdný název prohlížeč neodešle, Zrušit zavře formulář bez uložení', async ({ asAdmin }) => {
        await asAdmin.goto('/departments');
        await asAdmin.getByRole('button', { name: 'Nové oddělení' }).click();
        await asAdmin.getByRole('button', { name: 'Uložit' }).click();
        await expect(asAdmin.locator('#department-name')).toBeVisible();

        const name = uid('Zrušené');
        await asAdmin.locator('#department-name').fill(name);
        await asAdmin.getByRole('button', { name: 'Zrušit' }).click();
        await expect(asAdmin.locator('#department-name')).toBeHidden();
        await expect(row(asAdmin, name)).toHaveCount(0);
    });

    test('DEP-04 úprava názvu se uloží, formulář ukazuje nadpis úpravy', async ({ asAdmin }) => {
        const name = uid('Přejmenovat');
        await createDepartment(asAdmin, name);
        await row(asAdmin, name).getByRole('button', { name: 'Upravit' }).click();
        await expect(asAdmin.getByRole('heading', { name: 'Úprava oddělení' })).toBeVisible();
        await expect(asAdmin.locator('#department-name')).toHaveValue(name);

        await asAdmin.locator('#department-name').fill(`${name} nové`);
        await asAdmin.getByRole('button', { name: 'Uložit' }).click();
        await expect(row(asAdmin, `${name} nové`)).toBeVisible();
    });

    test('DEP-05 deaktivace s potvrzením; neaktivní oddělení se nenabízí pro nový doklad', async ({ asAdmin, asAlice }) => {
        const name = uid('Rušené');
        await createDepartment(asAdmin, name);
        await row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(asAdmin, false);
        await expect(row(asAdmin, name)).toContainText('Aktivní');
        await row(asAdmin, name).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(asAdmin);
        await expect(row(asAdmin, name)).toContainText('Neaktivní');

        await asAlice.goto('/documents/create');
        await expect(asAlice.locator('#document-department option', { hasText: 'Finance' })).toHaveCount(1);
        await expect(asAlice.locator('#document-department option', { hasText: name })).toHaveCount(0);
        await expect(asAlice.locator('#document-department option', { hasText: 'Archiv' })).toHaveCount(0);
    });
});

test.describe('Nastavení — Naše firma (milník 19)', () => {
    test('OUR-01 prázdná Naše firma vyzve v Propojení typu; neplatné DIČ ukáže chybu u pole; řádky se uloží normalizované a výzva zmizí', async ({ asAdmin, seed }) => {
        await asAdmin.goto(`/document-types/${seed.invoiceType}/edit`);
        await expect(asAdmin.locator('#linking-our-company')).toBeVisible();
        await expect(asAdmin.locator('#linking-our-company a')).toHaveAttribute('href', /\/settings#setting-our-company$/);

        await asAdmin.goto('/settings');
        const panel = asAdmin.locator('#setting-our-company');
        await expect(panel.locator('#our-company-empty')).toBeVisible();
        await panel.locator('.our-company-ico').first().fill('1234567');
        await panel.locator('.our-company-dic').first().fill('12345678');
        await panel.locator('#our-company-save').click();
        await expect(panel.locator('.field-error', { hasText: 'Toto není DIČ' })).toBeVisible();

        await panel.locator('.our-company-dic').first().fill('cz 0123 4567');
        await panel.getByRole('button', { name: 'Přidat firmu' }).click();
        await panel.locator('.our-company-ico').nth(1).fill('61835297');
        await panel.locator('#our-company-save').click();
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await asAdmin.reload();
        await expect(panel.locator('.our-company-ico')).toHaveCount(2);
        await expect(panel.locator('.our-company-ico').first()).toHaveValue('01234567');
        await expect(panel.locator('.our-company-dic').first()).toHaveValue('CZ01234567');
        await expect(panel.locator('.our-company-ico').nth(1)).toHaveValue('61835297');
        await expect(panel.locator('#our-company-empty')).toBeHidden();

        await asAdmin.goto(`/document-types/${seed.invoiceType}/edit`);
        await expect(asAdmin.locator('#type-linking h3')).toBeVisible();
        await expect(asAdmin.locator('#linking-our-company')).toBeHidden();

        await asAdmin.goto('/settings');
        await panel.getByRole('button', { name: 'Odebrat', exact: true }).first().click();
        await panel.getByRole('button', { name: 'Odebrat', exact: true }).first().click();
        await panel.locator('#our-company-save').click();
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await expect(panel.locator('#our-company-empty')).toBeVisible();
    });
});

test.describe('Propojení typu — návrh slov od modulu (milník 19)', () => {
    test('LW-01 bez modulu tlačítko chybí; návrhy se odškrtnou i po změně cíle, chyba modulu je nechá a Zahodit vrátí formulář', async ({ asAdmin, seed, problems }) => {
        await asAdmin.goto(`/document-types/${seed.invoiceType}/edit`);
        await expect(asAdmin.locator('#type-linking h3')).toBeVisible();
        await expect(asAdmin.locator('#linking-words-ask')).toBeHidden();

        const asked: unknown[] = [];
        const answers = [
            { status: 200, json: { data: { module: { slug: 'slova-e2e', name: 'Modul slov E2E' }, search_words: ['faktury'], own_labels: ['Invoice No.'], targets: [{ target_type_id: seed.contractType, labels: ['Contract No.'] }], dropped: 0 } } },
            { status: 502, json: { error: { code: 'module_error', message: 'Modul návrh nevrátil. Poskytovatel má výpadek.' } } },
        ];
        await asAdmin.route('**/api/admin/linking/word-modules', (route) => route.fulfill({ json: { data: [{ slug: 'slova-e2e', name: 'Modul slov E2E' }] } }));
        await asAdmin.route(`**/api/document-types/${seed.invoiceType}/linking/words`, (route) => {
            asked.push(route.request().postDataJSON());
            return route.fulfill(answers.shift() ?? { status: 500, json: {} });
        });
        await asAdmin.reload();
        const panel = asAdmin.locator('#type-linking');
        await expect(panel.locator('#linking-words-ask')).toBeVisible();
        await expect(panel.locator('#linking-words-module option')).toHaveText(['Modul slov E2E']);

        await panel.getByRole('button', { name: 'Přidat odkaz na typ' }).click();
        const target = panel.locator('.linking-target').last();
        await target.locator('select').selectOption(String(seed.contractType));
        await target.locator('textarea').fill('Číslo smlouvy');
        await panel.locator('#linking-words').fill('faktura');

        await panel.locator('#linking-suggest').click();
        await expect(panel.locator('#linking-proposals')).toBeVisible();
        await expect(panel.locator('#linking-words')).toHaveValue('faktura\nfaktury');
        await expect(panel.locator('#linking-own-labels')).toHaveValue('Invoice No.');
        await expect(target.locator('textarea')).toHaveValue('Číslo smlouvy\nContract No.');

        await target.locator('select').selectOption(String(seed.invoiceType));
        await panel.locator(`[data-proposals="target-${seed.contractType}"]`).getByLabel('Contract No.').uncheck();
        await expect(target.locator('textarea')).toHaveValue('Číslo smlouvy');

        await panel.locator('#linking-suggest').click();
        await expect(panel.locator('.error')).toHaveText('Modul návrh nevrátil. Poskytovatel má výpadek.');
        expect((asked[1] as { linking: { search_words: string[] } }).linking.search_words).toEqual(['faktura']);
        await expect(panel.locator('#linking-proposals')).toBeVisible();
        await expect(panel.locator('#linking-words')).toHaveValue('faktura\nfaktury');
        await expect(panel.locator('#linking-own-labels')).toHaveValue('Invoice No.');
        await expect(target.locator('textarea')).toHaveValue('Číslo smlouvy');

        await panel.locator('#linking-proposals-discard').click();
        await expect(panel.locator('#linking-proposals')).toBeHidden();
        await expect(panel.locator('#linking-words')).toHaveValue('faktura');
        await expect(panel.locator('#linking-own-labels')).toHaveValue('');
        expect(asked).toHaveLength(2);
        const expected = problems.list.findIndex((problem) => problem.startsWith('HTTP 502 POST') && problem.endsWith(`/api/document-types/${seed.invoiceType}/linking/words`));
        expect(expected, 'the module error came as 502 like from the real endpoint').toBeGreaterThanOrEqual(0);
        problems.list.splice(expected, 1);
    });
});
