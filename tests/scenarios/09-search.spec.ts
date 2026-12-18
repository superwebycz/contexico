import { test, expect, type Page } from '@playwright/test';
import {
    PEOPLE, code, confirmDialog, createDepartment, createDocument, createType, ensureUsers, hasTesseract, login, pageAs, processQueue, result, results, searchFor, setWorkflow, submitForApproval, textStatus, uid,
} from './support';

test.describe.serial('Hledání a extrakce textu z příloh', () => {
    let admin: Page;
    let author: Page;
    let chief: Page;
    let stranger: Page;
    let deputy: Page;
    let baseURL: string;

    const department = uid('Hledání');
    const otherDepartment = uid('Hledání jiné');
    const typeName = uid('Smlouva k hledání');
    const otherType = uid('Faktura k hledání');
    const number = String(Date.now()).slice(-9);

    const contract = (page: Page, name: string, files: string[] = [], dept = department, type = typeName, contractNumber = 'H-1') =>
        createDocument(page, type, dept, name, { contract_number: contractNumber }, files);

    test.beforeAll(async ({ browser }, testInfo) => {
        baseURL = String(testInfo.project.use.baseURL);
        ensureUsers(Object.values(PEOPLE));
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 } })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createDepartment(admin, otherDepartment);
        await createType(admin, typeName, code('hledana'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        await createType(admin, otherType, code('hledana_jina'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text', required: true }]);
        await setWorkflow(admin, department, [{ name: 'Vedoucí', approvers: [PEOPLE.chief.name] }]);
        [author, chief, stranger, deputy] = await Promise.all([PEOPLE.author, PEOPLE.chief, PEOPLE.stranger, PEOPLE.deputy].map((person) => pageAs(browser, baseURL, person)));
    });

    test.afterAll(async () => {
        for (const page of [admin, author, chief, stranger, deputy]) {
            await page.context().close();
        }
    });

    test('SC-34 PDF s textovou vrstvou: po zpracování ho hledání kontrolního slova najde a ukázka slovo zvýrazní', async () => {
        const name = uid('Smlouva s PDF');
        await contract(author, name, ['search-text.pdf']);
        processQueue();

        await expect(await textStatus(author, 'search-text.pdf')).toHaveText('Zpracováno', { timeout: 20_000 });

        await searchFor(author, 'borůvkovník', { department });
        const hit = result(author, name);
        await expect(hit).toBeVisible();
        await expect(hit.locator('mark').filter({ hasText: 'borůvkovník' })).toBeVisible();
        await expect(hit).toContainText('příloha search-text.pdf');
    });

    test('SC-35 sken jako obrázek se najde přes OCR, dotaz bez diakritiky najde slovo s diakritikou', async () => {
        test.skip(!hasTesseract(), 'Tesseract s jazykem ces není nainstalován (sudo apt install tesseract-ocr tesseract-ocr-ces).');
        const name = uid('Sken smlouvy');
        await contract(author, name, ['search-scan.png']);
        processQueue();

        await expect(await textStatus(author, 'search-scan.png')).toHaveText('Zpracováno', { timeout: 20_000 });

        await searchFor(author, 'safranovnik', { department });
        await expect(result(author, name)).toBeVisible();
        await expect(result(author, name).locator('mark').filter({ hasText: /šafránovník/i })).toBeVisible();
    });

    test('SC-36 hledání podle názvu a čísla smlouvy bez příloh; úprava metadat konceptu se projeví hned', async () => {
        const name = uid('Rámcová dohoda bez příloh');
        const id = await contract(author, name, [], department, typeName, `SML-${number}`);

        await searchFor(author, `SML-${number}`);
        await expect(result(author, name)).toBeVisible();
        await expect(result(author, name)).toContainText('metadata');
        await searchFor(author, name);
        await expect(result(author, name)).toContainText('název');

        await author.goto(`/documents/${id}/edit`);
        await author.locator('#meta-contract_number').fill(`DOD-${number}7`);
        await author.getByRole('button', { name: 'Uložit' }).click();
        await author.waitForURL(new RegExp(`/documents/${id}$`));

        await searchFor(author, `${number}7`);
        await expect(result(author, name)).toBeVisible();
        await searchFor(author, `"SML-${number}"`);
        await expect(result(author, name)).toHaveCount(0);
    });

    test('SC-37 viditelnost: cizí uživatel doklad nenajde, schvalovatel až po odeslání, autor vždy', async () => {
        const name = uid('Důvěrná smlouva');
        const id = await contract(author, name);

        await searchFor(stranger, `"${name}"`);
        await expect(stranger.getByText('Hledanému textu neodpovídá žádný doklad')).toBeVisible();
        await searchFor(chief, `"${name}"`);
        await expect(chief.getByText('Hledanému textu neodpovídá žádný doklad')).toBeVisible();

        await submitForApproval(author, id);

        await searchFor(chief, name, { literal: true });
        await expect(result(chief, name)).toBeVisible();
        await searchFor(stranger, `"${name}"`);
        await expect(stranger.getByText('Hledanému textu neodpovídá žádný doklad')).toBeVisible();
        await searchFor(stranger, name, { literal: true });
        await expect(result(stranger, name)).toHaveCount(0);
        await searchFor(author, name, { literal: true });
        await expect(result(author, name)).toBeVisible();
    });

    test('SC-38 odebraná příloha zmizí z hledání', async () => {
        const removalDepartment = otherDepartment;
        const name = uid('Doklad s odebranou přílohou');
        const id = await contract(author, name, ['search-text.pdf'], removalDepartment);
        processQueue();
        await expect(await textStatus(author, 'search-text.pdf')).toHaveText('Zpracováno', { timeout: 20_000 });
        await searchFor(author, 'borůvkovník', { department: removalDepartment });
        await expect(result(author, name)).toBeVisible();

        await author.goto(`/documents/${id}`);
        await author.locator('tbody tr').filter({ hasText: 'search-text.pdf' }).getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(author);
        await expect(author.locator('tbody tr').filter({ hasText: 'search-text.pdf' })).toHaveCount(0);

        await searchFor(author, 'borůvkovník', { department: removalDepartment });
        await expect(result(author, name)).toHaveCount(0);
    });

    test('SC-39 validace dotazu: krátký dotaz a samé operátory ukážou chybu, speciální znaky neskončí chybou serveru', async () => {
        await searchFor(chief, 'ab');
        await expect(chief.locator('.error')).toHaveText('Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');

        await searchFor(chief, '+-<>()~*"@');
        await expect(chief.locator('.error')).toHaveText('Zadejte alespoň jedno slovo o délce alespoň 3 znaků.');

        for (const q of ["smlouva' OR 1=1 --", '"smlouva <script>alert(1)</script>', 'Ελληνικά 📄 smlouva']) {
            await searchFor(chief, q);
            await expect(chief.getByText('Načtení se nezdařilo.')).toHaveCount(0);
            await expect(chief.locator('#documents-search-total, #documents-empty-search').filter({ visible: true })).toBeVisible();
        }
        await chief.goto('/dashboard');
        await chief.locator('#topsearch-q').fill('borůvkovník');
        await chief.locator('#topsearch-q').press('Enter');
        await chief.waitForURL(/\/documents\?q=/);
        await expect(chief.locator('#topsearch-q')).toHaveValue('borůvkovník');
    });

    test('SC-40 filtry typu, oddělení a stavu zužují výsledky a kombinují se s dotazem', async () => {
        const word = `filtr${number}`;
        const a = await contract(stranger, uid(`${word} smlouva A`), [], department, typeName);
        await contract(stranger, uid(`${word} faktura B`), [], otherDepartment, otherType);

        await searchFor(stranger, word);
        await expect(results(stranger)).toHaveCount(2);
        await searchFor(stranger, word, { type: otherType });
        await expect(results(stranger)).toHaveCount(1);
        await expect(results(stranger)).toContainText('faktura B');
        await searchFor(stranger, word, { department });
        await expect(results(stranger)).toHaveCount(1);
        await expect(results(stranger)).toContainText('smlouva A');

        await submitForApproval(stranger, a);
        await searchFor(stranger, word, { status: 'Ve schvalování' });
        await expect(results(stranger)).toHaveCount(1);
        await expect(results(stranger)).toContainText('smlouva A');
        await searchFor(stranger, word, { status: 'Koncept', department });
        await expect(stranger.getByText('Hledanému textu neodpovídá žádný doklad')).toBeVisible();
    });

    test('SC-41 poškozený soubor skončí chybou, admin ho v Indexaci zopakuje, běžný uživatel Indexaci nevidí, doklad jde odeslat', async () => {
        const name = uid('Doklad s poškozeným PDF');
        const id = await contract(deputy, name, ['search-corrupt.pdf']);
        processQueue();
        await expect(await textStatus(deputy, 'search-corrupt.pdf')).toHaveText('Chyba: soubor je poškozený', { timeout: 20_000 });

        await admin.goto('/indexing');
        await expect(admin.getByRole('heading', { name: 'Indexace' })).toBeVisible();
        await expect(admin.locator('tbody tr').filter({ hasText: name })).toContainText('soubor je poškozený');
        await admin.getByRole('button', { name: 'Zopakovat neúspěšné' }).click();
        await expect(admin.getByText(/Zařazeno znovu: \d+/)).toBeVisible();
        processQueue();
        await admin.reload();
        await expect(admin.locator('tbody tr').filter({ hasText: name })).toContainText('soubor je poškozený');

        await deputy.goto('/dashboard');
        await expect(deputy.locator('nav.sidebar').getByRole('link', { name: 'Indexace' })).toHaveCount(0);
        const response = await deputy.goto('/indexing');
        expect(response?.status()).toBe(403);

        await submitForApproval(deputy, id);
        await deputy.goto(`/documents/${id}`);
        await expect(await textStatus(deputy, 'search-corrupt.pdf')).toHaveText('Chyba: soubor je poškozený');
    });
});
