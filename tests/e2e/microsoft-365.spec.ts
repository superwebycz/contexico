import { execFile } from 'node:child_process';
import path from 'node:path';
import { promisify } from 'node:util';
import type { Locator, Page, Request } from '@playwright/test';
import { test, expect, watch } from './support/fixtures';
import { BASE_URL, MS_REDIRECT_URI, MS_TEST_AUTHORIZE_URL, MS_TEST_IMAP_PORT, MS_TEST_OAUTH_PORT, OTHER_ORIGIN, PASSWORD, ROOT, STATE_DIR, USERS, serverEnv } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { MS_MAIL_SCOPE, mailFixture, startTestMailServer, type TestMailServer, type TestOAuthProvider } from './support/mail-server';
import { code, confirmDialog, uid } from './support/ui';

const CLIENT = '4d2c6b8a-1e3f-4a5b-9c7d-0e1f2a3b4c5d';

const TEXTS = {
    cs: { title: 'Připojení k Microsoft 365', expired: 'Přihlášení do Contexica mezitím vypršelo. Přihlaste se a připojte schránku znovu.', signIn: 'Přihlásit se' },
    en: { title: 'Connecting to Microsoft 365', expired: 'Your Contexico session expired in the meantime. Sign in and connect the mailbox again.', signIn: 'Sign in' },
} as const;

type Answer<T> = { ok: boolean; status: number; data: T };

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

async function mailbox(page: Page): Promise<number> {
    await page.goto('/inbox/import');
    const created = await api<{ data: { id: number } }>(page, 'POST', '/admin/mail-accounts', { name: uid('Návrat M365'), auth: 'microsoft', ms_client_id: CLIENT, ms_tenant: 'return.test' });
    expect(created.status).toBe(201);
    return created.data.data.id;
}

async function startedState(page: Page, id: number): Promise<string> {
    const started = await api<{ data: { url: string } }>(page, 'POST', `/admin/mail-accounts/${id}/microsoft/start`);
    expect(started.status).toBe(200);
    return new URL(started.data.data.url).searchParams.get('state') ?? '';
}

function isImport(request: Request): boolean {
    const url = new URL(request.url());
    return request.isNavigationRequest() && url.pathname === '/inbox/import' && url.searchParams.has('ms_result');
}

test.describe('Microsoft 365: stránka návratu', () => {
    test('M365-01 a return with an error reaches the API with the session, ends as the own code on the page Import, and the same return again is stale', async ({ asAdmin }) => {
        const outside: string[] = [];
        asAdmin.on('request', (request) => {
            if (!request.url().startsWith(BASE_URL)) outside.push(request.url());
        });
        const id = await mailbox(asAdmin);
        const state = await startedState(asAdmin, id);
        const address = `/inbox/import/microsoft?error=consent_required&error_description=${encodeURIComponent('AADSTS65004: User declined to consent to access the app.')}&state=${encodeURIComponent(state)}&iss=${encodeURIComponent('https://login.example.test/v2.0')}&session_state=e2e-session`;

        const completion = asAdmin.waitForRequest((request) => request.url() === `${BASE_URL}/api/admin/mail-accounts/microsoft/complete`);
        const landing = asAdmin.waitForRequest(isImport);
        await asAdmin.goto(address, { waitUntil: 'commit' });
        const complete = await completion;
        const answer = await complete.response();
        expect(answer?.status(), 'Sanctum finds the session: no 401').toBe(200);
        expect(await complete.headerValue('referer')).toBe(`${BASE_URL}/inbox/import/microsoft`);
        expect(complete.postDataJSON()).toEqual({ state, error: 'consent_required', aadsts: 65004 });
        const result = new URL((await landing).url()).searchParams;
        expect(Object.fromEntries(result)).toEqual({ ms_result: 'ms_cancelled', ms_mailbox: String(id), ms_aadsts: '65004' });
        await asAdmin.waitForURL((url) => url.pathname === '/inbox/import');

        const again = asAdmin.waitForRequest(isImport);
        await asAdmin.goto(address, { waitUntil: 'commit' });
        expect(Object.fromEntries(new URL((await again).url()).searchParams)).toEqual({ ms_result: 'ms_state_invalid' });
        await asAdmin.waitForURL((url) => url.pathname === '/inbox/import');

        expect(outside, 'nothing leaves the instance').toEqual([]);
        expect((await api(asAdmin, 'DELETE', `/admin/mail-accounts/${id}`)).status).toBe(204);
    });

    test('M365-02 a return without an answer goes to the page Import as stale without asking the API', async ({ asAdmin }) => {
        const calls: string[] = [];
        asAdmin.on('request', (request) => {
            if (request.url().includes('/microsoft/complete')) calls.push(request.url());
        });
        const landing = asAdmin.waitForRequest(isImport);
        await asAdmin.goto('/inbox/import/microsoft?iss=x', { waitUntil: 'commit' });
        expect(Object.fromEntries(new URL((await landing).url()).searchParams)).toEqual({ ms_result: 'ms_state_invalid' });
        await asAdmin.waitForURL((url) => url.pathname === '/inbox/import');
        expect(calls).toEqual([]);
    });

    for (const locale of ['cs', 'en'] as const) {
        test(`M365-03 (${locale}) an expired session of Contexico shows its message with the sign-in and clears the address, without any redirect`, async ({ page }) => {
            const T = TEXTS[locale];
            await page.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
            const navigations: string[] = [];
            page.on('framenavigated', (frame) => {
                if (frame === page.mainFrame()) navigations.push(frame.url());
            });
            const completion = page.waitForResponse((response) => response.url() === `${BASE_URL}/api/admin/mail-accounts/microsoft/complete`);

            await page.goto('/inbox/import/microsoft?code=e2e-code-M33&state=e2e-state-M33&session_state=e2e');
            expect((await completion).status()).toBe(401);

            await expect(page).toHaveTitle(new RegExp(`^${T.title} – `));
            const status = page.locator('#ms-return-status');
            await expect(status).toHaveAttribute('role', 'status');
            await expect(status).toHaveText(T.expired);
            const signIn = page.getByRole('link', { name: T.signIn });
            await expect(signIn).toBeVisible();
            await expect(signIn).toHaveAttribute('href', `${BASE_URL}/login`);
            expect(page.url()).toBe(`${BASE_URL}/inbox/import/microsoft`);
            expect(await page.evaluate(() => window.location.search)).toBe('');
            expect(navigations.every((url) => new URL(url).pathname === '/inbox/import/microsoft')).toBe(true);
            expect(await page.content()).not.toContain('e2e-code-M33');
        });
    }
});

const LOCALES = ['cs', 'en'] as const;
type Locale = (typeof LOCALES)[number];

