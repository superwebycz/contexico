import { test, expect, type Page } from '@playwright/test';
import { spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import {
    ROOT, SCENARIO_MODULES, SCENARIO_PASSWORD, activateModule, code, confirmDialog, createDepartment, createType, decide, ensureUser, fillDocument, freePort, guardScenarioModules, login, moduleId,
    moduleRow, pageAs, putModule, refreshModules, restoreLocales, RUN, scenarioEmail, setWorkflow, submitForApproval, uid, useLocale, waitForPort, type ScenarioUser,
} from './support';

// Milník 20 (SC-134 až SC-137): Reporty pro správce z modulu modules/reports. Scénář spouští vlastní kopii modulu (id
// s kódem běhu, volný port, úložiště ve složce kopie v SCENARIO_MODULES_PATH, kterou po úspěchu smaže úklid scénářů)
// a nastaví ji na vlastní typ faktury běhu; R2 a R3 filtruje oddělením běhu. Modul uživatele ani jeho nastavení
// nemění. Oddělovače CSV se řídí výchozím jazykem instance (milník 21), SC-136 si ho proto přečte z Nastavení; anglickou
// dlaždici a anglická záhlaví CSV ověří běhový správce přepnutý přes useLocale, kterému restoreLocales() v afterAll jazyk
// vrátí. Kopie modulu má vlastní name i name_en, aby se ani v angličtině nepletla s modulem uživatele.

const MODULE = path.join(ROOT, 'modules/reports');

// Local dates in the zone of the module setting (the scenario sets Europe/Prague explicitly).
const ZONE = 'Europe/Prague';
const MIDNIGHT_MARGIN = 20 * 60_000;
function localDate(): string {
    return new Intl.DateTimeFormat('en-CA', { timeZone: ZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}
let today = localDate();
async function startAfterMidnightWhenClose(): Promise<void> {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: ZONE, hourCycle: 'h23', hour: '2-digit', minute: '2-digit', second: '2-digit' })
        .formatToParts(new Date()).map((part) => [part.type, part.value]));
    const left = ((24 - Number(parts.hour)) * 3600 - Number(parts.minute) * 60 - Number(parts.second)) * 1000;
    if (left >= MIDNIGHT_MARGIN) return;
    test.info().annotations.push({ type: 'půlnoc', description: `Do půlnoci v ${ZONE} zbývalo ${Math.ceil(left / 1000)} s; scénář počkal na nový den, aby se „dnes“ během běhu nezměnilo.` });
    await new Promise((resolve) => setTimeout(resolve, left + 5_000));
    today = localDate();
}
function day(offset: number): string {
    const date = new Date(`${today}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + offset);
    return date.toISOString().slice(0, 10);
}

// What the screenshots of milestone 20 (scripts/theme-screenshots.mjs, M20_SCREENS=1) need from this run: the module
// copy of the run (activated again by the screenshots, deactivated at their end), its settings and the run's names.
const STARTED = new Date(Date.now() - 60_000).toISOString();
const screens: Record<string, unknown> = { run: RUN, started: STARTED };
function saveScreens(part: Record<string, unknown>): void {
    Object.assign(screens, part);
    fs.writeFileSync(path.join(ROOT, 'storage/e2e/m20-screens.json'), JSON.stringify(screens, null, 2));
}

async function api(page: Page, method: string, url: string): Promise<{ status: number; data: unknown }> {
    return await page.evaluate(async ([m, u]) => {
        const answer = await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ status: number; data: unknown }> } }).dms.request(m, u);
        return { status: answer.status, data: answer.data };
    }, [method, url]);
}

test.describe.serial('Reporty pro správce', () => {
    let admin: Page;
    let approverPage: Page;
    let englishPage: Page | undefined;
    let baseURL = '';
    let data = '';
    let port = 0;
    const processes: ChildProcess[] = [];
    const id = moduleId('reporty31');
    const moduleName = `Reporty ${id}`;
    const moduleNameEn = `Reports ${id}`;
    const department = uid('Účtárna reportů');
    const invoiceType = uid('Faktura reportů');
    const invoiceCode = code('faktura_reporty');
    const approver: ScenarioUser = { name: uid('Schvalovatel reportů'), email: scenarioEmail('schvalovatel') };
    const regular: ScenarioUser = { name: uid('Uživatel bez reportů'), email: scenarioEmail('uzivatel') };
    const englishAdmin: ScenarioUser = { name: uid('Správce reportů v angličtině'), email: scenarioEmail('admin') };
    const names = {
        overdue: `=${uid('Faktura po splatnosti')}`, today: uid('Faktura splatná dnes'), waiting: uid('Faktura ve schvalování'), rejected: uid('Faktura zamítnutá'),
        approved: uid('Faktura schválená'), undated: uid('Faktura bez splatnosti'), soon: uid('Faktura splatná za 3 dny'), later: uid('Faktura další po splatnosti'),
    };
    const ids: Record<string, number> = {};

    async function invoice(name: string, due: string | null, amount: { value: string; currency: string } | null): Promise<number> {
        await fillDocument(admin, invoiceType, department, name, { invoice_number: `FR-${name.split(' ').pop()}`, ...(due === null ? {} : { due_date: due }) });
        if (amount !== null) {
            await admin.locator('#meta-amount_due').fill(amount.value);
            await admin.locator('#meta-amount_due + select').selectOption(amount.currency);
        }
        await admin.getByRole('button', { name: 'Uložit' }).click();
        await admin.waitForURL(/\/documents\/\d+$/);
        return Number(admin.url().split('/').pop());
    }

    async function openSettings(): Promise<void> {
        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Nastavení' }).click();
        await expect(admin.locator('#module-settings')).toBeVisible();
    }

    // Načíst asks the module; its copy of the catalogue comes from the worker a moment after the first question.
    async function choose(field: string, value: string): Promise<void> {
        await expect.poll(async () => {
            await Promise.all([admin.waitForResponse((r) => r.url().includes('/settings/options')), admin.locator(`#setting-load-${field}`).click()]);
            return await admin.locator(`#setting-${field} option[value="${value}"]`).count();
        }, { timeout: 60_000, intervals: [2000] }).toBe(1);
        await admin.locator(`#setting-${field}`).selectOption(value);
    }

    async function saveSettings(): Promise<void> {
        await admin.locator('#module-settings-save').click();
        await expect(admin.locator('#modules-message')).toHaveText('Nastavení je uložené.');
    }

    async function openReport(report: string): Promise<void> {
        await admin.goto(`/reports?module=${encodeURIComponent(id)}&report=${report}`);
        await expect(admin.locator(`#reports-tabs button[data-report="${report}"]`)).toHaveAttribute('aria-pressed', 'true');
    }

    function tile(key: string) {
        return admin.locator(`#report-tiles [data-tile="${key}"]`);
    }

    function reportRow(documentId: number) {
        return admin.locator(`#report-table tbody tr[data-row="${documentId}"]`);
    }

    async function stopModule(): Promise<void> {
        await Promise.all(processes.splice(0).map((child) => new Promise((resolve) => {
            if (child.exitCode !== null || child.signalCode !== null) { resolve(null); return; }
            child.once('exit', resolve);
            child.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        })));
    }

    test.beforeAll(async ({ browser }, info) => {
        test.setTimeout(420_000 + MIDNIGHT_MARGIN);
        if (!fs.existsSync(path.join(MODULE, 'vendor/autoload.php'))) {
            throw new Error('Run composer install in modules/reports first.');
        }
        await startAfterMidnightWhenClose();
        baseURL = String(info.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ', acceptDownloads: true })).newPage();
        await login(admin);
        await guardScenarioModules(admin);
        ensureUser(approver);
        ensureUser(regular);
        ensureUser(englishAdmin, 'admin');
        await createDepartment(admin, department);
        await createType(admin, invoiceType, invoiceCode, [
            { name: 'Číslo faktury', key: 'invoice_number', type: 'Text' },
            { name: 'Datum splatnosti', key: 'due_date', type: 'Datum' },
            { name: 'K úhradě', key: 'amount_due', type: 'Částka s měnou' },
        ]);
        await setWorkflow(admin, department, [{ name: 'Schválení faktur', approvers: [approver.name] }]);

        port = await freePort();
        data = path.join(SCENARIO_MODULES, id, 'data');
        const manifest = JSON.parse(fs.readFileSync(path.join(MODULE, 'manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...manifest, id, name: moduleName, name_en: moduleNameEn, webhook_url: `http://127.0.0.1:${port}/hook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        const env = { PATH: String(process.env.PATH), CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret, REPORTS_DATA_DIR: data };
        for (const args of [['serve', '--port', String(port)], ['worker', '--sleep', '1']]) {
            processes.push(spawn('php', ['bin/reports', ...args], { cwd: MODULE, env, stdio: 'ignore' }));
        }
        await waitForPort(port);

        await openSettings();
        await choose('invoice_type', invoiceCode);
        await choose('due_date_field', 'due_date');
        await choose('amount_field', 'amount_due');
        await admin.locator('#setting-timezone').fill(ZONE);
        await admin.locator('#setting-days_ahead').fill('7');
        await saveSettings();

        ids.overdue = await invoice(names.overdue, day(-1), { value: '1210.50', currency: 'CZK' });
        ids.today = await invoice(names.today, day(0), { value: '100', currency: 'CZK' });
        ids.waiting = await invoice(names.waiting, day(-10), { value: '2000', currency: 'EUR' });
        ids.rejected = await invoice(names.rejected, day(-20), { value: '750', currency: 'EUR' });
        ids.approved = await invoice(names.approved, day(-5), { value: '300', currency: 'CZK' });
        ids.undated = await invoice(names.undated, null, { value: '5', currency: 'CZK' });
        ids.soon = await invoice(names.soon, day(3), null);
        for (const key of ['waiting', 'rejected', 'approved']) await submitForApproval(admin, ids[key]);
        approverPage = await pageAs(browser, baseURL, approver);
        await decide(approverPage, ids.rejected, 'Zamítnout', 'Chybí objednávka.');
        await expect(approverPage.locator('.details dd').filter({ hasText: 'Zamítnuto' })).toBeVisible();
        await decide(approverPage, ids.approved, 'Schválit');
        await expect(approverPage.locator('.details dd').filter({ hasText: 'Schváleno' })).toBeVisible();
        saveScreens({ module: id, moduleName, invoiceType, invoiceCode, department, from: `${today.slice(0, 8)}01`, to: today, approver: approver.name, ids });
    });

    test.afterAll(async () => {
        const restored = await restoreLocales().then(() => null, (error: unknown) => error);
        await stopModule();
        if (admin) {
            try {
                // A copy left active after a failure would point the Reporty page to a stopped module.
                await admin.goto('/modules');
                const row = moduleRow(admin, id);
                await row.waitFor({ timeout: 10_000 }).catch(() => {});
                if ((await row.count()) > 0 && (await row.locator('[data-module-status]').getAttribute('data-module-status')) === 'active') {
                    await row.getByRole('button', { name: 'Deaktivovat' }).click();
                    await confirmDialog(admin);
                }
            } finally {
                await admin.context().close();
            }
        }
        if (approverPage) await approverPage.context().close();
        if (englishPage) await englishPage.context().close();
        if (restored !== null) throw restored;
    });

    test('SC-134 R1: dlaždice, skupiny, „čeká u“ a odkazy; schválená ani dnešní v tabulce nejsou; Obnovit přidá další fakturu', async () => {
        test.setTimeout(240_000);
        await admin.goto('/dashboard');
        await expect(admin.locator('#nav-reports')).toBeVisible();
        await openReport('overdue_invoices');
        await expect(tile('overdue').locator('.value')).toHaveText('2', { timeout: 60_000 });
        await expect(admin.locator('#report-header')).toHaveText(`${invoiceType} · splatnost: Datum splatnosti · částka: K úhradě`);
        await expect(tile('rejected').locator('.label')).toHaveText('Zamítnuto (mimo hlavní součet)');
        await expect(tile('rejected').locator('.value')).toHaveText('1');
        await expect(tile('rejected').locator('.sum')).toContainText('750');
        await expect(tile('due_soon').locator('.label')).toHaveText('Splatné do 7 dní');
        await expect(tile('due_soon').locator('.value')).toHaveText('2');
        await expect(tile('without_date').locator('.value')).toHaveText('1');
        await expect(tile('not_submitted').locator('.value')).toHaveText('1');
        await expect(tile('in_approval').locator('.value')).toHaveText('1');

        await expect(admin.locator('#report-table tbody tr')).toHaveCount(3);
        await expect(reportRow(ids.overdue).getByRole('link', { name: names.overdue })).toHaveAttribute('href', new RegExp(`/documents/${ids.overdue}$`));
        await expect(reportRow(ids.waiting).locator('[data-waiting]')).toContainText(`čeká u: ${approver.name}`);
        await expect(reportRow(ids.rejected).locator('[data-waiting]')).toContainText(`zamítl: ${approver.name}`);
        await expect(reportRow(ids.approved)).toHaveCount(0);
        await expect(reportRow(ids.today)).toHaveCount(0);
        await admin.locator('#report-group').selectOption('rejected');
        await expect(admin.locator('#report-table tbody tr')).toHaveCount(1);
        await expect(reportRow(ids.rejected)).toBeVisible();
        await admin.locator('#report-group').selectOption('all');
        await expect(admin.locator('#report-table tbody tr')).toHaveCount(3);

        const updated = await admin.locator('#report-updated').innerText();
        ids.later = await invoice(names.later, day(-2), { value: '42', currency: 'CZK' });
        await openReport('overdue_invoices');
        await expect(tile('overdue').locator('.value')).toHaveText('2', { timeout: 60_000 });
        await admin.locator('#report-refresh').click();
        await expect(tile('overdue').locator('.value')).toHaveText('3', { timeout: 60_000 });
        await expect(admin.locator('#report-updated')).not.toHaveText(updated);
        await expect(reportRow(ids.later)).toBeVisible();
        saveScreens({ ids });
    });

    test('SC-135 R2 a R3 s oddělením běhu; vypnutí přepínače R3 report skryje, zapnutí vrátí', async () => {
        test.setTimeout(240_000);
        await openReport('documents_created');
        await admin.locator('#report-from').fill(`${today.slice(0, 8)}01`);
        await admin.locator('#report-to').fill(today);
        await admin.locator('#report-department').selectOption({ label: department });
        await admin.locator('#report-show').click();
        await expect(tile('total').locator('.value')).toHaveText('8', { timeout: 60_000 });
        await expect(admin.locator('#report-table tbody tr')).toHaveCount(1);
        await expect(admin.locator('#report-table tbody tr').first()).toContainText(invoiceType);

        await openReport('approvals_by_person');
        await admin.locator('#report-department').selectOption({ label: department });
        await admin.locator('#report-show').click();
        const person = admin.locator('#report-table tbody tr').filter({ hasText: approver.name });
        await expect(person).toHaveCount(1, { timeout: 60_000 });
        await expect(person.locator('td.num')).toHaveText(['1', '1', '2', /\d/, /\d/]);
        await expect(tile('decisions').locator('.value')).toHaveText('2');
        await expect(admin.locator('#report-note')).toBeVisible();

        await openSettings();
        await admin.locator('#setting-approvals_report').uncheck();
        await saveSettings();
        await admin.goto(`/reports?module=${encodeURIComponent(id)}&report=approvals_by_person`);
        await expect(admin.locator('#reports-tabs button[data-report="overdue_invoices"]')).toBeVisible();
        await expect(admin.locator('#reports-tabs button[data-report="approvals_by_person"]')).toHaveCount(0);

        await openSettings();
        await admin.locator('#setting-approvals_report').check();
        await saveSettings();
        await openReport('approvals_by_person');
        await expect(admin.locator('#report-table tbody tr').filter({ hasText: approver.name })).toHaveCount(1, { timeout: 60_000 });
    });

    test('SC-136 CSV R1: BOM, oddělovače podle výchozího jazyka instance a řádky běhu; název začínající „=“ zůstane textem; audit report.exported; správce v angličtině má anglickou dlaždici i záhlaví CSV', async ({ browser }) => {
        test.setTimeout(300_000);
        const settings = (await api(admin, 'GET', '/admin/settings')).data as { data: { default_locale: string | null }; meta: { install_locale: string } };
        const instanceLocale = settings.data.default_locale ?? settings.meta.install_locale;
        const format = ({ cs: { separator: ';', amount: '1210,50' }, en: { separator: ',', amount: '1210.50' } } as Record<string, { separator: string; amount: string } | undefined>)[instanceLocale];
        if (format === undefined) throw new Error(`No CSV separators known for the default language of the instance "${instanceLocale}".`);
        await openReport('overdue_invoices');
        await expect(tile('overdue').locator('.value')).toHaveText('3', { timeout: 60_000 });
        await expect(admin.locator('#report-csv')).toBeEnabled();
        const [download] = await Promise.all([admin.waitForEvent('download'), admin.locator('#report-csv').click()]);
        const csv = fs.readFileSync((await download.path())!, 'utf8');
        expect(csv.startsWith('﻿')).toBe(true);
        expect(csv.split('\r\n')[0]).toContain(`"${format.separator}"`);
        expect(csv).toContain(`"'${names.overdue}"`);
        expect(csv).toContain(`"${format.amount}"`);
        for (const key of ['waiting', 'rejected', 'later']) expect(csv).toContain(names[key as keyof typeof names]);
        expect(csv).not.toContain(names.approved);
        await expect(admin.locator('#report-csv-error')).toBeHidden();

        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('report.');
        await admin.getByRole('button', { name: 'Filtrovat' }).click();
        const exported = admin.locator('#audit-table tbody tr[data-event="report.exported"]').filter({ hasText: id });
        await expect(exported.first()).toBeVisible({ timeout: 20_000 });
        await expect(exported.first()).toContainText('export CSV reportu');

        englishPage = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ', acceptDownloads: true })).newPage();
        const english = englishPage;
        await login(english, englishAdmin.email, SCENARIO_PASSWORD);
        const restoreEnglish = await useLocale(english, 'en');
        await english.goto(`/reports?module=${encodeURIComponent(id)}&report=overdue_invoices`);
        await expect(english.locator('#reports-tabs button[data-report="overdue_invoices"]')).toHaveAttribute('aria-pressed', 'true');
        await expect(english.locator(`#reports-module option[value="${id}"]`)).toHaveText(moduleNameEn);
        const overdue = english.locator('#report-tiles [data-tile="overdue"]');
        await expect(overdue.locator('.value')).toHaveText('3', { timeout: 60_000 });
        await expect(overdue.locator('.label')).toHaveText('Overdue, not approved');
        await expect(english.locator('#report-csv')).toBeEnabled();
        const [englishDownload] = await Promise.all([english.waitForEvent('download'), english.locator('#report-csv').click()]);
        const englishCsv = fs.readFileSync((await englishDownload.path())!, 'utf8');
        expect(englishCsv.startsWith('﻿')).toBe(true);
        const header = ['Document ID', 'Document', 'Department', 'Status', 'Waiting for / rejected by', 'Due date', 'Days overdue', 'Amount', 'Currency'];
        expect(englishCsv.slice(1).split('\r\n')[0], 'Anglická záhlaví s oddělovačem výchozího jazyka instance').toBe(header.map((cell) => `"${cell}"`).join(format.separator));
        expect(englishCsv, 'Desetinný oddělovač podle výchozího jazyka instance, ne podle jazyka správce').toContain(`"${format.amount}"`);
        expect(englishCsv).toContain('"In approval"');
        await expect(english.locator('#report-csv-error')).toBeHidden();

        await restoreEnglish();
        await expect(overdue.locator('.label')).toHaveText('Po splatnosti, neschválené', { timeout: 60_000 });
    });

    test('SC-137 běžný uživatel Reporty nevidí (403); deaktivovaná kopie modulu zmizí z výběru modulů', async ({ browser }) => {
        test.setTimeout(180_000);
        const user = await pageAs(browser, baseURL, regular);
        try {
            await user.goto('/dashboard');
            await expect(user.locator('#nav-reports')).toBeHidden();
            expect((await user.goto('/reports'))?.status()).toBe(403);
            await user.goto('/dashboard');
            expect((await api(user, 'GET', '/admin/reports')).status).toBe(403);
            const me = (await api(user, 'GET', '/me')).data as { meta?: { reports_available?: boolean } };
            expect(me.meta?.reports_available ?? false).toBe(false);
        } finally {
            await user.context().close();
        }

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Neaktivní');
        await stopModule();
        await admin.goto(`/reports?module=${encodeURIComponent(id)}`);
        await expect(admin.getByText('Načítám…')).toBeHidden();
        const list = (await api(admin, 'GET', '/admin/reports')).data as { data: { modules: { slug: string }[] } };
        expect(list.data.modules.map((item) => item.slug)).not.toContain(id);
        await expect(admin.locator(`#reports-module option[value="${id}"]`)).toHaveCount(0);
        if (list.data.modules.length === 0) await expect(admin.locator('#reports-empty')).toBeVisible();
    });
});
