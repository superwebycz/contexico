import { expect, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { execFile, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import net, { type AddressInfo } from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { startTestMailServer, type MailServerOptions, type OAuthConsent, type TestMailServer, type TestOAuthProvider } from '../e2e/support/mail-server';

export const EMAIL = process.env.SCENARIO_EMAIL ?? '';
if (EMAIL === '') {
    throw new Error('SCENARIO_EMAIL (.env.scenarios) must be the e-mail of the admin account the scenarios log in with.');
}
export const PASSWORD = process.env.SCENARIO_PASSWORD;
export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
export const FIXTURES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../Fixtures/files');

export const RUN = new Date().toISOString().slice(5, 19).replace(/\D/g, '');
let counter = 0;

/**
 * Every name a scenario creates contains RUN; scripts/scenario-cleanup.php removes only records carrying
 * a run token listed here, so data entered by people is never touched.
 */
export const RUN_TOKENS = path.join(ROOT, 'storage/e2e/scenario-runs.txt');
fs.mkdirSync(path.dirname(RUN_TOKENS), { recursive: true });
fs.appendFileSync(RUN_TOKENS, RUN + '\n');

/**
 * Two digits of the calling scenario file (e.g. 07 for 07-workflow-approval.spec.ts) follow RUN in every
 * name, so the data of a failed file can be kept while the data of passed files is removed.
 */
function fileCode(): string {
    return new Error().stack?.match(/tests\/scenarios\/(\d{2})-[^/:]+\.spec\.ts/)?.[1] ?? '99';
}

export function uid(prefix: string): string {
    counter += 1;
    return `${prefix} ${RUN}${fileCode()}${counter}`;
}

export function code(prefix: string): string {
    counter += 1;
    return `${prefix}_${RUN}${fileCode()}${counter}`;
}

export function fixture(name: string): string {
    return path.join(FIXTURES, name);
}

export function row(page: Page, text: string): Locator {
    return page.locator('tbody tr').filter({ hasText: text });
}

export async function login(page: Page, email = EMAIL, password = PASSWORD): Promise<void> {
    if (!password) {
        throw new Error('Set SCENARIO_PASSWORD (env var or .env.scenarios file).');
    }
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Přihlásit' }).click();
    await page.waitForURL('**/dashboard');
}

export async function createDepartment(page: Page, name: string): Promise<void> {
    await page.goto('/departments');
    await page.getByRole('button', { name: 'Nové oddělení' }).click();
    await page.locator('#department-name').fill(name);
    await page.getByRole('button', { name: 'Uložit' }).click();
    await expect(row(page, name)).toContainText('Aktivní');
}

export type Field = { name: string; key: string; type: string; required?: boolean; options?: string };

export async function addField(page: Page, field: Field): Promise<void> {
    await page.getByRole('button', { name: 'Přidat pole' }).click();
    const fieldRow = page.locator('.field-row').last();
    await fieldRow.getByLabel('Název pole').fill(field.name);
    await fieldRow.getByLabel('Klíč pole').fill(field.key);
    await fieldRow.getByLabel('Datový typ').selectOption({ label: field.type });
    if (field.required) {
        await fieldRow.getByLabel('Povinné').check();
    }
    if (field.options !== undefined) {
        await fieldRow.getByLabel('Možnosti (jedna na řádek)').fill(field.options);
    }
}

export async function createType(page: Page, name: string, typeCode: string, fields: Field[]): Promise<void> {
    await page.goto('/document-types/create');
    await page.locator('#type-name').fill(name);
    await page.locator('#type-code').fill(typeCode);
    for (const field of fields) {
        await addField(page, field);
    }
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/document-types$/);
    await expect(row(page, name)).toBeVisible();
}

export async function fillDocument(page: Page, typeName: string, department: string, name: string, meta: Record<string, string>): Promise<void> {
    await page.goto('/documents/create');
    await page.locator('#document-type').selectOption({ label: typeName });
    await page.locator('#document-name').fill(name);
    await page.locator('#document-department').selectOption({ label: department });
    await fillMeta(page, meta);
}

export async function fillMeta(page: Page, meta: Record<string, string>): Promise<void> {
    for (const [key, value] of Object.entries(meta)) {
        const input = page.locator(`#meta-${key}`);
        if ((await input.evaluate((element) => element.tagName)) === 'SELECT') {
            await input.selectOption({ label: value });
        } else {
            await input.fill(value);
        }
    }
}

export async function createDocument(page: Page, typeName: string, department: string, name: string, meta: Record<string, string>, files: string[] = []): Promise<number> {
    await fillDocument(page, typeName, department, name, meta);
    if (files.length > 0) {
        await page.locator('#document-files').setInputFiles(files.map(fixture));
    }
    await page.getByRole('button', { name: 'Uložit' }).click();
    await page.waitForURL(/\/documents\/\d+$/);
    await expect(page.getByRole('heading', { name })).toBeVisible();
    return Number(page.url().split('/').pop());
}

export function detail(page: Page, label: string): Locator {
    return page.locator('.details-row', { hasText: label }).locator('dd');
}

export async function documentsTotal(page: Page): Promise<number> {
    await page.goto('/dashboard');
    const value = page.locator('[data-card="documents-total"]');
    await expect(value).toHaveText(/^\d[\d\s ]*$/);
    return Number((await value.innerText()).replace(/\D/g, ''));
}

export const SCENARIO_PASSWORD = 'Scenario-heslo-2026';

export type ScenarioUser = { name: string; email: string };

export const PEOPLE = {
    author: { name: 'Autor Scénář', email: 'scenario.autor@example.test' },
    chief: { name: 'Vedoucí Scénář', email: 'scenario.vedouci@example.test' },
    director: { name: 'Ředitel Scénář', email: 'scenario.reditel@example.test' },
    deputy: { name: 'Zástup Scénář', email: 'scenario.zastup@example.test' },
    stranger: { name: 'Cizí Scénář', email: 'scenario.cizi@example.test' },
} satisfies Record<string, ScenarioUser>;

/**
 * The scenario people work in their own role with the visibility of milestones 3–8 (own documents and those
 * to approve, all types, incoming items), so the scenarios never depend on how the administrator set up the
 * system role Uživatel — which they never change.
 */
const SCENARIO_ROLE = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key('Scénáře – jen vlastní doklady')], ['name' => 'Scénáře – jen vlastní doklady', 'description' => 'Testovací role scénářů (nemazat ručně)', 'all_types' => true, 'sees_all_documents' => false, 'can_process_inbox' => true]);`;

/**
 * The own language a scenario gives its users (milestone 21, part D1): null = no own choice (default), the cookie cs of
 * the global setup keeps them Czech; 'cs' = an own choice of Czech. Another language only through useLocale(), which
 * puts it back.
 */
export type ScenarioLocale = 'cs' | null;

/**
 * The language as a PHP literal for tinker. It is written after firstOrCreate by forceFill: locale is not fillable, so
 * in the attributes of firstOrCreate it would be dropped without a word.
 */
function localeLiteral(locale: ScenarioLocale | undefined): string {
    const value = locale ?? null;
    if (value !== null && value !== 'cs') {
        throw new Error(`A scenario user gets the language cs or none (null), not ${JSON.stringify(locale)}; switch to another language with useLocale().`);
    }
    return JSON.stringify(value);
}

export function ensureUsers(users: ScenarioUser[], options: { locale?: ScenarioLocale } = {}): void {
    const locale = localeLiteral(options.locale);
    const code = users
        .map((user) => `App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(user.email)}], ['name' => ${JSON.stringify(user.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id, 'locale' => ${locale}])->save();`)
        .join(' ');
    execFileSync('php', ['artisan', 'tinker', '--execute', SCENARIO_ROLE + ' ' + code], { cwd: ROOT, stdio: 'pipe' });
}

export function processQueue(): void {
    execFileSync('php', ['artisan', 'queue:work', '--queue=default,extraction', '--stop-when-empty', '--tries=3'], { cwd: ROOT, stdio: 'pipe', timeout: 180_000 });
}

export function hasTesseract(): boolean {
    try {
        return execFileSync('tesseract', ['--list-langs'], { stdio: 'pipe', encoding: 'utf8' }).includes('ces');
    } catch {
        return false;
    }
}

export async function textStatus(page: Page, fileName: string): Promise<Locator> {
    return page.locator('tbody tr').filter({ hasText: fileName }).locator('td.text-status .badge');
}

export async function searchFor(page: Page, q: string, filters: { type?: string; department?: string; status?: string; literal?: boolean } = {}): Promise<void> {
    await page.goto('/documents');
    await expect(page.getByText('Načítám…')).toBeHidden();
    await page.locator('#topsearch-q').fill(q);
    if (filters.type) await page.locator('#filter-type').selectOption({ label: filters.type });
    if (filters.department) await page.locator('#filter-department').selectOption({ label: filters.department });
    if (filters.status) await page.locator('#filter-status').selectOption({ label: filters.status });
    await page.locator('#topsearch-q').press('Enter');
    await expect(page.getByText('Načítám…')).toBeHidden();
    if (filters.literal) {
        await page.locator('#search-literal').check();
        await expect(page.getByText('Načítám…')).toBeHidden();
    }
}

/**
 * The documents of the Dokumenty list (milestone 24: the search lives in the list): in the table one tbody each (its row
 * and, with a searched text, the row Nalezeno v under it), or the cards.
 */
export function results(page: Page): Locator {
    return page.locator('table.documents-table tbody, #documents-cards article.doc-card');
}

export function result(page: Page, name: string): Locator {
    return results(page).filter({ has: page.getByRole('link', { name, exact: true }) });
}

export async function inApprovals(page: Page, name: string): Promise<boolean> {
    await page.goto('/approvals');
    await expect(page.getByRole('heading', { name: 'Ke schválení', level: 2 })).toBeVisible();
    await expect(page.getByText('Načítám…')).toBeHidden();
    const next = page.locator('.pager').getByRole('button', { name: 'Další' });
    for (let current = 1; ; current++) {
        if ((await page.getByRole('link', { name, exact: true }).count()) > 0) return true;
        if (!(await next.isVisible()) || (await next.isDisabled())) return false;
        await next.click();
        await expect(page.locator('.pager span')).toContainText(`Strana ${current + 1} z`);
        await expect(page.getByText('Načítám…')).toBeHidden();
    }
}

export async function pageAs(browser: Browser, baseURL: string, user: ScenarioUser): Promise<Page> {
    const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' });
    const page = await context.newPage();
    await login(page, user.email, SCENARIO_PASSWORD);
    return page;
}

/**
 * Signs in through the ids of the sign-in form (#email, #password, #login-submit), so it works on the sign-in page in any
 * language, also in a context without the cookie cs, where login() and pageAs() do not find the button „Přihlásit“.
 * Waits for the dashboard, or for Změna hesla when the user has a temporary password.
 */
export async function loginById(page: Page, user: Pick<ScenarioUser, 'email'>, password: string = SCENARIO_PASSWORD): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(user.email);
    await page.locator('#password').fill(password);
    await page.locator('#login-submit').click();
    await page.waitForURL(/\/(dashboard|password)$/);
}

type LocaleWindow = {
    dms: {
        api: string;
        headers: () => Record<string, string>;
        request: (method: string, path: string, body?: unknown) => Promise<{ ok: boolean; status: number; data: { data?: { email: string; locale: string | null } } | null }>;
        setLocaleCookie: (code: string) => boolean;
    };
};

/**
 * Restores of useLocale() not done yet, the newest last; restoreLocales() runs them from the newest one.
 */
const pendingLocales: (() => Promise<void>)[] = [];

/**
 * Switches the signed-in user of the page to another language by the switch in the top bar (milestone 21, part D1):
 * reads the own language (data.locale of /api/me), chooses the language in #locale-menu and waits for html[lang]. On a
 * page without the top bar it opens /dashboard first. When the page is already in that language nothing is clicked or
 * saved. Only users of the run switch their language, never the account SCENARIO_EMAIL (the administrator of the run
 * comes from ensureUser({…, email: scenarioEmail('admin')}, 'admin')).
 * Returns restore(): opens /dashboard when the top bar is not shown, signs the user in again by loginById() with
 * `password` when the page has no session any more (e.g. a test failed after signing out) and refuses when the page is
 * signed in as another user, puts the original own language back (PUT /api/me/locale, null too), writes the cookie cs
 * and reloads. Every restore is kept for restoreLocales() before the switch is clicked, so a switch saved on the server
 * is put back even when a later step of useLocale() fails.
 */
export async function useLocale(page: Page, locale: string, password: string = SCENARIO_PASSWORD): Promise<() => Promise<void>> {
    if ((await page.locator('#locale-button').count()) === 0) await page.goto('/dashboard');
    const me = await page.evaluate(() => (window as unknown as LocaleWindow).dms.request('GET', '/me'));
    const account = me.data?.data;
    if (!me.ok || account === undefined) {
        throw new Error(`useLocale() needs a signed-in page; GET /api/me answered ${me.status}.`);
    }
    if (account.email.toLowerCase() === EMAIL.toLowerCase()) {
        throw new Error(`useLocale() switches only users of the run, never the account SCENARIO_EMAIL ${EMAIL}; use ensureUser({…, email: scenarioEmail('admin')}, 'admin').`);
    }
    const original = account.locale;
    const where = new Error().stack?.match(/tests\/scenarios\/(\d{2}-[^/:]+\.spec\.ts)/)?.[1] ?? 'a scenario';
    const html = page.locator('html');
    const notRestored = (reason: string): Error => new Error(`The language of ${account.email} (useLocale in ${where}) was not restored to ${JSON.stringify(original)}: ${reason}`);

    let done = false;
    const restore = async (): Promise<void> => {
        if (done) return;
        done = true;
        const index = pendingLocales.indexOf(restore);
        if (index >= 0) pendingLocales.splice(index, 1);
        if (page.isClosed()) {
            throw notRestored('its page was closed first; call restoreLocales() in afterAll before closing the pages.');
        }
        if ((await page.locator('#locale-button').count()) === 0) await page.goto('/dashboard');
        const signedIn = await page.evaluate(async () => {
            const dms = (window as unknown as LocaleWindow).dms;
            const answer = await fetch(dms.api + '/me', { headers: dms.headers() });
            return answer.ok ? ((await answer.json()) as { data?: { email?: string } }).data?.email ?? null : null;
        });
        if (signedIn === null) {
            try {
                await loginById(page, account, password);
            } catch (error) {
                throw notRestored(`the page had no session and signing in again failed: ${error instanceof Error ? error.message : String(error)}`);
            }
        } else if (signedIn.toLowerCase() !== account.email.toLowerCase()) {
            throw notRestored(`the page is signed in as ${signedIn}, whose language is left as it is.`);
        }
        const result = await page.evaluate(async (code) => {
            const dms = (window as unknown as LocaleWindow).dms;
            const r = await dms.request('PUT', '/me/locale', { locale: code });
            if (r.ok) dms.setLocaleCookie('cs');
            return { ok: r.ok, status: r.status };
        }, original);
        if (!result.ok) {
            throw notRestored(`PUT /api/me/locale answered ${result.status}.`);
        }
        await page.reload();
        await expect(html).toHaveAttribute('lang', original ?? 'cs');
    };
    pendingLocales.push(restore);

    if ((await html.getAttribute('lang')) !== locale) {
        await page.locator('#locale-button').click();
        const saved = page.waitForResponse((response) => response.url().endsWith('/api/me/locale') && response.request().method() === 'PUT');
        await page.locator(`#locale-menu [role="menuitemradio"][data-locale="${locale}"]`).click();
        const response = await saved;
        if (!response.ok()) {
            throw new Error(`Switching ${account.email} to ${locale} failed: PUT /api/me/locale answered ${response.status()}.`);
        }
    }
    await expect(html).toHaveAttribute('lang', locale);
    await page.waitForLoadState('load');
    return restore;
}

