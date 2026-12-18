import { test, expect, type Page } from '@playwright/test';
import {
    api, code, createDepartment, createDocument, createRule, createType, deleteRule, dropIntoInbox, ensureUser, fillDocument, fixture, guardScenarioInbox, login,
    openInboxItem, pageAs, processQueue, restoreLocales, result, scanInbox, scenarioEmail, searchFor, textStatus, uid, useLocale, type ScenarioUser,
} from './support';

const MIME = {
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    odt: 'application/vnd.oasis.opendocument.text',
    ods: 'application/vnd.oasis.opendocument.spreadsheet',
    odp: 'application/vnd.oasis.opendocument.presentation',
} as const;

const PROTECTED = {
    cs: 'Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt). Uložte ho bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF.',
    en: 'The file is password protected or in an old Office format (.doc, .xls, .ppt). Save it without a password as .docx, .xlsx or .pptx, or as PDF.',
};

type FileItem = { id: number; name: string; mime_type: string; text_status: string | null; text_method: string | null; error_code: string | null; has_text: boolean };

async function filesOf(page: Page, id: number): Promise<FileItem[]> {
    const answer = await api<{ data: { files: FileItem[] } }>(page, 'GET', `/documents/${id}`);
    expect(answer.status, `GET /api/documents/${id}`).toBe(200);
    return answer.data.data.files;
}

async function readTexts(page: Page, id: number): Promise<FileItem[]> {
    await expect.poll(async () => {
        processQueue();
        return (await filesOf(page, id)).every((file) => ['done', 'failed', 'skipped'].includes(file.text_status ?? ''));
    }, { timeout: 180_000, intervals: [1000, 2000, 5000], message: `Texty příloh dokladu ${id} jsou zpracované` }).toBe(true);
    return await filesOf(page, id);
}

function expectOfficeTexts(files: FileItem[], expected: Record<string, string>): void {
    expect(files.map((file) => file.name).sort()).toEqual(Object.keys(expected).sort());
    for (const file of files) {
        expect({ name: file.name, mime_type: file.mime_type, text_status: file.text_status, text_method: file.text_method, error_code: file.error_code, has_text: file.has_text })
            .toEqual({ name: file.name, mime_type: expected[file.name], text_status: 'done', text_method: 'office', error_code: null, has_text: true });
    }
}

function fileRow(page: Page, name: string) {
    return page.locator('.files-table tbody tr').filter({ hasText: name });
}

async function searchLiterallyInEnglish(page: Page, q: string, department: string): Promise<void> {
    await page.goto('/documents');
    await expect(page.getByText('Loading…')).toBeHidden();
    await page.locator('#topsearch-q').fill(q);
    await page.locator('#filter-department').selectOption({ label: department });
    await page.locator('#topsearch-q').press('Enter');
    await expect(page.getByText('Loading…')).toBeHidden();
    await page.locator('#search-literal').check();
    await expect(page.getByText('Loading…')).toBeHidden();
}

