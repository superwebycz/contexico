import { test, expect, type Page } from '@playwright/test';
import { spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
    ROOT, activateModule, api, code, createDepartment, decide, ensureUser, fillDocument, fixture, freePort, guardScenarioModules, login, moduleId, moduleRow, pageAs,
    processQueue, putModule, refreshModules, restoreLocales, restoreSwitches, result, runRole, scenarioEmail, searchFor, silenceOtherAssistants, submitForApproval,
    textStatus, uid, useLocale, waitForPort, setWorkflow, type ScenarioUser,
} from './support';

// Milník 25 (SC-159 až SC-166): AI u dokladu — souhrn a otázky nad otevřeným dokladem. Běží na kopii AI modulu
// s poskytovatelem fake (vzor SC-149): přepínač „AI u dokladu“ ostatních modulů scénář dočasně vypne až po zápisu
// jejich hodnot do storage/scenario-modules/.run36-document-assistant.json a vrátí je v afterAll (zbylý soubor obnoví
// začátek dalšího běhu nebo úklid scénářů); přepínač zamčený v .env modulu scénář zastaví, model uživatele se nevolá.
// Doklady zakládá autor běhu v UI s vygenerovanými přílohami text/plain (krátká smlouva, dlouhá smlouva přes limit
// s větou uprostřed) a fixturami search-text.pdf a package-empty.docx (prázdný Word, Bez rozpoznatelného textu);
// schválený doklad vznikne přes workflow oddělení běhu se schvalovatelem běhu. Pravidla falešného poskytovatele
// odpovídají podle otázky a textu, který model dostal, takže odpověď prokazuje, co jádro modulu poslalo.

const MODULE = path.join(ROOT, 'modules/ai-suggest');

type FileItem = { id: number; name: string; text_status: string | null };
type DocumentAnswer = { data: { status: string; files: FileItem[]; assistant?: { summary: boolean; questions: boolean; reason: string | null } } };
type ModuleSettingsAnswer = { data: { values: Record<string, unknown> } };
type AuditAnswer = { data: { event: string }[] };

/** The long contract: numbered articles without the words of the question, the sentence in the middle. */
function longContract(sentence: string): string {
    const article = (n: number): string => `Článek ${n}. Dodavatel zajistí pravidelné zásobování skladu odběratele krmivem pro služební psy podle týdenních objednávek. `
        + 'Každá dodávka obsahuje dodací list s uvedením hmotnosti, šarže a data výroby. Odběratel převezme zboží na rampě skladu v pracovní dny od sedmi do patnácti hodin '
        + 'a potvrdí převzetí podpisem oprávněné osoby. Reklamace zjevných vad uplatní odběratel písemně do pěti pracovních dnů od převzetí; skryté vady oznámí bez '
        + 'zbytečného odkladu po zjištění. Doprava, vykládka a likvidace obalů jsou zahrnuty v ceně dodávky.';
    const articles = Array.from({ length: 50 }, (_, i) => article(i + 1));
    articles.splice(25, 0, `Článek 25a. ${sentence}`);
    return 'Rámcová smlouva o dodávkách krmiva\n\n' + articles.join('\n\n') + '\n';
}

/** Like createDocument of support.ts, with attachments given by their absolute paths (generated files and fixtures). */
async function createWithFiles(page: Page, typeName: string, department: string, name: string, meta: Record<string, string>, files: string[]): Promise<number> {
    await fillDocument(page, typeName, department, name, meta);
    await page.locator('#document-files').setInputFiles(files);
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    await expect(page.getByRole('heading', { name })).toBeVisible();
    return Number(page.url().split('/').pop());
}

/** The detail is loaded: /api/me of the layout and the detail answered and init() finished. */
async function settled(page: Page): Promise<void> {
    await page.waitForFunction(() => {
        const element = document.querySelector('[x-data^="documentDetail"]');
        const alpine = (window as unknown as { Alpine?: { $data: (el: Element) => { loading: boolean; user: unknown } } }).Alpine;
        if (!element || !alpine) return false;
        const data = alpine.$data(element);
        return data.loading === false && data.user !== null;
    });
}

async function openDetail(page: Page, id: number): Promise<void> {
    await page.goto(`/documents/${id}`);
    await settled(page);
    await expect(page.locator('#document-metadata')).toBeVisible();
}

const exchanges = (page: Page) => page.locator('#document-assistant-exchanges li[data-found]');