/**
 * Runs every restore of useLocale() not done yet, from the newest one, and reports all that failed. Call it first in
 * afterAll of every file that uses useLocale(), while its pages are still open.
 */
export async function restoreLocales(): Promise<void> {
    const failed: string[] = [];
    for (let restore = pendingLocales.pop(); restore !== undefined; restore = pendingLocales.pop()) {
        try {
            await restore();
        } catch (error) {
            failed.push(error instanceof Error ? error.message : String(error));
        }
    }
    if (failed.length > 0) {
        throw new Error(failed.join('\n'));
    }
}

export async function setWorkflow(page: Page, department: string, levels: { name: string; approvers: string[] }[]): Promise<void> {
    await page.goto('/departments');
    await row(page, department).getByRole('button', { name: 'Workflow' }).click();
    const panel = page.locator('#workflow-panel');
    await expect(panel).toBeVisible();
    for (const [index, level] of levels.entries()) {
        await panel.getByRole('button', { name: 'Přidat úroveň' }).click();
        const card = panel.locator('.workflow-level').nth(index);
        await card.locator('input[type="text"]').fill(level.name);
        for (const approver of level.approvers) {
            await card.getByLabel(approver).check();
        }
    }
    await panel.getByRole('button', { name: 'Uložit' }).click();
    await expect(panel.getByText('Workflow bylo uloženo.')).toBeVisible();
}

