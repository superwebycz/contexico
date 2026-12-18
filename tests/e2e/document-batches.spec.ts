import { execFileSync } from 'node:child_process';
import path from 'node:path';
import type { Browser, Page, Route } from '@playwright/test';
import { test, expect, watch, untranslatedKeys } from './support/fixtures';
import { BASE_URL, PASSWORD, ROOT, serverEnv } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { code, confirmDialog } from './support/ui';

/**
 * Milestone 31, part D: the bulk changes of the Documents list on contexico_test (queue sync). Every test creates its
 * own user (tinker, the default role: only its own documents) and its own document type, so its documents disturb no
 * other spec; the waiting state, the progress and Stop are answered through page.route (the sync queue finishes a
 * change inside the request). M31_D_SHOTS=<dir> keeps screenshots of the main states.
 */

const SHOTS = process.env.M31_D_SHOTS ?? '';

type Answer<T> = { ok: boolean; status: number; data: T };
type Problems = { list: string[] };
type Locale = 'cs' | 'en';

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

function tinker(statement: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute', statement], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' }).trim().split('\n').pop() ?? '';
}

/** A letters-only marker: digits could read as a number or a date in a search. */
function marker(prefix: string): string {
    return prefix + Date.now().toString(36).replace(/\d/g, (digit) => 'abcdefghij'[Number(digit)]);
}

let users = 0;

/** A new user of the default role (all types, only own documents), signed in in its own context and language. */
async function batchUser(browser: Browser, problems: Problems, locale: Locale): Promise<{ page: Page; id: number; name: string }> {
    const email = `${code('batch')}@e2e.test`;
    users += 1;
    const name = `Batch ${users}`;
    const id = Number(tinker(`echo App\\Models\\User::create(["name" => "${name}", "email" => "${email}", "password" => "${PASSWORD}", "role_id" => App\\Models\\Role::defaultRole()?->id])->id;`));
    expect(id, 'the user was created').toBeGreaterThan(0);
    const context = await browser.newContext({ baseURL: BASE_URL });
    await context.addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
    const page = await context.newPage();
    await watch(page, problems);
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(PASSWORD);
    await page.locator('#login-submit').click();
    await page.waitForURL('**/dashboard');
    return { page, id, name };
}

async function close(page: Page, problems: Problems): Promise<void> {
    problems.list.push(...(await untranslatedKeys(page)).map((key) => `untranslated key: ${key}`));
    await page.context().close();
}

async function documentType(admin: Page, name: string, fields: Record<string, unknown>[]): Promise<number> {
    await admin.goto('/dashboard');
    const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', { name, code: code('hromadna'), fields });
    expect(type.status, JSON.stringify(type.data)).toBe(201);
    return type.data.data.id;
}

async function departmentId(page: Page, name: string): Promise<number> {
    const departments = await api<{ data: { id: number; name: string }[] }>(page, 'GET', '/departments');
    const found = departments.data.data.find((department) => department.name === name);
    expect(found, name).toBeTruthy();
    return found?.id ?? 0;
}

/** The documents of the user, created through the API in the given order (the list shows the newest first). */
async function createDocuments(page: Page, typeId: number, department: number, names: string[], metadata: Record<string, unknown> = {}): Promise<Record<string, number>> {
    const ids: Record<string, number> = {};
    for (const name of names) {
        const created = await api<{ data: { id: number } }>(page, 'POST', '/documents', { document_type_id: typeId, department_id: department, name, metadata });
        expect(created.status, `${name}: ${JSON.stringify(created.data)}`).toBe(201);
        ids[name] = created.data.data.id;
    }
    return ids;
}

function rows(page: Page) {
    return page.locator('table.documents-table tbody tr');
}

async function shot(page: Page, name: string): Promise<void> {
    if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${name}.png`) });
}

async function noHorizontalScroll(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const width = document.documentElement.clientWidth;
        const wide = Array.from(document.querySelectorAll('body *')).filter((element) => element.getBoundingClientRect().right > width + 0.5 && element.getClientRects().length > 0)
            .slice(0, 8).map((element) => `${element.tagName.toLowerCase()}#${element.id}.${String(element.getAttribute('class') ?? '').replace(/\s+/g, '.')}`);
        return { by: document.documentElement.scrollWidth - width, wide };
    });
    expect(overflow.by, `no horizontal scroll, wider: ${overflow.wide.join(', ')}`).toBeLessThanOrEqual(0);
}

/** What scrolls sideways, measured as scripts/theme-screenshots.mjs measures it: the page, or a visible element with its own scroll bar. */
function sidewaysScrolling(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const found: string[] = [];
        const root = document.documentElement;
        if (root.scrollWidth > root.clientWidth) found.push(`page +${root.scrollWidth - root.clientWidth} px`);
        for (const element of Array.from(document.querySelectorAll('body *'))) {
            const style = getComputedStyle(element);
            if (['auto', 'scroll'].includes(style.overflowX) && element.scrollWidth > element.clientWidth + 1 && (element as HTMLElement).offsetParent !== null) {
                found.push(`${element.tagName.toLowerCase()}${element.id ? '#' + element.id : ''}${Array.from(element.classList).map((name) => '.' + name).join('')} +${element.scrollWidth - element.clientWidth} px`);
            }
        }
        return found;
    });
}

async function noSidewaysScrolling(page: Page, what: string): Promise<void> {
    for (const width of [1280, 1024]) {
        await page.setViewportSize({ width, height: 800 });
        await expect.poll(() => sidewaysScrolling(page), { message: `${what} at ${width} px scrolls sideways` }).toEqual([]);
    }
    await page.setViewportSize({ width: 1280, height: 800 });
}

