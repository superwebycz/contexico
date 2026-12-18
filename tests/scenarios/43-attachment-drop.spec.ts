import { test, expect, type Locator, type Page } from '@playwright/test';
import fs from 'node:fs';
import {
    api, code, createDocument, ensureUser, ensureUsers, fillDocument, fixture, pageAs, restoreLocales, scenarioEmail, submitForApproval, uid, useLocale, type ScenarioUser,
} from './support';

type Payload = { name: string; type: string; bytes: number[] };

const FILES_POST = /\/api\/documents\/\d+\/files$/;

function payload(name: string, type: string, source = name): Payload {
    return { name, type, bytes: Array.from(fs.readFileSync(fixture(source))) };
}

function raw(name: string, type: string, content: string | Buffer): Payload {
    return { name, type, bytes: Array.from(typeof content === 'string' ? Buffer.from(content) : content) };
}

async function drag(page: Page, selector: string, kinds: string[], files: Payload[]): Promise<boolean[]> {
    return page.evaluate(([selector, kinds, files]) => {
        const data = new DataTransfer();
        for (const file of files as Payload[]) data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
        const target = document.querySelector(selector as string) as Element;
        return (kinds as string[]).map((kind) => target.dispatchEvent(new DragEvent(kind, { bubbles: true, cancelable: true, dataTransfer: data })));
    }, [selector, kinds, files] as const);
}

async function dropInBox(page: Page, files: Payload[]): Promise<void> {
    expect(await drag(page, 'h2', ['dragenter'], files)).toEqual([false]);
    await expect(page.locator('#upload-box')).toHaveAttribute('data-drag', 'page');
    expect(await drag(page, '#upload-box .upload-box-text', ['dragover'], files)).toEqual([false]);
    await expect(page.locator('#upload-box')).toHaveAttribute('data-drag', 'box');
    expect(await drag(page, '#upload-box .upload-box-text', ['drop'], files)).toEqual([false]);
    await expect(page.locator('#upload-box')).not.toHaveAttribute('data-drag', /./);
}

async function paste(page: Page, files: Payload[], onFocused = false): Promise<boolean> {
    return page.evaluate(([files, onFocused]) => {
        const data = new DataTransfer();
        for (const file of files as Payload[]) data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
        const target: EventTarget = onFocused && document.activeElement ? document.activeElement : document;
        return target.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data }));
    }, [files, onFocused] as const);
}

function sentFiles(page: Page): string[] {
    const sent: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && FILES_POST.test(request.url())) sent.push(request.url());
    });
    return sent;
}

function items(page: Page): Locator {
    return page.locator('#upload-list li');
}

function item(page: Page, name: string): Locator {
    return items(page).filter({ has: page.locator('.upload-item-name', { hasText: name }) });
}

function attachments(page: Page): Locator {
    return page.locator('.files-table tbody tr .file-name-text > span:first-child');
}

function uploadedEvents(page: Page): Locator {
    return page.locator('#history-panel li[data-event="document.file_uploaded"]');
}

function failure(page: Page): Locator {
    return page.locator('.error').filter({ has: page.getByRole('link', { name: /^(Detail dokladu|Document details)$/ }) });
}

async function markPage(page: Page): Promise<void> {
    await expect(page.locator('#upload-box')).toBeVisible();
    await page.evaluate(() => { (window as unknown as { dropMarker: number }).dropMarker = 1; });
}

async function stillSamePage(page: Page): Promise<void> {
    expect(await page.evaluate(() => (window as unknown as { dropMarker?: number }).dropMarker)).toBe(1);
}