export function activeStep(page: Page): Locator {
    return page.locator('.approval-step[data-status="active"]');
}

export async function openDocument(page: Page, id: number): Promise<void> {
    await page.goto(`/documents/${id}`);
    await expect(page.locator('#approval-panel')).toBeVisible();
}

export async function submitForApproval(page: Page, id: number): Promise<void> {
    await openDocument(page, id);
    await page.getByRole('button', { name: 'Odeslat ke schválení' }).click();
    await expect(page.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
}

export async function decide(page: Page, id: number, action: 'Schválit' | 'Zamítnout', comment?: string): Promise<void> {
    await openDocument(page, id);
    if (comment !== undefined) {
        await activeStep(page).locator('textarea').fill(comment);
    }
    await activeStep(page).getByRole('button', { name: action }).click();
}

export const SCENARIO_INBOX = process.env.SCENARIO_INBOX_PATH ?? '';

/**
 * Scenarios must never scan the administrator's real folder: before the first scan the configured
 * path of the dev instance has to be the dedicated scenario folder.
 */
export async function guardScenarioInbox(admin: Page): Promise<void> {
    if (SCENARIO_INBOX === '' || !path.isAbsolute(SCENARIO_INBOX)) {
        throw new Error('SCENARIO_INBOX_PATH (.env.scenarios) must be the absolute path of the dedicated scenario folder.');
    }
    const status = await admin.evaluate(async () => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ ok: boolean; data: { data: { path: string; enabled: boolean } } }> } }).dms.request('GET', '/admin/inbox/status')));
    if (!status.ok || !status.data.data.enabled || fs.realpathSync(status.data.data.path) !== fs.realpathSync(SCENARIO_INBOX)) {
        throw new Error(`Refusing to run: the dev instance watches "${status.ok ? status.data.data.path : '?'}", not SCENARIO_INBOX_PATH "${SCENARIO_INBOX}".`);
    }
}

export function dropIntoInbox(name: string, fixtureName: string | null, content?: string): string {
    const target = path.join(SCENARIO_INBOX, name);
    if (fixtureName === null) fs.writeFileSync(target, content ?? '');
    else fs.copyFileSync(fixture(fixtureName), target);
    return target;
}