const TENANT = 'firma-e2e.test';
const FORM_TENANT = 'vzor-e2e.test';
const ACCOUNT = 'faktury@firma-e2e.test';
const COLLEAGUE = 'kolega@firma-e2e.test';
const FORM_CLIENT = '3c5e7a9b-2d4f-4a6c-8e0b-1d3f5a7c9e2b';
const FLOW: Record<Locale, string> = { cs: '7c1e5a92-3b4d-4f6e-8a1b-2c3d4e5f6a7b', en: '8d2f6b03-4c5e-4a7f-9b2c-3d4e5f6a7b8c' };
const RECONNECT = 'b2d4f6a8-1c3e-4a5b-9d7f-0a1b2c3d4e5f';
const STATE = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
const EXPIRED = '9f8e7d6c-5b4a-4c3d-9e2f-1a0b9c8d7e6f';
const ORIGIN = '6e7f8a9b-0c1d-4e2f-8a3b-4c5d6e7f8a9b';
const DENY = 'e5f6a7b8-9c0d-4e1f-a2b3-c4d5e6f7a8b9';
const SHARED: Record<Locale, string> = { cs: '2f4a6c8e-0b1d-4f3a-9c5e-7a9b1d3f5a7c', en: '5a7c9e1b-3d5f-4b7a-8e0c-2d4f6a8c0e1b' };
const REFUSED: Record<Locale, string> = { cs: '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e', en: '1c2d3e4f-5a6b-4c7d-9e8f-0a1b2c3d4e5f' };
const FORGED = '2d3e4f5a-6b7c-4d8e-8f9a-1b2c3d4e5f6a';
const BACK = '3e4f5a6b-7c8d-4e9f-9a0b-2c3d4e5f6a7b';
const PASSWORD_LOGIN = 'faktury@heslo-e2e.test';
const OTHER_APP = 'https://dms.example.test';

const UI: Record<Locale, {
    method: string; password: string; clientId: string; clientIdHint: string; clientIdError: string; tenant: string; tenantError: string; mailbox: string; redirect: string;
    copy: string; copied: string; saveConnect: string; save: string; connect: string; reconnect: string; on: string; notConnected: string; needsReconnect: string;
    notConnectedHint: string; expiredHint: string; cancelled: string; redirectMismatch: string; appNotFound: string; stateInvalid: string; created: string; folders: string;
    fetching: string; summary: string; deleteConfirm: string; deleted: string; manual: string; off: string; saved: string; signInFailed: string; msServerError: string;
    wrongOrigin: string; httpsRequired: string; changed: string; connectedOffPlain: (reason: string) => string;
    connectedOff: (account: string, reason: string) => string; sharedLine: (mailbox: string, account: string) => string; sharedDenied: (account: string, mailbox: string) => string;
    connected: (account: string) => string; account: (account: string) => string; supportCode: (code: number) => string;
    connectLabel: (name: string) => string; reconnectLabel: (name: string) => string; origin: (origin: string) => string;
}> = {
    cs: {
        method: 'Způsob přihlášení', password: 'Heslo', clientId: 'ID aplikace (klienta)', clientIdHint: 'Najdete ho v Microsoft Entra na stránce Přehled registrace aplikace.',
        clientIdError: 'Zadejte ID aplikace (klienta) z registrace v Microsoft Entra ve tvaru 00000000-0000-0000-0000-000000000000.', tenant: 'ID adresáře (tenanta)',
        tenantError: 'Zadejte ID adresáře (tenanta) ve tvaru 00000000-0000-0000-0000-000000000000, nebo doménu organizace, např. firma.onmicrosoft.com. Hodnoty common, organizations a consumers nejdou použít.',
        mailbox: 'Adresa schránky (nepovinné)', redirect: 'Adresa přesměrování', copy: 'Kopírovat', copied: 'Zkopírováno.', saveConnect: 'Uložit a připojit', save: 'Uložit',
        connect: 'Připojit', reconnect: 'Připojit znovu', on: 'Zapnuto', notConnected: 'Nepřipojeno', needsReconnect: 'Je potřeba znovu připojit',
        notConnectedHint: 'Schránka ještě není připojená k Microsoft 365. Připojte ji tlačítkem Připojit.',
        expiredHint: 'Přihlášení u Microsoftu přestalo platit (např. změna hesla, odebraný přístup nebo 90 dní bez použití). Připojte schránku znovu.',
        cancelled: 'Přihlášení u Microsoftu bylo zrušeno.',
        redirectMismatch: 'Adresa přesměrování v registraci aplikace v Microsoft Entra nesouhlasí s adresou Contexica. Zkopírujte ji z formuláře schránky.',
        appNotFound: 'Microsoft nenašel aplikaci nebo adresář. Zkontrolujte ID aplikace (klienta) a ID adresáře (tenanta).',
        stateInvalid: 'Přihlášení u Microsoftu je zastaralé nebo nepatří k této stránce. Zkuste Připojit znovu.',
        created: 'Schránka je uložená a vypnutá. Připojte ji tlačítkem Připojit.', folders: 'Připojeno, složky:', fetching: 'Stahuje se…', summary: 'zpráv 1, položek 1, chyb 0',
        deleteConfirm: 'souhlas u Microsoftu se odebírá v Microsoft Entra', deleted: 'Schránka je smazaná.', manual: 'docs/administrace.md', off: 'Vypnuto', saved: 'Schránka je uložená.',
        signInFailed: 'Přihlášení u Microsoftu se nepodařilo dokončit. Zkuste schránku připojit znovu.', msServerError: 'Microsoft 365 odpověděl neočekávaně. Zkuste to později.',
        wrongOrigin: 'Připojení k Microsoft 365 funguje jen z adresy, na které Contexico běží podle APP_URL. Otevřete Contexico na této adrese a připojte schránku tam.',
        httpsRequired: 'Schránku Microsoft 365 nejde připojit: adresa Contexica v APP_URL nezačíná https (http jen na tomto počítači: localhost, 127.0.0.1, [::1]). Nastavte APP_URL na adresu https, na které uživatelé Contexico otevírají; postup popisuje příručka správce v kapitole Microsoft 365 a Exchange Online.',
        changed: 'Schránku mezitím změnil někdo jiný, proto se nic neuložilo. Zkontrolujte její aktuální nastavení a zkuste to znovu.',
        connectedOffPlain: (reason) => `Schránka je připojená k Microsoft 365, ale zůstala vypnutá: ${reason}`,
        connectedOff: (account, reason) => `Připojeno jako ${account}, schránka ale zůstala vypnutá: ${reason}`, sharedLine: (mailbox, account) => `Schránka ${mailbox} se čte jménem ${account}`,
        sharedDenied: (account, mailbox) => `Účet ${account} nemá přístup ke schránce ${mailbox}. Přístup přes IMAP může mít vypnutý i organizace.`,
        connected: (account) => `Připojeno jako ${account}, schránka je zapnutá.`, account: (account) => `Připojeno jako ${account}`, supportCode: (number) => `Kód pro podporu: AADSTS${number}`,
        connectLabel: (name) => `Připojit schránku ${name}`, reconnectLabel: (name) => `Připojit znovu schránku ${name}`, origin: (origin) => `Připojení k Microsoft 365 funguje jen z adresy ${origin}.`,
    },
    en: {
        method: 'Sign-in method', password: 'Password', clientId: 'Application (client) ID', clientIdHint: 'Shown on the Overview page of the app registration in the Microsoft Entra admin center.',
        clientIdError: 'Enter the Application (client) ID of the app registration in Microsoft Entra, in the form 00000000-0000-0000-0000-000000000000.', tenant: 'Directory (tenant) ID',
        tenantError: 'Enter the Directory (tenant) ID in the form 00000000-0000-0000-0000-000000000000, or your organisation’s domain, such as company.onmicrosoft.com. The values common, organizations and consumers cannot be used.',
        mailbox: 'Mailbox address (optional)', redirect: 'Redirect URI', copy: 'Copy', copied: 'Copied.', saveConnect: 'Save and connect', save: 'Save',
        connect: 'Connect', reconnect: 'Reconnect', on: 'On', notConnected: 'Not connected', needsReconnect: 'Reconnect needed',
        notConnectedHint: 'The mailbox is not connected to Microsoft 365 yet. Click Connect to sign in.',
        expiredHint: 'The Microsoft 365 sign-in is no longer valid (for example after a password change, removed access or 90 days without use). Reconnect the mailbox.',
        cancelled: 'The Microsoft 365 sign-in was cancelled.',
        redirectMismatch: 'The redirect URI in the Microsoft Entra app registration does not match Contexico’s address. Copy the redirect URI from the mailbox form.',
        appNotFound: 'Microsoft could not find the application or the directory. Check the Application (client) ID and the Directory (tenant) ID.',
        stateInvalid: 'The Microsoft 365 sign-in is out of date or does not belong to this page. Click Reconnect to try again.',
        created: 'The mailbox is saved and switched off. Click Connect to sign in to Microsoft 365.', folders: 'Connected, folders:', fetching: 'Fetching…', summary: 'messages 1, items 1, errors 0',
        deleteConfirm: 'the consent given at Microsoft is revoked in the Microsoft Entra admin center', deleted: 'The mailbox is deleted.', manual: 'docs/administration.md', off: 'Off', saved: 'The mailbox is saved.',
        signInFailed: 'The Microsoft 365 sign-in could not be completed. Try connecting the mailbox again.', msServerError: 'Microsoft 365 answered unexpectedly. Try again later.',
        wrongOrigin: 'Microsoft 365 mailboxes can only be connected from the address set in APP_URL. Open Contexico at that address and connect the mailbox there.',
        httpsRequired: 'The Microsoft 365 mailbox cannot be connected: Contexico’s address in APP_URL does not start with https (http is allowed only on this computer: localhost, 127.0.0.1, [::1]). Set APP_URL to the https address users open Contexico at; the administrator manual explains how in the chapter Microsoft 365 and Exchange Online.',
        changed: 'Someone else changed this mailbox in the meantime, so nothing was saved. Check its current settings and try again.',
        connectedOffPlain: (reason) => `The mailbox is connected to Microsoft 365 but remains switched off: ${reason}`,
        connectedOff: (account, reason) => `Connected as ${account}, but the mailbox remains switched off: ${reason}`, sharedLine: (mailbox, account) => `Mailbox ${mailbox}, signed in as ${account}`,
        sharedDenied: (account, mailbox) => `The account ${account} does not have access to the mailbox ${mailbox}. IMAP access may also be turned off in your organisation.`,
        connected: (account) => `Connected as ${account}. The mailbox is switched on.`, account: (account) => `Connected as ${account}`, supportCode: (number) => `Error code for support: AADSTS${number}`,
        connectLabel: (name) => `Connect mailbox ${name}`, reconnectLabel: (name) => `Reconnect mailbox ${name}`, origin: (origin) => `Microsoft 365 mailboxes can only be connected from ${origin}.`,
    },
};

