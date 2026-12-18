import { test, expect, type Download, type Locator, type Page, type Response } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    PEOPLE, ROOT, RUN, api, code, confirmDialog, createDepartment, createDocument, createType, dropIntoInbox, ensureUser, ensureUsers, guardScenarioInbox, login,
    openInboxItem, pageAs, restoreLocales, scanInbox, scenarioEmail, textStatus, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 29 (SC-186 až SC-191): Kontrola archivu. Soubory příloh a položek skrývá a vrací jen pomocník
// tests/scenarios/support/archive-files.php, který odmítne všechno, co není dato tohoto běhu souboru 40 (RUN40 v názvu,
// založené po začátku běhu). Soubor nikdy nespouští --quarantine a na celkové počty dev netvrdí: úložiště dev může mít
// osiřelé soubory a jiné nálezy. Na dokončení kontroly, náhledů a textu čeká opakovaným načtením; časové meze jsou jen
// pojistky proti zaseknutí (10 minut). Tlačítka, která působí na celou instanci, stiskne jen tehdy, když se týkají jen
// jeho dat, jinak test.skip se zprávou. Původní nastavení noční kontroly přečte na začátku a v afterAll ho vrátí (po
// přerušení i scripts/scenario-locale.php); skryté soubory vrací afterAll vždy.

type FileItem = { id: number; name: string; text_status: string | null; has_thumbnail: boolean };
type Settings = { enabled: boolean; time: string; timezone: string; limit: { setting: 'auto' | number; automatic_gb: number }; next_run_at: string | null };
type Finding = { id: number; kind: string; severity: string; document_id: number | null; file_id: number | null; inbox_item_id: number | null; name: string | null };
type Run = { id: number; kind: string; source: string; status: string };
type Report = {
    running: Run | null;
    last: (Run & { kinds: Record<string, Record<string, number>> }) | null;
    findings: { data: Finding[]; meta: { current_page: number; last_page: number } };
    texts: { attachments: { stuck: number; unprocessed: number }; inbox_items: { stuck: number; unprocessed: number } };
    settings: Settings;
};
type Stuck = { attachments: { stuck: number; unprocessed: number }; inbox_items: { stuck: number; unprocessed: number } };

const MINUTE = 60_000;
/** A PDF with text (its text is „Zpracováno“, sample.pdf has none); document B keeps sample.pdf for its thumbnail. */
const FILE_A = 'search-text.pdf';
const MISSING = {
    cs: 'Soubor přílohy v úložišti chybí. Obraťte se na správce.',
    en: 'The attachment file is missing from the storage. Please contact your administrator.',
};
const SKIP_THUMBNAIL = 'Doklad B nemá do 10 minut miniaturu (náhledy vypnuté, nebo chybí pdftoppm z poppler-utils); SC-188 a SC-189 potřebují ztracený obrázek náhledu.';
const ORDER = ['ok', 'warning', 'error'];

/**
 * Runs the helper of file 40 with the token of this run (restore-all without it) and returns its JSON answer; a refusal
 * stops the test with the reason of the helper.
 */
function archiveFiles(command: string, ...subject: (string | number)[]): Record<string, unknown> {
    const args = command === 'restore-all' ? [command] : [command, RUN, ...subject.map(String)];
    try {
        return JSON.parse(execFileSync('php', ['tests/scenarios/support/archive-files.php', ...args], { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })) as Record<string, unknown>;
    } catch (error) {
        const failed = error as { stdout?: string; stderr?: string; status?: number | null };
        throw new Error(`php tests/scenarios/support/archive-files.php ${args.join(' ')} failed (exit ${failed.status ?? '?'}): ${failed.stdout ?? ''}${failed.stderr ?? ''}`);
    }
}

async function filesOf(page: Page, id: number): Promise<FileItem[]> {
    const answer = await api<{ data: { files: FileItem[] } }>(page, 'GET', `/documents/${id}`);
    expect(answer.status, `GET /api/documents/${id}`).toBe(200);
    return answer.data.data.files;
}

async function archiveReport(page: Page, number = 1): Promise<Report> {
    const answer = await api<{ data: Report }>(page, 'GET', `/admin/archive-check?page=${number}`);
    expect(answer.status, 'GET /api/admin/archive-check').toBe(200);
    return answer.data.data;
}

/**
 * The stored errors and warnings of the last finished check, all pages.
 */
async function allFindings(page: Page): Promise<Finding[]> {
    const findings: Finding[] = [];
    for (let number = 1; number <= 40; number++) {
        const report = await archiveReport(page, number);
        findings.push(...report.findings.data);
        if (number >= report.findings.meta.last_page) break;
    }
    return findings;
}

/**
 * The status of the thumbnail image, never from the cache of the browser (thumbnails are cached for 5 minutes).
 */
async function thumbnailStatus(page: Page, document: number, file: number): Promise<number> {
    return page.evaluate(async ([d, f]) => (await fetch(`/api/documents/${d}/files/${f}/thumbnail`, { headers: { Accept: 'image/png' }, cache: 'no-store' })).status, [document, file]);
}