export function archived(kind: '_zpracovano' | '_odmitnuto', name: string): string[] {
    const now = new Date();
    const directory = path.join(SCENARIO_INBOX, kind, String(now.getUTCFullYear()), String(now.getUTCMonth() + 1).padStart(2, '0'));
    return fs.existsSync(directory) ? fs.readdirSync(directory).filter((file) => file.endsWith('_' + name)) : [];
}

export async function scanInbox(admin: Page, waitFor: string[] = [], options: { drain?: boolean } = {}): Promise<void> {
    const drain = options.drain ?? true;
    await admin.goto('/inbox/import');
    await admin.locator('#inbox-scan').click();
    await expect(admin.locator('.success').filter({ hasText: /Sken byl spuštěn|Sken už běží/ })).toBeVisible();
    if (drain) processQueue();
    for (const name of waitFor) {
        await expect.poll(() => fs.existsSync(path.join(SCENARIO_INBOX, name)), { timeout: drain ? 20_000 : 60_000 }).toBe(false);
    }
    await admin.reload();
}

export async function openInboxItem(page: Page, name: string, status = 'new'): Promise<boolean> {
    await page.goto('/inbox');
    await expect(page.getByRole('heading', { name: 'Příchozí', level: 2 })).toBeVisible();
    await expect(page.getByText('Načítám…')).toBeHidden();
    if ((await page.locator('#inbox-status').inputValue()) !== status) {
        const loaded = page.waitForResponse((r) => r.url().includes('/api/inbox?status=' + encodeURIComponent(status)));
        await page.locator('#inbox-status').selectOption(status);
        await loaded;
    }
    await expect(page.getByText('Načítám…')).toBeHidden();
    const next = page.locator('.pager').getByRole('button', { name: 'Další' });
    for (;;) {
        const link = page.getByRole('link', { name, exact: true });
        if ((await link.count()) > 0) {
            await link.click();
            await page.waitForURL(/\/inbox\/\d+$/);
            await expect(page.locator('#inbox-status-badge')).toBeVisible();
            return true;
        }
        if (!(await next.isVisible()) || (await next.isDisabled())) return false;
        await next.click();
        await expect(page.getByText('Načítám…')).toBeHidden();
    }
}

export async function inboxCard(page: Page): Promise<number> {
    await page.goto('/dashboard');
    const value = page.locator('[data-card="inbox-pending"]');
    await expect(value).toHaveText(/^\d[\d\s ]*$/);
    return Number((await value.innerText()).replace(/\D/g, ''));
}

export type RuleCondition = { source: 'filename' | 'text' | 'sender' | 'subject' | 'mail_account'; operator: 'contains_any' | 'contains_all' | 'regex'; value: string; negate?: boolean };

export async function createRule(admin: Page, rule: { name: string; conditions: RuleCondition[]; type: string; department?: string; user?: string; enabled?: boolean }): Promise<void> {
    await admin.goto('/classification-rules');
    await admin.locator('#rule-new').click();
    await admin.locator('#rule-name').fill(rule.name);
    for (const [i, condition] of rule.conditions.entries()) {
        if (i > 0) await admin.getByRole('button', { name: 'Přidat podmínku' }).click();
        const row = admin.locator('#rule-editor .condition').nth(i);
        await row.locator('select').nth(0).selectOption(condition.source);
        await row.locator('select').nth(1).selectOption(condition.operator);
        await row.locator('textarea').fill(condition.value);
        if (condition.negate) await row.getByRole('checkbox').check();
    }
    if (rule.enabled === false) await admin.locator('#rule-enabled').uncheck();
    await admin.locator('#rule-type').selectOption({ label: rule.type });
    if (rule.department) await admin.locator('#rule-department').selectOption({ label: rule.department });
    if (rule.user) await admin.locator('#rule-user').selectOption({ label: rule.user });
    await admin.getByRole('button', { name: 'Uložit pravidlo' }).click();
    await expect(admin.locator('#rules-table .rule-name').filter({ hasText: rule.name })).toBeVisible();
}

export function ruleRow(admin: Page, name: string): Locator {
    return admin.locator('#rules-table tbody tr').filter({ has: admin.locator('.rule-name', { hasText: name }) });
}

export async function deleteRule(admin: Page, name: string): Promise<void> {
    await admin.goto('/classification-rules');
    const rowLocator = ruleRow(admin, name);
    if ((await rowLocator.count()) === 0) return;
    await rowLocator.getByRole('button', { name: 'Smazat' }).click();
    await confirmDialog(admin);
    await expect(rowLocator).toHaveCount(0);
}

export type FieldRule = {
    key: string;
    labels: string;
    read: 'token' | 'line' | 'line_full';
    occurrence?: 'first' | 'last' | number;
    scopeAfter?: string;
    scopeBefore?: string;
};

export async function setFieldRules(admin: Page, typeName: string, rules: FieldRule[]): Promise<void> {
    await admin.goto('/document-types');
    await row(admin, typeName).getByRole('link', { name: 'Upravit' }).click();
    await expect(admin.locator('#field-rules')).toBeVisible();
    for (const rule of rules) {
        const field = admin.locator(`.field-rules[data-field="${rule.key}"]`);
        await field.getByRole('button', { name: 'Přidat pravidlo' }).click();
        const last = field.locator('.field-rule').last();
        await last.getByRole('textbox', { name: /^Štítky/ }).fill(rule.labels);
        await last.getByRole('combobox', { name: 'Číst' }).selectOption(rule.read);
        if (rule.occurrence !== undefined) {
            const occurrence = last.getByRole('combobox', { name: 'Výskyt' });
            if (typeof rule.occurrence === 'number') {
                await occurrence.selectOption('nth');
                await last.getByRole('spinbutton', { name: /Pořadí výskytu/ }).fill(String(rule.occurrence));
            } else {
                await occurrence.selectOption(rule.occurrence);
            }
        }
        if (rule.scopeAfter !== undefined) await last.getByRole('textbox', { name: /^Hledat až za štítkem/ }).fill(rule.scopeAfter);
        if (rule.scopeBefore !== undefined) await last.getByRole('textbox', { name: /^Hledat jen před štítkem/ }).fill(rule.scopeBefore);
    }
    await admin.locator('#field-rules-save').click();
    await expect(admin.locator('#field-rules .success')).toBeVisible();
}

/**
 * Switches the four-eyes rule in Administrace → Nastavení and returns the previous value, so that a
 * scenario can restore the administrator's own setting in afterAll (it is global, not scenario data).
 */