let mail: TestMailServer & { oauth: TestOAuthProvider };

test.beforeAll(async () => {
    mail = await startTestMailServer({
        port: MS_TEST_IMAP_PORT,
        oauth: {
            port: MS_TEST_OAUTH_PORT,
            redirectUri: MS_REDIRECT_URI,
            users: [ACCOUNT, COLLEAGUE],
            clients: { [FLOW.cs]: 'approve', [FLOW.en]: 'approve', [RECONNECT]: 'approve', [STATE]: 'approve', [EXPIRED]: 'approve', [ORIGIN]: 'approve', [DENY]: 'deny', [SHARED.cs]: 'prompt', [SHARED.en]: 'prompt', [BACK]: 'prompt' },
        },
    });
});

test.afterAll(async () => {
    await mail?.stop();
});

function leaving(page: Page, origin = BASE_URL): string[] {
    const seen: string[] = [];
    page.on('request', (request) => {
        const url = new URL(request.url());
        if (/(^|\.)(microsoftonline|office365|office|microsoft)\.com$/i.test(url.hostname) || (url.origin !== origin && url.origin !== mail.oauth.issuer)) seen.push(request.url());
    });
    return seen;
}

async function openSection(page: Page, locale: Locale): Promise<Locator> {
    await page.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
    await page.goto('/inbox/import');
    const section = page.locator('#mailboxes');
    await expect(section.locator('#mailbox-limits')).toBeVisible();
    return section;
}

function rowOf(section: Locator, name: string): Locator {
    return section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
}

async function createMailbox(page: Page, name: string, client: string, tenant = TENANT): Promise<number> {
    const created = await api<{ data: { id: number } }>(page, 'POST', '/admin/mail-accounts', { name, auth: 'microsoft', ms_client_id: client, ms_tenant: tenant });
    expect(created.status, JSON.stringify(created.data)).toBe(201);
    return created.data.data.id;
}

async function deleteMailbox(page: Page, id: number): Promise<void> {
    expect((await api(page, 'DELETE', `/admin/mail-accounts/${id}`)).status).toBe(204);
}

async function signIn(page: Page, act: () => Promise<void>): Promise<Record<string, string>> {
    const landing = page.waitForRequest(isImport);
    await act();
    const params = Object.fromEntries(new URL((await landing).url()).searchParams);
    await expect(page.locator('#mailbox-ms-result [data-result]')).toBeVisible();
    expect(page.url(), 'the address keeps no answer of the sign-in').toBe(`${BASE_URL}/inbox/import`);
    return params;
}

async function fetchMailbox(id: number): Promise<string> {
    return (await promisify(execFile)('php', ['artisan', 'contexico:mail-fetch', `--mailbox=${id}`], { cwd: ROOT, env: serverEnv(), encoding: 'utf8', timeout: 60_000 })).stdout;
}

async function failing(page: Page): Promise<{ count: number; first: string | null }> {
    const me = await api<{ meta: { mailboxes_failing: { count: number; first: string | null } } }>(page, 'GET', '/me');
    expect(me.status).toBe(200);
    return me.data.meta.mailboxes_failing;
}

