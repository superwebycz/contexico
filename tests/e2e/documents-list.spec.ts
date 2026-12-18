import { test, expect } from './support/fixtures';
import { USERS } from './support/env';
import { createContract, uid } from './support/ui';

test.describe('Seznam dokladů', () => {
    test('DOC-L-01 uživatel vidí jen své doklady se všemi sloupci', async ({ asAlice }) => {
        await asAlice.goto('/documents');

        await expect(asAlice.locator('thead th')).toHaveText(['', 'Název dokladu', 'Typ dokumentu', 'Partner', 'Oddělení', 'Stav', 'Související', 'Autor', 'Vytvořeno']);
        await expect(asAlice.getByRole('link', { name: 'Faktura na verzi 1' })).toBeVisible();
        await expect(asAlice.getByText('Bobova tajná faktura')).toHaveCount(0);
        await expect(asAlice.getByText('Smlouva Carol 01')).toHaveCount(0);
        for (const author of await asAlice.locator('tbody tr td:nth-child(8)').allInnerTexts()) {
            expect(author).toBe(USERS.alice.name);
        }
    });

    test('DOC-L-02 filtr podle typu, oddělení a stavu a jejich zrušení', async ({ asCarol }) => {
        await asCarol.goto('/documents');
        await expect(asCarol.locator('.pager')).toContainText('celkem 30');

        await asCarol.locator('#filter-department').selectOption({ label: 'Finance' });
        await asCarol.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asCarol.locator('.pager')).toBeHidden();
        await expect(asCarol.locator('tbody tr')).toHaveCount(15);
        for (const department of await asCarol.locator('tbody tr td:nth-child(5)').allInnerTexts()) {
            expect(department).toBe('Finance');
        }

        await asCarol.locator('#filter-type').selectOption({ label: 'Faktura' });
        await asCarol.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asCarol.getByText('Filtrům neodpovídá žádný doklad.')).toBeVisible();
        await expect(asCarol.getByText('Zatím nemáte žádné doklady.')).toBeHidden();

        await asCarol.getByRole('button', { name: 'Zrušit filtry' }).click();
        await expect(asCarol.locator('#filter-type')).toHaveValue('');
        await expect(asCarol.locator('.pager')).toContainText('celkem 30');

        await asCarol.locator('#filter-status').selectOption({ label: 'Koncept' });
        await asCarol.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asCarol.locator('.pager')).toContainText('celkem 30');
    });

    test('DOC-L-03 stránkování: 25 na stránku, Další, Předchozí a stav tlačítek', async ({ asCarol }) => {
        await asCarol.goto('/documents');
        const pager = asCarol.locator('.pager');

        await expect(asCarol.locator('tbody tr')).toHaveCount(25);
        await expect(pager).toContainText('Strana 1 z 2, celkem 30');
        await expect(pager.getByRole('button', { name: 'Předchozí' })).toBeDisabled();
        await pager.getByRole('button', { name: 'Další' }).click();
        await expect(pager).toContainText('Strana 2 z 2');
        await expect(asCarol.locator('tbody tr')).toHaveCount(5);
        await expect(pager.getByRole('button', { name: 'Další' })).toBeDisabled();
        await pager.getByRole('button', { name: 'Předchozí' }).click();
        await expect(pager).toContainText('Strana 1 z 2');
    });

    test('DOC-L-04 nejnovější doklad je v seznamu první', async ({ asAlice }) => {
        const name = uid('Nejnovější');
        await createContract(asAlice, name);
        await asAlice.goto('/documents');

        await expect(asAlice.locator('tbody tr').first()).toContainText(name);
    });

    test('DOC-L-05 filtr autora vidí jen admin a funguje', async ({ asAdmin, asAlice }) => {
        await asAlice.goto('/documents');
        await expect(asAlice.locator('#filter-author')).toBeHidden();

        await asAdmin.goto('/documents');
        await expect(asAdmin.locator('#filter-author')).toBeVisible();
        await asAdmin.locator('#filter-author').selectOption({ label: USERS.bob.name });
        await asAdmin.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(asAdmin.locator('tbody tr')).toHaveCount(1);
        await expect(asAdmin.locator('tbody tr')).toContainText('Bobova tajná faktura');
    });

    test('DOC-L-06 admin vidí doklady všech autorů', async ({ asAdmin }) => {
        await asAdmin.goto('/documents');
        await expect(asAdmin.locator('tbody tr').first()).toBeVisible();

        const authors = new Set(await asAdmin.locator('tbody tr td:nth-child(8)').allInnerTexts());
        expect(authors.size).toBeGreaterThan(1);
    });

    test('DOC-L-07 kliknutí na název otevře detail', async ({ asAlice }) => {
        await asAlice.goto('/documents');
        await asAlice.getByRole('link', { name: 'Faktura na verzi 1' }).click();

        await expect(asAlice).toHaveURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name: 'Faktura na verzi 1' })).toBeVisible();
    });

    test('DOC-L-08 tlačítko Nový doklad otevře formulář', async ({ asAlice }) => {
        await asAlice.goto('/documents');
        await asAlice.getByRole('link', { name: 'Nový doklad' }).click();

        await expect(asAlice).toHaveURL(/\/documents\/create$/);
    });
});