export async function setFourEyes(admin: Page, on: boolean): Promise<boolean> {
    await admin.goto('/settings');
    const checkbox = admin.locator('#four-eyes');
    await expect(checkbox).toBeVisible();
    const previous = await checkbox.isChecked();
    if (previous !== on) {
        await checkbox.click();
        await expect(admin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
    }
    await expect(checkbox).toBeChecked({ checked: on });
    return previous;
}

/**
 * Saves the appearance theme in Administrace → Nastavení → Vzhled and returns the previous one, so that a scenario
 * can restore the administrator's own choice afterwards (it is global, not scenario data).
 */
export async function setTheme(admin: Page, theme: string): Promise<string> {
    await admin.goto('/settings');
    await expect(admin.locator('#setting-appearance')).toBeVisible();
    const previous = await admin.evaluate(() => document.documentElement.dataset.theme ?? '');
    if (previous !== theme) {
        await admin.locator(`#theme-${theme}`).click();
        await admin.locator('#appearance-save').click();
        await expect(admin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
    }
    await expect(admin.locator(`#theme-${theme}`)).toHaveAttribute('aria-checked', 'true');
    return previous;
}

/**
 * E-mail of a user created by a scenario: scenario.<run+file+counter>.<name>@example.test (M8 A4). Such
 * users are never deleted (P-21); real accounts are never deactivated by scenarios.
 */
export function scenarioEmail(name: string): string {
    counter += 1;
    return `scenario.${RUN}${fileCode()}${counter}.${name}@example.test`;
}

export function ensureUser(user: ScenarioUser, role: 'user' | 'admin' = 'user', options: { locale?: ScenarioLocale } = {}): void {
    execFileSync('php', ['artisan', 'tinker', '--execute', SCENARIO_ROLE + ` App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(user.email)}], ['name' => ${JSON.stringify(user.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => ${role === 'admin' ? 'App\\Models\\Role::administrator()->id' : '$role->id'}])->forceFill(['locale' => ${localeLiteral(options.locale)}])->save();`], { cwd: ROOT, stdio: 'pipe' });
}

export async function usersRow(admin: Page, name: string): Promise<Locator> {
    await admin.goto('/users');
    await admin.locator('#users-q').fill(name);
    const found = admin.locator('#users-table tbody tr').filter({ hasText: name });
    await expect(found).toHaveCount(1);
    return found;
}

export async function deactivateUser(admin: Page, name: string): Promise<Locator> {
    const found = await usersRow(admin, name);
    await found.getByRole('button', { name: 'Deaktivovat' }).click();
    const dialog = admin.locator('#deactivate-dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

export async function confirmDeactivation(admin: Page): Promise<void> {
    await admin.locator('#deactivate-confirm').check();
    await admin.locator('#deactivate-submit').click();
    await expect(admin.locator('.success').filter({ hasText: 'Uživatel byl deaktivován.' })).toBeVisible();
}

export const SCENARIO_MODULES = process.env.SCENARIO_MODULES_PATH ?? '';

/**
 * A module id carrying the run token (lower case, as the manifest requires).
 */
export function moduleId(prefix: string): string {
    counter += 1;
    return `${prefix}-${RUN}${fileCode()}${counter}`;
}

/**
 * Module scenarios write manifests only into the dedicated folder the dev instance scans.
 */
export async function guardScenarioModules(admin: Page): Promise<void> {
    if (SCENARIO_MODULES === '' || !path.isAbsolute(SCENARIO_MODULES)) {
        throw new Error('SCENARIO_MODULES_PATH (.env.scenarios) must be the absolute path of the dedicated scenario folder.');
    }
    const status = await admin.evaluate(async () => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ ok: boolean; data: { data: { path: string; enabled: boolean } } }> } }).dms.request('GET', '/admin/modules/status')));
    if (!status.ok || !status.data.data.enabled || fs.realpathSync(status.data.data.path) !== fs.realpathSync(SCENARIO_MODULES)) {
        throw new Error(`Refusing to run: the dev instance scans modules in "${status.ok ? status.data.data.path : '?'}", not SCENARIO_MODULES_PATH "${SCENARIO_MODULES}".`);
    }
}

export function putModule(id: string, manifest: Record<string, unknown>): void {
    fs.mkdirSync(path.join(SCENARIO_MODULES, id), { recursive: true });
    fs.writeFileSync(path.join(SCENARIO_MODULES, id, 'manifest.json'), JSON.stringify({ manifest_version: 1, id, version: '1.0.0', author: 'Scénáře', ...manifest }));
}

export async function refreshModules(admin: Page): Promise<void> {
    await admin.goto('/modules');
    await admin.locator('#modules-refresh').click();
    await expect(admin.locator('#modules-message')).toHaveText('Seznam modulů je obnovený.', { timeout: 60_000 });
}

export function moduleRow(admin: Page, id: string): Locator {
    return admin.locator(`tr[data-module="${id}"]`);
}

/**
 * Activates a module in the UI and returns the one-time token and webhook secret.
 */
export async function activateModule(admin: Page, id: string, button = 'Aktivovat'): Promise<{ token: string; secret: string }> {
    await moduleRow(admin, id).getByRole('button', { name: button }).click();
    await admin.locator('#module-activate-confirm').check();
    await admin.locator('#module-activate-submit').click();
    await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Aktivní');
    const token = (await admin.locator('#module-token').count()) ? (await admin.locator('#module-token').textContent()) ?? '' : '';
    const secret = (await admin.locator('#module-webhook-secret').count()) ? (await admin.locator('#module-webhook-secret').textContent()) ?? '' : '';
    return { token, secret };
}

/**
 * Answers the confirmation dialog of the application (milestone 17, part G: an in-page dialog with an icon by severity
 * instead of the browser's window.confirm, same choice of Potvrdit / Zrušit).
 */
export async function confirmDialog(page: Page, accept = true): Promise<void> {
    const dialog = page.locator('#confirm-dialog');
    await expect(dialog).toBeVisible();
    await dialog.locator(accept ? '#confirm-dialog-ok' : '#confirm-dialog-cancel').click();
    await expect(dialog).toBeHidden();
}

/** A free TCP port on 127.0.0.1 (receivers of webhooks run in the Playwright process or as a module server). */
export async function freePort(): Promise<number> {
    const server = net.createServer();
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address() as AddressInfo;
    await new Promise((resolve) => server.close(resolve));
    return port;
}