/** Asks the question in the panel Otázky k dokladu (Enter) and waits for its exchange. */
async function ask(page: Page, question: string): Promise<void> {
    const before = await exchanges(page).count();
    const answered = page.waitForResponse((response) => /\/api\/documents\/\d+\/questions$/.test(response.url()) && response.request().method() === 'POST');
    await page.locator('#document-assistant-question').fill(question);
    await page.locator('#document-assistant-question').press('Enter');
    expect((await answered).status(), `Odpověď na otázku „${question}“`).toBe(200);
    await expect(exchanges(page)).toHaveCount(before + 1);
    await expect(page.locator('#document-assistant-working')).toBeHidden();
}

test.describe.serial('AI u dokladu', () => {
    let admin: Page | undefined;
    let authorPage: Page | undefined;
    let approverPage: Page | undefined;
    let viewerPage: Page | undefined;
    let baseURL = '';
    let serve: ChildProcess | null = null;
    let data = '';
    let activated = false;
    let typeId = 0;
    const id = moduleId('ai36');
    const moduleName = `AI u dokladu ${id}`;
    const moduleNameEn = `AI for documents ${id}`;
    const tag = uid('dokladu').split(' ').pop() ?? '';
    const departmentName = uid('Oddělení AI u dokladu');
    const excludedName = uid('Právní oddělení AI');
    const typeName = uid('Smlouva AI');
    const author: ScenarioUser = { name: uid('Autor AI u dokladu'), email: scenarioEmail('autorai') };
    const approver: ScenarioUser = { name: uid('Schvalovatel AI u dokladu'), email: scenarioEmail('schvalovatelai') };
    const viewer: ScenarioUser = { name: uid('Čtenář AI u dokladu'), email: scenarioEmail('ctenarai') };
    const roleName = uid('Role čtenáře smluv AI');
    const docs = { approved: uid('Smlouva o dodávce granulí'), long: uid('Dlouhá rámcová smlouva'), noText: uid('Smlouva bez textu'), excluded: uid('Smlouva právního oddělení') };
    const contractMarker = `granulovnik${tag}`;
    const summaryWord = `souhrnovnik${tag}`;
    const summary = `Smlouva o dodávce granulí pro služební psy (${summaryWord}). Dodavatel dodá 120 kg granulí měsíčně, výpovědní lhůta je tři měsíce.`;
    const middle = 'Výpovědní lhůta činí sedm měsíců a běží od prvního dne měsíce následujícího po doručení výpovědi.';
    const noTextNumber = `KS-${tag}-163`;
    const marker = `otazkaznacka${tag}`;
    const ids: Record<'approved' | 'long' | 'noText' | 'excluded', number> = { approved: 0, long: 0, noText: 0, excluded: 0 };
    const files = { contract: `smlouva-granule-${tag}.txt`, pdf: 'search-text.pdf', long: `ramcova-smlouva-${tag}.txt`, excluded: `smlouva-pravni-${tag}.txt` };
    const fileIds = { contract: 0, pdf: 0, long: 0 };

    async function settings(page: Page): Promise<Record<string, unknown>> {
        const answer = await api<ModuleSettingsAnswer>(page, 'GET', `/admin/modules/${id}/settings`);
        expect(answer.status).toBe(200);
        return answer.data.data.values;
    }

    /** Run alone (--grep) the switch of the copy is still off: the administrator switches it on like Administrace does. */
    async function switchOn(): Promise<void> {
        const page = admin!;
        await page.goto('/dashboard');
        if ((await settings(page)).document_assistant !== true) {
            expect((await api(page, 'PUT', `/admin/modules/${id}/settings`, { values: { document_assistant: true }, only: ['document_assistant'] })).status).toBe(200);
        }
    }

    /** Opens the settings of the copy in Administrace → Moduly. */
    async function openSettings(page: Page): Promise<void> {
        await page.goto('/modules');
        await moduleRow(page, id).getByRole('button', { name: 'Nastavení' }).click();
        await expect(page.locator('#module-settings')).toBeVisible();
        await expect(page.locator('#module-settings .setting[data-field="model"] [data-locked]'), 'AI_MODEL v prostředí kopie: Model je zamčený').toBeVisible({ timeout: 30_000 });
    }

    async function fileIdsOf(page: Page, documentId: number): Promise<FileItem[]> {
        const answer = await api<DocumentAnswer>(page, 'GET', `/documents/${documentId}`);
        expect(answer.status).toBe(200);
        return answer.data.data.files;
    }

    async function stopServe(): Promise<void> {
        await new Promise((resolve) => {
            if (serve === null || serve.exitCode !== null || serve.signalCode !== null) { resolve(null); return; }
            serve.once('exit', resolve);
            serve.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        });
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(480_000);
        if (!fs.existsSync(path.join(MODULE, 'vendor/autoload.php'))) {
            throw new Error('Run composer install in modules/ai-suggest first.');
        }
        baseURL = String(testInfo.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioModules(admin);
        await restoreSwitches(admin, 'document_assistant');

        await createDepartment(admin, departmentName);
        await createDepartment(admin, excludedName);
        await admin.goto('/dashboard');
        const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', {
            name: typeName, code: code('smlouva_ai'), counterparties: false, fields: [{ name: 'Číslo smlouvy', key: 'contract_number', data_type: 'text', required: false }],
        });
        expect(type.status, JSON.stringify(type.data)).toBe(201);
        typeId = type.data.data.id;
        ensureUser(author);
        ensureUser(approver);
        runRole(viewer, roleName, [typeId], { seesAllDocuments: true });
        await setWorkflow(admin, departmentName, [{ name: 'Schválení smluv', approvers: [approver.name] }]);

        data = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-ai36-'));
        const generated = path.join(data, 'files');
        fs.mkdirSync(generated);
        const contractText = [
            'Smlouva o dodávce granulí pro služební psy', `Kontrolní značka: ${contractMarker}`,
            'Článek 1. Předmět smlouvy: Dodavatel Granule Plus s.r.o. dodá odběrateli 120 kg granulí měsíčně.',
            'Článek 4.2 Výpovědní lhůta je tři měsíce a začíná prvním dnem měsíce následujícího po doručení výpovědi.',
            'Článek 5. Cena za jednu dodávku činí 4 800 Kč bez DPH.', '',
        ].join('\n');
        const long = longContract(middle);
        expect(long.length, 'Dlouhá smlouva je výrazně delší než výchozí limit modulu 12 000 znaků').toBeGreaterThan(25_000);
        expect(long.indexOf(middle), 'Věta je uprostřed, mimo začátek i konec').toBeGreaterThan(12_000);
        expect(long.length - long.indexOf(middle)).toBeGreaterThan(12_000);
        fs.writeFileSync(path.join(generated, files.contract), contractText);
        fs.writeFileSync(path.join(generated, files.long), long);
        fs.writeFileSync(path.join(generated, files.excluded), 'Smlouva o právním poradenství\nPoradce poskytne odběrateli právní služby v rozsahu deseti hodin měsíčně.\n');

        authorPage = await pageAs(browser, baseURL, author);
        ids.approved = await createWithFiles(authorPage, typeName, departmentName, docs.approved, { contract_number: `SD-${tag}` }, [path.join(generated, files.contract), fixture(files.pdf)]);
        ids.long = await createWithFiles(authorPage, typeName, departmentName, docs.long, { contract_number: `RS-${tag}` }, [path.join(generated, files.long)]);
        ids.noText = await createWithFiles(authorPage, typeName, departmentName, docs.noText, { contract_number: noTextNumber }, [fixture('package-empty.docx')]);
        ids.excluded = await createWithFiles(authorPage, typeName, excludedName, docs.excluded, { contract_number: `PO-${tag}` }, [path.join(generated, files.excluded)]);

        // The texts of the attachments (the dev instance may run its own queue worker as well).
        await expect.poll(async () => {
            processQueue();
            const statuses = await Promise.all(Object.values(ids).map(async (documentId) => (await fileIdsOf(authorPage!, documentId)).map((file) => file.text_status)));
            return statuses.flat().every((status) => status === 'done' || status === 'skipped' || status === 'failed');
        }, { timeout: 180_000, intervals: [2000, 5000], message: 'Texty příloh dokladů běhu jsou zpracované' }).toBe(true);
        const approvedFiles = await fileIdsOf(authorPage, ids.approved);
        fileIds.contract = approvedFiles.find((file) => file.name === files.contract)?.id ?? 0;
        fileIds.pdf = approvedFiles.find((file) => file.name === files.pdf)?.id ?? 0;
        fileIds.long = (await fileIdsOf(authorPage, ids.long)).find((file) => file.name === files.long)?.id ?? 0;
        expect(fileIds.contract * fileIds.pdf * fileIds.long).toBeGreaterThan(0);
        expect(approvedFiles.map((file) => file.text_status), 'Obě přílohy schvalované smlouvy mají text').toEqual(['done', 'done']);

        approverPage = await pageAs(browser, baseURL, approver);
        await submitForApproval(authorPage, ids.approved);
        await decide(approverPage, ids.approved, 'Schválit');
        await expect(approverPage.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();

        // The rules of the test provider: an answer only when the model got the text it needs (text_contains).
        fs.writeFileSync(path.join(data, 'fake.json'), JSON.stringify({
            document_summary: { rules: [{ text_contains: contractMarker, output: { summary } }] },
            document_question: {
                rules: [
                    { question_contains: 'notice period', text_contains: contractMarker, output: { answer: 'The notice period is three months; it starts on the first day of the month after the notice is delivered.', found: true, citations: [{ file_id: fileIds.contract, quote: 'Výpovědní lhůta je tři měsíce' }] } },
                    { question_contains: 'výpovědní lhůta', text_contains: middle, output: { answer: 'Výpovědní lhůta činí sedm měsíců.', found: true, citations: [{ file_id: fileIds.long, quote: middle }] } },
                    { question_contains: 'smlouvy o dílo', text_contains: 'borůvkovník', output: { answer: 'Číslo smlouvy o dílo je 2026/77.', found: true, citations: [{ file_id: fileIds.pdf, quote: 'Smlouva o dílo číslo 2026/77.' }] } },
                    { question_contains: 'číslo smlouvy', text_contains: noTextNumber, output: { answer: `Číslo smlouvy je ${noTextNumber}.`, found: true, citations: [{ file_id: 0, quote: noTextNumber }] } },
                    { question_contains: 'Kdo dodává', text_contains: contractMarker, output: { answer: 'Granule dodává společnost Granule Plus s.r.o.', found: true, citations: [{ file_id: fileIds.contract, quote: 'Dodavatel Granule Plus s.r.o.' }] } },
                ],
                default: { answer: '', found: false, citations: [] },
            },
        }));

        const port = await freePort();
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, name_en: moduleNameEn, webhook_url: `http://127.0.0.1:${port}/webhook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        activated = true;
        const env = { PATH: String(process.env.PATH), AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_MODEL: 'fake-small', AI_FAKE_FIXTURE: path.join(data, 'fake.json'), AI_DATA_DIR: data,
            CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret };
        serve = spawn('php', ['bin/ai-suggest', 'serve', '--port', String(port)], { cwd: MODULE, env, stdio: 'ignore' });
        await waitForPort(port);

        await silenceOtherAssistants(admin, 'document_assistant', id, /^ai36-\d+$/);
        await authorPage.goto('/dashboard');
        const me = await api<{ meta: { document_assistant?: boolean } }>(authorPage, 'GET', '/me');
        if (me.data.meta.document_assistant === true) {
            throw new Error('AI u dokladu nabízí i po dočasném vypnutí přepínačů jiný aktivní modul (schopnost bez přepínače nebo s jiným nastavením): scénář by volal cizí model, proto končí.');
        }
        viewerPage = await pageAs(browser, baseURL, viewer);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        const attempt = async (step: () => Promise<unknown>): Promise<void> => {
            try {
                await step();
            } catch (error) {
                errors.push(error);
            }
        };
        await attempt(() => restoreLocales());
        const page = admin;
        if (page) {
            if (activated) {
                await attempt(async () => {
                    await page.goto('/dashboard');
                    const off = await api(page, 'PUT', `/admin/modules/${id}/settings`, { values: { document_assistant: false, exclude_departments: '' }, only: ['document_assistant', 'exclude_departments'] });
                    if (off.status !== 200) throw new Error(`AI u dokladu u kopie ${id} se nevypnula (PUT ${off.status}).`);
                });
            }
            await attempt(() => restoreSwitches(page, 'document_assistant'));
            if (activated) {
                await attempt(async () => {
                    const deactivated = await api(page, 'POST', `/admin/modules/${id}/deactivate`);
                    if (deactivated.status !== 200) throw new Error(`Kopie modulu ${id} se nedeaktivovala (POST ${deactivated.status}).`);
                });
            }
        }
        await stopServe();
        if (data !== '') fs.rmSync(data, { recursive: true, force: true });
        for (const open of [viewerPage, approverPage, authorPage, admin]) {
            if (open) await open.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-159 bez schopnosti: detail schváleného dokladu nemá Shrnout ani Otázky k dokladu; správce zapne přepínač AI u dokladu u kopie modulu a autor po obnovení obojí vidí', async () => {
        const page = authorPage!;
        const settingsPage = admin!;
        await openDetail(page, ids.approved);
        await expect(page.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        expect((await api<{ meta: { document_assistant?: boolean } }>(page, 'GET', '/me')).data.meta.document_assistant, 'Ve výchozím stavu je AI u dokladu vypnutá').toBe(false);
        await expect(page.locator('#document-summary-propose')).toHaveCount(0);
        await expect(page.locator('#document-assistant')).toHaveCount(0);
        await expect(page.locator('#document-summary'), 'Bez souhrnu a bez AI není panel Shrnutí').toBeHidden();

        await openSettings(settingsPage);
        const toggle = settingsPage.locator('#setting-document_assistant');
        await expect(toggle, 'Přepínač AI u dokladu kopie není zamčený (AI_DOCUMENT_ASSISTANT scénář do prostředí nedává)').toBeVisible();
        await expect(settingsPage.locator('#module-settings .setting[data-field="document_assistant"]')).toContainText('AI u dokladu');
        await expect(toggle).not.toBeChecked();
        await toggle.check();
        await settingsPage.locator('#module-settings-save').click();
        await expect(settingsPage.locator('#modules-message')).toHaveText('Nastavení je uložené.');
        expect((await settings(settingsPage)).document_assistant).toBe(true);

        await page.reload();
        await settled(page);
        await expect(page.locator('#document-summary')).toBeVisible();
        await expect(page.locator('#document-summary-propose')).toHaveText('Shrnout pomocí AI');
        await expect(page.locator('#document-summary-propose')).toBeEnabled();
        await expect(page.locator('#document-assistant-title')).toHaveText('Otázky k dokladu');
        await expect(page.locator('#document-assistant-warning')).toHaveText('Odpověď AI může být chybná. Ověřte ji v dokladu.');
        await expect(page.locator('#document-assistant-privacy')).toHaveText('Text dokladu se odešle AI modulu, který nastavil správce.');
        await expect(page.locator('label[for="document-assistant-question"]')).toHaveText('Vaše otázka');
        await expect(page.locator('#document-assistant-send')).toHaveText('Odeslat');
        await expect(exchanges(page)).toHaveCount(0);
    });

    test('SC-160 autor shrne schválený doklad: Zahodit návrh, shrnout znovu a Uložit; souhrn je v detailu, v historii a najde se v seznamu, stav dokladu zůstává Schváleno', async () => {
        await switchOn();
        const page = authorPage!;
        await openDetail(page, ids.approved);
        const updates = page.locator('#history-panel li[data-event="document.updated"]');
        await expect(page.locator('#history-panel li').first()).toBeVisible();
        const before = await updates.count();
        const propose = page.locator('#document-summary-propose');
        const proposal = page.locator('#document-summary-proposal');

        await propose.click();
        await expect(proposal.locator('h4')).toHaveText('Návrh AI');
        await expect(page.locator('#document-summary-proposal-text')).toHaveText(summary);
        await expect(page.locator('#document-summary-leaves')).toHaveText('Zpracoval testovací poskytovatel.');
        await expect(page.locator('#document-summary-partial'), 'Krátká smlouva se vešla celá').toBeHidden();
        await page.locator('#document-summary-discard').click();
        await expect(proposal).toBeHidden();
        await expect(page.locator('#document-summary p'), 'Zahodit nic neuloží').toBeHidden();
        await expect(updates).toHaveCount(before);

        await propose.click();
        await expect(page.locator('#document-summary-proposal-text')).toHaveText(summary);
        await page.locator('#document-summary-save').click();
        await expect(page.locator('#document-summary p')).toHaveText(summary);
        await expect(proposal).toBeHidden();
        await expect(page.locator('#document-summary-status')).toHaveText('Shrnutí bylo uloženo.');
        await expect(updates, 'Uložený souhrn je v historii dokladu').toHaveCount(before + 1);
        await expect(updates.first()).toContainText(`úprava dokladu „${docs.approved}“`);

        await openDetail(page, ids.approved);
        await expect(page.locator('#document-summary p'), 'Souhrn zůstane po obnovení').toHaveText(summary);
        await expect(page.locator('.details dd').filter({ hasText: 'Schváleno' }), 'Uložení souhrnu nemění stav schváleného dokladu').toBeVisible();

        await searchFor(page, summaryWord);
        await expect(result(page, docs.approved), 'Slovo je jen ve shrnutí, ne v přílohách').toBeVisible();
        await expect(result(page, docs.approved)).toContainText('shrnutí');
    });

    test('SC-161 uživatel, který doklad vidí přes roli (ne autor ani správce): Shrnout nevidí, otázku položí a dostane odpověď s citací; klik na citaci otevře náhled přílohy', async () => {
        await switchOn();
        const page = viewerPage!;
        await openDetail(page, ids.approved);
        await expect(page.locator('#document-assistant')).toBeVisible();
        await expect(page.locator('#document-summary-propose'), 'Souhrn smí navrhnout a uložit jen autor nebo správce').toHaveCount(0);
        expect((await api(page, 'POST', `/documents/${ids.approved}/summary-proposal`)).status, 'Návrh souhrnu jiný uživatel nedostane').toBe(403);
        expect((await api(page, 'PUT', `/documents/${ids.approved}/summary`, { summary: 'Cizí souhrn' })).status, 'Uložit souhrn jiný uživatel nesmí').toBe(403);

        const select = page.locator('#preview-file');
        await expect(select).toBeVisible();
        await select.selectOption(String(fileIds.contract));
        await expect(page.locator('#preview-pdf')).toBeHidden();

        await ask(page, 'Jaké je číslo smlouvy o dílo?');
        const exchange = exchanges(page).last();
        await expect(exchange.locator('.ai-question')).toHaveText('Jaké je číslo smlouvy o dílo?');
        await expect(exchange.locator('.ai-answer').first()).toHaveText('Číslo smlouvy o dílo je 2026/77.');
        await expect(exchange.locator('.ai-not-found')).toBeHidden();
        const chip = exchange.locator('button.ai-citation');
        await expect(chip).toHaveCount(1);
        await expect(chip).toHaveText(`${files.pdf}: Smlouva o dílo číslo 2026/77.`);
        await expect(chip).toHaveAttribute('aria-label', `Zobrazit přílohu ${files.pdf} v náhledu: Smlouva o dílo číslo 2026/77.`);
        await expect(exchange.locator('[data-note="no-citation"]')).toBeHidden();
        await expect(exchange.locator('[data-note="partial"]')).toBeHidden();
        await expect(exchange.locator('.ai-leaves')).toHaveText('Zpracoval testovací poskytovatel.');

        await chip.click();
        await expect(select).toHaveValue(String(fileIds.pdf));
        await expect(page.locator('#preview-pdf')).toBeVisible();
        await expect(page.locator('#preview-panel')).toBeInViewport();
    });

    test('SC-162 otázka mimo obsah dá „V dokladu to není.“; u dlouhé smlouvy přes limit AI najde větu uprostřed a odpověď řekne, že AI viděla jen část dokladu', async () => {
        await switchOn();
        const page = viewerPage!;
        await openDetail(page, ids.approved);
        await ask(page, 'Kdo je zahradníkem?');
        const outside = exchanges(page).last();
        await expect(outside.locator('.ai-not-found')).toHaveText('V dokladu to není.');
        await expect(outside.locator('.ai-citations')).toBeHidden();
        await expect(outside.locator('[data-note="no-citation"]'), '„Není“ je samostatný stav odpovědi').toBeHidden();

        await openDetail(page, ids.long);
        await expect(await textStatus(page, files.long)).toHaveText('Zpracováno');
        await ask(page, 'Jaká je výpovědní lhůta?');
        const found = exchanges(page).last();
        await expect(found.locator('.ai-answer').first()).toHaveText('Výpovědní lhůta činí sedm měsíců.');
        await expect(found.locator('.ai-not-found')).toBeHidden();
        await expect(found.locator('button.ai-citation'), 'Věta z prostředku smlouvy, ověřená jádrem').toHaveText(`${files.long}: ${middle}`);
        await expect(found.locator('[data-note="partial"]')).toHaveText('AI viděla jen část dokladu.');
        await expect(found.locator('.ai-leaves')).toHaveText('Zpracoval testovací poskytovatel.');
    });

    test('SC-163 doklad jen s přílohou bez textu (prázdný Word, Bez rozpoznatelného textu): Shrnout nedostupné s důvodem, otázka nad údaji dokladu s upozorněním', async () => {
        await switchOn();
        const page = authorPage!;
        await openDetail(page, ids.noText);
        const status = await textStatus(page, 'package-empty.docx');
        await expect(status, 'Prázdný Word se přečte, ale nemá žádný text').toHaveAttribute('data-text-status', 'done');
        await expect(status).toHaveText('Bez rozpoznatelného textu');
        await expect(page.locator('#document-summary-propose')).toBeDisabled();
        await expect(page.locator('#document-summary-reason')).toHaveText('Přílohy nemají čitelný text.');
        await expect(page.locator('#document-assistant-data-only')).toHaveText('AI uvidí jen údaje dokladu, ne text příloh.');

        await ask(page, 'Jaké je číslo smlouvy?');
        const exchange = exchanges(page).last();
        await expect(exchange.locator('.ai-answer').first()).toHaveText(`Číslo smlouvy je ${noTextNumber}.`);
        const citation = exchange.locator('.ai-citations li');
        await expect(citation).toHaveCount(1);
        await expect(citation.locator('.ai-citation')).toHaveText(`Údaje dokladu: ${noTextNumber}`);
        await expect(citation.locator('button'), 'Citace z údajů dokladu není odkaz na přílohu').toHaveCount(0);
        await expect(exchange.locator('[data-note="partial"]'), 'Příloha bez textu: AI neviděla celý doklad').toHaveText('AI viděla jen část dokladu.');
    });

    test('SC-164 obnovení stránky smaže rozhovor; vyloučené oddělení (nastavení kopie modulu, jiná velikost písmen a bez diakritiky) nemá žádné tlačítko AI a jádro nic nepošle; nastavení se vrátí', async () => {
        await switchOn();
        const page = authorPage!;
        const settingsPage = admin!;
        await openDetail(page, ids.approved);
        await ask(page, 'Kdo dodává granule?');
        await expect(exchanges(page).last().locator('.ai-answer').first()).toHaveText('Granule dodává společnost Granule Plus s.r.o.');
        await page.reload();
        await settled(page);
        await expect(page.locator('#document-assistant')).toBeVisible();
        await expect(exchanges(page), 'Po obnovení stránky je rozhovor pryč').toHaveCount(0);
        await expect(page.locator('#document-assistant-new')).toBeHidden();

        await settingsPage.goto('/dashboard');
        const original = (await settings(settingsPage)).exclude_departments ?? '';
        const listed = `  ${excludedName.normalize('NFD').replace(/\p{M}/gu, '').toUpperCase().replace(/ /g, '   ')} , Jiné oddělení`;
        await openSettings(settingsPage);
        await settingsPage.locator('#setting-exclude_departments').fill(listed);
        await settingsPage.locator('#module-settings-save').click();
        await expect(settingsPage.locator('#modules-message')).toHaveText('Nastavení je uložené.');
        try {
            expect(String((await settings(settingsPage)).exclude_departments ?? '')).toContain('PRAVNI');
            await openDetail(page, ids.excluded);
            await expect(page.locator('#document-summary-propose')).toHaveCount(0);
            await expect(page.locator('#document-assistant')).toHaveCount(0);
            await expect(page.locator('#document-summary')).toBeHidden();
            const refused = await api<{ error?: { code: string; message: string } }>(page, 'POST', `/documents/${ids.excluded}/questions`, { question: 'Kdo poskytuje služby?', history: [] });
            expect(refused.status).toBe(422);
            expect(refused.data.error).toEqual({ code: 'excluded', message: 'AI u dokladu se pro doklady tohoto oddělení nebo typu nepoužívá.' });
            const audit = await api<AuditAnswer>(settingsPage, 'GET', `/audit?document_id=${ids.excluded}&event=document.assistant_used`);
            expect(audit.status).toBe(200);
            expect(audit.data.data, 'Jádro vyloučený doklad modulu neposlalo').toEqual([]);

            await openDetail(page, ids.approved);
            await expect(page.locator('#document-assistant'), 'Doklady jiných oddělení se to netýká').toBeVisible();
        } finally {
            const back = await api(settingsPage, 'PUT', `/admin/modules/${id}/settings`, { values: { exclude_departments: original }, only: ['exclude_departments'] });
            expect(back.status, 'Vyloučená oddělení kopie se vrátí').toBe(200);
        }
        expect((await settings(settingsPage)).exclude_departments ?? '').toBe(original);
        await openDetail(page, ids.excluded);
        await expect(page.locator('#document-assistant'), 'Bez vyloučení má doklad panel zase').toBeVisible();
        await expect(page.locator('#document-summary-propose')).toBeVisible();
    });

    test('SC-165 anglicky: texty panelu a tlačítek anglicky, otázka anglicky dostane anglickou odpověď s citací; jazyk účtu se vrátí', async () => {
        await switchOn();
        const page = authorPage!;
        const restore = await useLocale(page, 'en');
        await openDetail(page, ids.approved);
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await expect(page.locator('#document-summary-propose')).toHaveText('Summarize with AI');
        await expect(page.locator('#document-assistant-title')).toHaveText('Questions about the document');
        await expect(page.locator('#document-assistant-warning')).toHaveText('The AI answer may be wrong. Check it in the document.');
        await expect(page.locator('#document-assistant-privacy')).toHaveText('The text of the document is sent to the AI module set up by the administrator.');
        await expect(page.locator('label[for="document-assistant-question"]')).toHaveText('Your question');
        await expect(page.locator('#document-assistant-send')).toHaveText('Send');

        await ask(page, 'What is the notice period?');
        const exchange = exchanges(page).last();
        await expect(exchange.locator('.ai-answer').first()).toHaveText('The notice period is three months; it starts on the first day of the month after the notice is delivered.');
        const chip = exchange.locator('button.ai-citation');
        await expect(chip).toHaveText(`${files.contract}: Výpovědní lhůta je tři měsíce`);
        await expect(chip).toHaveAttribute('aria-label', `Show the attachment ${files.contract} in the preview: Výpovědní lhůta je tři měsíce`);
        await expect(exchange.locator('.ai-leaves')).toHaveText('Processed by the test provider.');
        await expect(page.locator('#document-assistant-new')).toHaveText('New conversation');

        await restore();
        await expect(page.locator('html')).toHaveAttribute('lang', 'cs');
    });

    test('SC-166 správce vidí „AI u dokladu“ v Auditu i v auditu dokladu bez textu otázky; v historii dokladu záznam není', async () => {
        await switchOn();
        const page = authorPage!;
        const adminPage = admin!;
        const question = `Kdo dodává granule? ${marker}`;
        await openDetail(page, ids.approved);
        await ask(page, question);
        await expect(exchanges(page).last().locator('.ai-question')).toHaveText(question);

        await adminPage.goto('/audit');
        await adminPage.locator('#audit-event').fill('document.assistant_used');
        await adminPage.locator('#audit-document').fill(String(ids.approved));
        await adminPage.getByRole('button', { name: 'Filtrovat' }).click();
        const rows = adminPage.locator('#audit-table tbody tr');
        await expect(rows.first()).toBeVisible();
        expect([...new Set(await rows.evaluateAll((list) => list.map((row) => row.getAttribute('data-event'))))], 'Jen záznamy AI u dokladu').toEqual(['document.assistant_used']);
        const newest = rows.first();
        await expect(newest).toContainText(`${author.name} – AI u dokladu: odeslání dokladu „${docs.approved}“ modulu ${id}`);
        await newest.getByRole('button', { name: 'Podrobnosti' }).click();
        const pair = (key: string) => newest.locator('.audit-details .details-row').filter({ has: adminPage.locator('dt', { hasText: new RegExp(`^${key}$`) }) }).locator('dd');
        await expect(pair('task')).toHaveText('question');
        await expect(pair('module')).toHaveText(id);
        await expect(pair('outcome')).toHaveText('ok');
        await expect(pair('leaves')).toHaveText('fake');
        await expect(adminPage.locator('#audit-table'), 'Text otázky se do auditu nezapisuje').not.toContainText(marker);
        await expect(adminPage.locator('#audit-table'), 'Ani text odpovědi').not.toContainText('Granule Plus');

        await openDetail(adminPage, ids.approved);
        await adminPage.locator('#document-audit-open').click();
        const popup = adminPage.locator('#document-audit');
        await expect(popup).toBeVisible();
        const entries = popup.locator('.audit-entry[data-event="document.assistant_used"]');
        await expect(entries.first()).toBeVisible();
        await expect(entries.first()).toContainText(`AI u dokladu: odeslání dokladu „${docs.approved}“`);
        await expect(popup).not.toContainText(marker);
        await adminPage.locator('#document-audit-close').click();
        await expect(popup).toBeHidden();

        for (const viewerOfHistory of [adminPage, page]) {
            await openDetail(viewerOfHistory, ids.approved);
            await expect(viewerOfHistory.locator('#history-panel li').first(), 'Historie dokladu je načtená').toBeVisible();
            await expect(viewerOfHistory.locator('#history-panel li[data-event="document.assistant_used"]'), 'Záznam AI u dokladu v historii dokladu není').toHaveCount(0);
            await expect(viewerOfHistory.locator('#history-panel')).not.toContainText('AI u dokladu: odeslání dokladu');
        }
    });
});
