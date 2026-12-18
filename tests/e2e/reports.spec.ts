import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';

type Answer = { status?: number; json: unknown };

const MODULE = { slug: 'reporty-e2e', name: 'Reporty E2E' };
const OTHER = { slug: 'reporty-druhy', name: 'Druhý modul reportů' };
const OFFERED = [
    { key: 'overdue_invoices', configured: true },
    { key: 'documents_created', configured: true },
    { key: 'approvals_by_person', configured: true },
];
const TILES = ['overdue', 'not_submitted', 'in_approval', 'rejected', 'due_soon', 'without_date', 'age_1_30', 'age_31_60', 'age_61_90', 'age_over_90'];

const overdue = {
    config: { document_type_id: 1, date_field: 'due_date', value_field: 'amount_due', days_ahead: 7, timezone: 'Europe/Prague' },
    tiles: Object.fromEntries(TILES.map((key) => [key, key === 'overdue' ? { count: 2, sums: [{ currency: 'EUR', value: '2000.0000' }], without_amount: 1 } : { count: 0, sums: [], without_amount: 0 }])),
    rows: [
        { document_id: 501, department_id: 7, status: 'in_approval', date: '2026-10-10', days_overdue: 30, value: { value: '2000.0000', currency: 'EUR' }, approval: { level_order: 2, levels: 2, activated_at: '2026-10-20T08:00:00Z', approver_ids: [11, 12] } },
        { document_id: 502, department_id: 7, status: 'draft', date: '2026-08-01', days_overdue: 100, value: null, approval: null },
    ],
    total_rows: 2,
};
const names = {
    documents: { 501: { id: 501, name: 'Faktura E2E po splatnosti' }, 502: null },
    departments: { 7: 'Účtárna E2E' },
    users: { 11: { name: 'Alena Reportová', active: true }, 12: { name: 'Bořek Reportový', active: false } },
    types: { 1: { name: 'Faktura E2E', color: null, icon: null } },
    fields: { due_date: 'Datum splatnosti', amount_due: 'K úhradě' },
};
const created = {
    params: { from: '2026-10-01', to: '2026-10-31', bucket: 'month', department_id: null },
    timezone: 'Europe/Prague',
    tiles: { total: 3 },
    rows: [{ period: '2026-10-01', document_type_id: 1, count: 3 }],
    total_rows: 1,
};

function view(report: string, state: 'ready' | 'computing' | 'error', result: unknown, error: unknown = null, computedAt = '2026-11-09T10:00:00Z'): Answer {
    return {
        json: {
            data: {
                module: MODULE, report, state, error, computed_at: result === null ? null : computedAt, as_of: result === null ? null : '2026-11-09',
                page: 1, page_size: 100, csv_max_rows: 10000, result, names: result === null ? null : names,
            },
        },
    };
}

async function offerReports(page: Page, modules = [MODULE], reports = OFFERED, error: unknown = null): Promise<URL[]> {
    const asked: URL[] = [];
    await page.route((url) => url.pathname === '/api/me', async (route) => {
        try {
            const response = await route.fetch();
            const me = await response.json();
            await route.fulfill({ response, json: { ...me, meta: { ...me.meta, reports_available: true } } });
        } catch (error) {
            if (!/disposed|already handled|closed/i.test(String(error))) throw error;
        }
    });
    await page.route((url) => url.pathname === '/api/admin/reports', (route) => {
        const url = new URL(route.request().url());
        asked.push(url);
        const module = modules.find((item) => item.slug === url.searchParams.get('module')) ?? modules[0];
        return route.fulfill({ json: { data: { modules, module: module.slug, reports, error } } });
    });
    return asked;
}

async function answerReports(page: Page, answer: (url: URL, method: string) => Answer): Promise<{ url: URL; method: string }[]> {
    const asked: { url: URL; method: string }[] = [];
    await page.route((url) => /^\/api\/admin\/reports\/[^/]+\/[a-z_]+(\/refresh)?$/.test(url.pathname), (route) => {
        const url = new URL(route.request().url());
        asked.push({ url, method: route.request().method() });
        const { status, json } = answer(url, route.request().method());
        return route.fulfill({ status: status ?? 200, json });
    });
    return asked;
}