export async function waitForPort(port: number): Promise<void> {
    for (let i = 0; i < 50; i++) {
        const open = await new Promise<boolean>((resolve) => {
            const socket = net.connect(port, '127.0.0.1', () => { socket.end(); resolve(true); });
            socket.on('error', () => resolve(false));
        });
        if (open) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(`Nothing listens on port ${port}.`);
}

/** Delivers the queued webhooks now (asynchronously: a receiver may run in this process). */
export async function dispatchWebhooks(): Promise<void> {
    await promisify(execFile)('php', ['artisan', 'contexico:webhooks-dispatch'], { cwd: ROOT, timeout: 60_000 });
}

export type Answer<T> = { ok: boolean; status: number; data: T };

/** A request of the API through dms.request of the signed-in page (its session and headers). */
export async function api<T>(page: Page, method: string, url: string, body?: unknown): Promise<Answer<T>> {
    return await page.evaluate(async ([m, u, b]) => {
        const answer = await (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ ok: boolean; status: number; data: unknown }> } }).dms.request(m as string, u as string, b);
        return { ok: answer.ok, status: answer.status, data: answer.data };
    }, [method, url, body] as const) as Answer<T>;
}

/**
 * A user of the run in an own role of the run: only the given types and only the own documents (scenario 34). With
 * seesAllDocuments the role sees every document of the given types, whoever created it (scenario 36: a user who sees a
 * document through the role, neither its author nor an administrator).
 */
export function runRole(user: ScenarioUser, roleName: string, typeIds: number[], options: { seesAllDocuments?: boolean } = {}): void {
    const role = `$role = App\\Models\\Role::query()->firstOrCreate(['name_key' => App\\Models\\Role::key(${JSON.stringify(roleName)})], ['name' => ${JSON.stringify(roleName)}, 'all_types' => false, 'sees_all_documents' => ${options.seesAllDocuments === true ? 'true' : 'false'}]); $role->documentTypes()->sync([${typeIds.join(', ')}]);`;
    execFileSync('php', ['artisan', 'tinker', '--execute', `${role} App\\Models\\User::firstOrCreate(['email' => ${JSON.stringify(user.email)}], ['name' => ${JSON.stringify(user.name)}, 'password' => ${JSON.stringify(SCENARIO_PASSWORD)}, 'role_id' => $role->id])->forceFill(['role_id' => $role->id])->save();`], { cwd: ROOT, stdio: 'pipe' });
}

/**
 * The switches of the AI module a scenario turns off at the other modules while its own copy answers: Asistent filtrů
 * (scenario 34, milestone 23, U17) and AI u dokladu (scenario 36, milestone 25). Each has its state file in the scenario
 * modules folder; scripts/scenario-cleanup.php knows the same files and restores what a broken run left.
 */
export const ASSISTANT_SWITCHES = {
    filter_assistant: { file: '.run34-filter-assistant.json', label: 'Asistent filtrů', env: 'AI_FILTER_ASSISTANT' },
    document_assistant: { file: '.run36-document-assistant.json', label: 'AI u dokladu', env: 'AI_DOCUMENT_ASSISTANT' },
} as const;

export type AssistantSwitch = keyof typeof ASSISTANT_SWITCHES;

type SwitchEntry = { slug: string; setting: AssistantSwitch; value: boolean };
type ModuleListItem = { slug: string; status: string; has_settings: boolean };
type ModuleSettingsValues = { data: { fields: { key: string }[]; values: Record<string, unknown>; overridden: string[] } };

/** The state file of the switch in the scenario modules folder. */
export function switchesFile(key: AssistantSwitch): string {
    return path.join(SCENARIO_MODULES, ASSISTANT_SWITCHES[key].file);
}

/**
 * Puts back the switches the state file of the switch holds through the service of Administrace (only that switch) and
 * removes the file; without the file nothing happens.
 */
export async function restoreSwitches(page: Page, key: AssistantSwitch): Promise<void> {
    const file = switchesFile(key);
    if (!fs.existsSync(file)) return;
    await page.goto('/dashboard');
    const entries = JSON.parse(fs.readFileSync(file, 'utf8')) as unknown;
    const failed: string[] = [];
    for (const entry of Array.isArray(entries) ? (entries as Partial<SwitchEntry>[]) : []) {
        if (typeof entry?.slug !== 'string' || entry.setting !== key) continue;
        const answer = await api(page, 'PUT', `/admin/modules/${entry.slug}/settings`, { values: { [key]: Boolean(entry.value) }, only: [key] });
        if (answer.status !== 200 && answer.status !== 404) failed.push(`${entry.slug} (PUT ${answer.status})`);
    }
    if (failed.length > 0) {
        throw new Error(`Přepínač ${ASSISTANT_SWITCHES[key].label} se nevrátil u modulů ${failed.join(', ')}; soubor ${file} zůstává pro úklid scénářů.`);
    }
    fs.unlinkSync(file);
}

/**
 * The other active modules (all but `own`) whose switch is on are written to the state file first and switched off
 * after that; a switch locked in the .env of a module stops the scenario before any change, so the model of the user is
 * never asked. Copies of the scenario left by a broken run (their slug matches `stale`) are only switched off (they are
 * scenario data).
 */
export async function silenceOtherAssistants(page: Page, key: AssistantSwitch, own: string, stale: RegExp): Promise<void> {
    const { label, env } = ASSISTANT_SWITCHES[key];
    await page.goto('/dashboard');
    const modules = await api<{ data: ModuleListItem[] }>(page, 'GET', '/admin/modules');
    expect(modules.status).toBe(200);
    const recorded: SwitchEntry[] = [];
    const leftovers: string[] = [];
    for (const other of modules.data.data.filter((item) => item.status === 'active' && item.has_settings && item.slug !== own)) {
        const settings = await api<ModuleSettingsValues>(page, 'GET', `/admin/modules/${other.slug}/settings`);
        expect(settings.status, `Nastavení modulu ${other.slug}`).toBe(200);
        if (!settings.data.data.fields.some((field) => field.key === key)) continue;
        if (settings.data.data.overridden.includes(key)) {
            throw new Error(`Modul ${other.slug} má přepínač ${label} zamčený v .env (${env}): scénář ho nemůže dočasně vypnout a v běhu by odpovídal model uživatele. Odeberte ${env} z .env modulu, nebo modul na dobu běhu deaktivujte.`);
        }
        if (settings.data.data.values[key] !== true) continue;
        if (stale.test(other.slug)) leftovers.push(other.slug);
        else recorded.push({ slug: other.slug, setting: key, value: true });
    }
    if (recorded.length > 0) fs.writeFileSync(switchesFile(key), JSON.stringify(recorded, null, 2) + '\n');
    for (const slug of [...leftovers, ...recorded.map((entry) => entry.slug)]) {
        const off = await api(page, 'PUT', `/admin/modules/${slug}/settings`, { values: { [key]: false }, only: [key] });
        expect(off.status, `Dočasné vypnutí přepínače ${label} u modulu ${slug}`).toBe(200);
        const now = await api<ModuleSettingsValues>(page, 'GET', `/admin/modules/${slug}/settings`);
        if (now.data.data.values[key] !== false) {
            throw new Error(`Modul ${slug}: přepínač ${label} se nepodařilo vypnout (asi je zamčený v .env modulu, ${env}). Scénář by volal model uživatele; odeberte ${env} z .env modulu, nebo modul na dobu běhu deaktivujte.`);
        }
    }
}