test.describe('Microsoft 365: formulář a připojení', () => {
    for (const locale of LOCALES) {
        test(`M365-04 (${locale}) the form of Microsoft 365: the sign-in method, no server and password, the redirect URI to copy, the IDs of the last mailbox and errors at their fields`, async ({ asAdmin }) => {
            const T = UI[locale];
            const seen = leaving(asAdmin);
            await asAdmin.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: BASE_URL });
            await openSection(asAdmin, locale);
            const stored = await createMailbox(asAdmin, uid(`Vzor ${locale}`), FORM_CLIENT, FORM_TENANT);
            const section = await openSection(asAdmin, locale);
            const result = section.locator('#mailbox-ms-result');
            await expect(result).toHaveAttribute('role', 'status');
            await expect(result).toHaveAttribute('aria-live', 'polite');

            await section.locator('#mailbox-new').click();
            const form = section.locator('#mailbox-editor');
            const method = form.getByLabel(T.method);
            await expect(method).toHaveValue('password');
            expect(await method.locator('option').allTextContents()).toEqual([T.password, 'Microsoft 365']);
            await expect(form.locator('#mailbox-server')).toBeVisible();
            await expect(form.locator('#mailbox-password-login')).toBeVisible();
            await expect(form.locator('#mailbox-microsoft')).toBeHidden();
            await expect(form.locator('#mailbox-ms-help')).toBeHidden();
            const login = form.locator('#mailbox-username');
            await login.fill(PASSWORD_LOGIN);

            await method.selectOption('microsoft');
            for (const hidden of ['#mailbox-server', '#mailbox-host', '#mailbox-encryption', '#mailbox-port', '#mailbox-private-network', '#mailbox-password-login', '#mailbox-secret', '#mailbox-help', '#mailbox-test']) {
                await expect(form.locator(hidden), `${hidden} is hidden for Microsoft 365`).toBeHidden();
            }
            await expect(form.locator('#mailbox-microsoft')).toBeVisible();
            const clientId = form.getByLabel(T.clientId);
            const tenant = form.getByLabel(T.tenant);
            await expect(clientId, 'the IDs of the last mailbox of Microsoft 365').toHaveValue(FORM_CLIENT);
            await expect(tenant).toHaveValue(FORM_TENANT);
            await expect(form.getByLabel(T.mailbox), 'the login of the password is not the address of the mailbox').toHaveValue('');
            await expect(clientId).toHaveAccessibleDescription(T.clientIdHint);
            await expect(form.locator('#mailbox-ms-steps li')).toHaveCount(3);
            await expect(form.locator('#mailbox-ms-manual')).toContainText(T.manual);

            const redirect = form.getByLabel(T.redirect);
            await expect(redirect).toHaveValue(MS_REDIRECT_URI);
            await expect(redirect).not.toBeEditable();
            const copied = form.locator('#mailbox-redirect-copied');
            await expect(copied).toHaveAttribute('role', 'status');
            await expect(copied).toHaveAttribute('aria-live', 'polite');
            await expect(copied).toHaveText('');
            await form.getByRole('button', { name: T.copy, exact: true }).click();
            await expect(copied).toHaveText(T.copied);
            expect(await asAdmin.evaluate(() => navigator.clipboard.readText()), 'the redirect URI is in the clipboard').toBe(MS_REDIRECT_URI);
            await expect(form.getByRole('button', { name: T.saveConnect })).toBeVisible();
            await expect(form.locator('#mailbox-save')).toBeHidden();

            await form.locator('#mailbox-name').fill(uid(`Chybná ID ${locale}`));
            await clientId.fill('not-a-guid');
            await tenant.fill('common');
            const signIns = mail.oauth.count({ type: 'authorize' });
            const refused = asAdmin.waitForResponse((response) => response.url() === `${BASE_URL}/api/admin/mail-accounts` && response.request().method() === 'POST');
            await form.getByRole('button', { name: T.saveConnect }).click();
            expect((await refused).status()).toBe(422);
            await expect(clientId).toHaveAttribute('aria-invalid', 'true');
            await expect(form.locator('#mailbox-ms-client-id-error')).toHaveText(T.clientIdError);
            await expect(clientId).toHaveAccessibleDescription(`${T.clientIdError} ${T.clientIdHint}`);
            await expect(tenant).toHaveAttribute('aria-invalid', 'true');
            await expect(form.locator('#mailbox-ms-tenant-error')).toHaveText(T.tenantError);
            expect(mail.oauth.count({ type: 'authorize' }), 'a refused form never goes to the sign-in').toBe(signIns);
            expect(asAdmin.url()).toBe(`${BASE_URL}/inbox/import`);

            await form.getByLabel(T.mailbox).fill(ACCOUNT);
            await method.selectOption('password');
            await expect(form.locator('#mailbox-server')).toBeVisible();
            await expect(form.locator('#mailbox-microsoft')).toBeHidden();
            await expect(login, 'the address of the mailbox of Microsoft 365 is not the login of the password').toHaveValue(PASSWORD_LOGIN);
            await method.selectOption('microsoft');
            await expect(form.getByLabel(T.mailbox)).toHaveValue(ACCOUNT);
            await method.selectOption('password');
            await expect(form.locator('#mailbox-save')).toBeVisible();
            await form.locator('button.secondary').last().click();
            await expect(section.locator('#mailbox-editor')).toHaveCount(0);

            await deleteMailbox(asAdmin, stored);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }

    for (const locale of LOCALES) {
        test(`M365-05 (${locale}) Save and connect (in en by Enter in a field) signs in at the test provider and comes back by itself; the test switches the mailbox on, the row shows the account, a message reaches the Inbox, and no code stays in the address`, async ({ asAdmin }) => {
            test.setTimeout(120_000);
            const T = UI[locale];
            const client = FLOW[locale];
            const seen = leaving(asAdmin);
            const token = code(`M33${locale}`);
            mail.addMessage(mailFixture('preposlana-faktura.eml', token));
            const section = await openSection(asAdmin, locale);
            const name = uid(`Microsoft ${locale}`);

            await section.locator('#mailbox-new').click();
            await section.locator('#mailbox-name').fill(name);
            await section.getByLabel(T.method).selectOption('microsoft');
            await section.getByLabel(T.clientId).fill(client);
            await section.getByLabel(T.tenant).fill(TENANT);

            const authorize = asAdmin.waitForRequest((request) => request.url().startsWith(`${MS_TEST_AUTHORIZE_URL}?`));
            const back = asAdmin.waitForRequest((request) => request.isNavigationRequest() && request.url().startsWith(`${MS_REDIRECT_URI}?`));
            const answers: { status: number; body: string }[] = [];
            await asAdmin.route(`${BASE_URL}/api/admin/mail-accounts/microsoft/complete`, async (route) => {
                const response = await route.fetch();
                answers.push({ status: response.status(), body: await response.text() });
                await route.fulfill({ response });
            });
            const params = await signIn(asAdmin, () => (locale === 'en' ? section.getByLabel(T.tenant).press('Enter') : section.getByRole('button', { name: T.saveConnect }).click()));
            await asAdmin.unrouteAll();

            const asked = new URL((await authorize).url()).searchParams;
            expect(asked.get('client_id')).toBe(client);
            expect(asked.get('redirect_uri')).toBe(MS_REDIRECT_URI);
            expect(asked.get('response_type')).toBe('code');
            expect(asked.get('response_mode')).toBe('query');
            expect(asked.get('code_challenge_method')).toBe('S256');
            expect(asked.get('scope')?.split(' ')).toEqual(expect.arrayContaining([MS_MAIL_SCOPE, 'offline_access', 'openid', 'profile', 'email']));
            expect(asked.get('state')).toMatch(/^[A-Za-z0-9_-]{43}$/);
            const answered = new URL((await back).url()).searchParams;
            const signInCode = answered.get('code') ?? '';
            const state = answered.get('state') ?? '';
            expect(signInCode).not.toBe('');
            expect(state).toBe(asked.get('state'));
            expect(answers.map((answer) => answer.status), 'one completion').toEqual([200]);
            const completed = answers[0].body;
            for (const secret of [signInCode, state]) expect(completed, 'the answer of complete keeps no code and no state').not.toContain(secret);
            expect(completed).not.toMatch(/access_token|refresh_token|verifier/);
            const id = (JSON.parse(completed) as { data: { mailbox: { id: number } } }).data.mailbox.id;
            expect(params).toEqual({ ms_result: 'connected', ms_mailbox: String(id) });

            await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'connected');
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.connected(ACCOUNT));
            await expect(section.locator('#mailbox-ms-result-code')).toBeHidden();
            const row = rowOf(section, name);
            const chip = row.locator('[data-mailbox-state]');
            await expect(chip).toHaveAttribute('data-state', 'on');
            await expect(chip).toHaveText(T.on);
            await expect(row.locator('[data-mailbox-account]')).toHaveText(T.account(ACCOUNT));
            await expect(row.locator('[data-mailbox-target]')).toHaveText(`Microsoft 365 · ${ACCOUNT}`);
            await expect(row.locator('[data-mailbox-connection]')).toBeHidden();
            await expect(row.locator('[data-action="connect"]')).toHaveText(T.reconnect);
            await expect(row.locator('[data-action="connect"]')).toHaveAccessibleName(T.reconnectLabel(name));
            await expect(row.locator('[data-mailbox-fetching]'), 'a connected mailbox is fetched at the next run').toHaveText(T.fetching);

            const html = await asAdmin.content();
            const listed = JSON.stringify((await api(asAdmin, 'GET', '/admin/mail-accounts')).data);
            const stored = await asAdmin.evaluate(() => JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage)]));
            for (const secret of [signInCode, state]) {
                expect(html, 'the page').not.toContain(secret);
                expect(listed, 'the API').not.toContain(secret);
                expect(stored, 'the storage of the browser').not.toContain(secret);
            }
            expect(listed).toContain(ACCOUNT);
            expect(listed).not.toMatch(/access_token|refresh_token/);
            const visited: string[] = [];
            asAdmin.on('framenavigated', (frame) => {
                if (frame === asAdmin.mainFrame()) visited.push(frame.url());
            });
            await asAdmin.goBack();
            await asAdmin.goForward();
            expect(visited.length, 'back and forward again').toBeGreaterThanOrEqual(2);
            for (const url of visited) expect(url, 'the history keeps no answer of the sign-in').toBe(`${BASE_URL}/inbox/import`);

            expect(mail.oauth.count({ type: 'code', client })).toBe(1);
            expect(mail.oauth.count({ type: 'token', client, grant: 'authorization_code', result: 'ok' }), 'one exchange of the code').toBe(1);
            expect(mail.oauth.count({ type: 'token', client, grant: 'refresh_token', result: 'ok' }), 'the test after connecting').toBe(1);
            expect(mail.oauth.count({ type: 'access', client, via: 'imap', result: 'ok' })).toBeGreaterThanOrEqual(1);

            await row.locator('[data-action="test"]').click();
            await expect(row.locator('[data-test-result]')).toContainText(T.folders);
            await expect(row.locator('[data-test-result]')).toContainText('INBOX');
            expect(mail.oauth.count({ type: 'token', client, grant: 'refresh_token', result: 'ok' }), 'Test connection refreshes once').toBe(2);

            expect(await fetchMailbox(id)).toContain(String(id));
            await expect(row.locator('[data-mailbox-fetching]')).toBeHidden({ timeout: 15_000 });
            await expect(row.locator('[data-mailbox-last-run]')).toContainText(T.summary);
            await expect(chip).toHaveText(T.on);
            expect(mail.oauth.count({ type: 'token', client, grant: 'refresh_token', result: 'ok' }), 'the run refreshes once').toBe(3);
            expect(mail.oauth.count({ type: 'token', client, result: 'invalid_grant' }), 'every rotated token was used once only').toBe(0);
            expect(mail.oauth.count({ type: 'revoke', client }), 'no grant was revoked').toBe(0);

            await asAdmin.goto('/inbox');
            const item = asAdmin.locator('#inbox-table tbody tr').filter({ hasText: `${token}-invoice.pdf` });
            await expect(item).toHaveCount(1);
            expect(await item.locator('[data-source-label]').getAttribute('title')).toContain(name);

            await openSection(asAdmin, locale);
            await rowOf(section, name).locator('[data-action="delete"]').click();
            await expect(asAdmin.locator('#confirm-dialog-message')).toContainText(T.deleteConfirm);
            await expect(asAdmin.locator('#confirm-dialog-message')).toContainText(name);
            await confirmDialog(asAdmin);
            await expect(section.locator('#mailbox-message')).toHaveText(T.deleted);
            await expect(rowOf(section, name)).toHaveCount(0);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }

    test('M365-06 a revoked sign-in: the run drops it, the row needs reconnecting, the card of the dashboard shows it to administrators only, and Reconnect brings the mailbox back switched on', async ({ asAdmin, asAlice }) => {
        test.setTimeout(120_000);
        const T = UI.cs;
        const seen = leaving(asAdmin);
        await openSection(asAdmin, 'cs');
        const before = await failing(asAdmin);
        const name = uid('Odvolané přihlášení');
        const id = await createMailbox(asAdmin, name, RECONNECT);
        let section = await openSection(asAdmin, 'cs');
        let row = rowOf(section, name);
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'not_connected');
        await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
        await expect(row.locator('[data-mailbox-connection]')).toHaveText(T.notConnectedHint);
        await expect(row.locator('[data-action="enable"]'), 'only a connected mailbox can be switched on').toBeHidden();
        await expect(row.locator('[data-action="test"]')).toBeHidden();
        const connect = row.locator('[data-action="connect"]');
        await expect(connect).toHaveText(T.connect);
        await expect(connect).toHaveAccessibleName(T.connectLabel(name));
        expect(await signIn(asAdmin, () => connect.click())).toEqual({ ms_result: 'connected', ms_mailbox: String(id) });
        await expect(row.locator('[data-mailbox-state]')).toHaveText(T.on);

        expect(mail.oauth.revoke({ client: RECONNECT }), 'the provider revokes the sign-in').toBeGreaterThan(0);
        await fetchMailbox(id);
        expect(mail.oauth.count({ type: 'token', client: RECONNECT, grant: 'refresh_token', result: 'invalid_grant' })).toBe(1);
        await fetchMailbox(id);
        expect(mail.oauth.count({ type: 'token', client: RECONNECT, grant: 'refresh_token' }), 'a dropped sign-in is never sent to the provider again').toBe(2);

        section = await openSection(asAdmin, 'cs');
        row = rowOf(section, name);
        await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'reconnect');
        await expect(row.locator('[data-mailbox-state]')).toHaveText(T.needsReconnect);
        await expect(row.locator('[data-mailbox-connection]')).toHaveText(T.expiredHint);
        await expect(row.locator('[data-mailbox-last-error]')).toBeHidden();
        await expect(row.locator('[data-action="test"]')).toBeHidden();

        const now = await failing(asAdmin);
        expect(now.count, 'the mailbox counts as failing at once').toBe(before.count + 1);
        const me = asAdmin.waitForResponse(`${BASE_URL}/api/me`);
        await asAdmin.goto('/dashboard');
        await me;
        const card = asAdmin.locator('#dashboard-mailboxes-failing');
        await expect(card).toBeVisible();
        await expect(card.locator('.label')).toHaveText('E-mailové schránky');
        await expect(card.locator('[data-card="mailboxes-failing"]')).toHaveText(String(now.count));
        if (now.count === 1) {
            expect(now.first).toBe(name);
            await expect(asAdmin.locator('#dashboard-mailboxes-failing-text')).toHaveText(`Schránka ${name} nestahuje poštu`);
        } else {
            await expect(asAdmin.locator('#dashboard-mailboxes-failing-text')).toHaveText(now.count <= 4 ? `${now.count} schránky nestahují poštu` : `${now.count} schránek nestahuje poštu`);
        }
        await expect(card).toHaveAttribute('href', `${BASE_URL}/inbox/import#mailboxes`);

        const aliceMe = asAlice.waitForResponse(`${BASE_URL}/api/me`);
        await asAlice.goto('/dashboard');
        const aliceAnswer = await (await aliceMe).json() as { meta: Record<string, unknown> };
        expect(aliceAnswer.meta, 'nobody else learns about mailboxes').not.toHaveProperty('mailboxes_failing');
        await expect(asAlice.locator('[data-card="documents-total"]')).toBeVisible();
        await expect(asAlice.locator('#dashboard-mailboxes-failing')).toBeHidden();

        await card.click();
        await expect(asAdmin).toHaveURL(`${BASE_URL}/inbox/import#mailboxes`);
        section = asAdmin.locator('#mailboxes');
        await expect(section.locator('#mailbox-limits')).toBeVisible();
        row = rowOf(section, name);
        const again = row.locator('[data-action="connect"]');
        await expect(again).toHaveText(T.reconnect);
        await expect(again).toHaveAccessibleName(T.reconnectLabel(name));
        expect(await signIn(asAdmin, () => again.click())).toEqual({ ms_result: 'connected', ms_mailbox: String(id) });
        await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.connected(ACCOUNT));
        await expect(row.locator('[data-mailbox-state]'), 'a switched-on mailbox stays switched on').toHaveText(T.on);
        await expect(row.locator('[data-mailbox-connection]')).toBeHidden();
        expect((await failing(asAdmin)).count).toBe(before.count);

        const meAgain = asAdmin.waitForResponse(`${BASE_URL}/api/me`);
        await asAdmin.goto('/dashboard');
        await meAgain;
        if (before.count === 0) await expect(card).toBeHidden();
        else await expect(card.locator('[data-card="mailboxes-failing"]')).toHaveText(String(before.count));

        await asAdmin.goto('/inbox/import');
        await deleteMailbox(asAdmin, id);
        expect(seen, 'nothing goes to Microsoft').toEqual([]);
    });
    for (const locale of LOCALES) {
        test(`M365-11 (${locale}) a shared mailbox signed in with an account without access: the consent page picks the other account, the mailbox stays switched off and the row and the result name both addresses`, async ({ asAdmin }) => {
            test.setTimeout(60_000);
            const T = UI[locale];
            const client = SHARED[locale];
            const seen = leaving(asAdmin);
            const section = await openSection(asAdmin, locale);
            const name = uid(`Sdílená ${locale}`);

            await section.locator('#mailbox-new').click();
            await section.locator('#mailbox-name').fill(name);
            await section.getByLabel(T.method).selectOption('microsoft');
            await section.getByLabel(T.clientId).fill(client);
            await section.getByLabel(T.tenant).fill(TENANT);
            await section.getByLabel(T.mailbox).fill(ACCOUNT);

            const params = await signIn(asAdmin, async () => {
                await section.getByRole('button', { name: T.saveConnect }).click();
                await asAdmin.waitForURL((url) => url.origin === mail.oauth.issuer && url.pathname === '/authorize');
                await asAdmin.locator(`input[name="user"][value="${COLLEAGUE}"]`).check();
                await asAdmin.locator('button[name="action"][value="allow"]').click();
            });
            const row = rowOf(section, name);
            const id = Number(params.ms_mailbox);
            expect(params).toEqual({ ms_result: 'connected', ms_mailbox: String(id), ms_test: 'ms_access_denied' });

            await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'connected_off');
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.connectedOff(COLLEAGUE, T.sharedDenied(COLLEAGUE, ACCOUNT)));
            await expect(section.locator('#mailbox-ms-result-code')).toBeHidden();
            await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'off');
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.off);
            await expect(row.locator('[data-mailbox-account]')).toHaveText(T.sharedLine(ACCOUNT, COLLEAGUE));
            await expect(row.locator('[data-mailbox-target]')).toHaveText(`Microsoft 365 · ${ACCOUNT}`);
            await expect(row.locator('[data-action="connect"]')).toHaveText(T.reconnect);

            expect(mail.oauth.count({ type: 'consent', client, user: COLLEAGUE })).toBe(1);
            expect(mail.oauth.count({ type: 'code', client, user: COLLEAGUE })).toBe(1);
            expect(mail.oauth.count({ type: 'token', client, grant: 'authorization_code', result: 'ok' })).toBe(1);
            expect(mail.oauth.count({ type: 'access', client, user: COLLEAGUE, via: 'imap', result: 'invalid_token' }), 'the token of the colleague does not open the shared mailbox').toBe(1);
            expect(mail.oauth.count({ type: 'access', client, result: 'ok' })).toBe(0);

            await deleteMailbox(asAdmin, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }
    for (const locale of LOCALES) {
        test(`M365-12 (${locale}) Save and connect whose start is refused after the save keeps the mailbox saved and switched off with the reason and Connect; a refused Connect frees the page again`, async ({ asAdmin }) => {
            const T = UI[locale];
            const seen = leaving(asAdmin);
            const section = await openSection(asAdmin, locale);
            const name = uid(`Odmítnutý start ${locale}`);
            const signIns = mail.oauth.count({ type: 'authorize' });
            const refusal = locale === 'cs'
                ? { code: 'ms_wrong_origin', message: T.wrongOrigin, app_origin: OTHER_APP }
                : { code: 'ms_https_required', message: T.httpsRequired, app_origin: BASE_URL };
            const starts: string[] = [];
            await asAdmin.route(/\/api\/admin\/mail-accounts\/\d+\/microsoft\/start$/, async (route) => {
                starts.push(route.request().url());
                await route.fulfill({ status: 422, json: { message: refusal.message, error: refusal } });
            });

            await section.locator('#mailbox-new').click();
            await section.locator('#mailbox-name').fill(name);
            await section.getByLabel(T.method).selectOption('microsoft');
            await section.getByLabel(T.clientId).fill(REFUSED[locale]);
            await section.getByLabel(T.tenant).fill(TENANT);
            const creation = asAdmin.waitForResponse((response) => response.url() === `${BASE_URL}/api/admin/mail-accounts` && response.request().method() === 'POST');
            await section.getByRole('button', { name: T.saveConnect }).click();
            const created = await creation;
            expect(created.status()).toBe(201);
            const id = ((await created.json()) as { data: { id: number } }).data.id;

            await expect(section.locator('#mailbox-error')).toHaveText(refusal.message);
            expect(starts, 'the start follows the save').toEqual([`${BASE_URL}/api/admin/mail-accounts/${id}/microsoft/start`]);
            await expect(section.locator('#mailbox-editor')).toHaveCount(0);
            await expect(section.locator('#mailbox-message'), 'the mailbox is saved').toHaveText(T.created);
            const row = rowOf(section, name);
            await expect(row.locator('[data-mailbox-state]')).toHaveAttribute('data-state', 'not_connected');
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            await expect(row.locator('[data-action="enable"]')).toBeHidden();
            const connect = row.locator('[data-action="connect"]');
            await expect(connect).toHaveText(T.connect);
            await expect(connect, 'Connect waits until the address is right').toBeDisabled();
            if (locale === 'cs') {
                await expect(section.locator('#mailbox-ms-origin-text')).toHaveText(T.origin(OTHER_APP));
                await expect(section.locator('#mailbox-ms-origin-link')).toHaveAttribute('href', `${OTHER_APP}/inbox/import`);
            } else {
                await expect(section.locator('#mailbox-ms-https')).toHaveText(T.httpsRequired);
            }
            await expect(section.locator('#mailbox-new')).toBeEnabled();
            expect(asAdmin.url()).toBe(`${BASE_URL}/inbox/import`);

            await asAdmin.unrouteAll();
            await asAdmin.route(/\/api\/admin\/mail-accounts\/\d+\/microsoft\/start$/, async (route) => {
                starts.push(route.request().url());
                await route.fulfill({ status: 409, json: { message: T.changed, error: { code: 'mailbox_changed', message: T.changed } } });
            });
            await openSection(asAdmin, locale);
            await expect(connect).toBeEnabled();
            await connect.click();
            await expect(section.locator('#mailbox-error')).toHaveText(T.changed);
            await expect(section.locator('#mailbox-message')).toBeHidden();
            await expect(connect, 'a refused start frees the page').toBeEnabled();
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            expect(starts).toHaveLength(2);
            await asAdmin.unrouteAll();

            expect(mail.oauth.count({ type: 'authorize' }), 'nothing went to the sign-in').toBe(signIns);
            await deleteMailbox(asAdmin, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }
});

test.describe('Microsoft 365: chyby návratu', () => {
    for (const locale of LOCALES) {
        test(`M365-07 (${locale}) a refused sign-in comes back as cancelled; an error of Microsoft with its AADSTS number shows its message and the support code; the result offers Reconnect`, async ({ asAdmin }) => {
            const T = UI[locale];
            const seen = leaving(asAdmin);
            await openSection(asAdmin, locale);
            const name = uid(`Odmítnutí ${locale}`);
            const id = await createMailbox(asAdmin, name, DENY);
            const section = await openSection(asAdmin, locale);
            const row = rowOf(section, name);

            expect(await signIn(asAdmin, () => row.locator('[data-action="connect"]').click())).toEqual({ ms_result: 'ms_cancelled', ms_mailbox: String(id) });
            await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'error');
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.cancelled);
            await expect(section.locator('#mailbox-ms-result-code')).toBeHidden();
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            const again = section.locator('#mailbox-ms-result-reconnect');
            await expect(again).toHaveText(T.reconnect);

            const [aadsts, result, text] = locale === 'cs' ? [50011, 'ms_redirect_mismatch', T.redirectMismatch] : [700016, 'ms_app_not_found', T.appNotFound];
            mail.oauth.queueDecision({ error: 'invalid_request', description: `AADSTS${aadsts}: an answer of the test provider` }, DENY);
            expect(await signIn(asAdmin, () => again.click())).toEqual({ ms_result: result, ms_mailbox: String(id), ms_aadsts: String(aadsts) });
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(text);
            await expect(section.locator('#mailbox-ms-result-code')).toHaveText(T.supportCode(aadsts));
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            expect(mail.oauth.count({ type: 'token', client: DENY }), 'no code to exchange').toBe(0);

            await asAdmin.reload();
            await expect(section.locator('#mailbox-limits')).toBeVisible();
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            await expect(section.locator('#mailbox-ms-result [data-result]'), 'the result shows once only').toHaveCount(0);
            await expect(section.locator('#mailbox-ms-result-actions')).toBeHidden();
            expect(asAdmin.url()).toBe(`${BASE_URL}/inbox/import`);

            await deleteMailbox(asAdmin, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }

    for (const locale of LOCALES) {
        test(`M365-08 (${locale}) a return with a foreign state or with no sign-in started is out of date; its code is never exchanged`, async ({ asAdmin }) => {
            const T = UI[locale];
            const seen = leaving(asAdmin);
            await openSection(asAdmin, locale);
            const name = uid(`Cizí stav ${locale}`);
            const id = await createMailbox(asAdmin, name, STATE);
            const section = await openSection(asAdmin, locale);
            const row = rowOf(section, name);
            const exchanged = mail.oauth.count({ type: 'token', client: STATE });

            mail.oauth.queueDecision('wrong-state', STATE);
            expect(await signIn(asAdmin, () => row.locator('[data-action="connect"]').click())).toEqual({ ms_result: 'ms_state_invalid' });
            await expect(section.locator('#mailbox-ms-result [data-result]')).toHaveAttribute('data-result', 'error');
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.stateInvalid);
            await expect(section.locator('#mailbox-ms-result-actions')).toBeHidden();
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            expect(mail.oauth.count({ type: 'token', client: STATE }), 'the code of a foreign state is never exchanged').toBe(exchanged);

            expect(await signIn(asAdmin, () => asAdmin.goto('/inbox/import/microsoft?code=e2e-code-M33&state=e2e-state-M33', { waitUntil: 'commit' }).then(() => undefined))).toEqual({ ms_result: 'ms_state_invalid' });
            await expect(section.locator('#mailbox-ms-result-text')).toHaveText(T.stateInvalid);
            expect(await asAdmin.content()).not.toContain('e2e-code-M33');

            await deleteMailbox(asAdmin, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }

    test('M365-09 the session of Contexico ends during the sign-in: the return page says so with a link to sign in, stays put, and the code is never exchanged', async ({ asAdmin }) => {
        const seen = leaving(asAdmin);
        await openSection(asAdmin, 'cs');
        const id = await createMailbox(asAdmin, uid('Vypršelá relace'), EXPIRED);
        const started = await api<{ data: { url: string } }>(asAdmin, 'POST', `/admin/mail-accounts/${id}/microsoft/start`);
        expect(started.status).toBe(200);
        await deleteMailbox(asAdmin, id);
        await asAdmin.context().clearCookies();
        await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'cs', url: BASE_URL }]);

        const completion = asAdmin.waitForResponse(`${BASE_URL}/api/admin/mail-accounts/microsoft/complete`);
        await asAdmin.goto(started.data.data.url);
        expect((await completion).status()).toBe(401);
        await expect(asAdmin.locator('#ms-return-status')).toHaveText(TEXTS.cs.expired);
        await expect(asAdmin.getByRole('link', { name: TEXTS.cs.signIn })).toHaveAttribute('href', `${BASE_URL}/login`);
        expect(asAdmin.url()).toBe(MS_REDIRECT_URI);
        expect(mail.oauth.count({ type: 'code', client: EXPIRED })).toBe(1);
        expect(mail.oauth.count({ type: 'token', client: EXPIRED }), 'the code is never exchanged').toBe(0);
        expect(seen, 'nothing goes to Microsoft').toEqual([]);
    });

    for (const locale of LOCALES) {
        test(`M365-13 (${locale}) the page Import trusts no answer in its address: an unknown result, a code or a mailbox that are no numbers show only its own message, a known result its text with the support code and Reconnect`, async ({ asAdmin }) => {
            const T = UI[locale];
            const seen = leaving(asAdmin);
            await openSection(asAdmin, locale);
            const name = uid(`Podvržený návrat ${locale}`);
            const id = await createMailbox(asAdmin, name, FORGED);
            const section = asAdmin.locator('#mailboxes');
            const result = section.locator('#mailbox-ms-result [data-result]');
            const text = section.locator('#mailbox-ms-result-text');
            const supportCode = section.locator('#mailbox-ms-result-code');
            const actions = section.locator('#mailbox-ms-result-actions');
            const open = async (query: Record<string, string>): Promise<void> => {
                await asAdmin.goto(`/inbox/import?${new URLSearchParams(query).toString()}`);
                await expect(section.locator('#mailbox-limits')).toBeVisible();
                await expect(result).toBeVisible();
                expect(asAdmin.url(), 'the address keeps no answer').toBe(`${BASE_URL}/inbox/import`);
            };

            await open({ ms_result: '<img src=x onerror="window.forged=1">', ms_aadsts: 'abc', ms_mailbox: `${id}<b>`, ms_test: 'evil', other: '1' });
            await expect(result).toHaveAttribute('data-result', 'error');
            await expect(text).toHaveText(T.signInFailed);
            await expect(supportCode).toBeHidden();
            await expect(actions).toBeHidden();
            await expect(section.locator('#mailbox-ms-result img')).toHaveCount(0);
            expect(await asAdmin.evaluate(() => 'forged' in window)).toBe(false);

            await open({ ms_result: 'ms_redirect_mismatch', ms_mailbox: String(id), ms_aadsts: '50011' });
            await expect(result).toHaveAttribute('data-result', 'error');
            await expect(text).toHaveText(T.redirectMismatch);
            await expect(supportCode).toHaveText(T.supportCode(50011));
            await expect(section.locator('#mailbox-ms-result-reconnect')).toHaveText(T.reconnect);

            await open({ ms_result: 'ms_cancelled', ms_mailbox: '0', ms_aadsts: '065004' });
            await expect(text).toHaveText(T.cancelled);
            await expect(supportCode).toBeHidden();
            await expect(actions).toBeHidden();

            await open({ ms_result: 'connected', ms_test: 'evil', ms_mailbox: String(id), ms_aadsts: '65004' });
            await expect(result).toHaveAttribute('data-result', 'connected_off');
            await expect(text).toHaveText(T.connectedOffPlain(T.msServerError));
            await expect(supportCode).toBeHidden();

            await asAdmin.reload();
            await expect(section.locator('#mailbox-limits')).toBeVisible();
            await expect(result, 'the result shows once only').toHaveCount(0);

            await deleteMailbox(asAdmin, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        });
    }

    test('M365-14 back from the sign-in page to the page Import kept by the browser frees the page again, and Connect works', async ({ playwright, problems }) => {
        test.setTimeout(60_000);
        const T = UI.cs;
        const browser = await playwright.chromium.launch({ channel: 'chromium', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
        try {
            const context = await browser.newContext({ storageState: path.join(STATE_DIR, 'admin.json'), baseURL: BASE_URL, locale: 'cs-CZ', timezoneId: 'Europe/Prague' });
            const page = await context.newPage();
            await watch(page, problems);
            const seen = leaving(page);
            const section = await openSection(page, 'cs');
            const name = uid('Zpět z přihlášení');
            const id = await createMailbox(page, name, BACK);
            await openSection(page, 'cs');
            const row = rowOf(section, name);
            const connect = row.locator('[data-action="connect"]');
            await expect(connect).toBeEnabled();
            await page.evaluate(() => {
                (window as unknown as { kept: boolean }).kept = true;
            });

            for (const round of [1, 2]) {
                await connect.click();
                await page.waitForURL((url) => url.origin === mail.oauth.issuer && url.pathname === '/authorize');
                await page.goBack({ waitUntil: 'commit' });
                await expect(page).toHaveURL(`${BASE_URL}/inbox/import`);
                expect(await page.evaluate(() => (window as unknown as { kept?: boolean }).kept === true), `round ${round}: the browser kept the page`).toBe(true);
                await expect(connect, `round ${round}: Connect works again`).toBeEnabled();
                await expect(section.locator('#mailbox-new')).toBeEnabled();
                await expect(row.locator('[data-action="edit"]')).toBeEnabled();
                await expect(section.locator('#mailbox-message')).toBeHidden();
                await expect(row.locator('[data-mailbox-state]')).toHaveText(T.notConnected);
            }

            await deleteMailbox(page, id);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
            await context.close();
        } finally {
            await browser.close();
        }
    });
});

test.describe('Microsoft 365: adresa Contexica', () => {
    test('M365-10 Import opened at another address than APP_URL names the right address with a link, offers no Connect, and the API refuses the start', async ({ browser, problems }) => {
        const T = UI.cs;
        const context = await browser.newContext({ locale: 'cs-CZ' });
        const page = await context.newPage();
        await watch(page, problems);
        const seen = leaving(page, OTHER_ORIGIN);
        try {
            await page.goto(`${OTHER_ORIGIN}/login`);
            await page.locator('#email').fill(USERS.admin.email);
            await page.locator('#password').fill(PASSWORD);
            await page.locator('#login-submit').click();
            await page.waitForURL(`${OTHER_ORIGIN}/dashboard`);
            await page.goto(`${OTHER_ORIGIN}/inbox/import`);
            const section = page.locator('#mailboxes');
            await expect(section.locator('#mailbox-limits')).toBeVisible();
            const name = uid('Jiná adresa');
            const id = await createMailbox(page, name, ORIGIN);
            await page.reload();
            await expect(section.locator('#mailbox-limits')).toBeVisible();

            await expect(section.locator('#mailbox-ms-origin')).toBeVisible();
            await expect(section.locator('#mailbox-ms-origin-text')).toHaveText(T.origin(BASE_URL));
            await expect(section.locator('#mailbox-ms-origin-link')).toHaveAttribute('href', `${BASE_URL}/inbox/import`);
            await expect(rowOf(section, name).locator('[data-action="connect"]')).toBeDisabled();
            await section.locator('#mailbox-new').click();
            await section.getByLabel(T.method).selectOption('microsoft');
            await expect(section.getByLabel(T.redirect), 'the redirect URI of APP_URL, not of this address').toHaveValue(MS_REDIRECT_URI);
            await expect(section.locator('#mailbox-save-connect')).toBeDisabled();
            await expect(section.locator('#mailbox-save')).toBeVisible();

            const added = uid('Jiná adresa Enter');
            await section.locator('#mailbox-name').fill(added);
            await section.getByLabel(T.clientId).fill(ORIGIN);
            await section.getByLabel(T.tenant).fill(TENANT);
            const creation = page.waitForResponse((response) => response.url() === `${OTHER_ORIGIN}/api/admin/mail-accounts` && response.request().method() === 'POST');
            await section.locator('#mailbox-name').press('Enter');
            const created = await creation;
            expect(created.status(), 'Enter saves a new mailbox although it cannot be connected here').toBe(201);
            const addedId = ((await created.json()) as { data: { id: number } }).data.id;
            await expect(section.locator('#mailbox-editor')).toHaveCount(0);
            await expect(section.locator('#mailbox-message')).toHaveText(T.created);

            await rowOf(section, name).locator('[data-action="edit"]').click();
            await section.locator('#mailbox-name').fill(`${name} upraveno`);
            const update = page.waitForResponse((response) => response.url() === `${OTHER_ORIGIN}/api/admin/mail-accounts/${id}` && response.request().method() === 'PUT');
            await section.locator('#mailbox-name').press('Enter');
            expect((await update).status(), 'Enter saves an edited mailbox too').toBe(200);
            await expect(section.locator('#mailbox-message')).toHaveText(T.saved);
            await expect(rowOf(section, `${name} upraveno`)).toHaveCount(1);

            const signIns = mail.oauth.count({ type: 'authorize' });
            const refused = await api<{ data?: unknown; error: { code: string; app_origin: string } }>(page, 'POST', `/admin/mail-accounts/${id}/microsoft/start`);
            expect(refused.status).toBe(422);
            expect(refused.data.error.code).toBe('ms_wrong_origin');
            expect(refused.data.error.app_origin).toBe(BASE_URL);
            expect(refused.data.data).toBeUndefined();
            expect(mail.oauth.count({ type: 'authorize' }), 'nothing went to the sign-in').toBe(signIns);

            await deleteMailbox(page, id);
            await deleteMailbox(page, addedId);
            expect(seen, 'nothing goes to Microsoft').toEqual([]);
        } finally {
            await context.close();
        }
    });
});
