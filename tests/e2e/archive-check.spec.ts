import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import type { Page, Response } from '@playwright/test';
import { test, expect } from './support/fixtures';
import { BASE_URL, DOCUMENTS_ROOT, INBOX_ROOT, ROOT, serverEnv } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { confirmDialog, createContract, fixture, uid } from './support/ui';

/**
 * Milestone 29, part A: the stored file of an attachment or an incoming item really disappears from the storage of
 * the e2e server (storage/e2e/documents). The download asks with HEAD first and the preview reads the code of the
 * answer, so both show the message of the language files instead of raw JSON, in Czech and in English, and nothing
 * is downloaded. Indexing names the error with a link to the archive check.
 */

const MISSING = {
    cs: 'Soubor přílohy v úložišti chybí. Obraťte se na správce.',
    en: 'The attachment file is missing from the storage. Please contact your administrator.',
};
const LOCALES = ['cs', 'en'] as const;
type Locale = (typeof LOCALES)[number];

function storageKey(expression: string): string {
    const output = execFileSync('php', ['artisan', 'tinker', '--execute', `echo ${expression};`], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' });
    const key = output.trim().split('\n').pop() ?? '';
    expect(key, 'a storage key of the form xx/<uuid>').toMatch(/^[0-9a-f]{2}\/[0-9a-f-]{36}$/);
    return key;
}

function deleteStoredFile(key: string): void {
    const file = path.join(DOCUMENTS_ROOT, key);
    expect(fs.existsSync(file), `the stored file ${key} exists before it is deleted`).toBe(true);
    fs.rmSync(file);
}

async function useLocale(page: Page, locale: Locale): Promise<void> {
    await page.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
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

function artisan(...args: string[]): { status: number | null; output: string } {
    const result = spawnSync('php', ['artisan', ...args], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' });
    return { status: result.status, output: `${result.stdout}${result.stderr}` };
}

function tinker(code: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute', code], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' }).trim().split('\n').pop() ?? '';
}

function storedFiles(): number {
    return fs.readdirSync(DOCUMENTS_ROOT, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile()).length;
}

async function uploadedFile(page: Page, name: string): Promise<{ document: number; file: number; key: string }> {
    const document = await createContract(page, name);
    await page.locator('#upload-files').setInputFiles(fixture('sample.pdf'));
    await page.getByRole('button', { name: 'Nahrát' }).click();
    await expect(page.locator('tbody tr').filter({ hasText: 'sample.pdf' })).toBeVisible();
    const row = JSON.parse(tinker(`echo json_encode(App\\Models\\DocumentFile::query()->where("document_id", ${document})->first(["id", "storage_key"]));`)) as { id: number; storage_key: string };
    return { document, file: row.id, key: row.storage_key };
}

test.describe('Kontrola archivu: chybějící soubor přílohy', () => {
    test('ARC-01 smazaný soubor přílohy: stažení i náhled v detailu dokladu ukážou hlášku česky i anglicky a nic se nestáhne', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Chybí soubor'));
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.pdf'));
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const panel = asAlice.locator('#preview-panel');
        await expect(panel.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        const [stored] = await Promise.all([
            asAlice.waitForEvent('download', (item) => !item.url().startsWith('blob:')),
            asAlice.locator('tbody tr').filter({ hasText: 'sample.pdf' }).getByRole('link', { name: 'Stáhnout' }).click(),
        ]);
        expect(stored.suggestedFilename(), 'while the file exists, the link downloads it after the HEAD check').toBe('sample.pdf');
        deleteStoredFile(storageKey(`App\\Models\\DocumentFile::query()->where("document_id", ${id})->value("storage_key")`));
        const downloads = countDownloads(asAlice);

        for (const locale of LOCALES) {
            const label = locale === 'cs' ? 'Stáhnout' : 'Download';
            await useLocale(asAlice, locale);
            await asAlice.goto(`/documents/${id}`);
            await expect(asAlice.locator('html')).toHaveAttribute('lang', locale);
            await expect(panel.locator('.preview-message.error')).toHaveText(MISSING[locale]);
            await expect(panel.locator('#preview-pdf')).toBeHidden();

            const pageError = asAlice.locator('div.error[x-text="error"]').first();
            await expect(pageError).toBeHidden();
            const fromTable = missingHead(asAlice);
            await asAlice.locator('tbody tr').filter({ hasText: 'sample.pdf' }).getByRole('link', { name: label }).click();
            await fromTable;
            await expect(pageError).toHaveText(MISSING[locale]);
            await expect(asAlice.locator('#document-error'), 'the page scrolls to the message above the files').toBeInViewport();

            await asAlice.goto(`/documents/${id}`);
            await expect(panel.locator('.preview-message.error')).toHaveText(MISSING[locale]);
            const fromPreview = missingHead(asAlice);
            await panel.getByRole('link', { name: label }).click();
            await fromPreview;
            await expect(pageError).toHaveText(MISSING[locale]);
            await expect(asAlice.locator('body')).not.toContainText('"code"');
        }
        expect(downloads.count, 'nothing is downloaded').toBe(0);
    });

    test('ARC-02 smazaný soubor položky Příchozích: stažení i náhled ukážou hlášku česky i anglicky', async ({ asAdmin }) => {
        const name = uid('chybi').replace(/\s/g, '-') + '.pdf';
        const target = path.join(INBOX_ROOT, name);
        fs.copyFileSync(fixture('sample.pdf'), target);
        const past = new Date(Date.now() - 120_000);
        fs.utimesSync(target, past, past);
        await asAdmin.goto('/inbox/import');
        await asAdmin.locator('#inbox-scan').click();
        await expect(asAdmin.locator('.success').filter({ hasText: /Sken byl spuštěn|Sken už běží/ })).toBeVisible();
        await asAdmin.goto('/inbox');
        await asAdmin.getByRole('link', { name, exact: true }).click();
        await asAdmin.waitForURL(/\/inbox\/\d+$/);
        const itemUrl = asAdmin.url();
        await expect(asAdmin.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        const [stored] = await Promise.all([
            asAdmin.waitForEvent('download', (item) => !item.url().startsWith('blob:')),
            asAdmin.locator('#inbox-details').getByRole('link', { name: 'Stáhnout soubor' }).click(),
        ]);
        expect(stored.suggestedFilename(), 'while the file exists, the link downloads it after the HEAD check').toBe(name);
        deleteStoredFile(storageKey(`App\\Models\\InboxItem::query()->whereKey(${Number(itemUrl.split('/').pop())})->value("storage_key")`));
        const downloads = countDownloads(asAdmin);

        for (const locale of LOCALES) {
            await useLocale(asAdmin, locale);
            await asAdmin.goto(itemUrl);
            await expect(asAdmin.locator('html')).toHaveAttribute('lang', locale);
            await expect(asAdmin.locator('#preview-panel .preview-message.error')).toHaveText(MISSING[locale]);
            await expect(asAdmin.locator('#preview-pdf')).toBeHidden();

            const pageError = asAdmin.locator('div.error[x-text="error"]').first();
            await expect(pageError).toBeHidden();
            const head = missingHead(asAdmin);
            await asAdmin.locator('#inbox-details').getByRole('link', { name: locale === 'cs' ? 'Stáhnout soubor' : 'Download file' }).click();
            await head;
            await expect(pageError).toHaveText(MISSING[locale]);
            await expect(asAdmin.locator('#inbox-item-error')).toBeInViewport();
        }
        expect(downloads.count, 'nothing is downloaded').toBe(0);
    });

    test('ARC-04 smazaný soubor přílohy: stažení z karty dokladu na nástěnce i v seznamu ukáže hlášku místo surové odpovědi', async ({ asAlice }) => {
        const name = uid('Karta bez souboru');
        const id = await createContract(asAlice, name);
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.pdf'));
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('tbody tr').filter({ hasText: 'sample.pdf' })).toBeVisible();
        deleteStoredFile(storageKey(`App\\Models\\DocumentFile::query()->where("document_id", ${id})->value("storage_key")`));
        const downloads = countDownloads(asAlice);

        for (const locale of LOCALES) {
            await useLocale(asAlice, locale);
            await asAlice.goto('/');
            await expect(asAlice.locator('html')).toHaveAttribute('lang', locale);
            const card = asAlice.locator('#recent-documents article').filter({ hasText: name });
            const head = missingHead(asAlice);
            await card.getByRole('link', { name: locale === 'cs' ? 'Stáhnout' : 'Download' }).click();
            await head;
            await expect(asAlice.locator('#recent-documents-error')).toHaveText(MISSING[locale]);
        }

        await useLocale(asAlice, 'cs');
        await asAlice.goto('/documents');
        await asAlice.locator('#documents-view-cards').click();
        const listed = asAlice.locator('article').filter({ hasText: name });
        const head = missingHead(asAlice);
        await listed.getByRole('link', { name: 'Stáhnout' }).click();
        await head;
        await expect(asAlice.locator('#documents-error')).toHaveText(MISSING.cs);
        await expect(asAlice.locator('#documents-error')).toBeInViewport();
        await expect(asAlice.locator('body')).not.toContainText('"code"');
        expect(downloads.count, 'nothing is downloaded').toBe(0);
    });

    test('ARC-03 text přílohy bez souboru je v Indexaci „soubor v úložišti chybí“ s odkazem na kontrolu archivu, česky i anglicky', async ({ asAdmin }) => {
        const documentName = uid('Indexace bez souboru');
        const id = await createContract(asAdmin, documentName);
        await asAdmin.locator('#upload-files').setInputFiles(fixture('sample.pdf'));
        await asAdmin.getByRole('button', { name: 'Nahrát' }).click();
        const file = asAdmin.locator('tbody tr').filter({ hasText: 'sample.pdf' });
        await expect(file.getByRole('button', { name: 'Znovu zpracovat' })).toBeVisible();
        deleteStoredFile(storageKey(`App\\Models\\DocumentFile::query()->where("document_id", ${id})->value("storage_key")`));

        await file.getByRole('button', { name: 'Znovu zpracovat' }).click();
        await expect(file.locator('.text-status')).toContainText('Chyba: soubor v úložišti chybí');

        for (const locale of LOCALES) {
            await useLocale(asAdmin, locale);
            await asAdmin.goto('/indexing');
            const failed = asAdmin.locator('tbody tr').filter({ hasText: documentName });
            await expect(failed).toContainText(locale === 'cs' ? 'soubor v úložišti chybí' : 'the file is missing from the storage');
            const link = failed.getByRole('link', { name: locale === 'cs' ? 'Kontrola archivu' : 'Archive check' });
            await expect(link).toHaveAttribute('href', /\/system#system-archive$/);
        }
    });
});

/**
 * Milestone 29, part B: php artisan contexico:archive-check runs in the terminal on the same e2e data (serverEnv): a
 * deleted file and a changed byte are "missing" and "different content" with exit code 1 and nothing deleted; a planted
 * file older than two hours is an orphan, and --quarantine moves it into _quarantine/<date>/ without changing the
 * database.
 */
test.describe('Kontrola archivu v terminálu', () => {
    test('ARC-05 smazaný soubor a změněný bajt: --full je najde jako „chybí“ a „jiný obsah“, skončí kódem 1 a nic nesmaže', async ({ asAlice }) => {
        const gone = await uploadedFile(asAlice, uid('Kontrola chybí'));
        const changed = await uploadedFile(asAlice, uid('Kontrola obsah'));
        deleteStoredFile(gone.key);
        const target = path.join(DOCUMENTS_ROOT, changed.key);
        const bytes = fs.readFileSync(target);
        bytes[100] = bytes[100] ^ 0xff;
        fs.writeFileSync(target, bytes);
        const before = { files: storedFiles(), rows: tinker('echo App\\Models\\DocumentFile::query()->count();') };

        const run = artisan('contexico:archive-check', '--full');

        expect(run.status, run.output).toBe(1);
        expect(run.output).toContain('Úplná kontrola archivu');
        expect(run.output).toMatch(/Soubor chybí: \d+/);
        expect(run.output).toMatch(/Jiný obsah souboru: \d+/);
        const findings = JSON.parse(tinker(
            'echo json_encode(App\\Models\\ArchiveCheckFinding::query()->where("run_id", App\\Models\\ArchiveCheckRun::query()->max("id"))'
            + `->whereIn("document_file_id", [${gone.file}, ${changed.file}])->orderBy("document_file_id")->get(["document_file_id", "kind", "severity"]));`,
        )) as Array<{ document_file_id: number; kind: string; severity: string }>;
        expect(findings).toEqual([
            { document_file_id: gone.file, kind: 'file_missing', severity: 'error' },
            { document_file_id: changed.file, kind: 'file_hash', severity: 'error' },
        ].sort((a, b) => a.document_file_id - b.document_file_id));
        expect({ files: storedFiles(), rows: tinker('echo App\\Models\\DocumentFile::query()->count();') }, 'nothing is deleted').toEqual(before);
        expect(fs.readFileSync(target).equals(bytes), 'the changed file stays as it is').toBe(true);
        expect(run.output, 'the output names no key').not.toContain(changed.key);
    });

    test('ARC-06 podstrčený soubor starší dvou hodin je osiřelý a --quarantine ho přesune do karantény bez změny databáze', async ({ asAlice }) => {
        const kept = await uploadedFile(asAlice, uid('Kontrola karanténa'));
        const key = `ab/e2e-orphan-${Date.now()}`;
        const planted = path.join(DOCUMENTS_ROOT, key);
        fs.mkdirSync(path.dirname(planted), { recursive: true });
        fs.writeFileSync(planted, 'planted orphan');
        execFileSync('touch', ['-d', '2 hours ago', planted]);
        const database = () => tinker('echo json_encode([App\\Models\\DocumentFile::query()->orderBy("id")->pluck("storage_key", "id"), App\\Models\\InboxItem::query()->orderBy("id")->pluck("storage_key", "id")]);');
        const before = database();

        const listed = artisan('contexico:archive-check', '--limit=0', '--list-orphans');
        expect(listed.output).toMatch(/Osiřelé soubory: \d+/);
        expect(listed.output).toMatch(new RegExp(`${key.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&')}\\s+14 B\\s+2 h`));
        expect(fs.existsSync(planted), 'the check moves nothing').toBe(true);

        const moved = artisan('contexico:archive-check', '--quarantine');
        expect(moved.status, moved.output).toBe(0);
        expect(moved.output).toMatch(/Přesunuto do karantény .*: [1-9]\d*, přeskočeno 0, osiřelých souborů zbývá 0\./);
        const quarantined = path.join(DOCUMENTS_ROOT, '_quarantine', new Date().toISOString().slice(0, 10), key);
        expect(fs.existsSync(planted)).toBe(false);
        expect(fs.readFileSync(quarantined, 'utf8')).toBe('planted orphan');
        expect(fs.existsSync(path.join(DOCUMENTS_ROOT, kept.key)), 'a referenced file never moves').toBe(true);
        expect(database(), 'the database does not change').toBe(before);

        const after = artisan('contexico:archive-check', '--limit=0', '--list-orphans');
        expect(after.output, 'the quarantine is never listed').not.toContain(key);
    });
});

// Milník 29, část C: oddíl Kontrola archivu ve Stavu systému a panel Noční kontrola archivu v Nastavení. Stav kontroly,
// nálezy a nastavení jsou v ARC-07 až ARC-10 podvržené přes page.route (e2e běží se spojením fronty sync, kontrola by
// doběhla hned v požadavku); ARC-11 čte a mění skutečné API a vrací původní nastavení.

type Progress = {
    id: number; kind: 'light' | 'full'; source: 'schedule' | 'admin' | 'terminal'; status: 'queued' | 'running' | 'done' | 'failed'; phase: 'light' | 'hash' | 'done'; error: string | null;
    files_done: number; files_total: number; bytes_done: number; bytes_total: number; hash_limit_bytes: number | null; started_at: string | null; finished_at: string | null; updated_at: string | null;
};
type Finding = { id: number; kind: string; severity: 'error' | 'warning'; document_id: number | null; file_id: number | null; inbox_item_id: number | null; name: string | null; expected_size: number | null; actual_size: number | null };
type Settings = { enabled: boolean; time: string; timezone: string; limit: { setting: 'auto' | number; automatic_gb: number }; next_run_at: string | null };
type Report = {
    running: Progress | null;
    last: (Progress & { kinds: Record<string, Record<string, number>>; orphan_bytes: number; skipped: string[]; totals: Record<string, number>; findings_stored: number; findings_total: number }) | null;
    unfinished: boolean;
    findings: { data: Finding[]; meta: { current_page: number; last_page: number; per_page: number; total: number } };
    texts: { attachments: { stuck: number; unprocessed: number }; inbox_items: { stuck: number; unprocessed: number } };
    settings: Settings;
};

const NIGHTLY: Settings = { enabled: true, time: '03:30', timezone: 'Europe/Prague', limit: { setting: 'auto', automatic_gb: 2 }, next_run_at: '2026-11-26T03:30:00+01:00' };

function progress(change: Partial<Progress> = {}): Progress {
    return {
        id: 7, kind: 'light', source: 'schedule', status: 'done', phase: 'done', error: null, files_done: 250, files_total: 250, bytes_done: 29809090, bytes_total: 29809090,
        hash_limit_bytes: 2147483648, started_at: '2026-11-25T02:30:00+00:00', finished_at: '2026-11-25T02:30:42+00:00', updated_at: '2026-11-25T02:30:42+00:00', ...change,
    };
}

function report(document: number, change: Partial<Report> = {}): Report {
    return {
        running: null,
        last: {
            ...progress(),
            kinds: { file_missing: { error: 1 }, thumbnail_lost: { warning: 1 }, thumbnail_none: { info: 3 }, orphan_files: { warning: 118148 }, inbox_original: { warning: 3, info: 2 } },
            orphan_bytes: 23900000, skipped: [], totals: { error: 1, warning: 118153, info: 5 }, findings_stored: 7, findings_total: 7,
        },
        unfinished: false,
        findings: {
            data: [
                { id: 1, kind: 'file_missing', severity: 'error', document_id: document, file_id: 11, inbox_item_id: null, name: 'smlouva.pdf', expected_size: 16977, actual_size: null },
                { id: 2, kind: 'thumbnail_lost', severity: 'warning', document_id: document, file_id: 12, inbox_item_id: null, name: 'scan.png', expected_size: null, actual_size: null },
                { id: 3, kind: 'inbox_original', severity: 'warning', document_id: null, file_id: null, inbox_item_id: 44, name: 'faktura.pdf', expected_size: 1000, actual_size: null },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 50, total: 3 },
        },
        texts: { attachments: { stuck: 2, unprocessed: 1 }, inbox_items: { stuck: 0, unprocessed: 0 } },
        settings: NIGHTLY,
        ...change,
    };
}

type ArchiveAnswer = Report | ((page: number) => Report) | { status: number };
type ArchiveState = { reports: ArchiveAnswer[]; gets: number; posts: number; answer: { status: number; json: unknown }; log?: Array<{ page: number; at: number }> };

/** Serves the archive check: every GET the next of state.reports (the last one stays), a POST run the given answer. */
async function fakeArchive(page: Page, state: ArchiveState): Promise<void> {
    await page.route(/\/api\/admin\/archive-check(\?.*|\/run)?$/, (route) => {
        if (route.request().method() === 'POST') {
            state.posts += 1;
            return route.fulfill(state.answer);
        }
        state.gets += 1;
        const asked = Number(new URL(route.request().url()).searchParams.get('page') ?? '1');
        state.log?.push({ page: asked, at: Date.now() });
        const current = (state.reports.length > 1 ? state.reports.shift() : state.reports[0]) as ArchiveAnswer;
        if (typeof current === 'function') {
            return route.fulfill({ json: { data: current(asked) } });
        }
        if ('status' in current) {
            return route.fulfill({ status: current.status, json: { message: 'Too Many Attempts.' } });
        }
        return route.fulfill({ json: { data: current } });
    });
}

/** The date and time as the page shows them in the zone of the server. */
async function zoned(page: Page, iso: string, zone: string): Promise<string> {
    return page.evaluate(([value, timeZone]) => new Date(value).toLocaleString(document.documentElement.lang, { year: 'numeric', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone }), [iso, zone]);
}

test.describe('Kontrola archivu ve Stavu systému (milník 29, část C)', () => {
    test('ARC-07 oddíl ukáže poslední kontrolu, příští noční běh s pásmem, souhrn s osiřelými jedním řádkem a nálezy s odkazy; úplnou kontrolu spustí po potvrzení a sleduje průběh', async ({ asAdmin, seed }) => {
        test.setTimeout(60_000);
        const state: ArchiveState = { reports: [report(seed.bobDocument)], gets: 0, posts: 0, answer: { status: 202, json: { data: { run: progress({ id: 8, kind: 'full', source: 'admin', status: 'queued', phase: 'light', files_done: 0, files_total: 0, bytes_done: 0, bytes_total: 0, hash_limit_bytes: null, finished_at: null }) } } } };
        await fakeArchive(asAdmin, state);
        await asAdmin.goto('/system');

        const section = asAdmin.locator('#system-archive');
        await expect(section.getByRole('heading', { name: 'Kontrola archivu' })).toBeVisible();
        await expect(section.locator('#archive-last dd')).toHaveText(/, běžná \(noční\), trvala 42 s; ověřen obsah 250 souborů \(28,4 MB\)$/);
        await expect(section.locator('#archive-next-text')).toHaveText(`${await zoned(asAdmin, NIGHTLY.next_run_at ?? '', 'Europe/Prague')} (Europe/Prague)`);
        await expect(section.locator('.archive-settings-link')).toHaveAttribute('href', /\/settings#setting-archive-check$/);
        await expect(section.locator('#archive-unfinished')).toBeHidden();

        const row = (key: string) => section.locator(`[data-archive-row="${key}"]`);
        await expect(row('files').locator('dt')).toHaveText('Soubory příloh');
        await expect(row('files').locator('.badge')).toHaveText('chyba');
        await expect(row('files').locator('.archive-row-text')).toHaveText('Soubor chybí: 1');
        await expect(row('thumbnails').locator('.badge')).toHaveText('varování');
        await expect(row('thumbnails').locator('.archive-row-text')).toHaveText('Chybí obrázek náhledu: 1, Příloha bez náhledu: 3');
        await expect(row('orphans').locator('dt')).toHaveText('Osiřelé soubory');
        await expect(row('orphans').locator('.archive-row-text'), 'orphan files only as a count and a size').toHaveText('souborů 118148, celkem 22,8 MB');
        await expect(row('originals').locator('.archive-row-text')).toHaveText('Originál v archivu příchozích chybí nebo nesedí: 5');
        await expect(row('texts').locator('.archive-row-text')).toHaveText('uvízlé 2, nezpracované 1');
        await expect(row('texts').locator('a')).toHaveAttribute('href', /\/indexing$/);

        const findings = section.locator('#archive-findings tbody tr');
        await expect(findings).toHaveCount(3);
        await expect(section.locator('#archive-findings tr[data-finding="orphan_files"]'), 'no list of orphan files').toHaveCount(0);
        await expect(findings.nth(0).locator('td').nth(0)).toHaveText('Soubor chybí');
        await expect(findings.nth(0).locator('.badge')).toHaveText('chyba');
        await expect(findings.nth(0).locator('a')).toHaveText('smlouva.pdf');
        await expect(findings.nth(0).locator('a')).toHaveAttribute('href', new RegExp(`/documents/${seed.bobDocument}$`));
        await expect(findings.nth(0).locator('td').nth(3)).toHaveText('16,6 kB / –');
        await expect(findings.nth(1).locator('td').nth(0)).toHaveText('Chybí obrázek náhledu');
        await expect(findings.nth(2).locator('a')).toHaveAttribute('href', /\/inbox\/44$/);
        await expect(section.locator('#archive-findings-cap')).toBeHidden();
        await expect(asAdmin.locator('#archive-findings').getByText(/[0-9a-f]{2}\/[0-9a-f-]{36}/)).toHaveCount(0);

        const running = progress({ id: 8, kind: 'full', source: 'admin', status: 'running', phase: 'hash', files_done: 3, files_total: 10, bytes_done: 1048576, bytes_total: 4194304, hash_limit_bytes: null, finished_at: null });
        const finished = report(seed.bobDocument, { last: { ...report(seed.bobDocument).last!, ...progress({ id: 8, kind: 'full', source: 'admin', files_done: 10, bytes_done: 4194304 }) } });
        state.reports = [report(seed.bobDocument, { running }), finished];
        state.log = [];
        await section.locator('#archive-run').click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-message')).toHaveText('Úplná kontrola archivu je zařazená a poběží na pozadí.');
        await expect(section.locator('#archive-running dd')).toHaveText('ověřování obsahu: 3 z 10 souborů, 1 MB z 4 MB');
        await expect(section.locator('#archive-run'), 'no second check while one runs').toBeDisabled();
        await expect(section.locator('#archive-message')).toHaveText('Kontrola archivu doběhla.', { timeout: 15_000 });
        await expect(section.locator('#archive-running')).toBeHidden();
        await expect(section.locator('#archive-last dd')).toHaveText(/, úplná \(spuštěná správcem\), trvala 42 s; ověřen obsah 10 souborů \(4 MB\)$/);
        await expect(section.locator('#archive-run')).toBeEnabled();
        expect(state.posts).toBe(1);
        expect(state.log.length, 'one GET after the start and one poll').toBe(2);
        const gap = state.log[1].at - state.log[0].at;
        expect(gap, 'polled every 3 to 5 seconds').toBeGreaterThanOrEqual(3_000);
        expect(gap, 'polled every 3 to 5 seconds').toBeLessThanOrEqual(5_000);
        const gets = state.gets;
        await asAdmin.waitForTimeout(6_000);
        expect(state.gets, 'no polling after the check finished').toBe(gets);

        state.answer = { status: 409, json: { message: 'Kontrola archivu už běží. Počkejte, až doběhne.', code: 'already_running', data: { run: running } } };
        state.reports = [report(seed.bobDocument, { running }), finished];
        await section.locator('#archive-run').click();
        await confirmDialog(asAdmin, false);
        expect(state.posts, 'cancelled in the dialog').toBe(1);
        await section.locator('#archive-run').click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-error')).toHaveText('Kontrola archivu už běží. Počkejte, až doběhne.');
        await expect(section.locator('#archive-message')).toBeHidden();
        await expect(section.locator('#archive-message'), 'the check that was already running finishes').toHaveText('Kontrola archivu doběhla.', { timeout: 15_000 });
        await expect(section.locator('#archive-error'), 'its error goes away with it').toBeHidden();
    });

    test('ARC-08 bez kontroly, nedoběhlá kontrola a vypnutá noční kontrola; odkaz z Indexace míří na oddíl', async ({ asAdmin, seed }) => {
        const state: ArchiveState = { reports: [report(seed.bobDocument, { last: null, findings: { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } }, texts: { attachments: { stuck: 0, unprocessed: 0 }, inbox_items: { stuck: 0, unprocessed: 0 } } })], gets: 0, posts: 0, answer: { status: 202, json: {} } };
        await fakeArchive(asAdmin, state);
        await asAdmin.goto('/system#system-archive');

        const section = asAdmin.locator('#system-archive');
        await expect(section.locator('#archive-last dd')).toHaveText('Kontrola archivu ještě neběžela.');
        await expect(section.locator('[data-archive-row="files"]')).toHaveCount(0);
        await expect(section.locator('[data-archive-row="texts"] .badge')).toHaveText('v pořádku');
        await expect(section.locator('#archive-findings')).toHaveCount(0);
        await expect(section).toBeInViewport();

        state.reports = [report(seed.bobDocument, { unfinished: true, settings: { ...NIGHTLY, enabled: false, next_run_at: null } })];
        await asAdmin.reload();
        await expect(section.locator('#archive-unfinished')).toHaveText('Poslední kontrola archivu nedoběhla.');
        await expect(section.locator('#archive-next-text')).toHaveText('Noční kontrola je vypnutá.');
    });

    test('ARC-09 anglicky: oddíl Archive check, souhrn, nálezy a průběh', async ({ asAdmin, seed }) => {
        await useLocale(asAdmin, 'en');
        const english = report(seed.bobDocument, { running: progress({ id: 8, status: 'queued', phase: 'light', finished_at: null }) });
        const state: ArchiveState = { reports: [{ ...english, last: { ...english.last!, findings_total: 9 } }], gets: 0, posts: 0, answer: { status: 202, json: {} } };
        await fakeArchive(asAdmin, state);
        await asAdmin.goto('/system');

        const section = asAdmin.locator('#system-archive');
        await expect(section.getByRole('heading', { name: 'Archive check' })).toBeVisible();
        await expect(section.locator('#archive-last dd')).toHaveText(/, regular \(nightly\), took 42 s; content verified of 250 files \(28\.4 MB\)$/);
        await expect(section.locator('#archive-running dt')).toHaveText('Check in progress');
        await expect(section.locator('#archive-running dd')).toHaveText('waiting in the attachment queue');
        await expect(section.locator('#archive-run')).toBeDisabled();
        await expect(section.locator('#archive-next-text')).toHaveText(`${await zoned(asAdmin, NIGHTLY.next_run_at ?? '', 'Europe/Prague')} (Europe/Prague)`);
        await expect(section.locator('[data-archive-row="files"] dt')).toHaveText('Attachment files');
        await expect(section.locator('[data-archive-row="files"] .archive-row-text')).toHaveText('File missing: 1');
        await expect(section.locator('[data-archive-row="orphans"] .archive-row-text')).toHaveText('118148 files, 22.8 MB in total');
        await expect(section.locator('[data-archive-row="texts"] .archive-row-text')).toHaveText('stuck 2, unprocessed 1');
        await expect(section.locator('#archive-findings tbody tr').nth(0).locator('td').nth(0)).toHaveText('File missing');
        await expect(section.locator('#archive-findings tbody tr').nth(0).locator('.badge')).toHaveText('error');
        await expect(section.locator('#archive-run')).toHaveText('Run a full check');
        await expect(section.locator('#archive-findings-cap')).toHaveText('7 findings stored of 9.');
    });

    test('ARC-12 přes 50 nálezů po stranách s větou o uložených; běžící kontrolu sleduje každé 3 až 5 s i po chybě načtení, po doběhnutí přestane a strana za koncem se vrátí na poslední', async ({ asAdmin, seed }) => {
        test.setTimeout(90_000);
        const finding = (id: number): Finding => ({ id, kind: 'file_missing', severity: 'error', document_id: seed.bobDocument, file_id: id, inbox_item_id: null, name: `soubor-${id}.pdf`, expected_size: 1000, actual_size: null });
        const paged = (total: number, stored: number, change: Partial<Report> = {}) => (asked: number): Report => {
            const base = report(seed.bobDocument, change);
            const data = Array.from({ length: stored }, (_, index) => finding(index + 1)).slice((asked - 1) * 50, asked * 50);
            return { ...base, last: { ...base.last!, findings_stored: stored, findings_total: total }, findings: { data, meta: { current_page: asked, last_page: Math.max(1, Math.ceil(stored / 50)), per_page: 50, total: stored } } };
        };
        const running = progress({ id: 8, status: 'running', phase: 'light', finished_at: null });
        const state: ArchiveState = { reports: [paged(75, 60)], gets: 0, posts: 0, answer: { status: 202, json: {} }, log: [] };
        await fakeArchive(asAdmin, state);
        await asAdmin.goto('/system');

        const section = asAdmin.locator('#system-archive');
        const rows = section.locator('#archive-findings tbody tr');
        const pager = section.locator('#archive-pager');
        await expect(rows).toHaveCount(50);
        await expect(section.locator('#archive-findings-cap')).toHaveText('Uloženo 60 nálezů z 75.');
        await expect(pager.locator('span')).toHaveText('Strana 1 z 2');
        await expect(pager.getByRole('button', { name: 'Předchozí' })).toBeDisabled();
        await asAdmin.waitForTimeout(5_000);
        expect(state.gets, 'no polling while no check runs').toBe(1);

        state.reports = [paged(75, 60, { running }), { status: 429 }, paged(75, 60, { running }), paged(10, 10)];
        await pager.getByRole('button', { name: 'Další' }).click();
        await expect(pager.locator('span')).toHaveText('Strana 2 z 2');
        await expect(rows).toHaveCount(10);
        await expect(rows.first().locator('a')).toHaveText('soubor-51.pdf');
        await expect(pager.getByRole('button', { name: 'Další' })).toBeDisabled();
        await expect(section.locator('#archive-running')).toBeVisible();
        await expect(section.locator('#archive-error'), 'a failed poll is shown').toHaveText('Data se nepodařilo načíst.', { timeout: 10_000 });
        await expect(section.locator('#archive-running'), 'the last known progress stays').toBeVisible();
        await expect(section.locator('#archive-error'), 'the next poll clears it').toBeHidden({ timeout: 10_000 });
        await expect(section.locator('#archive-message')).toHaveText('Kontrola archivu doběhla.', { timeout: 10_000 });
        await expect(rows.first().locator('a'), 'a page past the end goes back to the last page').toHaveText('soubor-1.pdf');
        await expect(rows).toHaveCount(10);
        await expect(pager).toBeHidden();
        await expect(section.locator('#archive-findings-cap')).toBeHidden();
        expect(state.log?.map((entry) => entry.page)).toEqual([1, 2, 2, 2, 2, 1]);
        const polls = (state.log ?? []).slice(1, 5).map((entry) => entry.at);
        for (let index = 1; index < polls.length; index += 1) {
            expect(polls[index] - polls[index - 1], 'polled every 3 to 5 seconds').toBeGreaterThanOrEqual(3_000);
            expect(polls[index] - polls[index - 1], 'polled every 3 to 5 seconds').toBeLessThanOrEqual(5_000);
        }
        const gets = state.gets;
        await asAdmin.waitForTimeout(6_000);
        expect(state.gets, 'no polling after the check finished').toBe(gets);
    });
});

type SettingsState = { current: Settings; saved: unknown[]; answers: Array<Settings | { status: number; json: unknown }> };

/** Serves the settings of the nightly check from state.current; a PUT is noted and answered with the next answer. */
async function fakeSettings(page: Page, state: SettingsState): Promise<void> {
    await page.route('**/api/admin/archive-check/settings', (route) => {
        if (route.request().method() === 'PUT') {
            state.saved.push(route.request().postDataJSON());
            const answer = state.answers.shift() ?? state.current;
            if ('status' in answer) {
                return route.fulfill(answer);
            }
            state.current = answer;
        }
        return route.fulfill({ json: { data: state.current } });
    });
}

test.describe('Noční kontrola archivu v Nastavení (milník 29, část C)', () => {
    test('ARC-10 panel pod Službami při startu ukáže čas s pásmem serveru a Automaticky; změny se ukládají hned, chybná hodnota se vrátí; česky i anglicky', async ({ asAdmin }) => {
        const state: SettingsState = {
            current: NIGHTLY, saved: [],
            answers: [
                { ...NIGHTLY, time: '04:15', next_run_at: '2026-11-26T04:15:00+01:00' },
                { ...NIGHTLY, time: '04:15', limit: { setting: 2, automatic_gb: 2 }, next_run_at: '2026-11-26T04:15:00+01:00' },
                { ...NIGHTLY, time: '04:15', limit: { setting: 3, automatic_gb: 2 }, next_run_at: '2026-11-26T04:15:00+01:00' },
                { ...NIGHTLY, enabled: false, time: '04:15', limit: { setting: 3, automatic_gb: 2 }, next_run_at: null },
                { status: 422, json: { message: 'invalid', errors: { time: ['Zadejte čas ve tvaru HH:MM (00:00 až 23:59).'] } } },
            ],
        };
        await fakeSettings(asAdmin, state);
        await asAdmin.goto('/settings');

        const panel = asAdmin.locator('#setting-archive-check');
        await expect(panel.getByRole('heading', { name: 'Noční kontrola archivu' })).toBeVisible();
        expect(await asAdmin.evaluate(() => {
            const services = document.getElementById('setting-services');
            return services !== null && services.nextElementSibling?.id === 'setting-archive-check';
        }), 'right under Services at start-up').toBe(true);
        await expect(panel.locator('#archive-check-enabled')).toBeChecked();
        await expect(panel.locator('#archive-check-time')).toHaveValue('03:30');
        await expect(panel.locator('#archive-check-zone')).toHaveText('v časovém pásmu serveru Europe/Prague');
        await expect(panel.locator('#archive-check-limit option:checked')).toHaveText('Automaticky (podle archivu: 2 GB)');
        await expect(panel.locator('#archive-check-limit-gb')).toBeHidden();
        await expect(panel.locator('#archive-check-next')).toHaveText(`Příští noční kontrola: ${await zoned(asAdmin, NIGHTLY.next_run_at ?? '', 'Europe/Prague')} (Europe/Prague).`);

        await panel.locator('#archive-check-time').fill('04:15');
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await expect(panel.locator('#archive-check-next')).toHaveText(`Příští noční kontrola: ${await zoned(asAdmin, '2026-11-26T04:15:00+01:00', 'Europe/Prague')} (Europe/Prague).`);
        await panel.locator('#archive-check-limit').selectOption('fixed');
        await expect(panel.locator('#archive-check-limit-gb')).toHaveValue('2');
        await panel.locator('#archive-check-limit-gb').fill('3');
        await panel.locator('#archive-check-limit-gb').press('Tab');
        await expect(panel.locator('#archive-check-limit-gb')).toHaveValue('3');
        await panel.locator('#archive-check-enabled').uncheck();
        await expect(panel.locator('#archive-check-next')).toHaveText('Noční kontrola je vypnutá.');
        await expect.poll(() => state.saved.length).toBe(4);

        await panel.locator('#archive-check-time').fill('05:00');
        await expect(asAdmin.locator('.error').first()).toHaveText('Zadejte čas ve tvaru HH:MM (00:00 až 23:59).');
        await expect(panel.locator('#archive-check-time'), 'a refused value goes back').toHaveValue('04:15');
        expect(state.saved).toEqual([{ time: '04:15' }, { limit_gb: 2 }, { limit_gb: 3 }, { enabled: false }, { time: '05:00' }]);

        await useLocale(asAdmin, 'en');
        state.current = NIGHTLY;
        await asAdmin.reload();
        await expect(panel.getByRole('heading', { name: 'Nightly archive check' })).toBeVisible();
        await expect(panel.locator('#archive-check-zone')).toHaveText('in the time zone of the server Europe/Prague');
        await expect(panel.locator('#archive-check-limit option:checked')).toHaveText('Automatic (by the archive: 2 GB)');
        await expect(panel.locator('label[for="archive-check-limit"]')).toHaveText('Content to verify per night');
        await expect(panel.locator('#archive-check-next')).toHaveText(`Next nightly check: ${await zoned(asAdmin, NIGHTLY.next_run_at ?? '', 'Europe/Prague')} (Europe/Prague).`);
    });

    test('ARC-11 skutečné API: běžný uživatel dostane 403; správce změní čas a vrátí původní; úplná kontrola z tlačítka doběhne', async ({ asAdmin, asAlice }) => {
        test.setTimeout(120_000);
        await asAlice.goto('/dashboard');
        for (const [method, path] of [['GET', '/admin/archive-check'], ['POST', '/admin/archive-check/run'], ['GET', '/admin/archive-check/settings'], ['PUT', '/admin/archive-check/settings']] as const) {
            const status = await asAlice.evaluate(async ([m, p]) => (await (window as unknown as { dms: { request: (method: string, path: string, body?: unknown) => Promise<{ status: number }> } }).dms.request(m, p, m === 'PUT' ? { enabled: false } : undefined)).status, [method, path]);
            expect(status, `${method} ${path}`).toBe(403);
        }

        await asAdmin.goto('/settings#setting-archive-check');
        const panel = asAdmin.locator('#setting-archive-check');
        const time = panel.locator('#archive-check-time');
        await expect(time).toHaveValue(/^\d{2}:\d{2}$/);
        const original = await time.inputValue();
        const changed = original === '04:15' ? '04:45' : '04:15';
        await time.fill(changed);
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await asAdmin.reload();
        await expect(time).toHaveValue(changed);
        await time.fill(original);
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        await asAdmin.reload();
        await expect(time).toHaveValue(original);

        await asAdmin.goto('/system');
        const section = asAdmin.locator('#system-archive');
        await expect(section.locator('#archive-run')).toBeEnabled();
        await section.locator('#archive-run').click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-message')).toHaveText('Úplná kontrola archivu je zařazená a poběží na pozadí.', { timeout: 90_000 });
        await expect(section.locator('#archive-last dd')).toHaveText(/, úplná \(spuštěná správcem\), trvala /);
        await expect(section.locator('[data-archive-row="orphans"]')).toBeVisible();
        await expect(asAdmin.locator('#system-checks tr[data-check="archive_check"]')).toBeVisible();
    });
});

// Milník 29, část D: opravy z obrazovky. Blok „Uvízlé a nezpracované“ v Indexaci a tlačítko „Doplnit chybějící náhledy“
// ve Stavu systému; odpovědi API jsou podvržené přes page.route (počty, výsledek zařazení, 409 queue_busy), česky i
// anglicky. Skutečné API jen pro 403 běžného uživatele.

type IndexingState = { stuck: { attachments: { stuck: number; unprocessed: number }; inbox_items: { stuck: number; unprocessed: number } }; failed: number; retryable: number; posts: number; answers: Array<{ status: number; json: unknown }> };

/** Serves the Indexing overview from the real answer with the given stuck counts and failures, and the requeue with the next answer. */
async function fakeIndexing(page: Page, state: IndexingState): Promise<void> {
    await page.route('**/api/admin/indexing', async (route) => {
        const response = await route.fetch();
        const json = await response.json();
        const failed = Array.from({ length: state.failed }, (_, index) => ({ document_id: 1, document_name: `Doklad ${index + 1}`, file_id: 900 + index, file_name: `soubor-${index + 1}.pdf`, error_code: index < state.failed - state.retryable ? 'file_missing' : 'timeout', attempts: 1, finished_at: null }));
        json.data = { ...json.data, counts: { ...json.data.counts, failed: state.failed }, failed, stuck: state.stuck, retryable: state.retryable };
        await route.fulfill({ response, json });
    });
    await page.route('**/api/admin/indexing/requeue-stuck', (route) => {
        state.posts += 1;
        return route.fulfill(state.answers.shift() ?? { status: 202, json: { data: { queued: { attachments: 0, inbox_items: 0 }, remaining: 0 } } });
    });
}

test.describe('Opravy z obrazovky (milník 29, část D)', () => {
    test('ARC-13 Indexace: blok Uvízlé a nezpracované s počty, potvrzením a výsledkem; Zopakovat neúspěšné je vypnuté, když neúspěšné nemají soubor; česky i anglicky', async ({ asAdmin }) => {
        const state: IndexingState = {
            stuck: { attachments: { stuck: 2, unprocessed: 1 }, inbox_items: { stuck: 1, unprocessed: 0 } }, failed: 2, retryable: 0, posts: 0,
            answers: [{ status: 202, json: { data: { queued: { attachments: 3, inbox_items: 1 }, remaining: 4 } } }, { status: 202, json: { data: { queued: { attachments: 2, inbox_items: 0 }, remaining: 0 } } }],
        };
        await fakeIndexing(asAdmin, state);
        await asAdmin.goto('/indexing');

        const block = asAdmin.locator('#indexing-stuck');
        await expect(block.getByRole('heading', { name: 'Uvízlé a nezpracované' })).toBeVisible();
        await expect(block.locator('#indexing-stuck-counts')).toHaveText('přílohy 3, položky Příchozích 1');
        const requeue = block.getByRole('button', { name: 'Znovu zařadit uvízlé a nezpracované přílohy' });
        await expect(requeue).toBeEnabled();
        await expect(asAdmin.locator('#indexing-retry'), 'only failures whose file is missing: the retry would queue nothing').toBeDisabled();
        await expect(asAdmin.locator('#indexing-retry-missing')).toHaveText('Přílohy, jejichž soubor v úložišti chybí, tlačítko Zopakovat neúspěšné přeskočí, dokud soubor neobnovíte ze zálohy.');

        await requeue.click();
        await expect(asAdmin.locator('#confirm-dialog')).toContainText('nejvýše 500 najednou');
        await confirmDialog(asAdmin, false);
        expect(state.posts, 'cancelled in the dialog').toBe(0);

        state.stuck = { attachments: { stuck: 1, unprocessed: 0 }, inbox_items: { stuck: 0, unprocessed: 0 } };
        state.retryable = 1;
        await requeue.click();
        await confirmDialog(asAdmin);
        await expect(block.locator('#indexing-stuck-message')).toHaveText('Znovu zařazeno – přílohy: 3, položky Příchozích: 1. Zbývá 4; až fronta příloh doběhne, klikněte znovu.');
        expect(state.posts).toBe(1);
        await expect(block.locator('#indexing-stuck-counts'), 'the counts are read again').toHaveText('přílohy 1, položky Příchozích 0');
        await expect(asAdmin.locator('#indexing-retry'), 'a retryable failure').toBeEnabled();
        await expect(asAdmin.locator('#indexing-retry-missing')).toBeVisible();

        state.stuck = { attachments: { stuck: 0, unprocessed: 0 }, inbox_items: { stuck: 0, unprocessed: 0 } };
        state.failed = 0;
        state.retryable = 0;
        await requeue.click();
        await confirmDialog(asAdmin);
        await expect(block.locator('#indexing-stuck-message')).toHaveText('Znovu zařazeno – přílohy: 2, položky Příchozích: 0.');
        await expect(requeue, 'nothing stuck').toBeDisabled();
        await expect(asAdmin.locator('#indexing-retry')).toBeDisabled();
        await expect(asAdmin.locator('#indexing-retry-missing')).toBeHidden();

        await useLocale(asAdmin, 'en');
        state.stuck = { attachments: { stuck: 2, unprocessed: 1 }, inbox_items: { stuck: 1, unprocessed: 1 } };
        state.failed = 1;
        state.answers = [{ status: 202, json: { data: { queued: { attachments: 3, inbox_items: 2 }, remaining: 7 } } }];
        await asAdmin.reload();
        await expect(block.getByRole('heading', { name: 'Stuck and unprocessed' })).toBeVisible();
        await expect(block.locator('#indexing-stuck-counts')).toHaveText('attachments 3, incoming items 2');
        await expect(asAdmin.locator('#indexing-retry-missing')).toHaveText('“Retry failed” skips attachments whose file is missing from the storage until you restore the file from a backup.');
        state.stuck = { attachments: { stuck: 0, unprocessed: 0 }, inbox_items: { stuck: 0, unprocessed: 7 } };
        await block.getByRole('button', { name: 'Requeue stuck and unprocessed attachments' }).click();
        await confirmDialog(asAdmin);
        await expect(block.locator('#indexing-stuck-message')).toHaveText('Queued again – attachments: 3, incoming items: 2. 7 remaining; click again once the attachment queue has finished.');
        await expect(block.locator('#indexing-stuck-counts'), 'the counts are read again').toHaveText('attachments 0, incoming items 7');
    });

    test('ARC-14 Stav systému: Doplnit chybějící náhledy po potvrzení řekne zařazeno a zbývá, při zaneprázdněné frontě počkat; během kontroly je vypnuté; česky i anglicky', async ({ asAdmin, seed }) => {
        const state: ArchiveState = { reports: [report(seed.bobDocument)], gets: 0, posts: 0, answer: { status: 202, json: {} } };
        await fakeArchive(asAdmin, state);
        const thumbnails = { posts: 0, answers: [
            { status: 202, json: { data: { queued: 500, remaining: 120 } } },
            { status: 409, json: { message: 'busy', code: 'queue_busy' } },
            { status: 202, json: { data: { queued: 3, remaining: 0 } } },
            { status: 409, json: { message: 'off', code: 'thumbnails_off' } },
            { status: 202, json: { data: { queued: 2, remaining: 0 } } },
            { status: 409, json: { message: 'busy', code: 'queue_busy' } },
        ] as Array<{ status: number; json: unknown }> };
        await asAdmin.route('**/api/admin/archive-check/thumbnails', (route) => {
            thumbnails.posts += 1;
            return route.fulfill(thumbnails.answers.shift() ?? { status: 500, json: {} });
        });
        await asAdmin.goto('/system');

        const section = asAdmin.locator('#system-archive');
        const button = section.getByRole('button', { name: 'Doplnit chybějící náhledy' });
        await expect(button).toBeEnabled();
        await button.click();
        await expect(asAdmin.locator('#confirm-dialog')).toContainText('nejvýše 500 najednou');
        await confirmDialog(asAdmin, false);
        expect(thumbnails.posts, 'cancelled in the dialog').toBe(0);

        await button.click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-message')).toHaveText('Zařazeno náhledů 500, zbývá 120. Další zařadíte, až fronta příloh doběhne.');
        await button.click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-error')).toHaveText('Ve frontě příloh čekají úlohy. Počkejte, až fronta příloh doběhne, a klikněte znovu.');
        await expect(section.locator('#archive-message')).toBeHidden();
        await button.click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-message')).toHaveText('Zařazeno náhledů 3, zbývá 0.');
        await expect(section.locator('#archive-error')).toBeHidden();
        await button.click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-error')).toHaveText('Náhledy jsou vypnuté (THUMBNAILS_ENABLED=false), nic se nezařadilo.');
        expect(thumbnails.posts).toBe(4);

        state.reports = [report(seed.bobDocument, { running: progress({ id: 8, status: 'running', phase: 'light', finished_at: null }) })];
        await asAdmin.reload();
        await expect(section.locator('#archive-running')).toBeVisible();
        await expect(button, 'no repair while a check runs').toBeDisabled();

        await useLocale(asAdmin, 'en');
        state.reports = [report(seed.bobDocument)];
        await asAdmin.reload();
        const english = section.getByRole('button', { name: 'Add missing thumbnails' });
        await english.click();
        await expect(asAdmin.locator('#confirm-dialog')).toContainText('at most 500 at once');
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-message')).toHaveText('Thumbnails queued: 2, remaining: 0.');
        await english.click();
        await confirmDialog(asAdmin);
        await expect(section.locator('#archive-error')).toHaveText('Jobs are waiting in the attachment queue. Please wait until the attachment queue has finished and click again.');
    });

    test('ARC-15 skutečné API: náhledy i nové zařazení uvízlých jsou jen pro správce', async ({ asAlice }) => {
        await asAlice.goto('/dashboard');
        for (const path of ['/admin/archive-check/thumbnails', '/admin/indexing/requeue-stuck']) {
            const status = await asAlice.evaluate(async (p) => (await (window as unknown as { dms: { request: (method: string, path: string) => Promise<{ status: number }> } }).dms.request('POST', p)).status, path);
            expect(status, `POST ${path}`).toBe(403);
        }
    });
});