test.describe.serial('Nahrávání příloh přetažením', () => {
    const runAdmin: ScenarioUser = { name: uid('Správce přetažení příloh'), email: scenarioEmail('admin') };
    const author: ScenarioUser = { name: uid('Autor přetažení příloh'), email: scenarioEmail('autor') };
    const english: ScenarioUser = { name: uid('Author drag and drop'), email: scenarioEmail('english') };
    const department = uid('Archiv přetažených příloh');
    const typeName = uid('Smlouva s přetaženými přílohami');
    let adminPage: Page;
    let authorPage: Page;
    let englishPage: Page;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(180_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUsers([author, english]);
        adminPage = await pageAs(browser, baseURL, runAdmin);
        authorPage = await pageAs(browser, baseURL, author);
        englishPage = await pageAs(browser, baseURL, english);
        const created = await api<{ data: { id: number } }>(adminPage, 'POST', '/departments', { name: department });
        expect(created.status, `POST /api/departments: ${JSON.stringify(created.data)}`).toBe(201);
        const type = await api(adminPage, 'POST', '/document-types', { name: typeName, code: code('smlouva_pretazeni'), fields: [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: true }] });
        expect(type.status, `POST /api/document-types: ${JSON.stringify(type.data)}`).toBe(201);
        const approver = await api<{ data: { id: number } }>(adminPage, 'GET', '/me');
        expect(approver.status, 'GET /api/me').toBe(200);
        const workflow = await api(adminPage, 'PUT', `/departments/${created.data.data.id}/workflow`, { levels: [{ level_order: 1, name: uid('Schválení přetažených příloh'), approvers: [approver.data.data.id] }] });
        expect(workflow.status, `PUT /api/departments/${created.data.data.id}/workflow: ${JSON.stringify(workflow.data)}`).toBe(200);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        for (const page of [englishPage, authorPage, adminPage]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-207 detail: tři soubory puštěné do pole, jeden odebraný křížkem, Nahrát; přílohy, náhled a historie bez obnovení stránky', async () => {
        const page = authorPage;
        await createDocument(page, typeName, department, uid('Doklad s přetaženými přílohami'), { contract_number: 'DR-207' });
        await markPage(page);
        const sent = sentFiles(page);
        await expect(page.locator('#upload-box')).toContainText('Přetáhněte soubory sem nebo');
        await expect(page.getByRole('button', { name: 'Vybrat soubory' })).toBeVisible();
        await expect(uploadedEvents(page)).toHaveCount(0);

        await dropInBox(page, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png'), payload('sample.txt', 'text/plain')]);
        await expect(items(page).locator('.upload-item-name')).toHaveText(['sample.pdf', 'sample.png', 'sample.txt']);
        await expect(items(page).locator('.upload-item-state')).toHaveText(['Připraveno', 'Připraveno', 'Připraveno']);
        await item(page, 'sample.png').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(page).locator('.upload-item-name')).toHaveText(['sample.pdf', 'sample.txt']);
        expect(sent).toHaveLength(0);

        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(items(page)).toHaveCount(0, { timeout: 30_000 });
        await expect(attachments(page)).toHaveText(['sample.pdf', 'sample.txt']);
        await expect(uploadedEvents(page)).toHaveCount(2);
        await expect(page.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        await expect(page.getByRole('button', { name: 'Nahrát' })).toBeEnabled();
        expect(sent).toHaveLength(2);
        await stillSamePage(page);
    });

    test('SC-208 předkontrola odmítne program a prázdný soubor hned, falešné PDF odmítne server, obrázek se nahraje', async () => {
        const page = authorPage;
        await createDocument(page, typeName, department, uid('Doklad se špatnými přetaženými soubory'), { contract_number: 'DR-208' });
        await markPage(page);
        const sent = sentFiles(page);

        await dropInBox(page, [
            payload('program.exe', 'application/octet-stream'),
            raw('prazdny.txt', 'text/plain', ''),
            raw('faktura.pdf', 'application/pdf', '<html><body>není pdf</body></html>'),
            payload('sample.jpg', 'image/jpeg'),
        ]);
        const errors = page.locator('form.upload .field-error');
        await expect(errors).toHaveText([
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
        ]);
        await expect(items(page).locator('.upload-item-state')).toHaveText(['Chyba', 'Chyba', 'Připraveno', 'Připraveno']);
        expect(sent).toHaveLength(0);

        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(errors).toHaveText([
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
            'Soubor faktura.pdf se nepodařilo nahrát. Obsah souboru neodpovídá jeho příponě.',
        ], { timeout: 30_000 });
        await expect(attachments(page)).toHaveText(['sample.jpg']);
        await expect(items(page).locator('.upload-item-name')).toHaveText(['program.exe', 'prazdny.txt', 'faktura.pdf']);
        await expect(items(page).filter({ has: page.locator('.upload-retry:visible') })).toHaveCount(0);
        expect(sent).toHaveLength(2);
        for (const name of ['program.exe', 'prazdny.txt', 'faktura.pdf']) {
            await item(page, name).getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        }
        await expect(items(page)).toHaveCount(0);
    });

    test('SC-209 Ctrl+V: snímek obrazovky ze schránky mimo textové pole přijde do seznamu jako pasted-….png a nahraje se; v poli hledání se nevloží', async () => {
        const page = authorPage;
        await createDocument(page, typeName, department, uid('Doklad se snímkem ze schránky'), { contract_number: 'DR-209' });
        await markPage(page);
        const sent = sentFiles(page);

        await page.locator('#topsearch-q').focus();
        expect(await paste(page, [payload('image.png', 'image/png', 'sample.png')], true)).toBe(true);
        await expect(items(page)).toHaveCount(0);
        await page.locator('#topsearch-q').blur();

        expect(await paste(page, [payload('image.png', 'image/png', 'sample.png')])).toBe(false);
        const pasted = items(page).locator('.upload-item-name');
        await expect(pasted).toHaveText([/^pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png$/]);
        const name = (await pasted.textContent()) ?? '';
        await expect(page.locator('#upload-live')).toHaveText(`Vloženo ze schránky: ${name}`);
        expect(sent).toHaveLength(0);

        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(items(page)).toHaveCount(0, { timeout: 30_000 });
        await expect(attachments(page)).toHaveText([name]);
        expect(sent).toHaveLength(1);
    });

    test('SC-210 nový doklad: dva soubory puštěné do pole, jeden odebraný, soubor puštěný mimo pole formulář nezahodí; Uložit a detail má jednu přílohu', async () => {
        const page = authorPage;
        const name = uid('Nový doklad s přetaženou přílohou');
        await fillDocument(page, typeName, department, name, { contract_number: 'DR-210' });
        await markPage(page);
        const sent = sentFiles(page);

        expect(await drag(page, '#document-name', ['dragenter', 'dragover', 'drop'], [payload('sample.txt', 'text/plain')])).toEqual([false, false, false]);
        await expect(items(page)).toHaveCount(0);
        await expect(page.locator('#document-name')).toHaveValue(name);
        await stillSamePage(page);

        await dropInBox(page, [payload('sample.pdf', 'application/pdf'), payload('sample.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')]);
        await expect(items(page).locator('.upload-item-state')).toHaveText(['Připraveno', 'Připraveno']);
        await item(page, 'sample.docx').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(page).locator('.upload-item-name')).toHaveText(['sample.pdf']);
        expect(sent).toHaveLength(0);

        await page.getByRole('button', { name: 'Uložit' }).click();
        await page.waitForURL(/\/documents\/\d+$/);
        await expect(page.getByRole('heading', { name })).toBeVisible();
        await expect(attachments(page)).toHaveText(['sample.pdf']);
        expect(sent).toHaveLength(1);
    });

    test('SC-211 nový doklad s nepovoleným souborem: doklad se uloží, formulář zůstane s hláškou a důvodem, odkaz vede na detail s nahranou přílohou', async () => {
        const page = authorPage;
        const name = uid('Nový doklad s programem');
        await fillDocument(page, typeName, department, name, { contract_number: 'DR-211' });
        await markPage(page);
        await dropInBox(page, [payload('sample.txt', 'text/plain'), payload('program.exe', 'application/octet-stream')]);
        await expect(page.locator('.upload .field-error')).toHaveText(['Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.']);

        await page.getByRole('button', { name: 'Uložit' }).click();
        await expect(page.locator('.error').filter({ hasText: 'Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.' })).toBeVisible({ timeout: 30_000 });
        await expect(failure(page).locator('div')).toHaveText(['Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.']);
        await expect(page.locator('.upload .field-error')).toHaveCount(0);
        await expect(items(page).locator('.upload-item-name')).toHaveText(['program.exe']);
        await expect(page.getByRole('button', { name: 'Uložit' })).toBeHidden();
        await expect(page.locator('#upload-box')).toBeHidden();
        await stillSamePage(page);

        await failure(page).getByRole('link', { name: 'Detail dokladu' }).click();
        await page.waitForURL(/\/documents\/\d+$/);
        await expect(page.getByRole('heading', { name })).toBeVisible();
        await expect(attachments(page)).toHaveText(['sample.txt']);
    });

    test('SC-212 doklad ve schvalování nemá pole: puštění ani Ctrl+V nic nepřidá a nic se nenahraje', async () => {
        const page = authorPage;
        const id = await createDocument(page, typeName, department, uid('Doklad ve schvalování bez pole'), { contract_number: 'DR-212' }, ['sample.pdf']);
        await submitForApproval(page, id);
        const sent = sentFiles(page);

        await expect(page.locator('#upload-box')).toBeHidden();
        await expect(page.locator('#upload-files')).toBeHidden();
        await expect(page.getByText('V tomto stavu nelze doklad upravovat ani měnit jeho přílohy.')).toBeVisible();
        expect(await drag(page, 'h2', ['dragenter', 'dragover'], [payload('sample.txt', 'text/plain')])).toEqual([true, true]);
        await expect(page.locator('#upload-box')).not.toHaveAttribute('data-drag', /./);
        expect(await drag(page, '#upload-box', ['dragenter', 'dragover', 'drop'], [payload('sample.txt', 'text/plain')])).toEqual([true, true, true]);
        expect(await paste(page, [payload('image.png', 'image/png', 'sample.png')])).toBe(true);
        await page.waitForTimeout(500);
        await expect(items(page)).toHaveCount(0);
        await expect(page.locator('#upload-live')).toHaveText('');
        await expect(attachments(page)).toHaveText(['sample.pdf']);
        expect(sent).toHaveLength(0);
    });

    test('SC-213 anglicky v detailu: pdf, png a txt do pole, png křížkem pryč, Upload; Done u prvního, dvě přílohy a dvě položky historie bez obnovení', async () => {
        const page = englishPage;
        const back = await useLocale(page, 'en');
        try {
            const id = await createDocumentInEnglish(page, uid('Drag and drop document'), 'DR-213');
            await page.goto(`/documents/${id}`);
            await markPage(page);
            await expect(page.locator('#upload-box')).toContainText('Drag files here or');
            await expect(page.getByRole('button', { name: 'Choose files' })).toBeVisible();
            let held = 0;
            await page.route('**/api/documents/*/files', async (route) => {
                if (route.request().method() !== 'POST') return route.fallback();
                held += 1;
                if (held === 2) await new Promise((resolve) => setTimeout(resolve, 5000));
                return route.continue();
            });

            await dropInBox(page, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png'), payload('sample.txt', 'text/plain'), payload('program.exe', 'application/octet-stream')]);
            await expect(items(page).locator('.upload-item-state')).toHaveText(['Ready', 'Ready', 'Ready', 'Error']);
            await expect(page.locator('form.upload .field-error')).toHaveText(['The file program.exe could not be uploaded. This file type is not allowed.']);
            await item(page, 'sample.png').getByRole('button', { name: 'Remove from list' }).click();
            await expect(items(page)).toHaveCount(3);

            await page.getByRole('button', { name: 'Upload' }).click();
            await expect(item(page, 'sample.pdf').locator('.upload-item-state')).toHaveText('Done', { timeout: 30_000 });
            await expect(item(page, 'sample.txt').locator('.upload-item-state')).toHaveText(/^Uploading \d+%$/);
            await expect(items(page).locator('.upload-item-name')).toHaveText(['program.exe'], { timeout: 30_000 });
            await expect(attachments(page)).toHaveText(['sample.pdf', 'sample.txt']);
            await expect(uploadedEvents(page)).toHaveCount(2);
            await expect(page.getByRole('button', { name: 'Upload' })).toBeEnabled();
            expect(held).toBe(2);
            await stillSamePage(page);
        } finally {
            await page.unrouteAll({ behavior: 'ignoreErrors' });
            await back();
        }
    });

    test('SC-214 anglicky ve formuláři: dva soubory puštěné do pole, jeden odebraný, Save a detail má jednu přílohu', async () => {
        const page = englishPage;
        const back = await useLocale(page, 'en');
        try {
            const name = uid('New document dropped in English');
            await fillDocument(page, typeName, department, name, { contract_number: 'DR-214' });
            await markPage(page);
            await expect(page.locator('#upload-box')).toContainText('Drag files here or');
            await dropInBox(page, [payload('sample.png', 'image/png'), payload('sample.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')]);
            await expect(items(page).locator('.upload-item-state')).toHaveText(['Ready', 'Ready']);
            await item(page, 'sample.png').getByRole('button', { name: 'Remove from list' }).click();

            await page.getByRole('button', { name: 'Save', exact: true }).click();
            await page.waitForURL(/\/documents\/\d+$/);
            await expect(page.getByRole('heading', { name })).toBeVisible();
            await expect(attachments(page)).toHaveText(['sample.xlsx']);
        } finally {
            await back();
        }
    });

    async function createDocumentInEnglish(page: Page, name: string, number: string): Promise<number> {
        await fillDocument(page, typeName, department, name, { contract_number: number });
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await page.waitForURL(/\/documents\/\d+$/);
        await expect(page.getByRole('heading', { name })).toBeVisible();
        return Number(page.url().split('/').pop());
    }
});