/**
 * The width of the thumbnail the detail of the document shows at the attachment, freshly loaded; 0 when it shows the
 * icon of the file instead (no thumbnail, or its image did not load).
 */
async function shownThumbnail(page: Page, document: number, file: number): Promise<number> {
    await page.goto(`/documents/${document}`);
    const row = page.locator(`tr[data-file="${file}"]`);
    await expect(row).toBeVisible();
    await row.scrollIntoViewIfNeeded();
    const image = row.locator('.file-thumb img');
    if ((await image.count()) === 0) return 0;
    return image.evaluate((img: HTMLImageElement) => (img.complete ? img.naturalWidth : new Promise<number>((resolve) => {
        img.addEventListener('load', () => resolve(img.naturalWidth), { once: true });
        img.addEventListener('error', () => resolve(0), { once: true });
        setTimeout(() => resolve(img.naturalWidth), 5000);
    })));
}

/**
 * Whether the attachment has its thumbnail within the time (a thumbnail is rendered after the text).
 */
async function waitForThumbnail(page: Page, document: number, file: number, timeout: number): Promise<boolean> {
    try {
        await expect.poll(async () => (await filesOf(page, document)).find((item) => item.id === file)?.has_thumbnail === true && (await thumbnailStatus(page, document, file)) === 200, {
            timeout, intervals: [2000, 5000, 10_000], message: `Příloha ${file} dokladu ${document} má miniaturu`,
        }).toBe(true);
        return true;
    } catch {
        return false;
    }
}