test.describe('Detail a úprava dokladu', () => {
    test('DOC-D-01 detail ukazuje typ, oddělení, stav, autora, data a verzi typu', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceV1Document}`);
        const details = asAlice.locator('.details').first();

        for (const [label, value] of [['Typ dokumentu', 'Faktura'], ['Oddělení', 'Finance'], ['Stav', 'Koncept'], ['Autor', USERS.alice.name]]) {
            await expect(details.locator('dt', { hasText: label }).locator('xpath=following-sibling::dd[1]')).toHaveText(value);
        }
        await expect(asAlice.getByText('Doklad se řídí verzí 1 typu dokumentu.')).toBeVisible();
    });

    test('DOC-D-02 doklad na starší verzi typu ukazuje jen pole své verze', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceV1Document}`);

        await expect(asAlice.locator('.details-row', { hasText: 'Číslo faktury' }).locator('dd')).toHaveText('FV-V1');
        await expect(asAlice.locator('.details-row', { hasText: 'Variabilní symbol' })).toHaveCount(0);
        await expect(asAlice.locator('.details-row')).toHaveCount(7);
    });

    test('DOC-D-03 cizí doklad: hláška Doklad nebyl nalezen a žádná data', async ({ asAlice, seed }) => {
        for (const uri of [`/documents/${seed.bobDocument}`, `/documents/${seed.bobDocument}/edit`, '/documents/999999', '/documents/999999/edit']) {
            await asAlice.goto(uri);
            await expect(asAlice.locator('.error')).toHaveText('Doklad nebyl nalezen.');
            await expect(asAlice.getByText('Bobova tajná faktura')).toHaveCount(0);
            await expect(asAlice.getByText('BOB-1')).toHaveCount(0);
        }
    });

    test('DOC-D-04 admin cizí doklad vidí i upraví', async ({ asAdmin, seed }) => {
        await asAdmin.goto(`/documents/${seed.bobDocument}`);
        await expect(asAdmin.getByRole('heading', { name: 'Bobova tajná faktura' })).toBeVisible();
        await asAdmin.getByRole('link', { name: 'Upravit' }).click();

        await expect(asAdmin.locator('#document-name')).toHaveValue('Bobova tajná faktura');
        await expect(asAdmin.locator('#meta-variable_symbol')).toHaveValue('777');
    });

    test('DOC-E-01 úprava názvu, oddělení a metadat se uloží a detail ji ukáže', async ({ asAlice }) => {
        await createContract(asAlice, uid('K úpravě'));
        await asAlice.getByRole('link', { name: 'Upravit' }).click();
        const name = uid('Upraveno');
        await asAlice.locator('#document-name').fill(name);
        await asAlice.locator('#document-department').selectOption({ label: 'Obchod' });
        await asAlice.locator('#meta-contract_number').fill('S-UPRAV');
        await asAlice.locator('#meta-valid_from').fill('2027-01-01');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name })).toBeVisible();
        await expect(asAlice.locator('.details dd', { hasText: 'Obchod' })).toBeVisible();
        await expect(asAlice.locator('.details-row', { hasText: 'Číslo smlouvy' }).locator('dd')).toHaveText('S-UPRAV');
        await expect(asAlice.locator('.details-row', { hasText: 'Platnost od' }).locator('dd')).toHaveText('1. 1. 2027');
    });

    test('DOC-E-02 úprava dokladu na verzi 1 nevyžaduje pole přidané ve verzi 2', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceV1Document}/edit`);

        await expect(asAlice.getByText('Doklad se řídí verzí 1 typu dokumentu.')).toBeVisible();
        await expect(asAlice.locator('#meta-variable_symbol')).toHaveCount(0);
        await expect(asAlice.locator('#meta-invoice_number')).toHaveValue('FV-V1');
        await expect(asAlice.locator('#meta-amount_total')).toHaveValue('100');
        await asAlice.locator('#meta-quantity').fill('3');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();

        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details-row', { hasText: 'Množství' }).locator('dd')).toHaveText('3');
    });

    test('DOC-E-03 typ dokumentu nelze při úpravě změnit', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceV1Document}/edit`);

        await expect(asAlice.locator('#document-type')).toBeDisabled();
        await expect(asAlice.locator('#document-type')).toHaveValue(String(seed.invoiceType));
    });

    test('DOC-E-04 vymazání nepovinné hodnoty ji odstraní', async ({ asAlice }) => {
        await createContract(asAlice, uid('Mazání hodnoty'));
        await asAlice.getByRole('link', { name: 'Upravit' }).click();
        await asAlice.locator('#meta-valid_from').fill('2027-05-01');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details-row', { hasText: 'Platnost od' }).locator('dd')).toHaveText('1. 5. 2027');

        await asAlice.getByRole('link', { name: 'Upravit' }).click();
        await asAlice.locator('#meta-valid_from').fill('');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details-row', { hasText: 'Platnost od' }).locator('dd')).toHaveText('–');
    });

    test('DOC-E-05 doklad ve zrušeném oddělení: oddělení zůstane označené (neaktivní) a lze uložit', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceArchivedDocument}/edit`);

        await expect(asAlice.locator('#document-department option:checked')).toHaveText('Archiv (neaktivní)');
        await asAlice.locator('#document-name').fill('Smlouva v archivu');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.locator('.details dd', { hasText: 'Archiv' })).toBeVisible();
    });

    test('DOC-E-06 v úpravě nelze vymazat povinné pole', async ({ asAlice, seed }) => {
        await asAlice.goto(`/documents/${seed.aliceV1Document}/edit`);
        await asAlice.locator('#meta-invoice_number').fill('');
        await asAlice.getByRole('button', { name: 'Uložit' }).click();

        await expect(asAlice).toHaveURL(/\/edit$/);
        await asAlice.goto(`/documents/${seed.aliceV1Document}`);
        await expect(asAlice.locator('.details-row', { hasText: 'Číslo faktury' }).locator('dd')).toHaveText('FV-V1');
    });
});
