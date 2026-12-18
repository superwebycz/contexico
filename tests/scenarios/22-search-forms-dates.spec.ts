import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { code, createDepartment, createType, fillDocument, login, processQueue, result, searchFor, uid } from './support';

// Milník 16 (SC-110 až SC-112): hledání najde jiné tvary slov a data psaná různě; číslo dokladu, IČO a částku najde
// na prvním místě jako dřív. Vlastní typ dokumentu a vlastní doklady s textovými přílohami, hledá se jen v něm.

test.describe.serial('Hledání: tvary slov a data', () => {
    let admin: Page;
    let dir = '';
    const department = uid('Oddělení hledání tvarů');
    const typeName = uid('Doklad hledání tvarů');
    const suffix = String(Date.now()).slice(-6);
    const numbers = { invoice: `FV-2026-9${suffix}`, ico: `7${suffix}1` };
    const names = {
        kukla: uid('Dodací list A'), toner: uid('Objednávka B'), paper: uid('Objednávka C'), date: uid('Faktura D'),
        slash: uid('Smlouva E'), invoice: uid('Faktura F'), ico: uid('Faktura G'), amount: uid('Faktura H'),
    };

    async function documentWithText(name: string, fileName: string, text: string, number = 'H-1'): Promise<void> {
        const file = path.join(dir, fileName);
        fs.writeFileSync(file, text);
        await fillDocument(admin, typeName, department, name, { doc_number: number });
        await admin.locator('#document-files').setInputFiles([file]);
        await admin.getByRole('button', { name: 'Uložit' }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        await expect(admin.getByRole('heading', { name })).toBeVisible();
    }

    async function resultNames(q: string): Promise<string[]> {
        await searchFor(admin, q, { type: typeName });
        return admin.locator('table.documents-table tbody tr td.doc-name > a').allInnerTexts();
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        dir = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-search-forms-'));
        admin = await (await browser.newContext({ baseURL: String(testInfo.project.use.baseURL), viewport: { width: 1280, height: 900 } })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('hledani_tvary'), [{ name: 'Číslo dokladu', key: 'doc_number', type: 'Text', required: true }]);
        await documentWithText(names.kukla, 'kukla.txt', 'Dodací list: svářečská kukla automatická, 2 ks.');
        await documentWithText(names.toner, 'toner.txt', 'Objednávka: tonerové kazety do tiskárny, 4 ks.');
        await documentWithText(names.paper, 'papir.txt', 'Objednávka: kancelářský papír A4, 5 balení.');
        await documentWithText(names.date, 'datum.txt', 'Faktura vystavena dne 17. října 2026.');
        await documentWithText(names.slash, 'lomitko.txt', 'Contract signed on 03/04/2026.');
        await documentWithText(names.invoice, 'cislo.txt', 'Faktura za služby, číslo v hlavičce dokladu.', numbers.invoice);
        await documentWithText(names.ico, 'ico.txt', `Dodavatel: Kovárna Novák s.r.o., IČO: ${numbers.ico}.`);
        await documentWithText(names.amount, 'castka.txt', 'Celkem k úhradě 12 480,50 Kč.');
        processQueue();
        await expect.poll(() => resultNames('svářečská kukla'), { timeout: 60_000, intervals: [2000] }).toContain(names.kukla);
    });

    test.afterAll(async () => {
        await admin.context().close();
        if (dir !== '') fs.rmSync(dir, { recursive: true, force: true });
    });

    test('SC-110 jiný tvar slova: „svářečské kukly“ a „tonerových kazet“ najdou doklady s „svářečská kukla“ a „tonerové kazety“, uvozovky zůstanou přesné', async () => {
        expect(await resultNames('svářečské kukly')).toEqual([names.kukla]);
        const hit = result(admin, names.kukla);
        await expect(hit.locator('mark').filter({ hasText: 'svářečská' })).toBeVisible();
        await expect(hit).toContainText('příloha kukla.txt');

        expect((await resultNames('tonerových kazet'))[0]).toBe(names.toner);
        expect(await resultNames('objednávka tonerových kazet')).toEqual([names.toner, names.paper]);

        expect(await resultNames('"svářečské kukly"')).toEqual([]);
        await expect(admin.locator('.search-empty')).toBeVisible();
        expect(await resultNames('"svářečská kukla"')).toEqual([names.kukla]);
    });

    test('SC-111 datum psané různě: „17. října 2026“ najdou dotazy 17.10.2026, 2026-10-17 a October 17, 2026; 03/04/2026 oba výklady; jiné datum nic', async () => {
        for (const q of ['17.10.2026', '2026-10-17', 'October 17, 2026']) {
            expect(await resultNames(q), q).toEqual([names.date]);
            const hit = result(admin, names.date);
            await expect(hit.locator('mark').filter({ hasText: '17. října 2026' })).toBeVisible();
            await expect(hit).toContainText('příloha datum.txt');
        }
        expect(await resultNames('faktura 17. 10. 2026')).toEqual([names.date]);

        expect(await resultNames('3. 4. 2026')).toEqual([names.slash]);
        expect(await resultNames('4. 3. 2026')).toEqual([names.slash]);
        expect(await resultNames('5. 4. 2026')).toEqual([]);
        expect(await resultNames('18.10.2026')).toEqual([]);
    });

    test('SC-112 nic se nezhoršilo: číslo dokladu, IČO a částka mají svůj doklad na prvním místě', async () => {
        expect((await resultNames(numbers.invoice))[0]).toBe(names.invoice);
        await expect(result(admin, names.invoice)).toContainText('metadata');
        expect((await resultNames(numbers.ico))[0]).toBe(names.ico);
        expect((await resultNames(`IČO ${numbers.ico}`))[0]).toBe(names.ico);
        expect((await resultNames('12 480,50'))[0]).toBe(names.amount);
    });
});
