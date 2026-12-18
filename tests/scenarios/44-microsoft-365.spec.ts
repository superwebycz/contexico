import { test, expect, type Locator, type Page, type Request } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { mailFixture, type TestMailServer, type TestOAuthProvider } from '../e2e/support/mail-server';
import {
    PEOPLE, ROOT, RUN, SCENARIO_MS_TENANT, api, code, confirmDialog, ensureUser, ensureUsers, fetchMail, guardScenarioMailbox, guardScenarioSignIns, loginById, pageAs,
    restoreLocales, scenarioEmail, startScenarioMicrosoftServer, uid, useLocale, type ScenarioSignInGuard, type ScenarioUser,
} from './support';

// Milník 33 (SC-215 až SC-223): Microsoft 365 bez PowerShellu. Soubor se nikdy nepřihlašuje u Microsoftu: jeho schránky
// Microsoft 365 mají ID adresáře scenario.test a mluví jen s testovacím serverem imapkit (přihlášení, token i IMAP), který
// běží v tomto procesu na 127.0.0.1 na pevných portech SCENARIO_MS_OAUTH_PORT a SCENARIO_MS_IMAP_PORT z .env.scenarios
// (startScenarioMicrosoftServer); dev .env na ně míří zkušebními adresami MAIL_MS_TEST_*. Pojistka guardScenarioMailbox
// hlídá ID adresáře před uložením, připojením, zkouškou a stažením a adresu přihlášení ze startu dřív, než na ni prohlížeč
// přejde (guardScenarioSignIns); každý požadavek prohlížeče na hostitele Microsoftu se přeruší a scénář selže. SC-223
// zkouší obě pojistky samotné; co by pojistka prohlížeče pustila, zachytí a přeruší ještě záchranná trasa. Schránky
// připojuje v každém běhu znovu (tokeny testovacího serveru žijí jen v paměti), na stažení čeká opakovaným spouštěním
// contexico:mail-fetch se svou schránkou (fetchMail). Tvrdí jen na své záznamy s kódem běhu; počet schránek na kartě
// Přehledu porovná s počtem před změnou své schránky a kartu s odpovědí, kterou Přehled sám načetl. V afterAll své
// schránky vypne (i po chybě) a zastaví server; zbytek smaže úklid.

type Account = {
    id: number; name: string; enabled: boolean; auth: string; username: string; ms_tenant: string | null; ms_account: string | null; connection: string | null;
    last_error: string | null; fetch_requested_at: string | null; last_run_at: string | null;
};
type Item = { id: number; original_name: string; source: { kind: string; mailbox?: { id: number; name: string } | null } };
type Failing = { count: number; first: string | null };

const MINUTE = 60_000;
/** The run code of this file in every name it creates (RUN and the two digits of the file). */
const OWN = `${RUN}44`;
const ACCOUNT = 'faktury@scenario.test';
const COLLEAGUE = 'kolega@scenario.test';
const CLIENTS = {
    form: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e501',
    flow: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e502',
    deny: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e503',
    state: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e504',
    shared: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e505',
    english: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e506',
    englishDeny: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e507',
    origin: '5c1a7e44-0b2d-4c3e-8f41-a1b2c3d4e508',
} as const;

async function accounts(page: Page): Promise<Account[]> {
    const answer = await api<{ data: Account[] }>(page, 'GET', '/admin/mail-accounts');
    expect(answer.status, 'GET /api/admin/mail-accounts').toBe(200);
    return answer.data.data.filter((candidate) => candidate.name.includes(OWN));
}

async function account(page: Page, id: number): Promise<Account> {
    const found = (await accounts(page)).find((candidate) => candidate.id === id);
    if (found === undefined) throw new Error(`Schránka č. ${id} není mezi schránkami tohoto běhu.`);
    return found;
}

/** The stored mailbox passes the safety catch before it is connected, tested or fetched. */
async function guardAccount(page: Page, id: number): Promise<void> {
    const mailbox = await account(page, id);
    expect(mailbox.auth, 'jen schránka Microsoft 365 testovacího serveru').toBe('microsoft');
    guardScenarioMailbox({ tenant: mailbox.ms_tenant });
}

/** The directory ID typed into the form passes the safety catch before Uložit a připojit. */
async function guardForm(section: Locator): Promise<void> {
    guardScenarioMailbox({ tenant: await section.locator('#mailbox-ms-tenant').inputValue() });
}

/** A mailbox of Microsoft 365 of the run saved through the API (switched off, not connected). */
async function createMailbox(page: Page, name: string, client: string): Promise<number> {
    guardScenarioMailbox({ tenant: SCENARIO_MS_TENANT });
    const created = await api<{ data: { id: number } }>(page, 'POST', '/admin/mail-accounts', { name, auth: 'microsoft', ms_client_id: client, ms_tenant: SCENARIO_MS_TENANT });
    expect(created.status, 'POST /api/admin/mail-accounts').toBe(201);
    return created.data.data.id;
}

async function openImport(page: Page): Promise<Locator> {
    await page.goto('/inbox/import');
    const section = page.locator('#mailboxes');
    await expect(section.locator('#mailbox-limits')).toBeVisible();
    return section;
}

function mailboxRow(page: Page, id: number): Locator {
    return page.locator(`#mailboxes-table tbody tr[data-mailbox="${id}"]`);
}

function isImport(request: Request): boolean {
    const url = new URL(request.url());
    return request.isNavigationRequest() && url.pathname === '/inbox/import' && url.searchParams.has('ms_result');
}

/** The incoming items of the run whose name carries the token (the newest pages of the list Příchozí). */
async function ownItems(page: Page, token: string): Promise<Item[]> {
    const found: Item[] = [];
    for (let number = 1; number <= 5; number++) {
        const answer = await api<{ data: Item[]; meta: { last_page: number } }>(page, 'GET', `/inbox?status=new&per_page=100&page=${number}`);
        expect(answer.status, 'GET /api/inbox?status=new').toBe(200);
        found.push(...answer.data.data.filter((item) => item.original_name.includes(token)));
        if (number >= answer.data.meta.last_page) break;
    }
    return found;
}