/** The only host a mailbox of the scenarios may point to (milestone 30, T16): the test mail server in this process. */
export const SCENARIO_MAIL_HOST = '127.0.0.1';

/** The ports of the test mail servers this process started and has not stopped yet. */
const scenarioMailPorts = new Set<number>();

/**
 * Starts the test mail server of tests/e2e/support/mail-server.ts (imapkit on 127.0.0.1 in this process, never a real
 * mail server) and lets guardScenarioMailbox() accept its port until stop().
 */
export async function startScenarioMailServer(options: MailServerOptions = {}): Promise<TestMailServer> {
    const server = await startTestMailServer(options);
    if (server.host !== SCENARIO_MAIL_HOST) {
        await server.stop();
        throw new Error(`The test mail server listens on ${server.host}, not on ${SCENARIO_MAIL_HOST}.`);
    }
    scenarioMailPorts.add(server.port);
    return {
        ...server,
        stop: async () => {
            scenarioMailPorts.delete(server.port);
            await server.stop();
        },
    };
}

/** The only directory (tenant) ID of the mailboxes of Microsoft 365 of the scenarios (milestone 33, U9): the reserved domain .test. */
export const SCENARIO_MS_TENANT = 'scenario.test';

/** The ports of the test server of Microsoft 365 this process started and has not stopped yet (startScenarioMicrosoftServer). */
let scenarioMicrosoft: { oauth: number; imap: number } | null = null;

/** A fixed port of the test server of Microsoft 365 from .env.scenarios (the dev .env points its test addresses to it). */
function scenarioMicrosoftPort(name: 'SCENARIO_MS_OAUTH_PORT' | 'SCENARIO_MS_IMAP_PORT'): number {
    const value = process.env[name] ?? '';
    const port = Number(value);
    if (!/^[1-9][0-9]{3,4}$/.test(value) || port < 1024 || port > 65535) {
        throw new Error(`${name} (.env.scenarios) must be the fixed port (1024–65535) of the test server of Microsoft 365 on ${SCENARIO_MAIL_HOST}; the dev .env points MAIL_MS_TEST_* to it.`);
    }
    return port;
}

/**
 * Starts the test server of Microsoft 365 (milestone 33, U9, T6): imapkit with its OAuth provider on 127.0.0.1 in this
 * process, the sign-in and the token on SCENARIO_MS_OAUTH_PORT and IMAP with XOAUTH2 on SCENARIO_MS_IMAP_PORT, never
 * Microsoft. The clients are own GUIDs with their consent, the redirect URI is the one of APP_URL. Refresh tokens are not
 * rotated: the dev scheduler may refresh the token of a switched-on mailbox while the scenario fetches or tests it, and
 * a rotating imapkit revokes the whole grant on such a race (H9, point 1), which Microsoft does not do (H8).
 */
export async function startScenarioMicrosoftServer(options: { redirectUri: string; clients: Record<string, OAuthConsent>; users: string[] }): Promise<TestMailServer & { oauth: TestOAuthProvider }> {
    const oauth = scenarioMicrosoftPort('SCENARIO_MS_OAUTH_PORT');
    const imap = scenarioMicrosoftPort('SCENARIO_MS_IMAP_PORT');
    if (oauth === imap || scenarioMicrosoft !== null) {
        throw new Error(scenarioMicrosoft !== null ? 'The test server of Microsoft 365 of this process runs already.' : 'SCENARIO_MS_OAUTH_PORT and SCENARIO_MS_IMAP_PORT (.env.scenarios) must differ.');
    }
    const server = await startTestMailServer({ port: imap, oauth: { port: oauth, redirectUri: options.redirectUri, clients: options.clients, users: options.users, rotateRefreshTokens: false } });
    if (server.host !== SCENARIO_MAIL_HOST || server.port !== imap || new URL(server.oauth.issuer).origin !== `http://${SCENARIO_MAIL_HOST}:${oauth}`) {
        await server.stop();
        throw new Error(`The test server of Microsoft 365 does not listen on ${SCENARIO_MAIL_HOST}:${oauth} and ${SCENARIO_MAIL_HOST}:${imap}.`);
    }
    scenarioMicrosoft = { oauth, imap };
    return {
        ...server,
        stop: async () => {
            scenarioMicrosoft = null;
            await server.stop();
        },
    };
}

/** A mailbox of Microsoft 365 for the safety catch: its directory (tenant) ID, the sign-in address its start gave, or both. */
export type ScenarioMicrosoftMailbox = { tenant?: string | null; signIn?: string };

/**
 * The safety catch of the mail scenarios (T16): every mailbox a scenario saves, tests, switches on or fetches has to
 * point to 127.0.0.1 and the port of a test mail server this process started and has not stopped
 * (startScenarioMailServer). Anything else throws before a request is sent, so a scenario never reaches a real
 * mailbox. A mailbox of Microsoft 365 (milestone 33, U9) needs the test server of Microsoft 365 of this process
 * (startScenarioMicrosoftServer), the directory ID scenario.test, and a sign-in address of its start on
 * http://127.0.0.1:<SCENARIO_MS_OAUTH_PORT>/authorize; guardScenarioSignIns() checks that address before the browser
 * goes there.
 */
