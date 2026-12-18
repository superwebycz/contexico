import { execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import type { Locator, Page } from '@playwright/test';
import { test, expect } from './support/fixtures';
import { BASE_URL, ROOT, serverEnv } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { mailFixture, startTestMailServer, type TestMailServer } from './support/mail-server';
import { code, confirmDialog, uid } from './support/ui';

/**
 * Milestone 30, parts A to D, against the test mail server (imapkit in this process on 127.0.0.1). MAIL-01 to MAIL-04
 * (part A): the section Mailboxes of Administration → Import. The administrator adds a mailbox, tests the connection,
 * sees the folders, switches the mailbox on and off and deletes it, in Czech and in English; the password never comes
 * back. Addresses of the local network and this computer need the option of the mailbox, no encryption only to this
 * computer, and the cloud metadata address never connects. MAIL-05 (part B): Fetch now into the Inbox. MAIL-06 (part
 * C): the rule source Sender and the label and detail of items from email. MAIL-07: since milestone 33 the form offers
 * Microsoft 365 as a sign-in method of its own (tests/e2e/microsoft-365.spec.ts); the form of a password shows none of
 * its fields, no field of the sign-in removed on 2026-11-28 comes back, and the API still refuses the former sign-in
 * type m365.
 */

const LOCALES = ['cs', 'en'] as const;
type Locale = (typeof LOCALES)[number];

const TEXTS: Record<Locale, Record<string, string>> = {
    cs: {
        title: 'Import do Příchozích', folderPart: 'Sledovaný adresář', section: 'E-mailové schránky', itemsPart: 'Položky Příchozích', connected: 'Připojeno, složky:',
        created: 'Schránka je uložená a vypnutá. Zapněte ji tlačítkem Zapnout.', on: 'Zapnuto', off: 'Vypnuto', enabled: 'Připojení funguje a schránka je zapnutá.',
        disabled: 'Schránka je vypnutá.', deleted: 'Schránka je smazaná.', secretSet: 'Heslo je nastavené.', limits: 'každých 5 min', empty: 'Žádná e-mailová schránka.',
        local: 'Adresa serveru je v místní síti nebo na tomto počítači.', insecure: 'Bez šifrování jde připojit jen server na tomto počítači', blocked: 'Tato adresa serveru je zakázaná',
        login: 'Server odmítl přihlašovací jméno nebo heslo.', required: 'Zadejte heslo.', saved: 'Schránka je uložená.',
        hint: 'Heslo obsahuje znaky s diakritikou, které některé servery nepřijmou. Použijte heslo aplikace nebo heslo bez diakritiky.',
    },
    en: {
        title: 'Inbox import', folderPart: 'Watched folder', section: 'Mailboxes', itemsPart: 'Inbox items', connected: 'Connected, folders:',
        created: 'The mailbox is saved and switched off. Switch it on with Switch on.', on: 'On', off: 'Off', enabled: 'The connection works and the mailbox is switched on.',
        disabled: 'The mailbox is switched off.', deleted: 'The mailbox is deleted.', secretSet: 'The password is set.', limits: 'every 5 min', empty: 'No mailbox yet.',
        local: 'The server address is in the local network or on this computer.', insecure: 'Without encryption only a server on this computer can be used', blocked: 'This server address is not allowed',
        login: 'The server refused the user name or the password.', required: 'Enter the password.', saved: 'The mailbox is saved.',
        hint: 'The password contains accented characters that some servers do not accept. Use an app password or a password without accents.',
    },
};

let server: TestMailServer;

test.beforeAll(async () => {
    server = await startTestMailServer();
});

test.afterAll(async () => {
    await server?.stop();
});

/**
 * Writes the last error of a mailbox straight into the e2e database, as a run of the scheduler (part B) would.
 */
function setLastError(name: string, error: string): void {
    execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Models\\MailAccount::query()->where("name", ${JSON.stringify(name)})->update(["last_error" => ${JSON.stringify(error)}, "last_error_at" => now()]);`], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' });
}

type Answer<T> = { ok: boolean; status: number; data: T };

/**
 * A request to the API of the application as the signed-in user of the page (window.dms.request).
 */
function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

async function useLocale(page: Page, locale: Locale): Promise<void> {
    await page.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
}

async function openSection(page: Page, locale: Locale): Promise<Locator> {
    await useLocale(page, locale);
    await page.goto('/inbox/import');
    const section = page.locator('#mailboxes');
    await expect(section.locator('#mailbox-limits')).toBeVisible();
    return section;
}

/**
 * Fills the form of a new mailbox for the test server; the port follows the encryption first and is then replaced.
 */
async function fillForm(section: Locator, name: string, options: { host?: string; encryption?: string; local?: boolean; password?: string; target?: TestMailServer } = {}): Promise<void> {
    const target = options.target ?? server;
    await section.locator('#mailbox-new').click();
    await section.locator('#mailbox-name').fill(name);
    await section.locator('#mailbox-host').fill(options.host ?? target.host);
    await section.locator('#mailbox-encryption').selectOption(options.encryption ?? 'none');
    await expect(section.locator('#mailbox-port')).toHaveValue(options.encryption === 'ssl' ? '993' : '143');
    await section.locator('#mailbox-port').fill(String(target.port));
    await section.locator('#mailbox-private-network').setChecked(options.local ?? true);
    await section.locator('#mailbox-username').fill(target.user);
    await section.locator('#mailbox-secret').fill(options.password ?? target.password);
}

test.describe('E-mailové schránky', () => {
    for (const locale of LOCALES) {
        test(`MAIL-01 (${locale}) správce přidá schránku, vyzkouší ji proti testovacímu serveru, zapne, vypne a smaže; heslo se nikdy nevrátí`, async ({ asAdmin }) => {
            const T = TEXTS[locale];
            const section = await openSection(asAdmin, locale);
            await expect(asAdmin.getByRole('heading', { level: 2, name: T.title })).toBeVisible();
            await expect(asAdmin.getByRole('heading', { level: 3, name: T.folderPart })).toBeVisible();
            await expect(section.getByRole('heading', { level: 3, name: T.section })).toBeVisible();
            await expect(asAdmin.getByRole('heading', { level: 3, name: T.itemsPart })).toBeVisible();
            await expect(asAdmin.locator('#inbox-scan')).toBeVisible();
            await expect(section.locator('#mailbox-limits')).toContainText(T.limits);

            const name = uid(`Faktury ${locale}`);
            await fillForm(section, name);
            const tested = asAdmin.waitForResponse((response) => response.url().endsWith('/api/admin/mail-accounts/test'));
            await section.locator('#mailbox-test').click();
            expect((await tested).status()).toBe(200);
            const result = section.locator('#mailbox-test-result');
            await expect(result).toHaveClass(/success/);
            await expect(result).toContainText(T.connected);
            await expect(result).toContainText('INBOX');
            await expect(result).toContainText('Archiv');
            await expect(section.locator('#mailbox-folders option[value="Archiv"]')).toHaveCount(1);
            await section.locator('#mailbox-folder').fill('INBOX');

            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.created);
            const row = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.off);
            await expect(row).toContainText(`${server.user} · ${server.host}:${server.port}`);

            await row.locator('[data-action="edit"]').click();
            await expect(section.locator('#mailbox-secret')).toHaveValue('');
            await expect(section.locator('#mailbox-secret-state')).toContainText(T.secretSet);
            await expect(section.locator('#mailbox-port')).toHaveValue(String(server.port));
            await section.locator('#mailbox-editor button.secondary').last().click();
            await expect(section.locator('#mailbox-editor')).toHaveCount(0);

            expect(await asAdmin.content(), 'the password is not in the page').not.toContain(server.password);
            const listed = await asAdmin.evaluate(async () => JSON.stringify((await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: unknown }> } }).dms.request('GET', '/admin/mail-accounts')).data));
            expect(listed).toContain(name);
            expect(listed, 'the password is not in the API').not.toContain(server.password);

            const before = server.connections();
            await row.locator('[data-action="test"]').click();
            await expect(row.locator('[data-test-result]')).toContainText(T.connected);
            expect(server.connections()).toBeGreaterThan(before);

            await row.locator('[data-action="enable"]').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.enabled);
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.on);
            await expect(row.locator('[data-action="disable"]')).toBeVisible();

            await row.locator('[data-action="disable"]').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.disabled);
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.off);

            await row.locator('[data-action="delete"]').click();
            await confirmDialog(asAdmin);
            await expect(section.locator('#mailbox-message')).toHaveText(T.deleted);
            await expect(row).toHaveCount(0);
        });
    }

    test('MAIL-02 local addresses need the option, no encryption only to this computer, the metadata address never connects, a wrong password is refused', async ({ asAdmin }) => {
        for (const locale of LOCALES) {
            const T = TEXTS[locale];
            const section = await openSection(asAdmin, locale);
            const before = server.connections();

            await fillForm(section, uid(`Bez volby ${locale}`), { local: false });
            await section.locator('#mailbox-test').click();
            await expect(section.locator('#mailbox-test-result')).toHaveClass(/error/);
            await expect(section.locator('#mailbox-test-result')).toContainText(T.local);
            expect(server.connections(), 'nothing connects without the option').toBe(before);

            await section.locator('#mailbox-host').fill('imap.example.test');
            await section.locator('#mailbox-private-network').setChecked(true);
            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-form-error')).toContainText(T.insecure);
            await expect(section.locator('#mailbox-encryption + .field-error')).toContainText(T.insecure);

            await section.locator('#mailbox-host').fill('169.254.169.254');
            await section.locator('#mailbox-encryption').selectOption('ssl');
            await section.locator('#mailbox-test').click();
            await expect(section.locator('#mailbox-test-result')).toContainText(T.blocked);

            await section.locator('#mailbox-host').fill(server.host);
            await section.locator('#mailbox-encryption').selectOption('none');
            await section.locator('#mailbox-port').fill(String(server.port));
            await section.locator('#mailbox-secret').fill('Spatne-heslo-1');
            await section.locator('#mailbox-test').click();
            await expect(section.locator('#mailbox-test-result')).toHaveText(T.login);
            expect(server.connections(), 'only the wrong password reached the server').toBe(before + 1);
            await expect(section.locator('#mailbox-test-hint'), 'no hint for a password in ASCII').toBeHidden();

            await section.locator('#mailbox-secret').fill('Heslo-čšř');
            const accented = asAdmin.waitForResponse((response) => response.url().endsWith('/api/admin/mail-accounts/test'));
            await section.locator('#mailbox-test').click();
            const answer = await (await accented).text();
            await expect(section.locator('#mailbox-test-result')).toHaveText(T.login);
            await expect(section.locator('#mailbox-test-hint'), 'the hint under the error (P0-R4)').toHaveText(T.hint);
            expect(answer, 'the password is not in the answer').not.toContain('Heslo-');

            await section.locator('#mailbox-secret').fill('');
            await section.locator('#mailbox-test').click();
            await expect(section.locator('#mailbox-test-result')).toContainText(T.required);
            await expect(section.locator('#mailbox-secret-state + .field-error')).toContainText(T.required);
        }
        await expect(asAdmin.locator('#mailboxes-table tbody tr').filter({ hasText: 'Bez volby' })).toHaveCount(0);
    });

    test('MAIL-03 the variants of the test server: personal folders only under INBOX., a server without MOVE, UIDPLUS and SASL-IR, and one with UIDPLUS but without MOVE', async ({ asAdmin }) => {
        const usual = await server.capabilities();
        for (const capability of ['MOVE', 'UIDPLUS', 'SASL-IR']) expect(usual, `the usual server announces ${capability}`).toContain(capability);
        const variant = await startTestMailServer({ inboxNamespace: true, move: false, uidplus: false, saslIr: false, folders: ['Archiv', 'Faktury'] });
        const uidplusOnly = await startTestMailServer({ move: false, uidplus: true });
        try {
            const reduced = await variant.capabilities();
            for (const capability of ['MOVE', 'UIDPLUS', 'SASL-IR']) expect(reduced, `the variant announces no ${capability}`).not.toContain(capability);
            const withoutMove = await uidplusOnly.capabilities();
            expect(withoutMove, 'UIDPLUS without MOVE').toContain('UIDPLUS');
            expect(withoutMove, 'UIDPLUS without MOVE').not.toContain('MOVE');

            expect(variant.folders()).toEqual(expect.arrayContaining(['INBOX', 'INBOX.Archiv', 'INBOX.Faktury']));
            const { uid: delivered } = variant.addMessage('From: invoices@acme.example\r\nSubject: Faktura\r\n\r\nText\r\n');
            expect(variant.messages().map((message) => message.uid)).toEqual([delivered]);
            expect(variant.flags(delivered)).toEqual([]);

            await asAdmin.goto('/inbox/import');
            const answer = await asAdmin.evaluate(async (body) => {
                const dms = (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<{ status: number; data: { data: { ok: boolean; folders?: string[] } } }> } }).dms;
                const r = await dms.request('POST', '/admin/mail-accounts/test', body);
                return { status: r.status, data: r.data.data };
            }, { host: variant.host, port: variant.port, encryption: 'none', private_network: true, username: variant.user, secret: variant.password, folder: 'INBOX.Faktury' });
            expect(answer.status).toBe(200);
            expect(answer.data.ok).toBe(true);
            expect(answer.data.folders).toEqual(expect.arrayContaining(['INBOX', 'INBOX.Archiv', 'INBOX.Faktury']));
            expect(variant.flags(delivered), 'a test reads no message and sets no flag').toEqual([]);
        } finally {
            await variant.stop();
            await uidplusOnly.stop();
        }
    });

    for (const locale of LOCALES) {
        test(`MAIL-04 (${locale}) the hint to a password with accents under every refused login: the row test, switching on, the state of the row and saving`, async ({ asAdmin }) => {
            const T = TEXTS[locale];
            let section = await openSection(asAdmin, locale);
            const name = uid(`Diakritika ${locale}`);
            await fillForm(section, name, { password: 'Heslo-čšř' });
            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.created);
            let row = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });

            await row.locator('[data-action="test"]').click();
            await expect(row.locator('[data-test-result]')).toHaveText(T.login);
            await expect(row.locator('[data-test-hint]')).toHaveText(T.hint);

            await row.locator('[data-action="enable"]').click();
            await expect(section.locator('#mailbox-error')).toHaveText(T.login);
            await expect(section.locator('#mailbox-error-hint')).toHaveText(T.hint);
            await expect(row.locator('[data-mailbox-state]')).toHaveText(T.off);

            setLastError(name, 'login_failed');
            section = await openSection(asAdmin, locale);
            row = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
            await expect(row.locator('[data-mailbox-last-error]')).toContainText(T.login);
            await expect(row.locator('[data-mailbox-hint]')).toHaveText(T.hint);

            await row.locator('[data-action="edit"]').click();
            await section.locator('#mailbox-secret').fill(server.password);
            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.saved);
            await expect(row.locator('[data-mailbox-last-error]')).toContainText(T.login);
            await expect(row.locator('[data-mailbox-hint]'), 'the stored password has no accents any more').toBeHidden();

            await row.locator('[data-action="enable"]').click();
            await expect(section.locator('#mailbox-message')).toHaveText(T.enabled);
            await expect(section.locator('#mailbox-error-hint')).toBeHidden();

            await row.locator('[data-action="edit"]').click();
            await section.locator('#mailbox-secret').fill('Heslo-čšř');
            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-form-error')).toHaveText(T.login);
            await expect(section.locator('#mailbox-form-hint')).toHaveText(T.hint);
            await section.locator('#mailbox-editor button.secondary').last().click();

            await row.locator('[data-action="test"]').click();
            await expect(row.locator('[data-test-result]')).toContainText(T.connected);
            await expect(row.locator('[data-test-hint]'), 'the accented password was not saved').toBeHidden();

            await row.locator('[data-action="delete"]').click();
            await confirmDialog(asAdmin);
            await expect(section.locator('#mailbox-message')).toHaveText(T.deleted);
            await expect(row).toHaveCount(0);
        });
    }
});

// Milník 30, část B: Stáhnout nyní je jen razítko; e2e nemá plánovač, proto stažení spustí příkaz contexico:mail-fetch
// se schránkou testu (jako scénáře, T16) a stránka výsledek uvidí sama při čtení seznamu po 5 s.

const FETCH_TEXTS: Record<Locale, Record<string, string>> = {
    cs: {
        fetch: 'Stáhnout nyní', requested: 'Schránka se stáhne do minuty při dalším běhu plánovače.', fetching: 'Stahuje se…', scheduler: 'Plánovač zřejmě neběží',
        finished: 'Stažení je dokončené.', summary: 'zpráv 2, položek 2, chyb 1', failed: 'Chyba', unsupported: 'Nepovolený typ souboru', source: 'Zdroj',
        unreachable: 'Server je nedostupný', area: 'E-mailové schránky', warning: 'varování', lastFetch: 'Poslední stažení e-mailu',
    },
    en: {
        fetch: 'Fetch now', requested: 'The mailbox is fetched within a minute, at the next run of the scheduler.', fetching: 'Fetching…', scheduler: 'The scheduler does not seem to be running',
        finished: 'The fetch has finished.', summary: 'messages 2, items 2, errors 1', failed: 'Error', unsupported: 'File type not allowed', source: 'Source',
        unreachable: 'The server cannot be reached', area: 'Mailboxes', warning: 'warning', lastFetch: 'Last fetch from mailboxes',
    },
};

/**
 * One run of the fetch of the mailbox $id against the e2e database, as the scheduler would start it. Asynchronous: the
 * test mail server runs in this process and must answer while the command runs.
 */
async function fetchMailbox(id: string): Promise<string> {
    return (await promisify(execFile)('php', ['artisan', 'contexico:mail-fetch', `--mailbox=${id}`], { cwd: ROOT, env: serverEnv(), encoding: 'utf8', timeout: 60_000 })).stdout;
}

test.describe('Stahování do Příchozích', () => {
    for (const locale of LOCALES) {
        test(`MAIL-05 (${locale}) Stáhnout nyní: dvě PDF bez loga, podvržený soubor jako chybová položka bez Zopakovat, zpráva přesunutá, text zůstal; Doctor a chyba serveru`, async ({ asAdmin }) => {
            test.setTimeout(180_000);
            const T = { ...TEXTS[locale], ...FETCH_TEXTS[locale] };
            const mail = await startTestMailServer();
            let running = true;
            try {
                const token = code(`M5${locale}`);
                const invoice = mail.addMessage(mailFixture('dve-pdf-a-logo.eml', token));
                const spoofed = mail.addMessage(mailFixture('podvrzene-pdf.eml', token));
                const text = mail.addMessage(mailFixture('jen-text.eml', token));

                let section = await openSection(asAdmin, locale);
                const name = uid(`Doklady ${locale}`);
                await fillForm(section, name, { target: mail });
                await section.locator('#mailbox-save').click();
                await expect(section.locator('#mailbox-message')).toHaveText(T.created);
                const row = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
                await expect(row.locator('[data-action="fetch"]'), 'a switched-off mailbox is not fetched').toBeHidden();
                await row.locator('[data-action="enable"]').click();
                await expect(section.locator('#mailbox-message')).toHaveText(T.enabled);
                const id = String(await row.getAttribute('data-mailbox'));

                const stamped = asAdmin.waitForResponse((response) => response.url().endsWith(`/api/admin/mail-accounts/${id}/fetch`));
                await row.locator('[data-action="fetch"]').click();
                expect((await stamped).status()).toBe(202);
                await expect(section.locator('#mailbox-message')).toHaveText(T.requested);
                await expect(row.locator('[data-mailbox-fetching]')).toHaveText(T.fetching);
                await expect(row.locator('[data-action="fetch"]')).toBeDisabled();
                await expect(section.locator('#mailbox-scheduler'), 'the e2e has no scheduler and the page says so').toContainText(T.scheduler);
                expect(mail.messages().map((message) => message.uid), 'the button only stamps the request').toEqual([invoice.uid, spoofed.uid, text.uid]);

                expect(await fetchMailbox(id)).toContain(id);
                await expect(row.locator('[data-mailbox-fetching]')).toBeHidden({ timeout: 15_000 });
                await expect(section.locator('#mailbox-message')).toHaveText(T.finished);
                await expect(section.locator('#mailbox-scheduler')).toBeHidden();
                await expect(row.locator('[data-mailbox-last-run]')).toContainText(T.summary);
                await expect(row.locator('[data-mailbox-state]')).toHaveText(T.on);

                expect(mail.folders()).toContain('Contexico/Processed');
                expect(mail.messages().map((message) => message.uid), 'only the message without an attachment stays in INBOX').toEqual([text.uid]);
                expect(mail.flags(text.uid), 'and stays unread').toEqual([]);
                const processed = mail.messages('Contexico/Processed');
                expect(processed, 'both messages with items were moved with MOVE').toHaveLength(2);
                for (const message of [...processed, ...mail.messages()]) expect(message.flags, 'nothing is ever marked for deletion').not.toContain('\\Deleted');

                await asAdmin.goto('/inbox');
                const items = asAdmin.locator('#inbox-table tbody tr').filter({ hasText: token });
                await expect(items).toHaveCount(2);
                await expect(items.filter({ hasText: `${token}-faktura-1.pdf` })).toHaveCount(1);
                await expect(items.filter({ hasText: `${token}-faktura-2.pdf` })).toHaveCount(1);
                await expect(asAdmin.locator('#inbox-table tbody tr').filter({ hasText: 'logo.png' }), 'the logo the HTML refers to is left out').toHaveCount(0);

                await asAdmin.locator('#inbox-status').selectOption('failed');
                const failedItem = asAdmin.locator('#inbox-table tbody tr').filter({ hasText: `${token}-podvrh.pdf` });
                await expect(failedItem).toHaveCount(1);
                await expect(failedItem.locator('.badge[data-status="failed"]')).toHaveText(T.failed);
                await failedItem.getByRole('link', { name: `${token}-podvrh.pdf` }).click();
                await expect(asAdmin.locator('#inbox-status-badge')).toHaveText(T.failed);
                await expect(asAdmin.locator('#inbox-details').getByRole('button', { name: locale === 'cs' ? 'Zopakovat' : 'Retry' }), 'a failed item from email is never retried').toHaveCount(0);
                await expect(asAdmin.locator('#inbox-details a.btn'), 'and has no file to download').toBeHidden();

                section = await openSection(asAdmin, locale);
                const failedRow = asAdmin.locator('#inbox-failed tbody tr').filter({ hasText: `${token}-podvrh.pdf` });
                await expect(asAdmin.locator('#inbox-failed thead')).toContainText(T.source);
                await expect(failedRow.locator('[data-source]')).toHaveText(name);
                await expect(failedRow.locator('[data-origin]')).toHaveText(`dodavatel@example.test · Podvrh ${token}`);
                await expect(failedRow).toContainText(T.unsupported);
                await expect(failedRow.getByRole('button')).toHaveCount(0);

                await asAdmin.goto('/system');
                const doctorRow = asAdmin.locator('#system-checks tr[data-check="mailboxes"]');
                await expect(doctorRow.locator('td').first()).toHaveText(T.area);
                await expect(asAdmin.locator('#system-last-mail dt')).toHaveText(T.lastFetch);
                await expect(asAdmin.locator('#system-checks tr').last(), 'Archiv stays last').toHaveAttribute('data-check', 'archive_check');

                await mail.stop();
                running = false;
                section = await openSection(asAdmin, locale);
                const stoppedRow = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
                await stoppedRow.locator('[data-action="fetch"]').click();
                await expect(stoppedRow.locator('[data-mailbox-fetching]')).toBeVisible();
                await fetchMailbox(id);
                await expect(stoppedRow.locator('[data-mailbox-last-error]')).toContainText(T.unreachable, { timeout: 15_000 });
                await expect(stoppedRow.locator('[data-mailbox-state]')).toHaveText(locale === 'cs' ? 'Chyba' : 'Error');

                await asAdmin.goto('/system');
                await expect(doctorRow, 'an error of a mailbox is a warning, never an error').toHaveAttribute('data-check-status', 'warning');
                await expect(doctorRow.locator('.badge')).toHaveText(T.warning);

                section = await openSection(asAdmin, locale);
                const offRow = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
                await offRow.locator('[data-action="fetch"]').click();
                await expect(offRow.locator('[data-mailbox-fetching]')).toBeVisible();
                await offRow.locator('[data-action="disable"]').click();
                await expect(section.locator('#mailbox-message')).toHaveText(T.disabled);
                await expect(offRow.locator('[data-mailbox-fetching]'), 'a switched-off mailbox is never fetched, so it is not shown as being fetched').toBeHidden();
                section = await openSection(asAdmin, locale);
                await expect(section.locator('#mailboxes-table tbody tr').filter({ hasText: name }).locator('[data-mailbox-fetching]'), 'nor after a reload').toBeHidden();
                await expect(section.locator('#mailbox-fetch-waiting')).toBeHidden();
                await section.locator('#mailboxes-table tbody tr').filter({ hasText: name }).locator('[data-action="delete"]').click();
                await confirmDialog(asAdmin);
                await expect(section.locator('#mailbox-message')).toHaveText(T.deleted);
            } finally {
                if (running) await mail.stop();
            }
        });
    }
});

// Milník 30, část C: pravidlo podle odesílatele (nový zdroj v editoru, uložení, Vyzkoušet s polem Odesílatel), štítek
// položky z e-mailu v Příchozích a řádky zprávy v detailu, i po smazání schránky (název zůstane).

const RULE_TEXTS: Record<Locale, Record<string, string>> = {
    cs: {
        sender: 'Odesílatel', senderHint: 'Celá adresa, nebo doména se zavináčem', mailOnly: 'Pravidlo jen pro e-mail: přidejte podmínku Schránka.',
        save: 'Uložit pravidlo', edit: 'Upravit', cancel: 'Zrušit', delete: 'Smazat', label: 'E-mail: ', mailboxTitle: 'Schránka: ', byRule: 'Navrženo pravidlem ',
        senderRow: 'Odesílatel', forwardedRow: 'Přeposlal', subjectRow: 'Předmět', dateRow: 'Datum zprávy', mailboxRow: 'Schránka',
    },
    en: {
        sender: 'Sender', senderHint: 'A whole address, or a domain with @', mailOnly: 'A rule only for items from a mailbox: add a Mailbox condition.',
        save: 'Save rule', edit: 'Edit', cancel: 'Cancel', delete: 'Delete', label: 'Email: ', mailboxTitle: 'Mailbox: ', byRule: 'Suggested by the rule ',
        senderRow: 'Sender', forwardedRow: 'Forwarded by', subjectRow: 'Subject', dateRow: 'Message date', mailboxRow: 'Mailbox',
    },
};

test.describe('Pravidla a štítek položek z e-mailu', () => {
    for (const locale of LOCALES) {
        test(`MAIL-06 (${locale}) pravidlo podle odesílatele v editoru a ve Vyzkoušet, štítek a detail přeposlané faktury i po smazání schránky`, async ({ asAdmin }) => {
            test.setTimeout(180_000);
            const T = { ...TEXTS[locale], ...RULE_TEXTS[locale] };
            const mail = await startTestMailServer();
            try {
                const token = code(`M6${locale}`);
                mail.addMessage(mailFixture('preposlana-faktura.eml', token));
                const ruleName = uid(`Odesílatel ${locale}`);

                await useLocale(asAdmin, locale);
                await asAdmin.goto('/classification-rules');
                await expect(asAdmin.locator('#rules-help')).toContainText(T.mailOnly);
                await asAdmin.locator('#rule-new').click();
                await asAdmin.locator('#rule-name').fill(ruleName);
                const condition = asAdmin.locator('#rule-editor .condition').first();
                await expect(condition.locator('[data-source-hint]')).toBeHidden();
                await expect(condition.locator('textarea'), 'without a hint the value has no description').not.toHaveAttribute('aria-describedby');
                await condition.locator('select').nth(0).selectOption({ label: T.sender });
                await expect(condition.locator('[data-source-hint]')).toContainText(T.senderHint);
                await expect(condition.locator('textarea'), 'the hint describes the value of the condition').toHaveAccessibleDescription(new RegExp(T.senderHint));
                await condition.locator('textarea').fill('invoices@acme.example');
                await asAdmin.locator('#rule-type').selectOption({ label: 'Faktura' });
                await asAdmin.getByRole('button', { name: T.save }).click();
                const ruleRow = asAdmin.locator('#rules-table tbody tr').filter({ hasText: ruleName });
                await expect(ruleRow).toHaveCount(1);
                await ruleRow.getByRole('button', { name: T.edit }).click();
                await expect(asAdmin.locator('#rule-editor .condition select').first(), 'the saved rule keeps the source').toHaveValue('sender');
                await asAdmin.locator('#rule-editor').getByRole('button', { name: T.cancel }).click();

                await asAdmin.locator('#test-sender').fill('Acme <invoices@acme.example>');
                await asAdmin.locator('#test-run').click();
                await expect(asAdmin.locator('#test-result tr').filter({ hasText: ruleName }), 'a sender alone is enough for the test tool').toHaveAttribute('data-result', 'matched');
                await asAdmin.locator('#test-sender').fill('"invoices@acme.example" <x@evil.test>');
                await asAdmin.locator('#test-run').click();
                await expect(asAdmin.locator('#test-result tr').filter({ hasText: ruleName }), 'a forged name with another address does not fulfil the rule').toHaveAttribute('data-result', 'not_matched');

                const rules = await api<{ data: { name: string; document_type: { id: number } }[] }>(asAdmin, 'GET', '/classification-rules');
                const typeId = rules.data.data.find((rule) => rule.name === ruleName)?.document_type.id;
                const extra: Record<string, number> = {};
                for (const source of ['subject', 'mail_account'] as const) {
                    const created = await api<{ data: { id: number } }>(asAdmin, 'POST', '/classification-rules', { name: `${ruleName} ${source}`, enabled: true, document_type_id: typeId, conditions: [{ source, operator: 'contains_any', value: token, negate: false }] });
                    expect(created.status, `the rule on the ${source}: ${JSON.stringify(created.data)}`).toBe(201);
                    extra[source] = created.data.data.id;
                }
                const testResult = (source: string): Locator => asAdmin.locator('#test-result tr').filter({ hasText: `${ruleName} ${source}` });
                await asAdmin.locator('#test-sender').fill('');
                await asAdmin.locator('#test-subject').fill(`Objednávka ${token}`);
                await asAdmin.locator('#test-run').click();
                await expect(testResult('subject'), 'a subject alone is enough for the test tool').toHaveAttribute('data-result', 'matched');
                await expect(testResult('mail_account'), 'the subject is not the mailbox').toHaveAttribute('data-result', 'not_matched');
                await asAdmin.locator('#test-subject').fill('');
                await asAdmin.locator('#test-mailbox').fill(`Sklad ${token}`);
                await asAdmin.locator('#test-run').click();
                await expect(testResult('mail_account'), 'a mailbox alone is enough for the test tool').toHaveAttribute('data-result', 'matched');
                await expect(testResult('subject'), 'the mailbox is not the subject').toHaveAttribute('data-result', 'not_matched');
                for (const id of Object.values(extra)) expect((await api(asAdmin, 'DELETE', `/classification-rules/${id}`)).status).toBe(204);

                let section = await openSection(asAdmin, locale);
                const name = uid(`Pravidla ${locale}`);
                await fillForm(section, name, { target: mail });
                await section.locator('#mailbox-save').click();
                await expect(section.locator('#mailbox-message')).toHaveText(T.created);
                const row = section.locator('#mailboxes-table tbody tr').filter({ hasText: name });
                await row.locator('[data-action="enable"]').click();
                await expect(section.locator('#mailbox-message')).toHaveText(T.enabled);
                const id = String(await row.getAttribute('data-mailbox'));
                expect(await fetchMailbox(id)).toContain(id);

                await asAdmin.goto('/inbox');
                const item = asAdmin.locator('#inbox-table tbody tr').filter({ hasText: `${token}-invoice.pdf` });
                await expect(item).toHaveCount(1);
                const label = item.locator('[data-source-label]');
                await expect(label, 'refinement 7: the sender and the subject of the forwarded message').toHaveText(`${T.label}invoices@acme.example · Invoice INV-2026-001 ${token}`);
                expect(await label.getAttribute('title')).toContain(`${T.mailboxTitle}${name}`);
                await expect(item.locator('.suggestion-chip'), 'the rule on the sender suggested the type').toHaveAttribute('title', `${T.byRule}${ruleName}`);

                await item.getByRole('link', { name: `${token}-invoice.pdf` }).click();
                const detailUrl = asAdmin.url();
                const details = asAdmin.locator('#inbox-details');
                for (const text of [T.senderRow, T.forwardedRow, T.subjectRow, T.dateRow, T.mailboxRow]) await expect(details.locator('dt').filter({ hasText: text }).first()).toBeVisible();
                await expect(asAdmin.locator('#inbox-mail-sender')).toHaveText('Acme <invoices@acme.example>');
                await expect(asAdmin.locator('#inbox-mail-forwarded')).toHaveText('kolega@example.test');
                await expect(asAdmin.locator('#inbox-mail-subject')).toHaveText(`Invoice INV-2026-001 ${token}`);
                const date = await asAdmin.evaluate(() => new Date('2026-11-24T15:00:00.000000Z').toLocaleString(document.documentElement.lang));
                await expect(asAdmin.locator('#inbox-mail-date'), 'the Date header of the forwarded message').toHaveText(date);
                await expect(asAdmin.locator('#inbox-mail-mailbox')).toHaveText(name);

                section = await openSection(asAdmin, locale);
                await section.locator('#mailboxes-table tbody tr').filter({ hasText: name }).locator('[data-action="delete"]').click();
                await confirmDialog(asAdmin);
                await expect(section.locator('#mailbox-message')).toHaveText(T.deleted);
                await asAdmin.goto(detailUrl);
                await expect(asAdmin.locator('#inbox-mail-mailbox'), 'the detail keeps the name of the deleted mailbox').toHaveText(name);
                await asAdmin.goto('/inbox');
                expect(await asAdmin.locator('#inbox-table tbody tr').filter({ hasText: `${token}-invoice.pdf` }).locator('[data-source-label]').getAttribute('title'), 'and so does the label').toContain(`${T.mailboxTitle}${name}`);

                await asAdmin.goto('/classification-rules');
                await asAdmin.locator('#rules-table tbody tr').filter({ hasText: ruleName }).getByRole('button', { name: T.delete }).click();
                await confirmDialog(asAdmin);
                await expect(asAdmin.locator('#rules-table tbody tr').filter({ hasText: ruleName })).toHaveCount(0);
            } finally {
                await mail.stop();
            }
        });
    }
});

const M365_TEXTS: Record<Locale, Record<string, string>> = {
    cs: { username: 'Přihlašovací jméno', secret: 'Heslo', passwordHint: 'Heslo se uloží šifrovaně a už se nikdy neukáže.', gmail: 'heslo aplikace', method: 'Způsob přihlášení', password: 'Heslo' },
    en: { username: 'User name', secret: 'Password', passwordHint: 'The password is stored encrypted and never shown again.', gmail: 'an app password', method: 'Sign-in method', password: 'Password' },
};

const REMOVED_M365_FIELDS = ['#mailbox-m365', '#mailbox-m365-server', '#mailbox-tenant', '#mailbox-client', '#mailbox-secret-expires', '#mailbox-help-m365', '#mailbox-address-hint'];

test.describe('Microsoft 365', () => {
    for (const locale of LOCALES) {
        test(`MAIL-07 (${locale}) the form offers Microsoft 365 only as a sign-in method of its own: a password form shows none of its fields and no field removed in milestone 31 comes back; the API still refuses the former sign-in type m365 and saves nothing`, async ({ asAdmin }) => {
            const T = { ...TEXTS[locale], ...M365_TEXTS[locale] };
            const sent: string[] = [];
            asAdmin.on('request', (request) => {
                if (request.url().endsWith('/api/admin/mail-accounts/test') || /microsoftonline|office365/.test(request.url())) sent.push(request.url());
            });
            const section = await openSection(asAdmin, locale);

            await section.locator('#mailbox-new').click();
            const form = section.locator('#mailbox-editor');
            const method = form.getByLabel(T.method);
            await expect(method, 'the choice of the sign-in method').toBeVisible();
            await expect(method).toHaveValue('password');
            expect(await method.locator('option').evaluateAll((options) => options.map((option) => [(option as HTMLOptionElement).value, option.textContent?.trim()]))).toEqual([['password', T.password], ['microsoft', 'Microsoft 365']]);
            await expect(form.locator('#mailbox-server')).toBeVisible();
            await expect(form.locator('#mailbox-host')).toBeVisible();
            await expect(form.locator('#mailbox-microsoft'), 'no field of Microsoft 365 before it is chosen').toBeHidden();
            await expect(form.locator('#mailbox-ms-help')).toBeHidden();
            for (const removed of REMOVED_M365_FIELDS) await expect(form.locator(removed), `${removed} is gone`).toHaveCount(0);
            await expect(form.locator('label[for="mailbox-username"]')).toHaveText(T.username);
            await expect(form.locator('label[for="mailbox-secret"]')).toHaveText(T.secret);
            await expect(form.locator('#mailbox-secret-state')).toHaveText(T.passwordHint);
            await expect(form.locator('#mailbox-help li')).toHaveCount(3);
            await expect(form.locator('#mailbox-help li').first()).toContainText(T.gmail);
            expect(await form.innerText(), 'the form of a password names no field of Microsoft 365').not.toMatch(/office365|tenant|Entra/i);

            await method.selectOption('microsoft');
            await expect(form.locator('#mailbox-microsoft')).toBeVisible();
            await expect(form.locator('#mailbox-server')).toBeHidden();
            await expect(form.locator('#mailbox-password-login')).toBeHidden();
            for (const removed of REMOVED_M365_FIELDS) await expect(form.locator(removed), `${removed} stays gone for Microsoft 365 too`).toHaveCount(0);
            await method.selectOption('password');
            await expect(form.locator('#mailbox-server')).toBeVisible();
            await expect(form.locator('#mailbox-microsoft')).toBeHidden();
            await form.locator('button.secondary').last().click();
            await expect(section.locator('#mailbox-editor')).toHaveCount(0);

            const before = await api<{ data: Array<Record<string, unknown>> }>(asAdmin, 'GET', '/admin/mail-accounts');
            const connections = server.connections();
            const name = uid(`Microsoft ${locale}`);
            const secret = `Fake~client.secret-${locale}-12345`;
            const refused = await api<{ errors?: Record<string, string[]> }>(asAdmin, 'POST', '/admin/mail-accounts', {
                name, auth: 'm365', host: server.host, port: server.port, encryption: 'none', private_network: true, username: `faktury-${locale}@firma.example.test`, secret,
                tenant_id: 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', client_id: '12345678-90ab-4cde-8f01-234567890abc', secret_expires_on: '2027-01-31',
            });
            expect(refused.status, 'the former sign-in type is refused like any unknown one').toBe(422);
            expect(Object.keys(refused.data.errors ?? {})).toContain('auth');
            const after = await api<{ data: Array<Record<string, unknown>> }>(asAdmin, 'GET', '/admin/mail-accounts');
            expect(after.data.data.length, 'nothing was saved').toBe(before.data.data.length);
            expect(after.data.data.some((account) => account.name === name)).toBe(false);
            expect(JSON.stringify(after.data), 'the client secret is not in the API').not.toContain(secret);
            const keys = after.data.data.flatMap((account) => Object.keys(account));
            for (const former of ['tenant_id', 'client_id', 'secret_expires_on', 'secret']) expect(keys, `no field ${former} of the former sign-in in the answer`).not.toContain(former);
            await asAdmin.reload();
            await expect(section.locator('#mailboxes-table tbody tr').filter({ hasText: name })).toHaveCount(0);
            expect(sent, 'never Test connection, never a connection to Microsoft').toEqual([]);
            expect(server.connections(), 'the refused mailbox never connected').toBe(connections);
        });
    }
});