function escape(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function archiveRow(page: Page): Locator {
    return page.locator('#system-checks tr[data-check="archive_check"]');
}

function countDownloads(page: Page): { count: number } {
    const seen = { count: 0 };
    page.on('download', (download) => {
        if (!download.url().startsWith('blob:')) seen.count += 1;
    });
    return seen;
}

function missingHead(page: Page): Promise<Response> {
    return page.waitForResponse((response) => response.request().method() === 'HEAD' && response.status() === 410);
}

function download(page: Page): Promise<Download> {
    return page.waitForEvent('download', (item) => !item.url().startsWith('blob:'));
}

/**
 * The row of a finding of the document in the table of findings of System status, paging forward until it is shown;
 * null when no page has it.
 */
async function findingRow(page: Page, kind: string, document: number): Promise<Locator | null> {
    const section = page.locator('#system-archive');
    const row = section.locator(`#archive-findings tbody tr[data-finding="${kind}"]`).filter({ has: page.locator(`a.archive-finding-link[href$="/documents/${document}"]`) });
    const next = section.locator('#archive-pager button').last();
    await expect(section.locator('#archive-overview'), 'Oddíl Kontrola archivu je načtený').toBeVisible();
    for (let number = 1; number <= 40; number++) {
        if ((await row.count()) > 0) return row;
        if (!(await next.isVisible()) || (await next.isDisabled())) return null;
        const shown = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/archive-check' && response.request().method() === 'GET');
        await next.click();
        await shown;
    }
    return null;
}

/**
 * Starts a full check by the button of System status and waits until it finished: while another check runs (the
 * nightly one, 409) it waits for it and starts its own. Shows the progress of its own check. Returns its id.
 */
async function runFullCheck(page: Page): Promise<number> {
    const section = page.locator('#system-archive');
    const deadline = Date.now() + 10 * MINUTE;
    for (;;) {
        await page.goto('/system');
        await expect(section.locator('#archive-run'), 'Žádná jiná kontrola neběží (čeká se, až doběhne)').toBeEnabled({ timeout: 10 * MINUTE });
        const answer = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/archive-check/run' && response.request().method() === 'POST');
        await section.locator('#archive-run').click();
        await confirmDialog(page);
        const response = await answer;
        if (response.status() === 202) {
            const run = ((await response.json()) as { data: { run: Run } }).data.run;
            expect(run.kind).toBe('full');
            await expect(section.locator('#archive-running dt')).toHaveText('Probíhá kontrola');
            await expect(section.locator('#archive-running dd')).toHaveText(/^(čeká ve frontě příloh|soubory, náhledy, originály příchozích a text|ověřování obsahu: \d+ z \d+ souborů, .+ z .+)$/);
            await expect(section.locator('#archive-run'), 'Během kontroly nejde spustit další').toBeDisabled();
            await expect(section.locator('#archive-message'), 'Úplná kontrola doběhne (pojistka 10 minut proti zaseknutí)').toHaveText('Kontrola archivu doběhla.', { timeout: 10 * MINUTE });
            await expect(section.locator('#archive-running')).toBeHidden();
            await expect(section.locator('#archive-last dd')).toHaveText(/, úplná \(spuštěná správcem\), trvala /);
            expect((await archiveReport(page)).last?.id, 'Poslední dokončená kontrola je ta spuštěná scénářem').toBe(run.id);
            return run.id;
        }
        expect(response.status(), 'POST /api/admin/archive-check/run: 202, nebo 409 když už kontrola běží').toBe(409);
        await expect(section.locator('#archive-error')).toHaveText('Kontrola archivu už běží. Počkejte, až doběhne.');
        test.info().annotations.push({ type: 'kontrola archivu', description: 'Už běžela jiná kontrola (409); scénář počkal, až doběhne, a spustil svou.' });
        await expect(section.locator('#archive-running'), 'Cizí kontrola doběhne (pojistka 10 minut)').toBeHidden({ timeout: 10 * MINUTE });
        if (Date.now() > deadline) throw new Error('Za 10 minut se nepodařilo spustit vlastní úplnou kontrolu archivu: pořád běží jiná.');
    }
}

/**
 * Renders the thumbnail of one attachment of this run again without touching other data: „Znovu zpracovat“ in the
 * detail of its document processes its text again and the thumbnail follows the text.
 */
async function reprocessFile(page: Page, document: number, file: number): Promise<void> {
    await page.goto(`/documents/${document}`);
    const requested = page.waitForResponse((response) => new URL(response.url()).pathname === `/api/documents/${document}/files/${file}/reindex` && response.request().method() === 'POST');
    await page.locator(`tr[data-file="${file}"]`).getByRole('button', { name: 'Znovu zpracovat' }).click();
    expect((await requested).status(), 'Znovu zpracovat přílohu RUN dokladu').toBe(202);
}

/**
 * Waits until the attachment queue is empty enough for „Doplnit chybějící náhledy“: clicks it and retries after 409
 * queue_busy. Returns the answer of the queued thumbnails.
 */
async function queueThumbnails(page: Page): Promise<{ queued: number; remaining: number }> {
    const section = page.locator('#system-archive');
    const deadline = Date.now() + 10 * MINUTE;
    for (;;) {
        await page.goto('/system');
        await expect(section.locator('#archive-thumbnails')).toBeEnabled({ timeout: 10 * MINUTE });
        const answer = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/archive-check/thumbnails' && response.request().method() === 'POST');
        await section.locator('#archive-thumbnails').click();
        await confirmDialog(page);
        const response = await answer;
        const body = (await response.json()) as { code?: string; data?: { queued: number; remaining: number } };
        if (response.status() === 202 && body.data) return body.data;
        expect(response.status()).toBe(409);
        if (body.code === 'thumbnails_off') {
            await expect(section.locator('#archive-error')).toHaveText('Náhledy jsou vypnuté (THUMBNAILS_ENABLED=false), nic se nezařadilo.');
            test.skip(true, 'Náhledy jsou na dev instanci vypnuté (THUMBNAILS_ENABLED=false).');
        }
        expect(body.code).toBe('queue_busy');
        await expect(section.locator('#archive-error')).toHaveText('Ve frontě příloh čekají úlohy. Počkejte, až fronta příloh doběhne, a klikněte znovu.');
        test.info().annotations.push({ type: 'náhledy', description: 'Fronta příloh byla zaneprázdněná (409 queue_busy); scénář počkal a zkusil znovu.' });
        if (Date.now() > deadline) throw new Error('Za 10 minut se fronta příloh nevyprázdnila, náhledy nešlo zařadit.');
        await page.waitForTimeout(10_000);
    }
}

/**
 * Puts the settings of the nightly check back to the original values read at the start, through the API of the panel,
 * only those that differ.
 */
async function restoreSettings(page: Page, original: Settings | null): Promise<void> {
    if (original === null) return;
    await page.goto('/dashboard');
    const now = await api<{ data: Settings }>(page, 'GET', '/admin/archive-check/settings');
    expect(now.status).toBe(200);
    const body: Record<string, unknown> = {};
    if (now.data.data.enabled !== original.enabled) body.enabled = original.enabled;
    if (now.data.data.time !== original.time) body.time = original.time;
    if (now.data.data.limit.setting !== original.limit.setting) body.limit_gb = original.limit.setting;
    if (Object.keys(body).length === 0) return;
    const answer = await api(page, 'PUT', '/admin/archive-check/settings', body);
    if (!answer.ok) {
        throw new Error(`The nightly archive check was not restored to ${JSON.stringify(original)}: PUT /api/admin/archive-check/settings answered ${answer.status}; php scripts/scenario-locale.php restore puts it back.`);
    }
}

test.describe.serial('Kontrola archivu (milník 29)', () => {
    let admin: Page | undefined;
    let english: Page | undefined;
    let author: Page | undefined;
    let original: Settings | null = null;
    let docA = 0;
    let docB = 0;
    let fileA = 0;
    let fileB = 0;
    let itemId = 0;
    let itemUrl = '';
    let thumbnailReady = false;
    let archiveBefore = '';

    const runAdmin: ScenarioUser = { name: uid('Správce archivu'), email: scenarioEmail('admin') };
    const department = uid('Středisko archivu');
    const typeName = uid('Typ archivu');
    const nameA = uid('Doklad A bez souboru');
    const nameB = uid('Doklad B s náhledem');
    const itemName = `${code('chybi-soubor')}.txt`;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUsers([PEOPLE.author]);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        const settings = await api<{ data: Settings }>(admin, 'GET', '/admin/archive-check/settings');
        expect(settings.status, 'GET /api/admin/archive-check/settings').toBe(200);
        original = settings.data.data;
        english = await pageAs(browser, baseURL, runAdmin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('archiv'), [{ name: 'Poznámka', key: 'poznamka', type: 'Text' }]);
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        for (const [kind, id] of [['file', fileA], ['item', itemId]] as const) {
            if (id === 0) continue;
            try {
                archiveFiles('restore', kind, id);
            } catch (error) {
                errors.push(error);
            }
        }
        try {
            archiveFiles('restore-all');
        } catch (error) {
            errors.push(error);
        }
        if (admin) await restoreSettings(admin, original).catch((error: unknown) => errors.push(error));
        for (const page of [author, english, admin]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-186 správce vidí ve Stavu systému oddíl Kontrola archivu s poslední kontrolou, příštím nočním během s pásmem a osiřelými jen jako počet; řádek Archiv; běžný uživatel dostane 403; anglicky „Archive check“ a „Archive“', async () => {
        const page = admin!;
        const report = await archiveReport(page);
        await page.goto('/system');
        const section = page.locator('#system-archive');
        await expect(section.locator('h3').first()).toContainText('Kontrola archivu');
        const last = section.locator('#archive-last dd');
        if (report.last === null) await expect(last).toHaveText('Kontrola archivu ještě neběžela.');
        else await expect(last).toHaveText(/^.+, (běžná|úplná) \((noční|spuštěná správcem|z terminálu)\), trvala (\d+ (s|min)|–); ověřen obsah \d+ souborů \(.+\)$/);
        const settings = report.settings;
        await expect(section.locator('#archive-next-text')).toHaveText(settings.enabled ? new RegExp(`^\\d.+ \\(${escape(settings.timezone)}\\)$`) : /^Noční kontrola je vypnutá\.$/);
        await expect(section.locator('.archive-settings-link')).toHaveAttribute('href', /\/settings#setting-archive-check$/);
        if (report.last !== null) {
            const orphans = section.locator('[data-archive-row="orphans"]');
            await expect(orphans.locator('dt')).toHaveText('Osiřelé soubory');
            await expect(orphans.locator('.archive-row-text'), 'Osiřelé soubory jen jako počet a velikost').toHaveText(/^(souborů \d+, celkem .+|žádné)$/);
            await expect(section.locator('#archive-findings tr[data-finding="orphan_files"]'), 'Žádný seznam osiřelých souborů').toHaveCount(0);
        }
        await expect(section.getByText(/[0-9a-f]{2}\/[0-9a-f-]{36}/), 'Žádný klíč úložiště').toHaveCount(0);
        const row = archiveRow(page);
        await expect(row.locator('td').first()).toHaveText('Archiv');
        await expect(row).toHaveAttribute('data-check-status', /^(ok|warning|error)$/);

        await author!.goto('/dashboard');
        expect((await api(author!, 'GET', '/admin/archive-check')).status, 'GET /api/admin/archive-check běžného uživatele').toBe(403);
        expect((await author!.goto('/system'))?.status(), '/system běžného uživatele').toBe(403);

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/system');
            await expect(english!.locator('#system-archive h3').first()).toContainText('Archive check');
            await expect(archiveRow(english!).locator('td').first()).toHaveText('Archive');
            if (report.last !== null) await expect(english!.locator('[data-archive-row="orphans"] dt')).toHaveText('Orphan files');
        } finally {
            await restore();
        }
    });

    test('SC-187 běžný uživatel u přílohy bez souboru vidí při stažení i náhledu hlášku místo surové chyby a nic se nestáhne; totéž u položky Příchozích; anglicky; po vrácení souborů stažení funguje', async () => {
        test.setTimeout(30 * MINUTE);
        const user = author!;
        docA = await createDocument(user, typeName, department, nameA, { poznamka: 'soubor se skryje' }, [FILE_A]);
        docB = await createDocument(user, typeName, department, nameB, { poznamka: 'náhled se smaže' }, ['sample.pdf']);
        fileA = (await filesOf(user, docA))[0].id;
        fileB = (await filesOf(user, docB))[0].id;
        await expect.poll(async () => (await filesOf(user, docA))[0].text_status, { timeout: 10 * MINUTE, intervals: [2000, 5000], message: 'Text přílohy dokladu A je zpracovaný (pojistka 10 minut)' }).toBe('done');
        await user.goto(`/documents/${docA}`);
        await expect(await textStatus(user, FILE_A)).toHaveText('Zpracováno');
        if (!(await waitForThumbnail(user, docA, fileA, MINUTE))) {
            test.info().annotations.push({ type: 'náhled A', description: 'Doklad A nemá do minuty miniaturu; skrytí souboru ji pak nedovolí vytvořit (data RUN40).' });
        }

        expect(archiveFiles('hide', 'file', fileA)).toMatchObject({ ok: true, hidden: true });
        const userDownloads = countDownloads(user);
        await user.goto(`/documents/${docA}`);
        const panel = user.locator('#preview-panel');
        await expect(panel.locator('.preview-message.error'), 'Náhled ukáže hlášku').toHaveText(MISSING.cs);
        await expect(panel.locator('#preview-pdf')).toBeHidden();
        const head = missingHead(user);
        await user.locator(`tr[data-file="${fileA}"]`).getByRole('link', { name: 'Stáhnout' }).click();
        await head;
        await expect(user.locator('#document-error')).toHaveText(MISSING.cs);
        await expect(user.locator('#document-error')).toBeInViewport();
        await expect(user.locator('body')).not.toContainText('"code"');
        expect(userDownloads.count, 'Nic se nestáhne').toBe(0);

        const page = admin!;
        await page.goto('/dashboard');
        await guardScenarioInbox(page);
        dropIntoInbox(itemName, null, `Průvodka ke kontrole archivu\nKontrolní slovo: archiv${RUN}\n`);
        await scanInbox(page, [itemName], { drain: false });
        expect(await openInboxItem(page, itemName), 'Položka je v Příchozích').toBe(true);
        itemUrl = page.url();
        itemId = Number(itemUrl.split('/').pop());
        await expect.poll(async () => {
            await page.goto(itemUrl);
            await expect(page.locator('#inbox-status-badge')).toBeVisible();
            const status = page.locator('#inbox-text-status');
            return (await status.isVisible()) ? (await status.innerText()).trim() : '';
        }, { timeout: 10 * MINUTE, intervals: [2000, 5000], message: 'Položka má zpracovaný text (pojistka 10 minut)' }).toBe('Text zpracován');
        expect(archiveFiles('hide', 'item', itemId)).toMatchObject({ ok: true, hidden: true });
        const adminDownloads = countDownloads(page);
        await page.goto(itemUrl);
        const itemHead = missingHead(page);
        await page.locator('#inbox-details').getByRole('link', { name: 'Stáhnout soubor' }).click();
        await itemHead;
        await expect(page.locator('#inbox-item-error')).toHaveText(MISSING.cs);
        expect(adminDownloads.count, 'Nic se nestáhne').toBe(0);

        const restore = await useLocale(english!, 'en');
        try {
            const en = english!;
            const enDownloads = countDownloads(en);
            await en.goto(`/documents/${docA}`);
            await expect(en.locator('#preview-panel .preview-message.error')).toHaveText(MISSING.en);
            const enHead = missingHead(en);
            await en.locator(`tr[data-file="${fileA}"]`).getByRole('link', { name: 'Download' }).click();
            await enHead;
            await expect(en.locator('#document-error')).toHaveText(MISSING.en);
            await en.goto(itemUrl);
            const enItemHead = missingHead(en);
            await en.locator('#inbox-details').getByRole('link', { name: 'Download file' }).click();
            await enItemHead;
            await expect(en.locator('#inbox-item-error')).toHaveText(MISSING.en);
            expect(enDownloads.count, 'Nic se nestáhne').toBe(0);
        } finally {
            await restore();
        }

        expect(archiveFiles('restore', 'file', fileA)).toMatchObject({ ok: true, restored: true });
        expect(archiveFiles('restore', 'item', itemId)).toMatchObject({ ok: true, restored: true });
        await user.goto(`/documents/${docA}`);
        await expect(user.locator('#preview-panel #preview-pdf')).toHaveAttribute('src', /^blob:/);
        const [stored] = await Promise.all([download(user), user.locator(`tr[data-file="${fileA}"]`).getByRole('link', { name: 'Stáhnout' }).click()]);
        expect(stored.suggestedFilename(), 'Po vrácení souboru se příloha stáhne').toBe(FILE_A);
        await expect(user.locator('#document-error')).toBeHidden();
        await page.goto(itemUrl);
        const [original] = await Promise.all([download(page), page.locator('#inbox-details').getByRole('link', { name: 'Stáhnout soubor' }).click()]);
        expect(original.suggestedFilename(), 'Po vrácení souboru se položka stáhne').toBe(itemName);
    });

    test('SC-188 úplná kontrola najde skrytý soubor dokladu A s odkazem a ztracený obrázek náhledu dokladu B, řádek Archiv je chyba (anglicky „File missing“); po vrácení souboru a nové kontrole nález A zmizí a Archiv má stav jako před skrytím, jen ztracený náhled B přidá varování', async () => {
        test.setTimeout(45 * MINUTE);
        const page = admin!;
        thumbnailReady = await waitForThumbnail(page, docB, fileB, 10 * MINUTE);
        test.skip(!thumbnailReady, SKIP_THUMBNAIL);

        await runFullCheck(page);
        await page.goto('/system');
        await expect(archiveRow(page)).toHaveAttribute('data-check-status', /^(ok|warning|error)$/);
        const before = (await archiveRow(page).getAttribute('data-check-status')) ?? 'ok';
        archiveBefore = before;
        expect(archiveFiles('hide', 'file', fileA)).toMatchObject({ ok: true, hidden: true });
        expect(archiveFiles('drop-thumbnail', 'file', fileB)).toMatchObject({ ok: true, dropped: true });

        await runFullCheck(page);
        const section = page.locator('#system-archive');
        const missing = await findingRow(page, 'file_missing', docA);
        expect(missing, 'Mezi nálezy je „Soubor chybí“ u dokladu A').not.toBeNull();
        await expect(missing!.locator('td').first()).toHaveText('Soubor chybí');
        await expect(missing!.locator('.badge')).toHaveText('chyba');
        await expect(missing!.locator('a.archive-finding-link')).toHaveText(FILE_A);
        await page.goto('/system');
        const lost = await findingRow(page, 'thumbnail_lost', docB);
        expect(lost, 'Mezi nálezy je „Chybí obrázek náhledu“ u dokladu B').not.toBeNull();
        await expect(lost!.locator('td').first()).toHaveText('Chybí obrázek náhledu');
        await expect(lost!.locator('.badge')).toHaveText('varování');
        await expect(archiveRow(page), 'Řádek Archiv podle poslední kontroly').toHaveAttribute('data-check-status', 'error');
        await expect(archiveRow(page).locator('.badge')).toHaveText('chyba');
        await expect(section.getByText(/[0-9a-f]{2}\/[0-9a-f-]{36}/), 'Žádný klíč úložiště').toHaveCount(0);

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/system');
            const row = await findingRow(english!, 'file_missing', docA);
            expect(row).not.toBeNull();
            await expect(row!.locator('td').first()).toHaveText('File missing');
            await expect(row!.locator('.badge')).toHaveText('error');
        } finally {
            await restore();
        }

        await page.goto('/system');
        const link = (await findingRow(page, 'file_missing', docA))!.locator('a.archive-finding-link');
        await link.click();
        await page.waitForURL(new RegExp(`/documents/${docA}$`));
        await expect(page.getByRole('heading', { name: nameA })).toBeVisible();

        expect(archiveFiles('restore', 'file', fileA)).toMatchObject({ ok: true, restored: true });
        await runFullCheck(page);
        expect((await allFindings(page)).filter((finding) => finding.kind === 'file_missing' && finding.document_id === docA), 'Nález dokladu A zmizel').toEqual([]);
        expect(await findingRow(page, 'file_missing', docA)).toBeNull();
        const expected = ORDER[Math.max(ORDER.indexOf(before), ORDER.indexOf('warning'))];
        await page.goto('/system');
        await expect(archiveRow(page), `Archiv jako po výchozí kontrole před skrytím souboru (${before}), jen ztracený náhled dokladu B přidá varování; shodu bez něj ověří závěrečná kontrola v SC-189`).toHaveAttribute('data-check-status', expected);
        test.info().annotations.push({ type: 'Archiv', description: `před skrytím ${before}, se skrytým souborem error, po vrácení ${expected}` });
    });

    test('SC-189 když se ztracený náhled týká jen dokladu B, správce klikne „Doplnit chybějící náhledy“ a doklad B má do 10 minut zase miniaturu; anglicky „Add missing thumbnails“; závěrečná úplná kontrola: Archiv má stejný stav jako před skrytím souboru', async () => {
        test.setTimeout(30 * MINUTE);
        test.skip(!thumbnailReady, SKIP_THUMBNAIL);
        const page = admin!;
        const lost = (await allFindings(page)).filter((finding) => finding.kind === 'thumbnail_lost');
        const scope = archiveFiles('thumbnails') as { enabled: boolean; total: number; run: number; other: number; people: number };
        const onlyRun = lost.length === 1 && lost[0].document_id === docB && scope.people === 0;

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/system');
            await expect(english!.locator('#archive-thumbnails')).toHaveText('Add missing thumbnails');
        } finally {
            await restore();
        }

        if (onlyRun) {
            const queued = await queueThumbnails(page);
            expect(queued.queued, 'Zařazený je aspoň náhled dokladu B').toBeGreaterThanOrEqual(1);
            expect(queued.remaining).toBe(0);
            await expect(page.locator('#archive-message')).toHaveText(`Zařazeno náhledů ${queued.queued}, zbývá 0.`);
            test.info().annotations.push({ type: 'náhledy', description: `zařazeno ${queued.queued} (před kliknutím k doplnění ${scope.total}, z toho RUN40 ${scope.run} a jiných souborů scénářů ${scope.other}, dat lidí 0)` });
        } else {
            await reprocessFile(page, docB, fileB);
        }
        expect(await waitForThumbnail(page, docB, fileB, 10 * MINUTE), 'Doklad B má do 10 minut zase miniaturu').toBe(true);
        await expect.poll(() => shownThumbnail(author!, docB, fileB), { timeout: 10 * MINUTE, intervals: [2000, 5000], message: 'Detail dokladu B ukazuje miniaturu (pojistka 10 minut)' }).toBeGreaterThan(10);
        await expect(author!.locator(`tr[data-file="${fileB}"] .file-thumb img`)).toBeVisible();

        await runFullCheck(page);
        const ours = (await allFindings(page)).filter((finding) => finding.document_id === docA || finding.document_id === docB || (itemId > 0 && finding.inbox_item_id === itemId));
        expect(ours, 'Závěrečná kontrola nemá žádný nález RUN dokladů ani položky').toEqual([]);
        await page.goto('/system');
        await expect(archiveRow(page), `Archiv má po vrácení souboru i náhledu stejný stav jako před skrytím souboru (${archiveBefore})`).toHaveAttribute('data-check-status', archiveBefore);
        test.info().annotations.push({ type: 'Archiv', description: `závěrečná úplná kontrola ${archiveBefore}, stejně jako před skrytím souboru` });
        test.skip(!onlyRun, `„Doplnit chybějící náhledy“ by zařadilo i náhledy dat lidí, nebo se ztracený obrázek netýká jen dokladu B (ztracené obrázky ${lost.length}, náhledy k doplnění ${scope.total}, z toho jiných než RUN40 ${scope.other}, dat lidí ${scope.people}); tlačítko scénář nestiskne. Náhled dokladu B vrátilo „Znovu zpracovat“ u jeho přílohy a závěrečná kontrola proběhla.`);
    });

    test('SC-190 uvízlý text RUN přílohy ukáže Indexace v bloku „Uvízlé a nezpracované“ a Stav systému s odkazem na Indexaci; když jsou uvízlé jen RUN přílohy, správce je znovu zařadí a text je do 10 minut Zpracováno; anglicky „Stuck and unprocessed“', async () => {
        test.setTimeout(30 * MINUTE);
        const page = admin!;
        expect(archiveFiles('stuck', 'file', fileA)).toMatchObject({ ok: true });

        await page.goto('/indexing');
        const block = page.locator('#indexing-stuck');
        await expect(block.locator('h3')).toHaveText('Uvízlé a nezpracované');
        await expect(block.locator('#indexing-stuck-counts')).toHaveText(/^přílohy \d+, položky Příchozích \d+$/);
        const counts = (await block.locator('#indexing-stuck-counts').innerText()).match(/^přílohy (\d+), položky Příchozích (\d+)$/);
        expect(Number(counts?.[1] ?? 0), 'Uvízlá RUN příloha se počítá').toBeGreaterThanOrEqual(1);
        await expect(block.locator('#indexing-requeue')).toBeEnabled();

        await page.goto('/system');
        const texts = page.locator('#system-archive [data-archive-row="texts"]');
        await expect(texts.locator('dt')).toHaveText('Text pro hledání');
        await expect(texts.locator('.archive-row-text')).toHaveText(/^uvízlé \d+, nezpracované \d+$/);
        const stuckShown = (await texts.locator('.archive-row-text').innerText()).match(/^uvízlé (\d+)/);
        expect(Number(stuckShown?.[1] ?? 0), 'Stav systému počítá uvízlý text živě').toBeGreaterThanOrEqual(1);
        await expect(texts.locator('.badge')).toHaveText('varování');
        await expect(page.locator('#archive-texts-link')).toHaveAttribute('href', /\/indexing$/);
        await page.locator('#archive-texts-link').click();
        await page.waitForURL(/\/indexing$/);

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/indexing');
            await expect(english!.locator('#indexing-stuck h3')).toHaveText('Stuck and unprocessed');
            await expect(english!.locator('#indexing-requeue')).toHaveText('Requeue stuck and unprocessed attachments');
        } finally {
            await restore();
        }

        const stuck = (await api<{ data: { stuck: Stuck } }>(page, 'GET', '/admin/indexing')).data.data.stuck;
        const total = stuck.attachments.stuck + stuck.attachments.unprocessed + stuck.inbox_items.stuck + stuck.inbox_items.unprocessed;
        test.skip(total !== 1, `Uvízlé a nezpracované nejsou jen RUN40 (${JSON.stringify(stuck)}); „Znovu zařadit…“ by zařadilo i cizí přílohy, scénář ho nestiskne a text RUN přílohy zůstane uvízlý do úklidu.`);
        await page.goto('/indexing');
        const requeued = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/indexing/requeue-stuck' && response.request().method() === 'POST');
        await page.locator('#indexing-requeue').click();
        await confirmDialog(page);
        expect((await requeued).status()).toBe(202);
        await expect(page.locator('#indexing-stuck-message')).toHaveText('Znovu zařazeno – přílohy: 1, položky Příchozích: 0.');
        await expect.poll(async () => (await filesOf(page, docA))[0].text_status, { timeout: 10 * MINUTE, intervals: [2000, 5000], message: 'Text RUN přílohy je zase zpracovaný (pojistka 10 minut)' }).toBe('done');
        await author!.goto(`/documents/${docA}`);
        await expect(await textStatus(author!, FILE_A)).toHaveText('Zpracováno');
    });

    test('SC-191 správce v Nastavení změní noční kontrolu (čas, pevný limit, vypnutí), hodnoty drží po obnovení, Stav systému ukáže vypnutou kontrolu a audit tři změny; pak vrátí původní hodnoty; anglicky „Nightly archive check“', async () => {
        const page = admin!;
        const start = original!;
        await page.goto('/settings');
        const panel = page.locator('#setting-archive-check');
        await expect(panel.locator('h3')).toHaveText('Noční kontrola archivu');
        const enabled = panel.locator('#archive-check-enabled');
        const time = panel.locator('#archive-check-time');
        const limit = panel.locator('#archive-check-limit');
        const gb = panel.locator('#archive-check-limit-gb');
        await expect(enabled).toBeChecked({ checked: start.enabled });
        await expect(time).toHaveValue(start.time);
        await expect(panel.locator('#archive-check-zone')).toHaveText(`v časovém pásmu serveru ${start.timezone}`);
        await expect(limit.locator('option[value="auto"]')).toHaveText(`Automaticky (podle archivu: ${start.limit.automatic_gb} GB)`);
        await expect(limit).toHaveValue(start.limit.setting === 'auto' ? 'auto' : 'fixed');
        if (start.limit.setting !== 'auto') await expect(gb).toHaveValue(String(start.limit.setting));

        const latest = await api<{ data: { id: number }[] }>(page, 'GET', '/audit?event=settings.updated&limit=1');
        expect(latest.status).toBe(200);
        const since = latest.data.data[0]?.id ?? 0;
        const newTime = start.time === '04:15' ? '04:45' : '04:15';
        const newLimit = [3, 4, 5].find((value) => value !== start.limit.setting && value !== start.limit.automatic_gb) ?? 6;
        const saved = (): Promise<Response> => page.waitForResponse((response) => new URL(response.url()).pathname === '/api/admin/archive-check/settings' && response.request().method() === 'PUT');

        let answer = saved();
        await time.fill(newTime);
        expect((await answer).status()).toBe(200);
        if (start.limit.setting === 'auto') {
            answer = saved();
            await limit.selectOption('fixed');
            expect((await answer).status()).toBe(200);
        }
        answer = saved();
        await gb.fill(String(newLimit));
        await gb.press('Tab');
        expect((await answer).status()).toBe(200);
        if (start.enabled) {
            answer = saved();
            await enabled.uncheck();
            expect((await answer).status()).toBe(200);
        }
        await expect(panel.locator('#archive-check-next')).toHaveText('Noční kontrola je vypnutá.');

        await page.reload();
        await expect(time).toHaveValue(newTime);
        await expect(limit).toHaveValue('fixed');
        await expect(gb).toHaveValue(String(newLimit));
        await expect(enabled).not.toBeChecked();
        await page.goto('/system');
        await expect(page.locator('#archive-next-text')).toHaveText('Noční kontrola je vypnutá.');

        const audit = await api<{ data: { id: number; sentence: string }[] }>(page, 'GET', '/audit?event=settings.updated&limit=20');
        const changes = audit.data.data.filter((row) => row.id > since).map((row) => row.sentence);
        expect(changes.find((sentence) => sentence.includes('archive_check.time')), 'Audit: změna času').toContain(`na „${newTime}“`);
        expect(changes.find((sentence) => sentence.includes('archive_check.limit_gb')), 'Audit: změna limitu').toContain(`na „${newLimit}“`);
        if (start.enabled) expect(changes.find((sentence) => sentence.includes('archive_check.enabled')), 'Audit: vypnutí').toContain('na „ne“');
        await page.goto('/audit');
        await page.locator('#audit-event').fill('settings.updated');
        await page.getByRole('button', { name: 'Filtrovat' }).click();
        await expect(page.locator('#audit-table tbody tr').filter({ hasText: 'archive_check.time' }).first()).toContainText(`na „${newTime}“`);

        const restore = await useLocale(english!, 'en');
        try {
            await english!.goto('/settings');
            await expect(english!.locator('#setting-archive-check h3')).toHaveText('Nightly archive check');
            await expect(english!.locator('#archive-check-next')).toHaveText('The nightly check is switched off.');
        } finally {
            await restore();
        }

        await page.goto('/settings');
        if (start.enabled) {
            answer = saved();
            await enabled.check();
            expect((await answer).status()).toBe(200);
        }
        answer = saved();
        await time.fill(start.time);
        expect((await answer).status()).toBe(200);
        answer = saved();
        if (start.limit.setting === 'auto') {
            await limit.selectOption('auto');
        } else {
            await gb.fill(String(start.limit.setting));
            await gb.press('Tab');
        }
        expect((await answer).status()).toBe(200);
        await page.reload();
        await expect(enabled).toBeChecked({ checked: start.enabled });
        await expect(time).toHaveValue(start.time);
        await expect(limit).toHaveValue(start.limit.setting === 'auto' ? 'auto' : 'fixed');
        const now = await api<{ data: Settings }>(page, 'GET', '/admin/archive-check/settings');
        expect({ enabled: now.data.data.enabled, time: now.data.data.time, limit: now.data.data.limit.setting }, 'Původní hodnoty, ne výchozí').toEqual({ enabled: start.enabled, time: start.time, limit: start.limit.setting });
    });
});