export function guardScenarioMailbox(host: string, port: number): void;
export function guardScenarioMailbox(microsoft: ScenarioMicrosoftMailbox): void;
export function guardScenarioMailbox(target: string | ScenarioMicrosoftMailbox, port?: number): void {
    if (typeof target === 'string') {
        if (target !== SCENARIO_MAIL_HOST || port === undefined || !Number.isInteger(port) || !scenarioMailPorts.has(port)) {
            const running = [...scenarioMailPorts].join(', ') || 'none';
            throw new Error(`Refusing the mailbox ${JSON.stringify(target)}:${port}: scenarios use only the test mail server of this process on ${SCENARIO_MAIL_HOST} (ports ${running}).`);
        }
        return;
    }
    const running = scenarioMicrosoft;
    if (running === null) {
        throw new Error('Refusing the mailbox of Microsoft 365: the test server of Microsoft 365 of this process (startScenarioMicrosoftServer) does not run.');
    }
    if (target.tenant === undefined && target.signIn === undefined) {
        throw new Error('guardScenarioMailbox() needs the directory (tenant) ID or the sign-in address of the mailbox of Microsoft 365.');
    }
    if (target.tenant !== undefined && target.tenant !== SCENARIO_MS_TENANT) {
        throw new Error(`Refusing the mailbox of Microsoft 365 with the directory ${JSON.stringify(target.tenant)}: scenarios use only ${SCENARIO_MS_TENANT}, never a real tenant.`);
    }
    if (target.signIn !== undefined) {
        const origin = `http://${SCENARIO_MAIL_HOST}:${running.oauth}`;
        let url: URL | null = null;
        try {
            url = new URL(target.signIn);
        } catch {
            url = null;
        }
        if (url === null || url.origin !== origin || url.pathname !== '/authorize' || !target.signIn.startsWith(`${origin}/authorize?`)) {
            const shown = url === null ? 'an invalid address' : `${url.origin}${url.pathname}`;
            throw new Error(`Refusing the sign-in at ${shown}: scenarios sign in only at the test server of this process, ${origin}/authorize.`);
        }
    }
}

/** Hosts of Microsoft a browser of the scenarios never reaches (milestone 33, U9): the sign-in, Exchange Online and the rest. */
const MICROSOFT_HOSTS = /(^|\.)(microsoftonline\.com|microsoftonline-p\.com|microsoft\.com|microsoft|microsoft365\.com|office365\.com|office\.com|office\.net|outlook\.com|live\.com|windows\.net|msauth\.net|msftauth\.net|msauthimages\.net|msftauthimages\.net)$/i;

/** What guardScenarioSignIns() refused in a browser context; check() throws when anything was refused. */
export type ScenarioSignInGuard = { refused: string[]; check(): void };

/**
 * The safety catch of the sign-ins of Microsoft 365 in a browser context of the scenarios (milestone 33, U9): every
 * request to a host of Microsoft (login.microsoftonline.com, login.microsoft.com, *.microsoftonline.com,
 * outlook.office365.com, …) is aborted, and the answer of POST /api/admin/mail-accounts/{id}/microsoft/start reaches the
 * page only when its sign-in address passes guardScenarioMailbox(); otherwise the request is aborted, so the browser goes
 * nowhere. Both are recorded; check() fails the scenario.
 */
export async function guardScenarioSignIns(context: BrowserContext): Promise<ScenarioSignInGuard> {
    const refused: string[] = [];
    await context.route((url) => MICROSOFT_HOSTS.test(url.hostname), async (route) => {
        const url = new URL(route.request().url());
        refused.push(`a request to ${url.origin}${url.pathname}`);
        await route.abort('blockedbyclient');
    });
    await context.route(/\/api\/admin\/mail-accounts\/\d+\/microsoft\/start$/, async (route) => {
        const response = await route.fetch();
        let signIn: unknown = null;
        try {
            signIn = ((await response.json()) as { data?: { url?: unknown } } | null)?.data?.url ?? null;
        } catch {
            signIn = null;
        }
        if (response.ok() || signIn !== null) {
            try {
                if (typeof signIn !== 'string') throw new Error('The start answered without a sign-in address.');
                guardScenarioMailbox({ signIn });
            } catch (error) {
                refused.push(error instanceof Error ? error.message : String(error));
                await route.abort('blockedbyclient');
                return;
            }
        }
        await route.fulfill({ response });
    });
    return {
        refused,
        check: () => {
            if (refused.length > 0) throw new Error(`The safety catch of the sign-ins refused: ${refused.join('; ')}`);
        },
    };
}

/**
 * Runs php artisan contexico:mail-fetch --mailbox=<id> against the dev instance until `done` holds (without it until
 * one run took place), at most 10 minutes; returns the output of the last run. Asynchronous, because the test mail
 * server runs in this process and has to answer while the command runs, and repeated, because the dev scheduler may
 * hold the lock of the fetch (exit 2) or fetch the mailbox itself meanwhile. `done` is asked before every run. A
 * mailbox that is switched off or deleted stops it at once.
 */
export async function fetchMail(mailboxId: number, done?: () => Promise<boolean>): Promise<string> {
    if (!Number.isInteger(mailboxId) || mailboxId < 1) throw new Error(`fetchMail needs the id of a mailbox of the scenario, not ${mailboxId}.`);
    const deadline = Date.now() + 10 * 60_000;
    let output = '';
    for (;;) {
        if (done !== undefined && (await done())) return output;
        let ran = false;
        try {
            output = (await promisify(execFile)('php', ['artisan', 'contexico:mail-fetch', `--mailbox=${mailboxId}`], { cwd: ROOT, timeout: 5 * 60_000, encoding: 'utf8' })).stdout;
            ran = true;
        } catch (error) {
            const failed = error as { code?: number | string; stdout?: string; stderr?: string };
            output = `${failed.stdout ?? ''}${failed.stderr ?? ''}`;
            if (failed.code !== 2 || output.includes(String(mailboxId)) || output.includes('--mailbox')) {
                throw new Error(`php artisan contexico:mail-fetch --mailbox=${mailboxId} failed (exit ${failed.code ?? '?'}): ${output}`);
            }
        }
        if (done === undefined && ran) return output;
        if (Date.now() > deadline) {
            throw new Error(`The fetch of mailbox ${mailboxId} did not finish within 10 minutes; last output: ${output}`);
        }
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
}

export type BrowserProblems = { list: string[] };

export async function watchBrowser(page: Page, problems: BrowserProblems): Promise<void> {
    page.on('pageerror', (error) => problems.list.push(`JS error: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error' && !message.text().startsWith('Failed to load resource')) {
            problems.list.push(`console.error: ${message.text()}`);
        }
        if (message.type() === 'warning' && message.text().startsWith('Alpine Expression Error')) {
            problems.list.push(`console.warn: ${message.text()}`);
        }
    });
    page.on('response', (response) => {
        if (response.status() >= 500) {
            problems.list.push(`HTTP ${response.status()} ${response.request().method()} ${response.url()}`);
        }
    });
    await page.addInitScript(() => {
        window.addEventListener('securitypolicyviolation', (event) => {
            console.error(`CSP violation: ${event.effectiveDirective} blocked ${event.blockedURI || 'inline'} at ${event.sourceFile || event.documentURI}:${event.lineNumber} ${event.sample}`.trim());
        });
    });
}