test.describe.serial('Text z dokumentů Office (milník 27)', () => {
    let admin: Page;
    let accountant: Page;
    let baseURL = '';

    const department = uid('Účtárna Office');
    const typeName = uid('Smlouva z Office');
    const person: ScenarioUser = { name: uid('Účetní Office'), email: scenarioEmail('ucetnioffice') };
    const names = { word: uid('Smlouva s Wordem a Excelem'), slides: uid('Prezentace a sešit LibreOffice'), other: uid('Doklad s ODT, ODP a nerozpoznanými soubory'), locked: uid('Doklad se zaheslovaným Wordem') };
    const ids = { word: 0, slides: 0, other: 0, locked: 0 };
    const ruleName = uid('Pravidlo sešitu Office');
    const inboxFile = `${code('sklad-office')}.xlsx`;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(240_000);
        baseURL = String(testInfo.project.use.baseURL);
        ensureUser(person);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('smlouva_office'), [{ name: 'Číslo smlouvy', key: 'contract_number', type: 'Text' }]);
        accountant = await pageAs(browser, baseURL, person);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        if (admin) await deleteRule(admin, ruleName).catch((error: unknown) => errors.push(error));
        for (const page of [accountant, admin]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-175 účetní nahraje DOCX a XLSX: obě přílohy Zpracováno, hledání v hlavičce najde doklad podle slova z Wordu i bez diakritiky a podle slova z druhého listu sešitu', async () => {
        ids.word = await createDocument(accountant, typeName, department, names.word, { contract_number: 'OF-175' }, ['package-text.docx', 'package-sheet.xlsx']);
        expectOfficeTexts(await readTexts(accountant, ids.word), { 'package-text.docx': MIME.docx, 'package-sheet.xlsx': MIME.xlsx });
        await expect(await textStatus(accountant, 'package-text.docx')).toHaveText('Zpracováno', { timeout: 20_000 });
        await expect(await textStatus(accountant, 'package-sheet.xlsx')).toHaveText('Zpracováno', { timeout: 20_000 });

        await searchFor(accountant, 'šafránovka', { department });
        let hit = result(accountant, names.word);
        await expect(hit.locator('mark').filter({ hasText: 'šafránovka' })).toBeVisible();
        await expect(hit).toContainText('příloha package-text.docx');

        await searchFor(accountant, 'safranovka', { department });
        hit = result(accountant, names.word);
        await expect(hit.locator('mark').filter({ hasText: /šafránovka/i })).toBeVisible();
        await expect(hit).toContainText('příloha package-text.docx');

        await searchFor(accountant, 'jantarek', { department });
        hit = result(accountant, names.word);
        await expect(hit.locator('mark').filter({ hasText: 'jantarek' })).toBeVisible();
        await expect(hit).toContainText('příloha package-sheet.xlsx');
        await expect(hit, 'slovo je jen v sešitu').not.toContainText('příloha package-text.docx');
    });

    test('SC-176 anglicky: PPTX a ODS mají stav Processed, PPTX ikonu prezentace a hledání „Purchase order“ najde doklad', async () => {
        const restore = await useLocale(accountant, 'en');
        try {
            await fillDocument(accountant, typeName, department, names.slides, { contract_number: 'OF-176' });
            await accountant.locator('#document-files').setInputFiles([fixture('package-slides.pptx'), fixture('package-sheet.ods')]);
            await accountant.getByRole('button', { name: 'Save', exact: true }).click();
            await accountant.waitForURL(/\/documents\/\d+$/);
            await expect(accountant.getByRole('heading', { name: names.slides })).toBeVisible();
            ids.slides = Number(accountant.url().split('/').pop());

            expectOfficeTexts(await readTexts(accountant, ids.slides), { 'package-slides.pptx': MIME.pptx, 'package-sheet.ods': MIME.ods });
            await expect(await textStatus(accountant, 'package-slides.pptx')).toHaveText('Processed', { timeout: 20_000 });
            await expect(await textStatus(accountant, 'package-sheet.ods')).toHaveText('Processed', { timeout: 20_000 });
            await expect(fileRow(accountant, 'package-slides.pptx').locator('.file-thumb use')).toHaveAttribute('href', /#slideshow$/);
            await expect(fileRow(accountant, 'package-sheet.ods').locator('.file-thumb use')).toHaveAttribute('href', /#grid_on$/);

            await searchLiterallyInEnglish(accountant, 'Purchase order', department);
            const hit = result(accountant, names.slides);
            await expect(hit).toBeVisible();
            await expect(hit).toContainText('attachment package-slides.pptx');
            await expect(hit.locator('mark').filter({ hasText: /^Purchase$/ })).toBeVisible();

            await searchLiterallyInEnglish(accountant, '"Purchase order"', department);
            await expect(accountant.locator('#documents-search-total')).toHaveText('Documents found: 1');
            await expect(result(accountant, names.slides).locator('mark').filter({ hasText: 'Purchase order' })).toBeVisible();
            await expect(result(accountant, names.word), 'Word ze SC-175 má jen slovo Order, ne celé „Purchase order“').toHaveCount(0);
        } finally {
            await restore();
        }
    });

    test('SC-177 ODT, ODP a soubory, které finfo nepozná (DOCX v rozložení Wordu pro Mac, ODS s mimetype na 18. pozici), se nahrají s typem podle obsahu, zpracují a najdou', async () => {
        const files: Record<string, string> = {
            'package-text.odt': MIME.odt, 'package-slides.odp': MIME.odp, 'package-mac-layout.docx': MIME.docx, 'package-mimetype-late.ods': MIME.ods,
        };
        ids.other = await createDocument(accountant, typeName, department, names.other, { contract_number: 'OF-177' }, Object.keys(files));
        expectOfficeTexts(await readTexts(accountant, ids.other), files);
        for (const [name, icon] of [['package-text.odt', 'description'], ['package-slides.odp', 'slideshow'], ['package-mac-layout.docx', 'description'], ['package-mimetype-late.ods', 'grid_on']]) {
            await expect(await textStatus(accountant, name), name).toHaveText('Zpracováno', { timeout: 20_000 });
            await expect(fileRow(accountant, name).locator('.file-thumb use'), name).toHaveAttribute('href', new RegExp(`#${icon}$`));
        }

        for (const [word, name] of [['heronvale', 'package-text.odt'], ['slajdovka', 'package-slides.odp'], ['orchardine', 'package-mac-layout.docx'], ['ferulovka', 'package-mimetype-late.ods']]) {
            await searchFor(accountant, word, { department });
            const hit = result(accountant, names.other);
            await expect(hit.locator('mark').filter({ hasText: word }), word).toBeVisible();
            await expect(hit, word).toContainText(`příloha ${name}`);
        }
    });

    test('SC-178 zaheslovaný DOCX: nahrání skončí srozumitelnou hláškou česky i po přepnutí do angličtiny a doklad zůstane bez přílohy', async () => {
        await fillDocument(accountant, typeName, department, names.locked, { contract_number: 'OF-178' });
        await accountant.locator('#document-files').setInputFiles([fixture('package-protected.docx')]);
        await accountant.getByRole('button', { name: 'Uložit' }).click();
        const failure = accountant.locator('.error').filter({ has: accountant.getByRole('link', { name: 'Detail dokladu' }) });
        await expect(failure.locator('div')).toHaveText([`Soubor package-protected.docx se nepodařilo nahrát. ${PROTECTED.cs}`]);
        await expect(accountant.locator('.error').filter({ hasText: 'Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.' })).toBeVisible();

        await failure.getByRole('link', { name: 'Detail dokladu' }).click();
        await accountant.waitForURL(/\/documents\/\d+$/);
        await expect(accountant.getByRole('heading', { name: names.locked })).toBeVisible();
        ids.locked = Number(accountant.url().split('/').pop());
        await expect(accountant.locator('#document-files-panel')).toContainText('Doklad nemá žádné přílohy.');
        expect(await filesOf(accountant, ids.locked)).toEqual([]);

        const restore = await useLocale(accountant, 'en');
        try {
            await accountant.goto(`/documents/${ids.locked}`);
            await expect(accountant.locator('#document-files-panel')).toContainText('The document has no attachments.');
            await accountant.locator('#upload-files').setInputFiles(fixture('package-protected.docx'));
            await accountant.locator('form.upload button[type="submit"]').click();
            await expect(accountant.locator('form.upload .field-error')).toHaveText([`The file package-protected.docx could not be uploaded. ${PROTECTED.en}`]);
            await expect(accountant.locator('form.upload button[type="submit"]')).toBeEnabled();
            await expect(accountant.locator('.files-table tbody tr')).toHaveCount(0);
            expect(await filesOf(accountant, ids.locked)).toEqual([]);
        } finally {
            await restore();
        }
    });

    test('SC-179 Příchozí: pravidlo „Text obsahuje“ se slovem z druhého listu zachytí XLSX ze scénářového adresáře a navrhne scénářový typ', async () => {
        await admin.goto('/dashboard');
        await guardScenarioInbox(admin);
        await createRule(admin, { name: ruleName, conditions: [{ source: 'text', operator: 'contains_any', value: 'jantarek' }], type: typeName, department });

        dropIntoInbox(inboxFile, 'package-sheet.xlsx');
        await scanInbox(admin, [inboxFile]);
        processQueue();

        expect(await openInboxItem(admin, inboxFile)).toBe(true);
        await expect(admin.locator('#inbox-text-status')).toHaveText('Text zpracován');
        await expect(admin.locator('#suggestion-notice')).toContainText(`Navrženo pravidlem ${ruleName}`);
        await expect(admin.locator('#document-type option:checked')).toHaveText(typeName);
        await expect(admin.locator('#document-department option:checked')).toHaveText(department);

        await deleteRule(admin, ruleName);
    });

    test('SC-180 správce u DOCX ze SC-175 klikne na Znovu zpracovat: Ve frontě, po zpracování fronty znovu Zpracováno a hledání doklad dál najde; Indexace nemá varování o Office', async () => {
        const fileId = (await filesOf(accountant, ids.word)).find((file) => file.name === 'package-text.docx')?.id ?? 0;
        expect(fileId).toBeGreaterThan(0);
        await admin.goto(`/documents/${ids.word}`);
        await expect(admin.getByRole('heading', { name: names.word })).toBeVisible();
        const row = fileRow(admin, 'package-text.docx');
        const badge = row.locator('td.text-status .badge');
        await expect(badge).toHaveText('Zpracováno');

        const requested = admin.waitForResponse((response) => new URL(response.url()).pathname === `/api/documents/${ids.word}/files/${fileId}/reindex` && response.request().method() === 'POST');
        const reloaded = admin.waitForResponse((response) => new URL(response.url()).pathname === `/api/documents/${ids.word}` && response.request().method() === 'GET');
        await row.getByRole('button', { name: 'Znovu zpracovat' }).click();
        const answer = await requested;
        expect(answer.status()).toBe(202);
        expect(((await answer.json()) as { data: { text_status: string } }).data.text_status).toBe('pending');
        const shown = ((await (await reloaded).json()) as { data: { files: FileItem[] } }).data.files.find((file) => file.id === fileId)?.text_status ?? '';
        const labels: Record<string, string> = { pending: 'Ve frontě', processing: 'Zpracovává se', done: 'Zpracováno' };
        expect(Object.keys(labels), `Stav přílohy po kliknutí: ${shown}`).toContain(shown);
        if (shown !== 'pending') {
            test.info().annotations.push({ type: 'worker', description: `Fronta dev instance přílohu převzala dřív, než se detail načetl (${shown}); místo „Ve frontě“ detail ukázal „${labels[shown]}“.` });
        }
        await expect(badge).toHaveText(labels[shown]);

        await expect.poll(async () => {
            processQueue();
            return (await filesOf(admin, ids.word)).find((file) => file.id === fileId)?.text_status;
        }, { timeout: 120_000, intervals: [1000, 2000, 5000], message: 'Znovu zpracovaná příloha má text' }).toBe('done');
        await expect(badge).toHaveText('Zpracováno', { timeout: 20_000 });
        const again = (await filesOf(admin, ids.word)).find((file) => file.id === fileId);
        expect({ text_method: again?.text_method, has_text: again?.has_text }).toEqual({ text_method: 'office', has_text: true });

        await searchFor(admin, 'šafránovka', { department });
        await expect(result(admin, names.word)).toContainText('příloha package-text.docx');

        await admin.goto('/indexing');
        await expect(admin.getByRole('heading', { name: 'Indexace' })).toBeVisible();
        await expect(admin.locator('.indexing-warnings')).toBeVisible();
        await expect(admin.locator('.indexing-warnings .soon').filter({ hasText: 'Office' })).toHaveCount(0);
        const indexing = await api<{ data: { office: { available: boolean; problem: string | null } } }>(admin, 'GET', '/admin/indexing');
        expect(indexing.status).toBe(200);
        expect(indexing.data.data.office).toMatchObject({ available: true, problem: null });
    });
});