test.describe('Hromadné změny v seznamu Dokumenty (milník 31)', () => {
    test('BATCH-01 výběr přes stránky (H11), zaškrtávátko stránky, Vybrat všech N jen bez rozpracovaného formuláře, zrušení při Filtrovat a ne při psaní, změna oddělení podle filtru se štítkem v historii, karty a Přehled', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(180_000);
        const { page } = await batchUser(browser, problems, 'cs');
        try {
            const m = marker('vyber');
            const typeId = await documentType(asAdmin, `Hromadný typ ${m}`, [{ name: 'Poznámka', key: 'note', data_type: 'text', required: false }]);
            const names = Array.from({ length: 30 }, (_, index) => `${m} ${String(index + 1).padStart(2, '0')}`);
            const ids = await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
            const pick = (name: string) => page.getByRole('checkbox', { name: `Vybrat doklad ${name}`, exact: true });
            const count = page.locator('#documents-batch-count');
            const pager = page.locator('.pager');

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(25);
            await expect(page.locator('table.documents-table thead th').first().getByRole('checkbox', { name: 'Vybrat celou stránku' })).toBeVisible();
            await expect(page.locator('#documents-batch-bar')).toBeHidden();
            await expect(page.locator('#documents-batches')).toHaveText('Hromadné změny');

            const live = page.locator('#documents-batch-count-status');
            await expect(live, 'the live region of the count is rendered before the first tick').toHaveText('');
            expect(await live.evaluate((element) => element.getAttribute('role') === 'status' && element.closest('#documents-batch-bar') === null)).toBe(true);
            await pick(names[29]).check();
            await expect(live, 'the first tick is announced').toHaveText('Vybráno: 1');
            await pick(names[28]).check();
            await expect(count).toHaveText('Vybráno: 2');
            await expect(live).toHaveText('Vybráno: 2');
            await expect(page.locator('#documents-select-page')).not.toBeChecked();
            expect(await page.locator('#documents-select-page').evaluate((input) => (input as HTMLInputElement).indeterminate)).toBe(true);
            await pager.getByRole('button', { name: 'Další' }).click();
            await expect(rows(page)).toHaveCount(5);
            await expect(pick(names[29])).toHaveCount(0);
            await pick(names[0]).check();
            await expect(count).toHaveText('Vybráno: 3');
            await pager.getByRole('button', { name: 'Předchozí' }).click();
            await expect(rows(page)).toHaveCount(25);
            await expect(pick(names[29]), 'H11: the selection survives the next page').toBeChecked();
            await expect(pick(names[28])).toBeChecked();
            await expect(pick(names[27])).not.toBeChecked();
            await pick(names[28]).uncheck();
            await expect(count, 'H11: the state reacts to a change').toHaveText('Vybráno: 2');
            await pick(names[28]).check();
            await expect(page.locator('#documents-batch-all'), 'the page is not selected as a whole').toBeHidden();

            await page.locator('#filter-status').selectOption('draft');
            await expect(count, 'typing into the form keeps the selection').toHaveText('Vybráno: 3');
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Vybráno: 26');
            await shot(page, '01-bar-pending');
            await expect(page.locator('#documents-batch-all'), 'not while the form differs from the loaded list').toBeHidden();
            await page.locator('#filter-status').selectOption('');
            await expect(page.locator('#documents-batch-all')).toHaveText('Vybrat všech 30 dokladů podle filtru');
            await page.locator('#documents-batch-all').click();
            await expect(count).toHaveText('Vybráno všech 30 dokladů podle filtru');
            await shot(page, '02-bar-all');
            await expect(pick(names[27])).toBeChecked();
            await expect(pick(names[27]), 'one by one they cannot be unticked').toBeDisabled();
            await expect(page.locator('#documents-select-page')).toBeDisabled();
            await page.locator('#documents-batch-clear').click();
            await expect(page.locator('#documents-batch-bar')).toBeHidden();
            await expect(pick(names[29])).not.toBeChecked();

            await pick(names[29]).check();
            await expect(count).toHaveText('Vybráno: 1');
            await page.getByRole('button', { name: 'Filtrovat', exact: true }).click();
            await expect(page.locator('#documents-batch-bar'), 'Filtrovat drops the selection').toBeHidden();
            await expect(pick(names[29])).not.toBeChecked();

            await page.setViewportSize({ width: 375, height: 812 });
            await pick(names[29]).check();
            await expect(page.locator('#documents-batch-bar')).toBeVisible();
            await expect(page.locator('#documents-batch-department')).toBeVisible();
            await expect(pick(names[28])).toBeVisible();
            await noHorizontalScroll(page);
            await shot(page, '03-mobile');
            await page.setViewportSize({ width: 1280, height: 900 });
            await page.locator('#documents-batch-clear').click();

            await page.locator('#documents-view-cards').click();
            await expect(page.locator('#documents-cards .doc-card input.batch-pick')).toHaveCount(25);
            await pick(names[27]).check();
            await expect(count).toHaveText('Vybráno: 1');
            await expect(page.locator(`#documents-cards .doc-card[data-document="${ids[names[27]]}"]`)).toHaveClass(/selected/);
            await shot(page, '04-cards');
            await page.locator('#documents-view-table').click();
            await expect(pick(names[27])).toBeChecked();

            await page.locator('#documents-select-page').check();
            await page.locator('#documents-batch-all').click();
            await page.locator('#documents-batch-department').click();
            await expect(page.locator('#batch-dialog')).toBeVisible();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Změnit oddělení');
            await expect(page.locator('#batch-dialog-scope')).toHaveText('Vybráno všech 30 dokladů podle filtru');
            await expect(page.locator('#batch-dialog table, #batch-dialog thead, #batch-dialog tbody'), 'no table in a dialog').toHaveCount(0);
            await expect(page.locator('#batch-department option', { hasText: 'Archiv' }), 'only active departments').toHaveCount(0);
            await page.locator('#batch-department').selectOption({ label: 'Obchod' });
            await shot(page, '05-dialog-value');
            const dryRun = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/api/document-batches/preview'));
            await page.locator('#batch-dialog-dry-run').click();
            const body = (await dryRun).postDataJSON() as { selection: { mode: string; filter: Record<string, unknown>; tz?: string } };
            expect(body.selection).toEqual({ mode: 'filter', filter: { document_type_id: String(typeId) }, tz: 'Europe/Prague' });
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Změní se: 30');
            await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Přeskočí se: 0');
            await expect(page.locator('#batch-preview-change li')).toHaveCount(20);
            await shot(page, '06-dialog-preview');
            await expect(page.locator('#batch-preview-change li').first()).toHaveText(names[0]);
            await page.locator('#batch-dialog-confirm').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Změnit oddělení u 30 dokladů?');
            await expect(page.locator('#confirm-dialog')).toHaveAttribute('data-severity', 'warning');
            await confirmDialog(page);
            await expect(page.locator('#batch-state-text')).toHaveText('Dokončeno');
            await expect(page.locator('#batch-result-counts [data-count="changed"]')).toHaveText('Změněno: 30');
            await expect(page.locator('#batch-dialog-summary')).toHaveText('Oddělení → Obchod');
            await shot(page, '07-dialog-result');
            await expect(count.locator('xpath=..'), 'the selection is dropped when the change is over').toBeHidden();
            await page.locator('#batch-dialog-close').click();
            await expect(page.locator('#batch-dialog')).toBeHidden();
            await expect(page.locator('#documents-batch-bar')).toBeHidden();
            await expect(rows(page).first().locator('td').nth(4), 'the list was loaded again').toHaveText('Obchod');
            await expect(page.locator('#documents-batch-progress-state')).toHaveText('Hromadná změna doběhla. Změněno: 30 · Beze změny: 0 · Přeskočeno: 0');
            await shot(page, '08-strip-finished');

            await page.goto(`/documents/${ids[names[0]]}`);
            const history = page.locator('#history-panel');
            await expect(history.locator('li[data-event="document.updated"] .batch-chip')).toHaveText('Hromadná změna');
            await history.scrollIntoViewIfNeeded();
            await shot(page, '09-history');

            await asAdmin.goto('/audit');
            await asAdmin.locator('#audit-document').fill(String(ids[names[0]]));
            await asAdmin.locator('#audit-filters').getByRole('button', { name: 'Filtrovat' }).click();
            await expect(asAdmin.locator('#audit-table tr[data-event="document.updated"] .batch-chip')).toHaveText('Hromadná změna');
            await asAdmin.goto(`/documents/${ids[names[0]]}`);
            await asAdmin.locator('#document-audit-open').click();
            await expect(asAdmin.locator('#document-audit .audit-entry[data-event="document.updated"] .batch-chip'), 'the audit of the document on its detail').toHaveText('Hromadná změna');

            await page.goto('/dashboard');
            await expect(page.locator('.doc-card').first()).toBeVisible();
            await expect(page.locator('.doc-card input[type="checkbox"]'), 'the dashboard has no ticks').toHaveCount(0);
        } finally {
            await close(page, problems);
        }
    });

    test('BATCH-02 limit z Nastavení: panel správce, zaškrtávátko stránky na hranici, nad limitem, odmítnutí too_many načte limit, bez podmínky a s textem se Vybrat všech N nenabídne', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(180_000);
        const { page } = await batchUser(browser, problems, 'cs');
        let original: number | null = null;
        try {
            const m = marker('limit');
            const typeId = await documentType(asAdmin, `Limitní typ ${m}`, [{ name: 'Poznámka', key: 'note', data_type: 'text', required: false }]);
            const settings = await api<{ data: { limit: number } }>(asAdmin, 'GET', '/admin/document-batches/settings');
            expect(settings.status).toBe(200);
            original = settings.data.data.limit;
            const names = Array.from({ length: 26 }, (_, index) => `${m} ${String(index + 1).padStart(2, '0')}`);
            await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
            const pick = (name: string) => page.getByRole('checkbox', { name: `Vybrat doklad ${name}`, exact: true });
            const count = page.locator('#documents-batch-count');
            const note = page.locator('#documents-batch-note');

            await asAdmin.goto('/settings');
            const panel = asAdmin.locator('#setting-document-batches');
            const limit = asAdmin.locator('#document-batches-limit');
            await expect(panel.locator('h3')).toHaveText('Hromadné změny');
            await expect(panel.locator('label[for="document-batches-limit"]')).toHaveText('Nejvýš dokladů v jedné změně');
            await expect(limit).toHaveValue(String(original));
            await expect(asAdmin.locator('#document-batches-limit-help')).toHaveText('Celé číslo od 1 do 1000, výchozí 500. Velká změna běží po částech ve frontě úloh.');
            await limit.fill('1001');
            await limit.blur();
            await expect(asAdmin.locator('.error').first()).toHaveText('Zadejte celé číslo od 1 do 1000.');
            await expect(limit).toHaveValue(String(original));
            await limit.fill('10');
            await limit.blur();
            await expect(asAdmin.locator('.success')).toBeVisible();
            await asAdmin.reload();
            await expect(asAdmin.locator('#document-batches-limit')).toHaveValue('10');
            await asAdmin.locator('#setting-document-batches').scrollIntoViewIfNeeded();
            await shot(asAdmin, '10-settings');

            await page.goto('/documents');
            await expect(rows(page)).toHaveCount(25);
            await page.locator('#documents-select-page').click();
            await expect(page.locator('#documents-select-page'), 'a page over the limit ticks nothing').not.toBeChecked();
            await expect(note).toHaveText('Najednou jde změnit nejvýš 10 dokladů.');
            await expect(count).toHaveText('Vybráno: 0');
            await expect(page.locator('#documents-batch-count-status'), 'the refusal is announced with its reason').toHaveText('Vybráno: 0 · Najednou jde změnit nejvýš 10 dokladů.');
            for (const name of names.slice(16, 26)) await pick(name).check();
            await expect(count).toHaveText('Vybráno: 10');
            await expect(pick(names[15]), 'the eleventh cannot be ticked').toBeDisabled();
            await expect(note).toHaveText('Najednou jde změnit nejvýš 10 dokladů.');

            await api(asAdmin, 'PUT', '/admin/document-batches/settings', { limit: 5 });
            await page.locator('#documents-batch-department').click();
            await page.locator('#batch-department').selectOption({ label: 'Obchod' });
            await page.locator('#batch-dialog-dry-run').click();
            await expect(page.locator('#batch-dialog-error')).toHaveText('Najednou jde změnit nejvýš 5 dokladů (vybráno: 10).');
            await page.locator('#batch-dialog-close').click();
            await expect(count, 'the selection is kept').toHaveText('Vybráno: 10');
            await expect(note).toHaveText('Výběr je větší, než správce nyní dovoluje. Odškrtněte část dokladů. Najednou jde změnit nejvýš 5 dokladů.');
            await shot(page, '11-too-big');
            await expect(page.locator('#documents-batch-department')).toBeDisabled();

            await api(asAdmin, 'PUT', '/admin/document-batches/settings', { limit: 30 });
            await page.reload();
            await expect(rows(page)).toHaveCount(25);
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Vybráno: 25');
            await expect(page.locator('#documents-batch-all'), 'without a condition').toBeHidden();
            await expect(note).toHaveText('Bez podmínky filtru nelze vybrat všechny doklady. Zužte seznam aspoň jednou podmínkou.');

            await page.locator('#topsearch-q').fill(m);
            await page.locator('#topsearch-q').press('Enter');
            await expect(page.locator('#documents-search-total')).toHaveText('Nalezeno dokladů: 26');
            await expect(page.locator('#documents-batch-bar'), 'a new search drops the selection').toBeHidden();
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Vybráno: 25');
            await expect(page.locator('#documents-batch-all'), 'never with a searched text').toBeHidden();
            await expect(note).toHaveText('S hledaným textem lze vybrat jen zaškrtnuté doklady.');

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(25);
            await page.locator('#documents-select-page').check();
            await expect(page.locator('#documents-batch-all')).toHaveText('Vybrat všech 26 dokladů podle filtru');
            await api(asAdmin, 'PUT', '/admin/document-batches/settings', { limit: 25 });
            await page.reload();
            await expect(rows(page)).toHaveCount(25);
            await page.locator('#documents-select-page').check();
            await expect(count).toHaveText('Vybráno: 25');
            await expect(page.locator('#documents-batch-all'), 'over the limit').toBeHidden();
            await expect(note).toHaveText('Najednou jde změnit nejvýš 25 dokladů.');
        } finally {
            if (original !== null) await api(asAdmin, 'PUT', '/admin/document-batches/settings', { limit: original });
            await close(page, problems);
        }
    });

    test('BATCH-03 (en) field value: preview with reasons, confirmation with the count, result, skipped documents, label in the history, the list of changes and its undo', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(180_000);
        const { page } = await batchUser(browser, problems, 'en');
        try {
            const m = marker('field');
            const typeName = `Field type ${m}`;
            const note = { name: 'Note', key: 'note', data_type: 'text', required: false };
            const typeId = await documentType(asAdmin, typeName, [note]);
            const finance = await departmentId(page, 'Finance');
            const names = { a: `${m} A`, b: `${m} B`, c: `${m} C`, d: `${m} D`, e: `${m} E` };
            const old = await createDocuments(page, typeId, finance, [names.a, names.b], { note: 'old' });
            const changed = await api(asAdmin, 'PUT', `/document-types/${typeId}`, { name: typeName, fields: [note, { name: 'Due date', key: 'due', data_type: 'date', required: false }] });
            expect(changed.status).toBe(200);
            const current = await createDocuments(page, typeId, finance, [names.c, names.d, names.e], { note: 'new' });
            const ids = { ...old, ...current };
            const submitted = await api(page, 'POST', `/documents/${ids[names.e]}/submit`);
            expect(submitted.ok, JSON.stringify(submitted.data)).toBe(true);

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(5);
            await page.locator('#documents-select-page').check();
            await expect(page.locator('#documents-batch-count')).toHaveText('Selected: 5');
            await expect(page.locator('#documents-batch-all'), 'the whole list is on the page').toBeHidden();
            await page.locator('#documents-batch-field').click();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Change field value');
            await expect(page.locator('#batch-dialog-scope')).toHaveText('Selected: 5 documents');
            await expect(page.locator('#batch-field-type')).toHaveText(`Field of the type ${typeName}`);
            await page.locator('#batch-field').selectOption('due');
            await expect(page.locator('#batch-clear')).toBeVisible();
            await expect(page.locator('#batch-dialog-dry-run')).toBeDisabled();
            await page.locator('#batch-value').fill('2026-12-24');
            await page.locator('#batch-dialog-dry-run').click();
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 2');
            await expect(page.locator('#batch-preview-counts [data-count="skipped"]')).toHaveText('Will be skipped: 3');
            await expect(page.locator('#batch-preview-reasons [data-reason="field_missing"]')).toHaveText('The field is not in this version of the type: 2');
            await expect(page.locator('#batch-preview-reasons [data-reason="state"]')).toHaveText('The document is in approval or approved: 1');
            await expect(page.locator('#batch-preview-change li')).toHaveText([names.c, names.d]);
            await expect(page.locator(`#batch-preview-skipped li[data-document="${ids[names.e]}"]`)).toContainText('The document is in approval or approved');
            await shot(page, '12-en-preview-reasons');
            await page.locator('#batch-dialog-back').click();
            await expect(page.locator('#batch-value')).toHaveValue('2026-12-24');
            await page.locator('#batch-dialog-dry-run').click();
            await page.locator('#batch-dialog-confirm').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Change the field value of 2 documents?');
            await confirmDialog(page);
            await expect(page.locator('#batch-state-text')).toHaveText('Done');
            await expect(page.locator('#batch-result-counts li')).toHaveText(['Changed: 2', 'Unchanged: 0', 'Skipped: 3']);
            await expect(page.locator('#batch-result-reasons [data-reason="field_missing"]')).toHaveText('The field is not in this version of the type: 2');
            await expect(page.locator('#batch-result-skipped li')).toHaveCount(3);

            await page.locator('#batch-dialog-skipped').click();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Skipped documents');
            await expect(page.locator('#batch-skipped-list li')).toHaveCount(3);
            await expect(page.locator(`#batch-skipped-list li[data-document="${ids[names.a]}"]`)).toContainText('The field is not in this version of the type');
            await expect(page.locator(`#batch-skipped-list li[data-document="${ids[names.e]}"] a`)).toHaveAttribute('href', new RegExp(`/documents/${ids[names.e]}$`));
            await expect(page.locator('#batch-skipped-pager')).toBeHidden();
            await page.locator('#batch-dialog-back').click();
            await expect(page.locator('#batch-result-counts li').first()).toHaveText('Changed: 2');
            await page.locator('#batch-dialog-close').click();
            await expect(page.locator('#documents-batch-bar')).toBeHidden();
            await expect(page.locator('#documents-select-page')).not.toBeChecked();

            await page.goto(`/documents/${ids[names.c]}`);
            await expect(page.locator('#history-panel .batch-chip')).toHaveText(['Bulk change']);

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(5);
            await page.locator('#documents-batches').click();
            await expect(page.locator('#batches-dialog-hint')).toHaveText('Your last 20 changes.');
            const change = page.locator('#batches-list .batch-change').first();
            await expect(change.locator('.related-name')).toHaveText('Due date → 2026-12-24');
            await expect(change.locator('.batch-status').first()).toHaveText('Done');
            await expect(change.locator('.batch-change-counts')).toHaveText('Changed: 2 · Unchanged: 0 · Skipped: 3');
            await shot(page, '13-en-changes');
            await change.locator('.batch-change-undo').click();
            await expect(page.locator('#batches-dialog')).toBeHidden();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Undo this change');
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will be undone: 2');
            await page.locator('#batch-dialog-confirm').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Undo the change of 2 documents?');
            await confirmDialog(page);
            await expect(page.locator('#batch-result-counts li').first()).toHaveText('Undone: 2');
            await expect(page.locator('#batch-dialog-summary')).toHaveText('Undo: Due date → 2026-12-24');
            await page.locator('#batch-dialog-close').click();

            await page.locator('#documents-batches').click();
            await expect(page.locator('#batches-list .batch-change')).toHaveCount(2);
            await expect(page.locator('#batches-list .batch-change').first().locator('.related-name')).toHaveText('Undo: Due date → 2026-12-24');
            const original = page.locator('#batches-list .batch-change').nth(1);
            await expect(original.locator('.batch-status').nth(1)).toHaveText('Undone');
            await expect(original.locator('.batch-change-undo'), 'a change is undone once').toBeHidden();
            await original.locator('.batch-change-skipped').click();
            await expect(page.locator('#batch-skipped-list li')).toHaveCount(3);
            await page.locator('#batch-dialog-close').click();

            await page.goto(`/documents/${ids[names.c]}`);
            await expect(page.locator('#history-panel .batch-chip')).toHaveText(['Undo of a bulk change', 'Bulk change']);
        } finally {
            await close(page, problems);
        }
    });

    test('BATCH-04 podvržený stav čeká: pruh průběhu bez výběru, varování o workeru, neaktivní akce lišty, neplatné Filtrovat výběr nezruší, otevřený seznam změn sleduje průběh, Zastavit načte znovu načtený seznam, ne rozpracovaný formulář', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(120_000);
        const { page, id, name } = await batchUser(browser, problems, 'cs');
        try {
            const m = marker('ceka');
            const typeId = await documentType(asAdmin, `Čekací typ ${m}`, [{ name: 'Poznámka', key: 'note', data_type: 'text', required: false }, { name: 'Počet', key: 'pocet', data_type: 'number', required: false }]);
            const names = [`${m} 1`, `${m} 2`, `${m} 3`];
            await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
            let state = { status: 'queued', processed: 0, waiting: true };
            const detail = () => ({
                id: 990001, action: 'department', summary: 'Oddělení → Obchod', status: state.status, total: 60, processed: state.processed,
                counts: { changed: state.processed, unchanged: 0, skipped: state.status === 'stopped' ? { stopped: 60 - state.processed } : {} },
                waiting: state.waiting, worker_ok: false, can_stop: ['queued', 'running'].includes(state.status), can_undo: state.status === 'stopped', undo_of: null, undone_by: null,
                user: { id, name }, created_at: new Date().toISOString(), finished_at: state.status === 'stopped' ? new Date().toISOString() : null, skipped_samples: [],
            });
            await page.route('**/api/document-batches', (route: Route) => route.request().method() === 'GET'
                ? route.fulfill({ json: { data: [detail()], active: ['queued', 'running'].includes(state.status) ? { status: state.status, processed: state.processed, total: 60 } : null, meta: { limit: 500, sync_max: 50 } } })
                : route.fallback());
            await page.route('**/api/document-batches/990001', (route: Route) => route.fulfill({ json: { data: detail() } }));
            await page.route('**/api/document-batches/990001/stop', (route: Route) => {
                state = { status: 'stopped', processed: state.processed, waiting: false };
                return route.fulfill({ json: { data: detail() } });
            });

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(3);
            await expect(page.locator('#documents-batch-bar')).toBeHidden();
            const strip = page.locator('#documents-batch-progress');
            await expect(strip, 'the strip shows without a selection').toBeVisible();
            await expect(page.locator('#documents-batch-progress-summary')).toHaveText('Oddělení → Obchod');
            await expect(page.locator('#documents-batch-progress-state')).toHaveText('Čeká na zpracování');
            await expect(page.locator('#documents-batch-progress-worker')).toHaveText('Fronta úloh zřejmě neběží; změna se zpracuje, až ji správce spustí (Stav systému, Fronta a plánovač).');
            await expect(strip).toHaveAttribute('data-status', 'queued');

            state = { status: 'running', processed: 10, waiting: false };
            await expect(page.locator('#documents-batch-progress-state')).toHaveText('Zpracováno 10 z 60', { timeout: 15_000 });
            await expect(page.locator('#documents-batch-progress-status')).toHaveText('Běží', { timeout: 15_000 });
            await expect(page.locator('#documents-batch-progress-bar')).toHaveAttribute('value', '10');
            await shot(page, '14-strip-running');

            await page.getByRole('checkbox', { name: `Vybrat doklad ${names[0]}`, exact: true }).check();
            await expect(page.locator('#documents-batch-count')).toHaveText('Vybráno: 1');
            await expect(page.locator('#documents-batch-department'), 'no new change while the own one runs').toBeDisabled();
            await expect(page.locator('#documents-batch-busy')).toHaveText('Akce půjdou spustit, až vaše hromadná změna doběhne.');

            await page.locator('#documents-more-filters').click();
            await page.locator('#filter-field-pocet-min').fill('abc');
            await page.getByRole('button', { name: 'Filtrovat', exact: true }).click();
            await expect(page.locator('[data-field="pocet"] .field-error')).toContainText('Zadejte číslo');
            await expect(page.locator('#documents-batch-count'), 'Filtrovat with an invalid form loads nothing and keeps the selection').toHaveText('Vybráno: 1');
            await page.locator('#filter-field-pocet-min').fill('');
            await page.locator('#filter-status').selectOption('approved');

            await page.locator('#documents-batches').click();
            const row = page.locator('#batches-list .batch-change[data-batch="990001"]');
            await expect(row.locator('.batch-status').first()).toHaveText('Běží');
            await expect(row.locator('.batch-change-stop')).toBeVisible();
            await expect(row.locator('.batch-change-counts')).toHaveText('Zpracováno 10 z 60');
            state = { status: 'running', processed: 30, waiting: false };
            await expect(row.locator('.batch-change-counts'), 'the open list follows the progress').toHaveText('Zpracováno 30 z 60', { timeout: 15_000 });
            await page.locator('#batches-dialog-close').click();
            await expect(page.locator('#batches-dialog')).toBeHidden();

            const listed = page.waitForResponse((response) => response.url().includes('/api/documents?') && response.request().method() === 'GET');
            await page.locator('#documents-batch-progress-stop').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Zastavit hromadnou změnu? Zbylé doklady se nezmění, už změněné zůstanou a půjdou vrátit.');
            await confirmDialog(page);
            const reloaded = await listed;
            expect(new URL(reloaded.url()).searchParams.get('status'), 'the reload asks for the loaded list, not for the unsent form').toBeNull();
            await expect(page).toHaveURL(new RegExp(`/documents\\?document_type_id=${typeId}$`));
            await expect(rows(page)).toHaveCount(3);
            await expect(page.locator('#filter-status'), 'the unsent form stays as it was').toHaveValue('approved');
            await expect(page.locator('#documents-batch-progress-state')).toHaveText('Hromadná změna byla zastavena. Změněno: 30 · Beze změny: 0 · Přeskočeno: 30');
            await expect(page.locator('#documents-batch-progress-status'), 'the live region tells the phase, not every step').toHaveText('Hromadná změna byla zastavena. Změněno: 30 · Beze změny: 0 · Přeskočeno: 30');
            await expect(page.locator('#documents-batch-progress-stop')).toBeHidden();
            await expect(page.locator('#documents-batch-bar'), 'the stop drops the selection').toBeHidden();
            await expect(page.getByRole('checkbox', { name: `Vybrat doklad ${names[0]}`, exact: true })).not.toBeChecked();
            await page.locator('#documents-batch-progress-close').click();
            await expect(strip).toBeHidden();
        } finally {
            await close(page, problems);
        }
    });

    test('BATCH-05 (en) a change the queue takes over: waiting and progress in the dialog, Stop, skipped documents page by page', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(120_000);
        const { page, id, name } = await batchUser(browser, problems, 'en');
        try {
            const m = marker('queue');
            const typeId = await documentType(asAdmin, `Queue type ${m}`, [{ name: 'Note', key: 'note', data_type: 'text', required: false }]);
            const names = [`${m} 1`, `${m} 2`, `${m} 3`];
            const ids = await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
            let state = { status: 'queued', processed: 0, waiting: true };
            const detail = () => ({
                id: 990002, action: 'department', summary: 'Department → Obchod', status: state.status, total: 2, processed: state.processed,
                counts: { changed: state.processed, unchanged: 0, skipped: state.status === 'stopped' ? { stopped: 2 - state.processed } : {} },
                waiting: state.waiting, worker_ok: state.status !== 'queued', can_stop: ['queued', 'running'].includes(state.status), can_undo: state.status === 'stopped', undo_of: null, undone_by: null,
                user: { id, name }, created_at: new Date().toISOString(), finished_at: null,
                skipped_samples: state.status === 'stopped' ? [{ id: ids[names[1]], name: names[1], reason: 'stopped' }] : [],
            });
            const started: string[] = [];
            const refusals = [
                { status: 409, json: { message: 'running', error: { code: 'batch_running', message: 'Another bulk change is running (120 of 500 processed). Try again when it has finished.', processed: 120, total: 500 } } },
                { status: 409, json: { message: 'changed', error: { code: 'selection_changed', message: 'The selection has changed meanwhile, check the preview again.' } } },
            ];
            await page.route('**/api/document-batches', (route: Route) => {
                if (route.request().method() !== 'POST') return route.fallback();
                started.push(route.request().postData() ?? '');
                const refusal = refusals.shift();
                return refusal ? route.fulfill(refusal) : route.fulfill({ status: 202, json: { data: detail() } });
            });
            await page.route('**/api/document-batches/990002', (route: Route) => route.fulfill({ json: { data: detail() } }));
            await page.route('**/api/document-batches/990002/stop', (route: Route) => {
                state = { status: 'stopped', processed: 1, waiting: false };
                return route.fulfill({ json: { data: detail() } });
            });
            await page.route((url) => url.pathname.endsWith('/api/document-batches/990002/items'), (route: Route) => {
                const asked = Number(new URL(route.request().url()).searchParams.get('page'));
                const data = asked === 1 ? [{ id: ids[names[1]], name: names[1], reason: 'stopped' }] : [{ id: ids[names[2]], name: names[2], reason: 'conflict' }];
                return route.fulfill({ json: { data, meta: { current_page: asked, last_page: 2, per_page: 25, total: 26, not_found: 1 } } });
            });

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(3);
            await page.getByRole('checkbox', { name: `Select document ${names[1]}`, exact: true }).check();
            await page.getByRole('checkbox', { name: `Select document ${names[2]}`, exact: true }).check();
            await expect(page.locator('#documents-batch-count')).toHaveText('Selected: 2');
            await page.locator('#documents-batch-department').click();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Change department');
            await page.locator('#batch-department').selectOption({ label: 'Obchod' });
            await page.locator('#batch-dialog-dry-run').click();
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 2');
            await page.locator('#batch-dialog-confirm').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Change the department of 2 documents?');
            await confirmDialog(page);
            await expect(page.locator('#batch-dialog-error'), 'one change at a time (refinement 10)').toHaveText('Another bulk change is running (120 of 500 processed). Try again when it has finished.');
            await expect(page.locator('#batch-dialog')).toHaveAttribute('data-step', 'preview');
            const again = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/api/document-batches/preview'));
            await page.locator('#batch-dialog-confirm').click();
            await confirmDialog(page);
            await again;
            await expect(page.locator('#batch-dialog-notice'), 'a new preview after the selection changed').toHaveText('The selection has changed meanwhile, check the preview again.');
            await expect(page.locator('#batch-dialog-error')).toBeHidden();
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 2');
            await page.locator('#batch-dialog-confirm').click();
            await confirmDialog(page);
            await expect(page.locator('#batch-dialog')).toHaveAttribute('data-step', 'progress');
            expect(started).toHaveLength(3);
            expect(JSON.parse(started[2])).toMatchObject({ selection: { mode: 'ids', ids: [ids[names[1]], ids[names[2]]] }, action: 'department', expected_count: 2 });
            await expect(page.locator('#batch-state-text')).toHaveText('Waiting for processing');
            await expect(page.locator('#batch-state-worker')).toHaveText('The job queue does not seem to run; the change is processed once an administrator starts it (System status, Queue and scheduler).');
            await shot(page, '15-en-waiting');
            await expect(page.locator('#batch-dialog-undo')).toBeHidden();

            state = { status: 'running', processed: 1, waiting: false };
            await expect(page.locator('#batch-state-text')).toHaveText('1 of 2 processed', { timeout: 15_000 });
            await expect(page.locator('#batch-state-status')).toHaveText('Running', { timeout: 15_000 });
            await expect(page.locator('#batch-state-worker')).toBeHidden();
            await expect(page.locator('#documents-batch-department'), 'the bar behind the dialog is not active').toBeDisabled();

            await page.locator('#batch-dialog-stop').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Stop the bulk change? The remaining documents stay unchanged; the changed ones stay changed and can be undone.');
            await confirmDialog(page);
            await expect(page.locator('#batch-state-text')).toHaveText('Stopped');
            await expect(page.locator('#batch-result-counts li')).toHaveText(['Changed: 1', 'Unchanged: 0', 'Skipped: 1']);
            await expect(page.locator('#batch-result-reasons [data-reason="stopped"]')).toHaveText('Stopped: 1');
            await expect(page.locator('#batch-dialog-undo')).toBeVisible();
            await expect(page.locator('#documents-batch-bar')).toBeHidden();

            await page.locator('#batch-dialog-skipped').click();
            await expect(page.locator('#batch-skipped-list li')).toHaveCount(1);
            await expect(page.locator('#batch-skipped-list li a')).toHaveText(names[1]);
            await expect(page.locator('#batch-skipped-list li .hint')).toHaveText('Stopped');
            await expect(page.locator('#batch-skipped-not-found')).toHaveText('Not found: 1');
            await expect(page.locator('#batch-skipped-pager span')).toHaveText('Page 1 of 2');
            await shot(page, '16-en-skipped');
            await expect(page.locator('#batch-skipped-previous')).toBeDisabled();
            await page.locator('#batch-skipped-next').click();
            await expect(page.locator('#batch-skipped-pager span')).toHaveText('Page 2 of 2');
            await expect(page.locator('#batch-skipped-list li a')).toHaveText(names[2]);
            await expect(page.locator('#batch-skipped-list li .hint')).toHaveText('The document was being edited, try again');
            await expect(page.locator('#batch-skipped-next')).toBeDisabled();
            await page.locator('#batch-dialog-close').click();
            await expect(page.locator('#batch-dialog')).toBeHidden();
            await expect(page.locator('#documents-batch-progress-state')).toHaveText('The bulk change was stopped. Changed: 1 · Unchanged: 0 · Skipped: 1');
        } finally {
            await close(page, problems);
        }
    });

    test('BATCH-06 (en) business partner: the same suggester as the partner filter, Esc closes the suggestions first and then the dialog, Set partner and Restore automatically determined partners', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(120_000);
        const { page } = await batchUser(browser, problems, 'en');
        try {
            const m = marker('partner');
            const typeId = await documentType(asAdmin, `Partner type ${m}`, [{ name: 'Note', key: 'note', data_type: 'text', required: false }]);
            const names = [`${m} 1`, `${m} 2`];
            const ids = await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
            await page.route('**/api/me', async (route: Route) => {
                const response = await route.fetch();
                const body = await response.json() as { meta: Record<string, unknown> };
                body.meta.counterparties_available = true;
                return route.fulfill({ response, json: body });
            });
            const searched: string[] = [];
            await page.route((url) => url.pathname.endsWith('/api/counterparties'), (route: Route) => {
                searched.push(new URL(route.request().url()).searchParams.get('q') ?? '');
                return route.fulfill({ json: { data: [{ id: 7001, name: `Alfa ${m} s.r.o.`, name_proposed: false, identifiers: [{ kind: 'company', value: '27082441' }] }, { id: 7002, name: `Beta ${m} a.s.`, name_proposed: false, identifiers: [] }], meta: { total: 2 } } });
            });
            const asked: Record<string, unknown>[] = [];
            await page.route('**/api/document-batches/preview', (route: Route) => {
                asked.push(route.request().postDataJSON() as Record<string, unknown>);
                return route.fulfill({ json: { data: { total: 2, not_found: 0, change: 2, unchanged: 0, skipped: {}, samples: { change: names.map((name) => ({ id: ids[name], name })), skipped: [] }, expected_count: 2, fingerprint: 'a'.repeat(64) } } });
            });

            await page.goto(`/documents?document_type_id=${typeId}`);
            await expect(rows(page)).toHaveCount(2);
            await page.locator('#documents-select-page').check();
            await page.locator('#documents-batch-counterparty').click();
            await expect(page.locator('#batch-dialog-title')).toHaveText('Business partner');
            await expect(page.locator('#batch-partner-set')).toBeChecked();
            await expect(page.locator('#batch-dialog-dry-run'), 'a partner is needed').toBeDisabled();
            await expect(page.locator('#batch-counterparty-needed')).toHaveText('Choose a business partner.');
            await page.locator('#batch-counterparty').fill('Alfa');
            await expect(page.locator('#batch-counterparty-options li')).toHaveCount(2);
            expect(searched).toContain('Alfa');
            await expect(page.locator('#batch-counterparty-options li').first()).toContainText('Company ID 27082441');
            await page.locator('#batch-counterparty').press('Escape');
            await expect(page.locator('#batch-counterparty-options'), 'Esc closes the suggestions first').toBeHidden();
            await expect(page.locator('#batch-dialog')).toBeVisible();
            await page.locator('#batch-counterparty').press('ArrowDown');
            await page.locator('#batch-counterparty').press('Enter');
            await expect(page.locator('#batch-counterparty-chosen')).toHaveText(`Alfa ${m} s.r.o.`);
            await page.locator('#batch-dialog-dry-run').click();
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 2');
            expect(asked[0]).toEqual({ selection: { mode: 'ids', ids: [ids[names[1]], ids[names[0]]] }, action: 'counterparty_set', value: { counterparty_id: 7001 } });
            await page.locator('#batch-dialog-back').click();
            await page.locator('#batch-partner-restore').check();
            await expect(page.locator('#batch-counterparty')).toBeHidden();
            await page.locator('#batch-dialog-dry-run').click();
            await expect(page.locator('#batch-preview-counts [data-count="change"]')).toHaveText('Will change: 2');
            expect(asked[1]).toEqual({ selection: { mode: 'ids', ids: [ids[names[1]], ids[names[0]]] }, action: 'counterparty_restore', value: {} });
            await page.locator('#batch-dialog-confirm').click();
            await expect(page.locator('#confirm-dialog-message')).toHaveText('Restore the automatically determined partners of 2 documents?');
            await confirmDialog(page, false);
            await expect(page.locator('#batch-dialog')).toHaveAttribute('data-step', 'preview');
            await page.locator('#batch-dialog-back').click();
            await page.locator('#batch-partner-set').check();
            await page.locator('#batch-counterparty').focus();
            await page.locator('#batch-counterparty').press('Escape');
            await expect(page.locator('#batch-dialog'), 'with the suggestions closed Esc closes the dialog').toBeHidden();
            await expect(page.locator('#documents-batch-counterparty')).toBeFocused();
            await expect(page.locator('#documents-batch-count'), 'a cancelled confirmation keeps the selection').toHaveText('Selected: 2');
        } finally {
            await close(page, problems);
        }
    });

    test('BATCH-07 sloupec zaškrtávátek nepřidá vodorovné posouvání: seznam s hledaným textem (cs i en) při 1280 a 1024 px, s lištou výběru i v kartách', async ({ browser, asAdmin, problems }) => {
        test.setTimeout(150_000);
        const m = `sirka${marker('').slice(-4)}`;
        const typeId = await documentType(asAdmin, `Šířka ${m}`, [{ name: 'Poznámka', key: 'note', data_type: 'text', required: false }]);
        const names = ['Smlouva o dílo – dodávka a implementace systému DMS', 'faktura-OB-77-grafika-modry-pixel', 'Faktura 2026011 – Jana Pospíšilová – úklid', 'Objednávka 2610083 – Officina Hanák', 'Kalorix Energie – faktura 5102912936 (10/2026)'].map((name) => `${name} ${m}`);
        for (const locale of ['cs', 'en'] as const) {
            const { page } = await batchUser(browser, problems, locale);
            try {
                await createDocuments(page, typeId, await departmentId(page, 'Právní'), names);
                await page.route((url) => url.pathname === '/api/documents', async (route: Route) => {
                    const response = await route.fetch();
                    const body = await response.json() as { data: Record<string, unknown>[] };
                    body.data.forEach((item, index) => {
                        item.document_type = { ...(item.document_type as object), name: 'Objednávka' };
                        item.department = { ...(item.department as object), name: 'Finanční oddělení' };
                        item.author = { ...(item.author as object), name: 'Administrator' };
                        item.status = index % 2 === 0 ? 'in_approval' : 'approved';
                        item.counterparties = [{ id: 9001 + index, name: 'DocuSphere Solutions s.r.o.', name_proposed: true, identifiers: [{ kind: 'company', value: '27384915' }] }, { id: 9101 + index, name: null, name_proposed: false, identifiers: [{ kind: 'company', value: '27384915' }] }];
                        item.related = [{ document_type: { id: 9001, name: 'Faktura', color: 2, icon: 'description' }, count: 1 }, { document_type: { id: 9002, name: 'Objednávka', color: 3, icon: 'shopping_cart' }, count: 1 }];
                    });
                    return route.fulfill({ response, json: body });
                });
                await page.setViewportSize({ width: 1280, height: 800 });
                await page.goto(`/documents?q=${m}&literal=1`);
                await expect(page.locator('table.documents-table > tbody')).toHaveCount(names.length);
                await expect(page.locator('table.documents-table .search-found-row').filter({ visible: true })).toHaveCount(names.length);
                await expect(page.locator('#search-literal')).toBeChecked();
                await expect(page.locator('table.documents-table td.counterparty-cell .chip').filter({ visible: true }).first()).toBeVisible();
                await noSidewaysScrolling(page, `${locale}: the list with a searched text`);

                await page.locator('table.documents-table input.batch-pick').first().check();
                await expect(page.locator('#documents-batch-bar')).toBeVisible();
                await noSidewaysScrolling(page, `${locale}: the list with the selection bar`);

                await page.locator('#documents-view-cards').click();
                await expect(page.locator('#documents-cards .doc-card')).toHaveCount(names.length);
                await noSidewaysScrolling(page, `${locale}: the cards with a searched text`);
                await page.locator('#documents-batch-clear').click();
                await page.locator('#documents-view-table').click();
                await expect(page.locator('table.documents-table')).toBeVisible();
            } finally {
                await close(page, problems);
            }
        }
    });
});