async function failing(page: Page): Promise<Failing> {
    const me = await api<{ meta: { mailboxes_failing?: Failing } }>(page, 'GET', '/me');
    expect(me.status, 'GET /api/me').toBe(200);
    const found = me.data.meta.mailboxes_failing;
    if (found === undefined) throw new Error('GET /api/me správce nemá meta.mailboxes_failing.');
    return found;
}

async function failingReaches(page: Page, count: number, message: string): Promise<void> {
    await expect.poll(async () => (await failing(page)).count, { message, timeout: 30_000 }).toBe(count);
}

/**
 * Switches off every mailbox of this file through the API of Administrace; when the page cannot do it any more, through
 * the model (only names with the run code of this file).
 */
async function switchOffOwnMailboxes(page: Page | undefined): Promise<void> {
    try {
        if (page === undefined || page.isClosed()) throw new Error('no page');
        await page.goto('/dashboard');
        for (const mailbox of (await accounts(page)).filter((candidate) => candidate.enabled)) {
            const off = await api(page, 'PUT', `/admin/mail-accounts/${mailbox.id}`, { enabled: false });
            if (off.status !== 200) throw new Error(`PUT /api/admin/mail-accounts/${mailbox.id} answered ${off.status}`);
        }
        if ((await accounts(page)).some((candidate) => candidate.enabled)) throw new Error('a mailbox stayed on');
    } catch {
        execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Models\\MailAccount::query()->where('name', 'like', ${JSON.stringify(`%${OWN}%`)})->update(['enabled' => false]);`], { cwd: ROOT, stdio: 'pipe' });
    }
}

test.describe.serial('Microsoft 365 (milník 33)', () => {
    let admin: Page | undefined;
    let english: Page | undefined;
    let author: Page | undefined;
    let server: (TestMailServer & { oauth: TestOAuthProvider }) | undefined;
    let origin = '';
    let redirectUri = '';
    let mailboxId = 0;
    let mailboxName = '';
    const guards = new Map<Page, ScenarioSignInGuard>();

    const runAdmin: ScenarioUser = { name: uid('Správce Microsoft 365'), email: scenarioEmail('admin') };
    const englishAdmin: ScenarioUser = { name: uid('Microsoft 365 administrator'), email: scenarioEmail('admin') };

    async function openDashboard(page: Page): Promise<Failing> {
        const me = page.waitForResponse(`${origin}/api/me`);
        await page.goto('/dashboard');
        const shown = ((await (await me).json()) as { meta: { mailboxes_failing?: Failing } }).meta.mailboxes_failing;
        if (shown === undefined) throw new Error('Přehled správce načetl /api/me bez meta.mailboxes_failing.');
        return shown;
    }

    /** Waits for the return to the page Import after `act` and gives its parameters; the address keeps none of them. */
    async function signIn(page: Page, act: () => Promise<void>): Promise<Record<string, string>> {
        const landing = page.waitForRequest(isImport, { timeout: 60_000 });
        await act();
        let request: Request;
        try {
            request = await landing;
        } catch (error) {
            guards.get(page)?.check();
            throw error;
        }
        const params = Object.fromEntries(new URL(request.url()).searchParams);
        await expect(page.locator('#mailbox-ms-result [data-result]')).toBeVisible();
        await expect(page, 'adresa nenese odpověď přihlášení').toHaveURL(`${origin}/inbox/import`);
        return params;
    }

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        origin = new URL(baseURL).origin;
        ensureUser(runAdmin, 'admin');
        ensureUser(englishAdmin, 'admin');
        ensureUsers([PEOPLE.author]);
        admin = await pageAs(browser, baseURL, runAdmin);
        english = await pageAs(browser, baseURL, englishAdmin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        for (const page of [admin, english, author]) guards.set(page, await guardScenarioSignIns(page.context()));
        for (const page of [admin, english]) await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });

        await openImport(admin);
        const listed = await api<{ meta: { redirect_uri: string; redirect_allowed: boolean; app_origin: string | null } }>(admin, 'GET', '/admin/mail-accounts');
        redirectUri = `${origin}/inbox/import/microsoft`;
        expect(listed.data.meta.redirect_uri, 'APP_URL dev .env je adresa scénářů (SCENARIO_URL)').toBe(redirectUri);
        expect(listed.data.meta.app_origin).toBe(origin);
        expect(listed.data.meta.redirect_allowed).toBe(true);
        server = await startScenarioMicrosoftServer({
            redirectUri,
            users: [ACCOUNT, COLLEAGUE],
            clients: {
                [CLIENTS.form]: 'approve', [CLIENTS.flow]: 'approve', [CLIENTS.deny]: 'deny', [CLIENTS.state]: 'approve', [CLIENTS.shared]: 'prompt',
                [CLIENTS.english]: 'approve', [CLIENTS.englishDeny]: 'deny', [CLIENTS.origin]: 'approve',
            },
        });
        await useLocale(english, 'en');
    });

    test.afterEach(() => {
        for (const guard of guards.values()) guard.check();
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        await switchOffOwnMailboxes(admin).catch((error: unknown) => errors.push(error));
        await server?.stop().catch((error: unknown) => errors.push(error));
        for (const page of [author, english, admin]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-215 formulář Microsoft 365: Způsob přihlášení skryje server, šifrování, port, místní síť a heslo, ukáže ID aplikace a adresáře z poslední schránky, adresu přesměrování jen ke čtení a Kopírovat ohlásí „Zkopírováno.“; chybná ID ukáže u polí a nikam nejde; nepřipojená schránka má stav Nepřipojeno a Připojit s popiskem; anglicky „Sign-in method“, „Copied.“', async () => {
        const page = admin!;
        const en = english!;
        const mail = server!;
        await openImport(page);
        const pattern = uid('Vzor Microsoft 365');
        await createMailbox(page, pattern, CLIENTS.form);
        const section = await openImport(page);
        const result = section.locator('#mailbox-ms-result');
        await expect(result).toHaveAttribute('role', 'status');
        await expect(result).toHaveAttribute('aria-live', 'polite');
        const row = section.locator('#mailboxes-table tbody tr').filter({ hasText: pattern });
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'not_connected');
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Nepřipojeno');
        await expect(row.locator('[data-mailbox-connection]')).toHaveText('Schránka ještě není připojená k Microsoft 365. Připojte ji tlačítkem Připojit.');
        await expect(row.locator('[data-mailbox-target]')).toHaveText('Microsoft 365');
        await expect(row.locator('[data-action="enable"]'), 'zapnout jde jen připojenou schránku').toBeHidden();
        await expect(row.locator('[data-action="test"]')).toBeHidden();
        await expect(row.locator('[data-action="connect"]')).toHaveText('Připojit');
        await expect(row.locator('[data-action="connect"]')).toHaveAccessibleName(`Připojit schránku ${pattern}`);

        await section.locator('#mailbox-new').click();
        const form = section.locator('#mailbox-editor');
        const method = form.getByLabel('Způsob přihlášení');
        await expect(method).toHaveValue('password');
        expect(await method.locator('option').allTextContents()).toEqual(['Heslo', 'Microsoft 365']);
        await expect(form.locator('#mailbox-server')).toBeVisible();
        await expect(form.locator('#mailbox-secret')).toBeVisible();
        await expect(form.locator('#mailbox-microsoft')).toBeHidden();
        await method.selectOption('microsoft');
        for (const hidden of ['#mailbox-server', '#mailbox-host', '#mailbox-encryption', '#mailbox-port', '#mailbox-private-network', '#mailbox-password-login', '#mailbox-secret', '#mailbox-help', '#mailbox-test']) {
            await expect(form.locator(hidden), `${hidden} u Microsoft 365 není vidět`).toBeHidden();
        }
        await expect(form.locator('#mailbox-microsoft')).toBeVisible();
        const clientId = form.getByLabel('ID aplikace (klienta)');
        const tenant = form.getByLabel('ID adresáře (tenanta)');
        await expect(clientId, 'ID aplikace z poslední schránky Microsoft 365').toHaveValue(CLIENTS.form);
        await expect(tenant).toHaveValue(SCENARIO_MS_TENANT);
        await expect(form.getByLabel('Adresa schránky (nepovinné)')).toHaveValue('');
        await expect(clientId).toHaveAccessibleDescription('Najdete ho v Microsoft Entra na stránce Přehled registrace aplikace.');
        await expect(form.locator('#mailbox-ms-steps li')).toHaveCount(3);
        await expect(form.locator('#mailbox-ms-manual')).toContainText('docs/administrace.md');

        const redirect = form.getByLabel('Adresa přesměrování');
        await expect(redirect).toHaveValue(redirectUri);
        await expect(redirect).not.toBeEditable();
        const copied = form.locator('#mailbox-redirect-copied');
        await expect(copied).toHaveAttribute('role', 'status');
        await expect(copied).toHaveAttribute('aria-live', 'polite');
        await expect(copied).toHaveText('');
        await form.getByRole('button', { name: 'Kopírovat', exact: true }).click();
        await expect(copied).toHaveText('Zkopírováno.');
        expect(await page.evaluate(() => navigator.clipboard.readText()), 'adresa přesměrování je ve schránce').toBe(redirectUri);
        await expect(form.getByRole('button', { name: 'Uložit a připojit' })).toBeVisible();
        await expect(form.locator('#mailbox-save')).toBeHidden();

        await form.locator('#mailbox-name').fill(uid('Chybná ID'));
        await clientId.fill('neni-guid');
        await tenant.fill('common');
        const signIns = mail.oauth.count({ type: 'authorize' });
        const refused = page.waitForResponse((response) => response.url() === `${origin}/api/admin/mail-accounts` && response.request().method() === 'POST');
        await form.getByRole('button', { name: 'Uložit a připojit' }).click();
        expect((await refused).status(), 'chybná ID API odmítne a nic neuloží').toBe(422);
        await expect(clientId).toHaveAttribute('aria-invalid', 'true');
        await expect(form.locator('#mailbox-ms-client-id-error')).toHaveText('Zadejte ID aplikace (klienta) z registrace v Microsoft Entra ve tvaru 00000000-0000-0000-0000-000000000000.');
        await expect(tenant).toHaveAttribute('aria-invalid', 'true');
        await expect(form.locator('#mailbox-ms-tenant-error')).toHaveText('Zadejte ID adresáře (tenanta) ve tvaru 00000000-0000-0000-0000-000000000000, nebo doménu organizace, např. firma.onmicrosoft.com. Hodnoty common, organizations a consumers nejdou použít.');
        expect(mail.oauth.count({ type: 'authorize' }), 'odmítnutý formulář nejde na přihlášení').toBe(signIns);
        await expect(page).toHaveURL(`${origin}/inbox/import`);
        await form.getByRole('button', { name: 'Zrušit' }).click();
        await expect(section.locator('#mailbox-editor')).toHaveCount(0);

        const enSection = await openImport(en);
        await enSection.locator('#mailbox-new').click();
        const enForm = enSection.locator('#mailbox-editor');
        const enMethod = enForm.getByLabel('Sign-in method');
        expect(await enMethod.locator('option').allTextContents()).toEqual(['Password', 'Microsoft 365']);
        await enMethod.selectOption('microsoft');
        await expect(enForm.getByLabel('Application (client) ID')).toHaveAccessibleDescription('Shown on the Overview page of the app registration in the Microsoft Entra admin center.');
        await expect(enForm.getByLabel('Directory (tenant) ID')).toBeVisible();
        await expect(enForm.getByLabel('Mailbox address (optional)')).toBeVisible();
        await expect(enForm.getByLabel('Redirect URI')).toHaveValue(redirectUri);
        await enForm.getByRole('button', { name: 'Copy', exact: true }).click();
        await expect(enForm.locator('#mailbox-redirect-copied')).toHaveText('Copied.');
        await expect(enForm.getByRole('button', { name: 'Save and connect' })).toBeVisible();
        await enForm.getByRole('button', { name: 'Cancel' }).click();
        await expect(enSection.locator('#mailbox-editor')).toHaveCount(0);
        expect(mail.oauth.count({ type: 'authorize' }), 'formulář sám nikam nepřihlašuje').toBe(signIns);
    });

    test('SC-216 Uložit a připojit přihlásí správce u testovacího serveru a prohlížeč se sám vrátí; zkouška schránku zapne, řádek ukáže „Připojeno jako …“ a Připojit znovu, v adrese ani na stránce nezůstane kód; Vyzkoušet připojení a stažení přinesou zprávu do Příchozích se jménem schránky', async () => {
        test.setTimeout(15 * MINUTE);
        const page = admin!;
        const mail = server!;
        const token = code('ms');
        mail.addMessage(mailFixture('preposlana-faktura.eml', token));
        mailboxName = uid('Faktury Microsoft 365');
        const section = await openImport(page);

        await section.locator('#mailbox-new').click();
        await section.locator('#mailbox-name').fill(mailboxName);
        await section.getByLabel('Způsob přihlášení').selectOption('microsoft');
        await section.getByLabel('ID aplikace (klienta)').fill(CLIENTS.flow);
        await section.getByLabel('ID adresáře (tenanta)').fill(SCENARIO_MS_TENANT);
        await guardForm(section);
        const authorize = page.waitForRequest((request) => request.url().startsWith(`${mail.oauth.issuer}/authorize?`));
        const back = page.waitForRequest((request) => request.isNavigationRequest() && request.url().startsWith(`${redirectUri}?`));
        const params = await signIn(page, () => section.getByRole('button', { name: 'Uložit a připojit' }).click());

        const asked = new URL((await authorize).url()).searchParams;
        expect(asked.get('client_id')).toBe(CLIENTS.flow);
        expect(asked.get('redirect_uri')).toBe(redirectUri);
        expect(asked.get('response_mode')).toBe('query');
        expect(asked.get('code_challenge_method')).toBe('S256');
        const answered = new URL((await back).url()).searchParams;
        const signInCode = answered.get('code') ?? '';
        const state = answered.get('state') ?? '';
        expect(signInCode).not.toBe('');
        expect(state).toBe(asked.get('state'));
        mailboxId = Number(params.ms_mailbox);
        expect(mailboxId).toBeGreaterThan(0);
        expect(params).toEqual({ ms_result: 'connected', ms_mailbox: String(mailboxId) });

        await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'connected');
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(`Připojeno jako ${ACCOUNT}, schránka je zapnutá.`);
        await expect(section.locator('#mailbox-ms-result-code')).toBeHidden();
        const row = mailboxRow(page, mailboxId);
        await expect(row).toContainText(mailboxName);
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'on');
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Zapnuto');
        await expect(row.locator('[data-mailbox-account]')).toHaveText(`Připojeno jako ${ACCOUNT}`);
        await expect(row.locator('[data-mailbox-target]')).toHaveText(`Microsoft 365 · ${ACCOUNT}`);
        await expect(row.locator('[data-mailbox-connection]')).toBeHidden();
        await expect(row.locator('[data-action="connect"]')).toHaveText('Připojit znovu');
        await expect(row.locator('[data-action="connect"]')).toHaveAccessibleName(`Připojit znovu schránku ${mailboxName}`);

        const html = await page.content();
        const own = JSON.stringify(await account(page, mailboxId));
        const stored = await page.evaluate(() => JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage)]));
        for (const secret of [signInCode, state]) {
            expect(html.includes(secret), 'kód ani stav přihlášení nejsou na stránce').toBe(false);
            expect(own.includes(secret), 'ani v API').toBe(false);
            expect(stored.includes(secret), 'ani v úložišti prohlížeče').toBe(false);
        }
        expect(/access_token|refresh_token/.test(own), 'API nevrací token').toBe(false);
        expect(mail.oauth.count({ type: 'code', client: CLIENTS.flow })).toBe(1);
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.flow, grant: 'authorization_code', result: 'ok' }), 'jedna výměna kódu').toBe(1);
        expect(mail.oauth.count({ type: 'access', client: CLIENTS.flow, via: 'imap', result: 'ok' }), 'zkouška po připojení prošla přes IMAP').toBeGreaterThanOrEqual(1);

        await guardAccount(page, mailboxId);
        await row.locator('[data-action="test"]').click();
        await expect(row.locator('[data-test-result]')).toContainText('Připojeno, složky:', { timeout: 30_000 });
        await expect(row.locator('[data-test-result]')).toContainText('INBOX');

        await guardAccount(page, mailboxId);
        await fetchMail(mailboxId, async () => (await ownItems(page, token)).length > 0);
        const [item] = await ownItems(page, token);
        expect(item.original_name).toContain(`${token}-invoice.pdf`);
        expect(item.source.kind).toBe('mail');
        expect(item.source.mailbox?.name, 'položka nese jméno schránky Microsoft 365').toBe(mailboxName);
        await page.goto(`/inbox/${item.id}`);
        await expect(page.locator('#inbox-mail-mailbox')).toHaveText(mailboxName);
        expect(mail.oauth.count({ type: 'revoke', client: CLIENTS.flow }), 'žádné přihlášení se nezrušilo').toBe(0);
    });

    test('SC-217 odvolané přihlášení: stažení ho zahodí a víckrát ho nepošle, řádek ukáže „Je potřeba znovu připojit“ s nápovědou, Přehled správci kartu E-mailové schránky (anglicky „Mailboxes“) a běžnému uživateli ne; z karty Připojit znovu vrátí schránku zapnutou a karta zmizí', async () => {
        test.setTimeout(15 * MINUTE);
        const page = admin!;
        const en = english!;
        const user = author!;
        const mail = server!;
        expect(mailboxId, 'schránka ze SC-216').toBeGreaterThan(0);
        await openImport(page);
        const before = await failing(page);

        expect(mail.oauth.revoke({ client: CLIENTS.flow }), 'testovací server přihlášení odvolá').toBeGreaterThan(0);
        await guardAccount(page, mailboxId);
        await fetchMail(mailboxId, async () => (await account(page, mailboxId)).last_error === 'reconnect_required');
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.flow, grant: 'refresh_token', result: 'invalid_grant' }), 'obnova narazila na odvolané přihlášení').toBeGreaterThanOrEqual(1);
        const refreshes = mail.oauth.count({ type: 'token', client: CLIENTS.flow, grant: 'refresh_token' });
        await fetchMail(mailboxId);
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.flow, grant: 'refresh_token' }), 'zahozené přihlášení už nikam nejde').toBe(refreshes);

        let section = await openImport(page);
        let row = mailboxRow(page, mailboxId);
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'reconnect');
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Je potřeba znovu připojit');
        await expect(row.locator('[data-mailbox-connection]')).toHaveText('Přihlášení u Microsoftu přestalo platit (např. změna hesla, odebraný přístup nebo 90 dní bez použití). Připojte schránku znovu.');
        await expect(row.locator('[data-mailbox-last-error]')).toBeHidden();
        await expect(row.locator('[data-action="test"]')).toBeHidden();

        expect((await account(page, mailboxId)).enabled, 'schránka zůstala zapnutá, proto ji karta počítá').toBe(true);
        await failingReaches(page, before.count + 1, 'schránka se počítá mezi nestahující hned');
        const now = await openDashboard(page);
        expect(now.count, 'Přehled počítá i tuto schránku').toBeGreaterThanOrEqual(1);
        const card = page.locator('#dashboard-mailboxes-failing');
        await expect(card).toBeVisible();
        await expect(card.locator('.label')).toHaveText('E-mailové schránky');
        await expect(card.locator('[data-card="mailboxes-failing"]')).toHaveText(String(now.count));
        const text = page.locator('#dashboard-mailboxes-failing-text');
        if (now.count === 1) await expect(text).toHaveText(`Schránka ${mailboxName} nestahuje poštu`);
        else await expect(text).toHaveText(now.count <= 4 ? `${now.count} schránky nestahují poštu` : `${now.count} schránek nestahuje poštu`);
        await expect(card).toHaveAttribute('href', `${origin}/inbox/import#mailboxes`);

        const enNow = await openDashboard(en);
        expect(enNow.count).toBeGreaterThanOrEqual(1);
        const enCard = en.locator('#dashboard-mailboxes-failing');
        await expect(enCard.locator('.label')).toHaveText('Mailboxes');
        if (enNow.count === 1) await expect(en.locator('#dashboard-mailboxes-failing-text')).toHaveText(`Mailbox ${mailboxName} is not fetching mail`);
        else await expect(en.locator('#dashboard-mailboxes-failing-text')).toHaveText(`${enNow.count} mailboxes are not fetching mail`);

        const userMe = user.waitForResponse(`${origin}/api/me`);
        await user.goto('/dashboard');
        const answer = await (await userMe).json() as { meta: Record<string, unknown> };
        expect('mailboxes_failing' in answer.meta, 'uživatel bez správy o schránkách neví').toBe(false);
        await expect(user.locator('[data-card="documents-total"]')).toBeVisible();
        await expect(user.locator('#dashboard-mailboxes-failing')).toBeHidden();

        await card.click();
        await expect(page).toHaveURL(`${origin}/inbox/import#mailboxes`);
        section = page.locator('#mailboxes');
        await expect(section.locator('#mailbox-limits')).toBeVisible();
        row = mailboxRow(page, mailboxId);
        const again = row.locator('[data-action="connect"]');
        await expect(again).toHaveText('Připojit znovu');
        await expect(again).toHaveAccessibleName(`Připojit znovu schránku ${mailboxName}`);
        await guardAccount(page, mailboxId);
        const connecting = await failing(page);
        expect(await signIn(page, () => again.click())).toEqual({ ms_result: 'connected', ms_mailbox: String(mailboxId) });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(`Připojeno jako ${ACCOUNT}, schránka je zapnutá.`);
        await expect(row.locator('[data-mailbox-state]'), 'zapnutá schránka zůstane zapnutá').toHaveText('Zapnuto');
        await expect(row.locator('[data-mailbox-connection]')).toBeHidden();
        await failingReaches(page, connecting.count - 1, 'po připojení je nestahujících o jednu méně');

        const left = await openDashboard(page);
        if (left.count === 0) await expect(card).toBeHidden();
        else await expect(card.locator('[data-card="mailboxes-failing"]')).toHaveText(String(left.count));
    });

    test('SC-218 zrušené přihlášení se vrátí jako „Přihlášení u Microsoftu bylo zrušeno.“; storno souhlasu s kódem AADSTS65004 a chyba AADSTS700016 ukážou svou hlášku a „Kód pro podporu“; výsledek nabídne Připojit znovu, kód se nikdy nevymění a po obnovení stránky výsledek zmizí', async () => {
        const page = admin!;
        const mail = server!;
        await openImport(page);
        const name = uid('Zrušené přihlášení');
        const id = await createMailbox(page, name, CLIENTS.deny);
        const section = await openImport(page);
        const row = mailboxRow(page, id);

        await guardAccount(page, id);
        expect(await signIn(page, () => row.locator('[data-action="connect"]').click())).toEqual({ ms_result: 'ms_cancelled', ms_mailbox: String(id) });
        await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'error');
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText('Přihlášení u Microsoftu bylo zrušeno.');
        await expect(section.locator('#mailbox-ms-result-code')).toBeHidden();
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Nepřipojeno');
        const again = section.locator('#mailbox-ms-result-reconnect');
        await expect(again).toHaveText('Připojit znovu');

        mail.oauth.queueDecision({ error: 'consent_required', description: 'AADSTS65004: the consent was declined at the test server of the scenarios' }, CLIENTS.deny);
        await guardAccount(page, id);
        expect(await signIn(page, () => again.click())).toEqual({ ms_result: 'ms_cancelled', ms_mailbox: String(id), ms_aadsts: '65004' });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText('Přihlášení u Microsoftu bylo zrušeno.');
        await expect(section.locator('#mailbox-ms-result-code')).toHaveText('Kód pro podporu: AADSTS65004');

        mail.oauth.queueDecision({ error: 'invalid_request', description: 'AADSTS700016: an answer of the test server of the scenarios' }, CLIENTS.deny);
        await guardAccount(page, id);
        expect(await signIn(page, () => again.click())).toEqual({ ms_result: 'ms_app_not_found', ms_mailbox: String(id), ms_aadsts: '700016' });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText('Microsoft nenašel aplikaci nebo adresář. Zkontrolujte ID aplikace (klienta) a ID adresáře (tenanta).');
        await expect(section.locator('#mailbox-ms-result-code')).toHaveText('Kód pro podporu: AADSTS700016');
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Nepřipojeno');
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.deny }), 'žádný kód k výměně').toBe(0);

        await page.reload();
        await expect(section.locator('#mailbox-limits')).toBeVisible();
        await expect(section.locator('#mailbox-ms-result [data-result]'), 'výsledek se ukáže jen jednou').toHaveCount(0);
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Nepřipojeno');
        await expect(page).toHaveURL(`${origin}/inbox/import`);
    });

    test('SC-219 návrat s cizím stavem nebo bez zahájeného přihlášení je „zastaralé nebo nepatří k této stránce“ a jeho kód se nikdy nevymění; smazání schránky Microsoft 365 v potvrzení řekne, kde se odebírá souhlas u Microsoftu', async () => {
        const page = admin!;
        const mail = server!;
        await openImport(page);
        const name = uid('Cizí stav');
        const id = await createMailbox(page, name, CLIENTS.state);
        const section = await openImport(page);
        const row = mailboxRow(page, id);
        const stateInvalid = 'Přihlášení u Microsoftu je zastaralé nebo nepatří k této stránce. Zkuste Připojit znovu.';

        mail.oauth.queueDecision('wrong-state', CLIENTS.state);
        await guardAccount(page, id);
        expect(await signIn(page, () => row.locator('[data-action="connect"]').click())).toEqual({ ms_result: 'ms_state_invalid' });
        await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'error');
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(stateInvalid);
        await expect(section.locator('#mailbox-ms-result-actions')).toBeHidden();
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Nepřipojeno');
        expect(mail.oauth.count({ type: 'code', client: CLIENTS.state }), 'testovací server kód vydal').toBe(1);
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.state }), 'kód cizího stavu se nevymění').toBe(0);

        const fake = code('kod');
        expect(await signIn(page, () => page.goto(`/inbox/import/microsoft?code=${fake}&state=${code('stav')}`, { waitUntil: 'commit' }).then(() => undefined))).toEqual({ ms_result: 'ms_state_invalid' });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(stateInvalid);
        expect((await page.content()).includes(fake), 'podvržený kód není na stránce').toBe(false);
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.state })).toBe(0);

        await row.locator('[data-action="delete"]').click();
        await expect(page.locator('#confirm-dialog-message')).toContainText('souhlas u Microsoftu se odebírá v Microsoft Entra');
        await expect(page.locator('#confirm-dialog-message')).toContainText(name);
        await confirmDialog(page);
        await expect(section.locator('#mailbox-message')).toHaveText('Schránka je smazaná.');
        await expect(mailboxRow(page, id)).toHaveCount(0);
    });

    test('SC-220 sdílená schránka přihlášená účtem bez přístupu: na stránce souhlasu se vybere jiný účet, schránka zůstane vypnutá a výsledek i řádek jmenují obě adresy', async () => {
        const page = admin!;
        const mail = server!;
        const section = await openImport(page);
        const name = uid('Sdílená schránka');

        await section.locator('#mailbox-new').click();
        await section.locator('#mailbox-name').fill(name);
        await section.getByLabel('Způsob přihlášení').selectOption('microsoft');
        await section.getByLabel('ID aplikace (klienta)').fill(CLIENTS.shared);
        await section.getByLabel('ID adresáře (tenanta)').fill(SCENARIO_MS_TENANT);
        await section.getByLabel('Adresa schránky (nepovinné)').fill(ACCOUNT);
        await guardForm(section);
        const params = await signIn(page, async () => {
            await section.getByRole('button', { name: 'Uložit a připojit' }).click();
            await page.waitForURL((url) => url.origin === mail.oauth.issuer && url.pathname === '/authorize');
            await page.locator(`input[name="user"][value="${COLLEAGUE}"]`).check();
            await page.locator('button[name="action"][value="allow"]').click();
        });
        const id = Number(params.ms_mailbox);
        expect(params).toEqual({ ms_result: 'connected', ms_mailbox: String(id), ms_test: 'ms_access_denied' });

        await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'connected_off');
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(`Připojeno jako ${COLLEAGUE}, schránka ale zůstala vypnutá: Účet ${COLLEAGUE} nemá přístup ke schránce ${ACCOUNT}. Přístup přes IMAP může mít vypnutý i organizace.`);
        const row = mailboxRow(page, id);
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'off');
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Vypnuto');
        await expect(row.locator('[data-mailbox-account]')).toHaveText(`Schránka ${ACCOUNT} se čte jménem ${COLLEAGUE}`);
        await expect(row.locator('[data-mailbox-target]')).toHaveText(`Microsoft 365 · ${ACCOUNT}`);
        await expect(row.locator('[data-action="connect"]')).toHaveText('Připojit znovu');

        expect(mail.oauth.count({ type: 'consent', client: CLIENTS.shared, user: COLLEAGUE }), 'souhlas dal vybraný účet').toBe(1);
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.shared, grant: 'authorization_code', result: 'ok' })).toBe(1);
        expect(mail.oauth.count({ type: 'access', client: CLIENTS.shared, user: COLLEAGUE, via: 'imap', result: 'invalid_token' }), 'token kolegy sdílenou schránku neotevře').toBeGreaterThanOrEqual(1);
        expect(mail.oauth.count({ type: 'access', client: CLIENTS.shared, result: 'ok' })).toBe(0);
    });

    test('SC-221 anglicky: Save and connect vrátí „Connected as … The mailbox is switched on.“ a řádek „On“ s „Reconnect“; nepřipojená schránka „Not connected“ s „Connect“ a zrušené přihlášení „The Microsoft 365 sign-in was cancelled.“', async () => {
        const en = english!;
        const mail = server!;
        const section = await openImport(en);
        const name = uid('Microsoft 365 invoices');
        await expect(section.locator('#mailbox-ms-result')).toHaveAttribute('aria-live', 'polite');

        await section.locator('#mailbox-new').click();
        await section.locator('#mailbox-name').fill(name);
        await section.getByLabel('Sign-in method').selectOption('microsoft');
        await section.getByLabel('Application (client) ID').fill(CLIENTS.english);
        await section.getByLabel('Directory (tenant) ID').fill(SCENARIO_MS_TENANT);
        await guardForm(section);
        const params = await signIn(en, () => section.getByRole('button', { name: 'Save and connect' }).click());
        const id = Number(params.ms_mailbox);
        expect(params).toEqual({ ms_result: 'connected', ms_mailbox: String(id) });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(`Connected as ${ACCOUNT}. The mailbox is switched on.`);
        const row = mailboxRow(en, id);
        await expect(row.locator('[data-mailbox-state]')).toHaveText('On');
        await expect(row.locator('[data-mailbox-account]')).toHaveText(`Connected as ${ACCOUNT}`);
        await expect(row.locator('[data-action="connect"]')).toHaveText('Reconnect');
        await expect(row.locator('[data-action="connect"]')).toHaveAccessibleName(`Reconnect mailbox ${name}`);

        const denied = uid('Microsoft 365 cancelled');
        const deniedId = await createMailbox(en, denied, CLIENTS.englishDeny);
        await openImport(en);
        const deniedRow = mailboxRow(en, deniedId);
        await expect(deniedRow.locator('[data-mailbox-state]')).toHaveText('Not connected');
        await expect(deniedRow.locator('[data-mailbox-connection]')).toHaveText('The mailbox is not connected to Microsoft 365 yet. Click Connect to sign in.');
        await expect(deniedRow.locator('[data-action="connect"]')).toHaveText('Connect');
        await expect(deniedRow.locator('[data-action="connect"]')).toHaveAccessibleName(`Connect mailbox ${denied}`);
        await guardAccount(en, deniedId);
        expect(await signIn(en, () => deniedRow.locator('[data-action="connect"]').click())).toEqual({ ms_result: 'ms_cancelled', ms_mailbox: String(deniedId) });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText('The Microsoft 365 sign-in was cancelled.');
        await expect(section.locator('#mailbox-ms-result-reconnect')).toHaveText('Reconnect');
        expect(mail.oauth.count({ type: 'token', client: CLIENTS.englishDeny })).toBe(0);
    });

    test('SC-222 Import otevřený na jiné adrese než APP_URL ukáže správnou adresu s odkazem, Připojit ani Uložit a připojit nenabídne a API start odmítne; nic nejde na přihlášení', async ({ browser }) => {
        const scenario = new URL(origin);
        const other = scenario.hostname === 'localhost' ? '127.0.0.1' : scenario.hostname === '127.0.0.1' ? 'localhost' : null;
        test.skip(other === null, 'Jiná adresa téže dev instance je jen localhost ↔ 127.0.0.1.');
        const otherOrigin = `${scenario.protocol}//${other}${scenario.port === '' ? '' : `:${scenario.port}`}`;
        const mail = server!;
        const context = await browser.newContext({ baseURL: otherOrigin, locale: 'cs-CZ', viewport: { width: 1280, height: 800 } });
        const guard = await guardScenarioSignIns(context);
        try {
            await context.addCookies([{ name: 'contexico_locale', value: 'cs', url: otherOrigin }]);
            const page = await context.newPage();
            guards.set(page, guard);
            await loginById(page, runAdmin);
            await openImport(page);
            const name = uid('Jiná adresa');
            const id = await createMailbox(page, name, CLIENTS.origin);
            const section = await openImport(page);

            await expect(section.locator('#mailbox-ms-origin')).toBeVisible();
            await expect(section.locator('#mailbox-ms-origin-text')).toHaveText(`Připojení k Microsoft 365 funguje jen z adresy ${origin}.`);
            await expect(section.locator('#mailbox-ms-origin-link')).toHaveAttribute('href', `${origin}/inbox/import`);
            await expect(mailboxRow(page, id).locator('[data-action="connect"]')).toBeDisabled();
            await section.locator('#mailbox-new').click();
            await section.getByLabel('Způsob přihlášení').selectOption('microsoft');
            await expect(section.getByLabel('Adresa přesměrování'), 'adresa přesměrování z APP_URL, ne z této adresy').toHaveValue(redirectUri);
            await expect(section.locator('#mailbox-save-connect')).toBeDisabled();
            await expect(section.locator('#mailbox-save')).toBeVisible();
            await section.locator('#mailbox-editor').getByRole('button', { name: 'Zrušit' }).click();

            const signIns = mail.oauth.count({ type: 'authorize' });
            await guardAccount(page, id);
            const refused = await api<{ data?: unknown; error: { code: string; app_origin: string } }>(page, 'POST', `/admin/mail-accounts/${id}/microsoft/start`);
            expect(refused.status).toBe(422);
            expect(refused.data.error.code).toBe('ms_wrong_origin');
            expect(refused.data.error.app_origin).toBe(origin);
            expect(refused.data.data).toBeUndefined();
            expect(mail.oauth.count({ type: 'authorize' }), 'nic nešlo na přihlášení').toBe(signIns);
            expect((await api(page, 'DELETE', `/admin/mail-accounts/${id}`)).status).toBe(204);
        } finally {
            await context.close();
        }
    });


    test('SC-223 pojistky scénářů samy: odmítnou skutečný tenant i adresu přihlášení mimo testovací server, prohlížeč nepustí na žádného hostitele Microsoftu a odpověď startu s adresou Microsoftu stránce nedají; nic neodejde na síť', async ({ browser }) => {
        const mail = server!;
        const signInOrigin = new URL(mail.oauth.issuer).origin;
        const port = Number(new URL(signInOrigin).port);
        const testServer = `${signInOrigin}/authorize?client_id=${CLIENTS.flow}&state=pojistka`;
        const microsoft = `https://login.microsoftonline.com/${SCENARIO_MS_TENANT}/oauth2/v2.0/authorize?client_id=${CLIENTS.flow}`;
        expect(() => guardScenarioMailbox({ tenant: SCENARIO_MS_TENANT, signIn: testServer }), 'testovací server tohoto procesu projde').not.toThrow();
        for (const tenant of ['firma.onmicrosoft.com', '00000000-0000-0000-0000-000000000000', 'common', 'scenario.test.firma.cz', '', null]) {
            expect(() => guardScenarioMailbox({ tenant }), `ID adresáře ${JSON.stringify(tenant)}`).toThrow(/Refusing the mailbox of Microsoft 365 with the directory/);
        }
        for (const signIn of [
            microsoft,
            `http://localhost:${port}/authorize?client_id=${CLIENTS.flow}`,
            `http://127.0.0.1:${port + 1}/authorize?client_id=${CLIENTS.flow}`,
            `https://127.0.0.1:${port}/authorize?client_id=${CLIENTS.flow}`,
            `${signInOrigin}/token?client_id=${CLIENTS.flow}`,
            `${signInOrigin}/authorize`,
            'není adresa',
        ]) {
            expect(() => guardScenarioMailbox({ tenant: SCENARIO_MS_TENANT, signIn }), signIn).toThrow(/Refusing the sign-in/);
        }
        expect(() => guardScenarioMailbox({})).toThrow(/needs the directory/);

        let started = '';
        const local = createServer((request, response) => {
            if (request.method === 'POST' && request.url === '/api/admin/mail-accounts/1/microsoft/start') {
                response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ data: { url: started } }));
                return;
            }
            response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end('<!doctype html><title>Pojistka</title><p>Pojistka scénářů</p>');
        });
        await new Promise<void>((resolve) => local.listen(0, '127.0.0.1', resolve));
        const localOrigin = `http://127.0.0.1:${(local.address() as AddressInfo).port}`;
        const hosts = ['login.microsoftonline.com', 'login.microsoft.com', 'outlook.office365.com', 'login.live.com', 'login.windows.net', 'aadcdn.msftauth.net', 'outlook.cloud.microsoft'];
        const context = await browser.newContext();
        const escaped: string[] = [];
        await context.route((url) => hosts.includes(url.hostname), async (route) => {
            escaped.push(new URL(route.request().url()).hostname);
            await route.abort('blockedbyclient');
        });
        const guard = await guardScenarioSignIns(context);
        try {
            const page = await context.newPage();
            await page.goto(localOrigin);
            await expect(page.locator('p')).toHaveText('Pojistka scénářů');
            for (const host of hosts) {
                const reached = await page.evaluate(async (url) => fetch(url, { mode: 'no-cors' }).then(() => true, () => false), `https://${host}/${SCENARIO_MS_TENANT}/oauth2/v2.0/authorize`);
                expect(reached, `${host} se nedosáhne`).toBe(false);
            }
            expect(escaped, 'pojistka prohlížeče zastavila každého hostitele Microsoftu sama').toEqual([]);
            expect(guard.refused).toEqual(hosts.map((host) => `a request to https://${host}/${SCENARIO_MS_TENANT}/oauth2/v2.0/authorize`));

            const start = () => page.evaluate(async () => fetch('/api/admin/mail-accounts/1/microsoft/start', { method: 'POST' }).then((reply) => reply.status, () => 0));
            started = microsoft;
            expect(await start(), 'odpověď startu s adresou Microsoftu stránka nedostane').toBe(0);
            expect(guard.refused).toHaveLength(hosts.length + 1);
            expect(guard.refused.at(-1)).toBe(`Refusing the sign-in at https://login.microsoftonline.com/${SCENARIO_MS_TENANT}/oauth2/v2.0/authorize: scenarios sign in only at the test server of this process, ${signInOrigin}/authorize.`);
            started = testServer;
            expect(await start(), 'adresa testovacího serveru projde').toBe(200);
            expect(guard.refused).toHaveLength(hosts.length + 1);
            expect(escaped).toEqual([]);
            expect(() => guard.check(), 'zaznamenané odmítnutí scénář shodí').toThrow(/The safety catch of the sign-ins refused: a request to https:\/\/login\.microsoftonline\.com\//);
        } finally {
            await context.close();
            await new Promise<void>((resolve) => local.close(() => resolve()));
        }
    });
});