function dropServerError(problems: { list: string[] }, path: string): void {
    const index = problems.list.findIndex((problem) => problem.startsWith('HTTP 502') && problem.endsWith(path));
    expect(index, 'the module error came as 502 like from the real endpoint').toBeGreaterThanOrEqual(0);
    problems.list.splice(index, 1);
}

test.describe('Reporty pro správce (milník 20)', () => {
    test('RP-01 bez modulu reportů je prázdný stav s odkazem na Moduly a položka menu chybí; běžný uživatel dostane 403', async ({ asAdmin, asAlice }) => {
        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('#reports-empty')).toBeVisible();
        await expect(asAdmin.locator('#reports-empty a')).toHaveAttribute('href', /\/modules$/);
        await expect(asAdmin.locator('#nav-modules')).toBeVisible();
        await expect(asAdmin.locator('#nav-reports')).toBeHidden();
        await expect(asAdmin.locator('#reports-tabs')).toBeHidden();

        expect((await asAlice.goto('/reports'))?.status()).toBe(403);
        await asAlice.goto('/dashboard');
        await expect(asAlice.locator('#nav-reports')).toHaveCount(0);
    });

    test('RP-02 R1 s dlaždicemi, názvy od jádra a odkazy; výběr modulu; report a parametry jsou v adrese', async ({ asAdmin }) => {
        const lists = await offerReports(asAdmin, [MODULE, OTHER]);
        const asked = await answerReports(asAdmin, (url) => (url.pathname.endsWith('/overdue_invoices') ? view('overdue_invoices', 'ready', overdue) : view('documents_created', 'ready', created)));

        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('#nav-reports')).toBeVisible();
        await expect(asAdmin.locator('#nav-reports')).toHaveClass(/active/);
        await expect(asAdmin.locator('#report-header')).toHaveText('Faktura E2E · splatnost: Datum splatnosti · částka: K úhradě');
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');
        await expect(asAdmin.locator('[data-tile="overdue"] .sum')).toHaveText([/2\s000,00\s€/, 'bez částky: 1']);
        await expect(asAdmin.locator('[data-tile="due_soon"] .label')).toHaveText('Splatné do 7 dní');
        await expect(asAdmin.locator('#report-updated')).toContainText('Aktualizováno v');

        const first = asAdmin.locator('#report-table tbody tr').first();
        await expect(first.getByRole('link', { name: 'Faktura E2E po splatnosti' })).toHaveAttribute('href', /\/documents\/501$/);
        await expect(first.locator('[data-waiting]')).toHaveText(/úroveň 2 z 2 · čeká u: Alena Reportová, Bořek Reportový · od /);
        await expect(first.locator('.department-chip')).toHaveText('Účtárna E2E');
        await expect(asAdmin.locator('#report-table tbody tr').nth(1)).toContainText('doklad není k dispozici');
        await expect(asAdmin).toHaveURL(/\/reports\?module=reporty-e2e&report=overdue_invoices&group=all$/);

        await asAdmin.locator('#reports-module').selectOption(OTHER.slug);
        await expect.poll(() => lists.at(-1)?.searchParams.get('module')).toBe(OTHER.slug);

        await asAdmin.locator('#reports-tabs [data-report="documents_created"]').click();
        await asAdmin.locator('#report-from').fill('2026-10-01');
        await asAdmin.locator('#report-to').fill('2026-10-31');
        await asAdmin.locator('#report-bucket').selectOption('week');
        await asAdmin.locator('#report-show').click();
        await expect(asAdmin).toHaveURL(/report=documents_created&from=2026-10-01&to=2026-10-31&bucket=week$/);
        await expect(asAdmin.locator('[data-tile="total"] .value')).toHaveText('3');

        await asAdmin.reload();
        await expect(asAdmin.locator('#report-from')).toHaveValue('2026-10-01');
        await expect.poll(() => asked.at(-1)?.url.search).toBe('?from=2026-10-01&to=2026-10-31&bucket=week&page=1');
        expect(asked.at(-1)?.url.pathname).toBe(`/api/admin/reports/${OTHER.slug}/documents_created`);
    });

    test('RP-03 Počítám… se ptá po 3 s; po 60 s Výpočet pořád běží a Zkusit znovu se zeptá znovu', async ({ asAdmin }) => {
        await asAdmin.clock.install();
        await offerReports(asAdmin);
        const answers = [view('overdue_invoices', 'computing', null), view('overdue_invoices', 'ready', overdue)];
        const asked = await answerReports(asAdmin, (url) => (url.pathname.endsWith('/overdue_invoices') ? (answers.shift() ?? view('overdue_invoices', 'ready', overdue)) : view('documents_created', 'computing', null)));

        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('#report-computing')).toHaveText(/Počítám…/);
        await expect(asAdmin.locator('#report-tiles')).toHaveCount(0);
        await asAdmin.clock.fastForward(3000);
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');
        await expect(asAdmin.locator('#report-computing')).toBeHidden();
        expect(asked).toHaveLength(2);

        await asAdmin.locator('#reports-tabs [data-report="documents_created"]').click();
        await expect(asAdmin.locator('#report-computing')).toHaveText(/Počítám…/);
        const before = asked.length;
        await asAdmin.clock.fastForward(3000);
        await expect.poll(() => asked.length).toBe(before + 1);
        await expect(asAdmin.locator('#report-try-again')).toBeHidden();
        await asAdmin.clock.fastForward(60_000);
        await expect(asAdmin.locator('#report-computing')).toContainText('Výpočet pořád běží.');
        const stopped = asked.length;
        await asAdmin.locator('#report-try-again').click();
        await expect.poll(() => asked.length).toBe(stopped + 1);
        expect(asked.every((question) => question.method === 'GET')).toBe(true);
    });

    test('RP-04 chyby: nenastavený report vede do nastavení modulu, selhání nabídne Obnovit, neodpovídající modul vede na Služby při startu', async ({ asAdmin, problems }) => {
        const lists = await offerReports(asAdmin);
        const answers: Answer[] = [
            view('overdue_invoices', 'error', null, { code: 'not_configured', message: 'Report není nastavený — v nastavení modulu zvolte typ faktury a pole splatnosti.', unreachable: false }),
            view('overdue_invoices', 'error', null, { code: 'failed', message: 'Výpočet reportu selhal; zkuste Obnovit.', unreachable: false }),
            view('overdue_invoices', 'ready', overdue),
            { status: 502, json: { error: { code: 'module_unreachable', message: 'Modul reportů neodpovídá. Nejčastěji nejsou zapnuté jeho služby: zapněte je v Nastavení → Služby při startu.', unreachable: true } } },
        ];
        const asked = await answerReports(asAdmin, () => answers.shift() ?? view('overdue_invoices', 'computing', null));

        await asAdmin.goto('/reports');
        const stateError = asAdmin.locator('#report-state-error');
        await expect(stateError).toHaveAttribute('data-error', 'not_configured');
        await expect(stateError.getByRole('link', { name: 'Nastavení modulu' })).toHaveAttribute('href', /\/modules\?settings=reporty-e2e$/);
        await expect(asAdmin.locator('#report-error-refresh')).toBeHidden();

        await asAdmin.reload();
        await expect(stateError).toHaveAttribute('data-error', 'failed');
        await expect(stateError.getByRole('link', { name: 'Nastavení modulu' })).toBeHidden();
        await asAdmin.locator('#report-error-refresh').click();
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');
        await expect(stateError).toHaveCount(0);
        expect(asked.at(-1)?.method).toBe('POST');
        expect(asked.at(-1)?.url.pathname).toBe('/api/admin/reports/reporty-e2e/overdue_invoices/refresh');

        await asAdmin.reload();
        await expect(asAdmin.locator('#report-error')).toContainText('Modul reportů neodpovídá.');
        await expect(asAdmin.locator('#report-error').getByRole('link', { name: 'Služby při startu' })).toHaveAttribute('href', /\/settings#setting-services$/);
        dropServerError(problems, '/api/admin/reports/reporty-e2e/overdue_invoices?group=all&page=1');
        expect(lists).toHaveLength(3);
    });

    test('RP-05 nedostupný modul už v seznamu reportů ukáže odkaz na Služby při startu', async ({ asAdmin }) => {
        await offerReports(asAdmin, [MODULE], [], { code: 'module_unreachable', message: 'Modul reportů neodpovídá. Nejčastěji nejsou zapnuté jeho služby: zapněte je v Nastavení → Služby při startu.', unreachable: true });
        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('#reports-list-error')).toContainText('Modul reportů neodpovídá.');
        await expect(asAdmin.locator('#reports-list-error').getByRole('link', { name: 'Služby při startu' })).toHaveAttribute('href', /#setting-services$/);
        await expect(asAdmin.locator('#reports-tabs')).toBeHidden();
        await expect(asAdmin.locator('#reports-empty')).toBeHidden();
    });

    test('RP-06 Stáhnout CSV pošle čas výpočtu a stáhne soubor; změněný výsledek stránka sama načte a CSV jde stáhnout znovu', async ({ asAdmin }) => {
        await offerReports(asAdmin);
        const results = [view('overdue_invoices', 'ready', overdue), view('overdue_invoices', 'ready', overdue, null, '2026-11-09T10:20:00Z')];
        const asked = await answerReports(asAdmin, () => (results.length > 1 ? results.shift() : results[0]) as Answer);
        const csv: URL[] = [];
        const file = { status: 200, body: '﻿"ID dokladu";"Doklad"\r\n"501";"Faktura E2E po splatnosti"\r\n', headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="overdue_invoices-2026-11-09.csv"' } };
        const answers = [
            file,
            { status: 409, json: { error: { code: 'changed', message: 'Výsledek se mezitím přepočítal; obnovte stránku a stáhněte CSV znovu.', unreachable: false } } },
            file,
            { status: 409, json: { error: { code: 'failed', message: 'Výpočet reportu selhal; zkuste Obnovit.', unreachable: false } } },
        ];
        await asAdmin.route((url) => url.pathname.endsWith('/csv'), (route) => {
            csv.push(new URL(route.request().url()));
            return route.fulfill(answers.shift() ?? { status: 500, json: {} });
        });

        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('#report-csv')).toBeEnabled();
        const [download] = await Promise.all([asAdmin.waitForEvent('download'), asAdmin.locator('#report-csv').click()]);
        expect(download.suggestedFilename()).toBe('overdue_invoices-2026-11-09.csv');
        expect(csv[0].pathname).toBe('/api/admin/reports/reporty-e2e/overdue_invoices/csv');
        expect(csv[0].searchParams.get('computed_at')).toBe('2026-11-09T10:00:00Z');
        expect(csv[0].searchParams.get('group')).toBe('all');
        await expect(asAdmin.locator('#report-csv-error')).toBeHidden();

        const before = await asAdmin.locator('#report-updated').textContent();
        await asAdmin.locator('#report-csv').click();
        await expect(asAdmin.locator('#report-csv-notice')).toHaveText('CSV se nestáhlo, protože se report mezitím přepočítal. Nový výsledek je zobrazený; stáhněte CSV znovu.');
        await expect(asAdmin.locator('#report-csv-notice')).toHaveClass(/success/);
        await expect(asAdmin.locator('#report-updated')).not.toHaveText(before ?? '');
        await expect(asAdmin.locator('#report-csv-error')).toBeHidden();
        await expect(asAdmin.locator('#report-csv')).toBeEnabled();
        expect(asked.map((question) => question.method)).toEqual(['GET', 'GET']);

        const [again] = await Promise.all([asAdmin.waitForEvent('download'), asAdmin.locator('#report-csv').click()]);
        expect(again.suggestedFilename()).toBe('overdue_invoices-2026-11-09.csv');
        expect(csv[2].searchParams.get('computed_at')).toBe('2026-11-09T10:20:00Z');
        await expect(asAdmin.locator('#report-csv-notice')).toBeHidden();

        await asAdmin.locator('#report-csv').click();
        await expect(asAdmin.locator('#report-csv-error')).toHaveText('Výpočet reportu selhal; zkuste Obnovit.');
        await expect(asAdmin.locator('#report-csv-notice')).toBeHidden();
        expect(csv).toHaveLength(4);
        expect(asked).toHaveLength(2);
    });

    test('RP-08 CSV během přepočtu: stránka ukáže Počítám… s předchozím výsledkem, počká na nový a CSV pak stáhne s novým časem výpočtu; Obnovit upozornění skryje', async ({ asAdmin }) => {
        await asAdmin.clock.install();
        await offerReports(asAdmin);
        const fresh = { ...overdue, tiles: { ...overdue.tiles, overdue: { count: 3, sums: [{ currency: 'EUR', value: '2500.0000' }], without_amount: 1 } } };
        let current = view('overdue_invoices', 'ready', overdue);
        const asked = await answerReports(asAdmin, () => current);
        const csv: URL[] = [];
        const answers = [
            { status: 409, json: { error: { code: 'not_ready', message: 'Report se právě přepočítává; počkejte na výsledek a stáhněte CSV znovu.', unreachable: false } } },
            { status: 200, body: '﻿"ID dokladu";"Doklad"\r\n"501";"Faktura E2E po splatnosti"\r\n', headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="overdue_invoices-2026-11-09.csv"' } },
        ];
        await asAdmin.route((url) => url.pathname.endsWith('/csv'), (route) => {
            csv.push(new URL(route.request().url()));
            return route.fulfill(answers.shift() ?? { status: 500, json: {} });
        });
        const notice = asAdmin.locator('#report-csv-notice');

        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');
        current = view('overdue_invoices', 'computing', overdue);
        await asAdmin.locator('#report-csv').click();
        await expect(asAdmin.locator('#report-computing')).toBeVisible();
        await expect(asAdmin.locator('#report-computing')).toHaveText(/Počítám… Zobrazený výsledek je předchozí\./);
        await expect(notice).toHaveText('CSV se nestáhlo, protože se report právě přepočítává. Až se zobrazí nový výsledek, stáhněte CSV znovu.');
        await expect(notice).toHaveClass(/soon/);
        await expect(asAdmin.locator('#report-csv-error')).toBeHidden();
        await expect(asAdmin.locator('#report-csv')).toBeDisabled();
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');

        current = view('overdue_invoices', 'ready', fresh, null, '2026-11-09T10:20:00Z');
        await asAdmin.clock.fastForward(3000);
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('3');
        await expect(asAdmin.locator('#report-computing')).toBeHidden();
        await expect(notice).toHaveText('CSV se nestáhlo, protože se report mezitím přepočítal. Nový výsledek je zobrazený; stáhněte CSV znovu.');
        await expect(notice).toHaveClass(/success/);
        await expect(asAdmin.locator('#report-csv')).toBeEnabled();
        expect(asked.length).toBeGreaterThanOrEqual(3);
        expect(asked.every((question) => question.method === 'GET')).toBe(true);

        const [download] = await Promise.all([asAdmin.waitForEvent('download'), asAdmin.locator('#report-csv').click()]);
        expect(download.suggestedFilename()).toBe('overdue_invoices-2026-11-09.csv');
        expect(csv.map((url) => url.searchParams.get('computed_at'))).toEqual(['2026-11-09T10:00:00Z', '2026-11-09T10:20:00Z']);
        await expect(notice).toBeHidden();

        answers.push({ status: 409, json: { error: { code: 'changed', message: 'Výsledek se mezitím přepočítal; obnovte stránku a stáhněte CSV znovu.', unreachable: false } } });
        current = view('overdue_invoices', 'ready', fresh, null, '2026-11-09T10:40:00Z');
        await asAdmin.locator('#report-csv').click();
        await expect(notice).toHaveAttribute('data-notice', 'refreshed');
        current = view('overdue_invoices', 'computing', fresh, null, '2026-11-09T10:40:00Z');
        await asAdmin.locator('#report-refresh').click();
        await expect(asAdmin.locator('#report-computing')).toBeVisible();
        await expect(notice).toBeHidden();
        expect(asked.at(-1)?.method).toBe('POST');
    });

    test('RP-09 dlouhý přepočet po CSV: Zkusit znovu upozornění ponechá; chyba výpočtu nebo neplatné parametry při novém načtení upozornění skryjí', async ({ asAdmin }) => {
        await asAdmin.clock.install();
        await offerReports(asAdmin);
        const fresh = { ...overdue, tiles: { ...overdue.tiles, overdue: { count: 3, sums: [{ currency: 'EUR', value: '2500.0000' }], without_amount: 1 } } };
        let current: Answer = view('overdue_invoices', 'ready', overdue);
        const asked = await answerReports(asAdmin, () => current);
        const csvAnswers: object[] = [];
        await asAdmin.route((url) => url.pathname.endsWith('/csv'), (route) => route.fulfill(csvAnswers.shift() ?? { status: 500, json: {} }));
        const notReady = { status: 409, json: { error: { code: 'not_ready', message: 'Report se právě přepočítává; počkejte na výsledek a stáhněte CSV znovu.', unreachable: false } } };
        const notice = asAdmin.locator('#report-csv-notice');

        await asAdmin.goto('/reports');
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('2');
        current = view('overdue_invoices', 'computing', overdue);
        csvAnswers.push(notReady);
        await asAdmin.locator('#report-csv').click();
        await expect(notice).toHaveAttribute('data-notice', 'waiting');
        const before = asked.length;
        await asAdmin.clock.fastForward(3000);
        await expect.poll(() => asked.length).toBeGreaterThan(before);
        await asAdmin.clock.fastForward(60_000);
        await expect(asAdmin.locator('#report-computing')).toContainText('Výpočet pořád běží.');
        await expect(asAdmin.locator('#report-try-again')).toBeVisible();
        await expect(notice).toHaveAttribute('data-notice', 'waiting');

        await asAdmin.locator('#report-try-again').click();
        await expect(asAdmin.locator('#report-try-again')).toBeHidden();
        await expect(notice).toHaveAttribute('data-notice', 'waiting');
        current = view('overdue_invoices', 'ready', fresh, null, '2026-11-09T10:20:00Z');
        await asAdmin.clock.fastForward(3000);
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('3');
        await expect(notice).toHaveText('CSV se nestáhlo, protože se report mezitím přepočítal. Nový výsledek je zobrazený; stáhněte CSV znovu.');

        current = view('overdue_invoices', 'error', null, { code: 'failed', message: 'Výpočet reportu selhal; zkuste Obnovit.', unreachable: false });
        csvAnswers.push(notReady);
        await asAdmin.locator('#report-csv').click();
        await expect(asAdmin.locator('#report-state-error')).toHaveAttribute('data-error', 'failed');
        await expect(notice).toBeHidden();

        current = view('overdue_invoices', 'ready', fresh, null, '2026-11-09T10:20:00Z');
        await asAdmin.locator('#report-error-refresh').click();
        await expect(asAdmin.locator('[data-tile="overdue"] .value')).toHaveText('3');
        current = { status: 422, json: { message: 'Neplatná skupina.', errors: { group: ['Neplatná skupina.'] } } };
        csvAnswers.push({ status: 409, json: { error: { code: 'changed', message: 'Výsledek se mezitím přepočítal; obnovte stránku a stáhněte CSV znovu.', unreachable: false } } });
        await asAdmin.locator('#report-csv').click();
        await expect(asAdmin.locator('.field-error')).toHaveText('Neplatná skupina.');
        await expect(notice).toBeHidden();
        await expect(asAdmin.locator('#report-csv-error')).toBeHidden();
        expect(csvAnswers).toHaveLength(0);
    });

    test('RP-07 tabulka nad 10 000 řádků nabídne jen 100 stran a předem upozorní na oříznutí', async ({ asAdmin }) => {
        await offerReports(asAdmin);
        const asked = await answerReports(asAdmin, () => view('documents_created', 'ready', { ...created, tiles: { total: 10050 }, total_rows: 10050 }));

        await asAdmin.goto('/reports?module=reporty-e2e&report=documents_created&page=100');
        await expect(asAdmin.locator('.pager span')).toHaveText(/^Strana 100 z 100 \(10\s050 řádků\)$/);
        await expect(asAdmin.locator('.pager').getByRole('button', { name: 'Další' })).toBeDisabled();
        await expect(asAdmin.locator('#report-csv-truncated')).toHaveText(/^Report má 10\s050 řádků; tabulka i CSV obsahují jen prvních 10\s000\.$/);
        expect(asked.at(-1)?.url.searchParams.get('page')).toBe('100');
    });
});
