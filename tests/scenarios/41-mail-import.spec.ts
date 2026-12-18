import { test, expect, type Locator, type Page, type Request, type Response } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { mailFixture, type TestMailServer } from '../e2e/support/mail-server';
import {
    PEOPLE, ROOT, RUN, SCENARIO_MAIL_HOST, api, code, confirmDialog, ensureUser, ensureUsers, fetchMail, fixture, guardScenarioInbox, guardScenarioMailbox, pageAs,
    restoreLocales, ruleRow, scenarioEmail, startScenarioMailServer, uid, useLocale, type ScenarioUser,
} from './support';

// Milník 30 (SC-192 až SC-199): Import z e-mailu. Soubor mluví jen s testovacím serverem imapkit, který běží v tomto
// procesu na 127.0.0.1 (startScenarioMailServer); každá schránka projde před uložením, zkouškou, zapnutím a stažením
// pojistkou guardScenarioMailbox. Že formulář nabízí Microsoft 365 jen jako vlastní způsob přihlášení (milník 33, scénáře
// souboru 44) a API dál odmítá starý typ m365, ověří ve formuláři a odmítnutím v API, které nic neuloží. Na stažení čeká
// opakovaným spouštěním contexico:mail-fetch se svou schránkou a opakovaným čtením (pojistka 10 minut); plánovač
// dev může schránku stahovat souběžně. Tvrdí jen na své záznamy s kódem běhu; řádek Doctoru porovná se stavem před
// scénářem. V afterAll své schránky vypne (i po chybě), smaže svá pravidla a zastaví server; zbytek smaže úklid.

type Summary = { messages?: number; items?: number; failed?: number };
type Account = {
    id: number; name: string; enabled: boolean; auth: string; host: string; port: number; secret_set: boolean;
    fetch_requested_at: string | null; last_run_at: string | null; last_error: string | null; last_summary: Summary | null;
};
type Item = {
    id: number; status: string; original_name: string; error_code: string | null; has_file: boolean; permissions: { retry: boolean };
    suggestion: { rule_name: string | null; document_type: { name: string } | null } | null;
    source: { kind: string; from?: { address: string | null; name: string | null }; subject?: string | null; forwarded_by?: string | null; mailbox?: { id: number; name: string } | null };
};
type Part = { text: string } | { message: string } | { name: string; type: string; data: Buffer };

const MINUTE = 60_000;
const WAIT = 10 * MINUTE;
/** The run code of this file in every name it creates (RUN and the two digits of the file). */
const OWN = `${RUN}41`;

/**
 * A message of RFC 5322 with fictitious addresses only: a text, attachments in base64 and forwarded messages.
 */
function mime(from: string, subject: string, messageId: string, parts: Part[]): string {
    const boundary = `run41-${Math.random().toString(36).slice(2)}`;
    const lines = [`From: ${from}`, 'To: faktury@example.test', `Subject: ${subject}`, `Date: ${new Date().toUTCString()}`, `Message-ID: <${messageId}>`, 'MIME-Version: 1.0', `Content-Type: multipart/mixed; boundary="${boundary}"`, ''];
    for (const part of parts) {
        lines.push(`--${boundary}`);
        if ('text' in part) {
            lines.push('Content-Type: text/plain; charset=utf-8', '', part.text);
        } else if ('message' in part) {
            lines.push('Content-Type: message/rfc822', 'Content-Disposition: attachment; filename="faktura.eml"', '', part.message);
        } else {
            lines.push(`Content-Type: ${part.type}; name="${part.name}"`, `Content-Disposition: attachment; filename="${part.name}"`, 'Content-Transfer-Encoding: base64', '', ...(part.data.toString('base64').match(/.{1,76}/g) ?? []));
        }
    }
    lines.push(`--${boundary}--`, '');
    return lines.join('\r\n');
}

function attachment(name: string, type: string, fixtureName: string): Part {
    return { name, type, data: fs.readFileSync(fixture(fixtureName)) };
}

async function accounts(page: Page): Promise<Account[]> {
    const answer = await api<{ data: Account[] }>(page, 'GET', '/admin/mail-accounts');
    expect(answer.status, 'GET /api/admin/mail-accounts').toBe(200);
    return answer.data.data;
}

async function account(page: Page, id: number): Promise<Account> {
    const found = (await accounts(page)).find((candidate) => candidate.id === id);
    if (found === undefined) throw new Error(`Schránka č. ${id} není v seznamu schránek.`);
    return found;
}

/** Asked to fetch and not fetched since (as the page counts it). */
function pending(mailbox: Account): boolean {
    return mailbox.enabled && mailbox.fetch_requested_at !== null && (mailbox.last_run_at === null || new Date(mailbox.last_run_at) < new Date(mailbox.fetch_requested_at));
}

/** The stored mailbox passes the safety catch before it is tested, switched on or fetched. */
async function guardAccount(page: Page, id: number): Promise<void> {
    const mailbox = await account(page, id);
    expect(mailbox.auth, 'jen schránka s heslem na testovacím serveru').toBe('password');
    guardScenarioMailbox(mailbox.host, mailbox.port);
}

/** The values typed into the form pass the safety catch before Uložit or Vyzkoušet připojení. */
async function guardForm(section: Locator): Promise<void> {
    guardScenarioMailbox(await section.locator('#mailbox-host').inputValue(), Number(await section.locator('#mailbox-port').inputValue()));
}

/** Incoming items of the status (all pages of the API) that fulfil the predicate. */
async function items(page: Page, status: 'new' | 'failed', predicate: (item: Item) => boolean): Promise<Item[]> {
    const found: Item[] = [];
    for (let number = 1; number <= 100; number++) {
        const answer = await api<{ data: Item[]; meta: { last_page: number } }>(page, 'GET', `/inbox?status=${status}&per_page=100&page=${number}`);
        expect(answer.status, `GET /api/inbox?status=${status}`).toBe(200);
        found.push(...answer.data.data.filter(predicate));
        if (number >= answer.data.meta.last_page) break;
    }
    return found;
}

const named = (token: string) => (item: Item): boolean => item.original_name.includes(token);

async function openImport(page: Page): Promise<Locator> {
    await page.goto('/inbox/import');
    const section = page.locator('#mailboxes');
    await expect(section.locator('#mailbox-limits')).toBeVisible();
    return section;
}

function mailboxRow(page: Page, id: number): Locator {
    return page.locator(`#mailboxes-table tbody tr[data-mailbox="${id}"]`);
}

/** Stáhnout nyní of the own mailbox (only a stamp, 202); the fetch itself runs the scheduler or fetchMail(). */
async function requestFetch(page: Page, id: number): Promise<Locator> {
    const section = await openImport(page);
    const stamped = page.waitForResponse((response) => response.url().endsWith(`/api/admin/mail-accounts/${id}/fetch`) && response.request().method() === 'POST');
    await mailboxRow(page, id).locator('[data-action="fetch"]').click();
    expect((await stamped).status(), 'Stáhnout nyní je jen razítko').toBe(202);
    return section;
}

/** Stáhnout nyní and the fetch by the command until the request is done and `also` holds. */
async function fetchNow(page: Page, id: number, also: () => Promise<boolean> = async () => true): Promise<void> {
    await guardAccount(page, id);
    await requestFetch(page, id);
    await fetchMail(id, async () => !pending(await account(page, id)) && (await also()));
}

/**
 * The row of the item in the list Příchozí (any language): the list of the status, page after page.
 */
async function inboxRow(page: Page, id: number, status: 'new' | 'failed' = 'new'): Promise<Locator> {
    const loaded = page.waitForResponse((response) => response.url().includes('/api/inbox?status=new'));
    await page.goto('/inbox');
    await loaded;
    if (status !== 'new') {
        const filtered = page.waitForResponse((response) => response.url().includes(`/api/inbox?status=${status}`));
        await page.locator('#inbox-status').selectOption(status);
        await filtered;
    }
    const row = page.locator(`#inbox-table tbody tr[data-item="${id}"]`);
    const next = page.locator('.pager button').last();
    for (let i = 0; i < 100; i++) {
        await expect(page.locator('#inbox-table tbody tr').first()).toBeVisible();
        if ((await row.count()) > 0) return row;
        if (!(await next.isVisible()) || (await next.isDisabled())) break;
        const more = page.waitForResponse((response) => response.url().includes('/api/inbox?status='));
        await next.click();
        await more;
    }
    throw new Error(`Položka č. ${id} není v seznamu Příchozí (${status}).`);
}

async function systemRow(page: Page): Promise<Locator> {
    await page.goto('/system');
    const row = page.locator('#system-checks tr[data-check="mailboxes"]');
    await expect(row).toHaveAttribute('data-check-status', /^(ok|warning|error)$/);
    return row;
}

/**
 * Switches off every mailbox of this file through the API of Administrace; when the page cannot do it any more, through
 * the model (only names with the run code of this file).
 */
async function switchOffOwnMailboxes(page: Page | undefined): Promise<void> {
    try {
        if (page === undefined || page.isClosed()) throw new Error('no page');
        await page.goto('/dashboard');
        for (const mailbox of (await accounts(page)).filter((candidate) => candidate.name.includes(OWN) && candidate.enabled)) {
            const off = await api(page, 'PUT', `/admin/mail-accounts/${mailbox.id}`, { enabled: false });
            if (off.status !== 200) throw new Error(`PUT /api/admin/mail-accounts/${mailbox.id} answered ${off.status}`);
        }
        if ((await accounts(page)).some((candidate) => candidate.name.includes(OWN) && candidate.enabled)) throw new Error('a mailbox stayed on');
    } catch {
        execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Models\\MailAccount::query()->where('name', 'like', ${JSON.stringify(`%${OWN}%`)})->update(['enabled' => false]);`], { cwd: ROOT, stdio: 'pipe' });
    }
}

async function deleteOwnRules(page: Page): Promise<void> {
    await page.goto('/dashboard');
    const rules = await api<{ data: { id: number; name: string }[] }>(page, 'GET', '/classification-rules');
    for (const rule of rules.data.data.filter((candidate) => candidate.name.includes(OWN))) {
        const removed = await api(page, 'DELETE', `/classification-rules/${rule.id}`);
        if (removed.status !== 204) throw new Error(`DELETE /api/classification-rules/${rule.id} answered ${removed.status}`);
    }
}

test.describe.serial('Import z e-mailu (milník 30)', () => {
    let admin: Page | undefined;
    let english: Page | undefined;
    let author: Page | undefined;
    let server: TestMailServer | undefined;
    let mailboxId = 0;
    let invoiceItems: number[] = [];

    const runAdmin: ScenarioUser = { name: uid('Správce e-mailu'), email: scenarioEmail('admin') };
    const englishAdmin: ScenarioUser = { name: uid('Mail administrator'), email: scenarioEmail('admin') };
    const mailboxName = uid('Faktury e-mail');
    const typeName = uid('Invoice');
    const typeCode = code('invoice');
    const senderRule = uid('Sender invoices');
    const subjectRule = uid('Subject INV-2026-001');
    const microsoftName = uid('Microsoft 365');
    const microsoftSecret = `Fake~client.secret-${code('m365')}`;

    test.beforeAll(async ({ browser }, testInfo) => {
        test.setTimeout(300_000);
        const baseURL = String(testInfo.project.use.baseURL);
        ensureUser(runAdmin, 'admin');
        ensureUser(englishAdmin, 'admin');
        ensureUsers([PEOPLE.author]);
        server = await startScenarioMailServer();
        admin = await pageAs(browser, baseURL, runAdmin);
        english = await pageAs(browser, baseURL, englishAdmin);
        author = await pageAs(browser, baseURL, PEOPLE.author);
        await guardScenarioInbox(admin);
        await useLocale(english, 'en');
    });

    test.afterAll(async () => {
        const errors: unknown[] = [];
        await restoreLocales().catch((error: unknown) => errors.push(error));
        await switchOffOwnMailboxes(admin).catch((error: unknown) => errors.push(error));
        if (admin && !admin.isClosed()) await deleteOwnRules(admin).catch((error: unknown) => errors.push(error));
        await server?.stop().catch((error: unknown) => errors.push(error));
        for (const page of [author, english, admin]) {
            if (page) await page.context().close();
        }
        if (errors.length > 0) throw errors[0];
    });

    test('SC-192 správce přidá schránku na testovacím serveru, vyzkouší připojení se složkami INBOX a Archiv, uloží ji vypnutou bez vráceného hesla a zapne ji; běžný uživatel dostane 403; anglicky „Mailboxes“, „Test connection“, „Connected“', async () => {
        const page = admin!;
        const mail = server!;
        const section = await openImport(page);
        await expect(page.getByRole('heading', { level: 2, name: 'Import do Příchozích' })).toBeVisible();
        await expect(page.getByRole('heading', { level: 3, name: 'Sledovaný adresář' })).toBeVisible();
        await expect(section.getByRole('heading', { level: 3, name: 'E-mailové schránky' })).toBeVisible();

        await section.getByRole('button', { name: 'Přidat schránku' }).click();
        await section.locator('#mailbox-name').fill(mailboxName);
        await section.locator('#mailbox-host').fill(mail.host);
        await section.locator('#mailbox-encryption').selectOption({ label: 'Bez šifrování (jen tento počítač)' });
        await section.locator('#mailbox-port').fill(String(mail.port));
        await section.getByLabel('Server je v místní síti nebo na tomto počítači').check();
        await section.locator('#mailbox-username').fill(mail.user);
        await section.locator('#mailbox-secret').fill(mail.password);

        await guardForm(section);
        await expect(section.locator('#mailbox-test')).toHaveText('Vyzkoušet připojení');
        await section.locator('#mailbox-test').click();
        const result = section.locator('#mailbox-test-result');
        await expect(result).toHaveClass(/success/, { timeout: 30_000 });
        await expect(result).toContainText('Připojeno, složky:');
        await expect(result).toContainText('INBOX');
        await expect(result).toContainText('Archiv');

        await guardForm(section);
        await section.locator('#mailbox-save').click();
        await expect(section.locator('#mailbox-message')).toHaveText('Schránka je uložená a vypnutá. Zapněte ji tlačítkem Zapnout.');
        const row = section.locator('#mailboxes-table tbody tr').filter({ hasText: mailboxName });
        mailboxId = Number(await row.getAttribute('data-mailbox'));
        expect(mailboxId).toBeGreaterThan(0);
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Vypnuto');
        await expect(row).toContainText(`${mail.user} · ${mail.host}:${mail.port}`);

        await row.locator('[data-action="edit"]').click();
        await expect(section.locator('#mailbox-secret'), 'pole hesla je po uložení prázdné').toHaveValue('');
        await expect(section.locator('#mailbox-secret-state')).toContainText('Heslo je nastavené.');
        await section.locator('#mailbox-editor').getByRole('button', { name: 'Zrušit' }).click();
        await expect(section.locator('#mailbox-editor')).toHaveCount(0);
        expect(await page.content(), 'heslo není ve zdrojovém HTML stránky').not.toContain(mail.password);
        const listed = JSON.stringify((await api(page, 'GET', '/admin/mail-accounts')).data);
        expect(listed).toContain(mailboxName);
        expect(listed, 'heslo není v odpovědi GET /api/admin/mail-accounts').not.toContain(mail.password);

        await guardAccount(page, mailboxId);
        await row.locator('[data-action="enable"]').click();
        await expect(section.locator('#mailbox-message')).toHaveText('Připojení funguje a schránka je zapnutá.', { timeout: 30_000 });
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Zapnuto');
        await fetchMail(mailboxId);
        const first = await account(page, mailboxId);
        expect(first.last_run_at, 'první stažení prázdné schránky proběhlo').not.toBeNull();

        const user = author!;
        await user.goto('/dashboard');
        expect((await api(user, 'GET', '/admin/mail-accounts')).status, 'GET /api/admin/mail-accounts běžného uživatele').toBe(403);
        expect((await user.goto('/inbox/import'))?.status(), '/inbox/import běžného uživatele').toBe(403);

        const en = english!;
        const enSection = await openImport(en);
        await expect(enSection.getByRole('heading', { level: 3, name: 'Mailboxes' })).toBeVisible();
        const enRow = mailboxRow(en, mailboxId);
        await expect(enRow.locator('[data-action="test"]')).toHaveText('Test connection');
        await guardAccount(en, mailboxId);
        await enRow.locator('[data-action="test"]').click();
        await expect(enRow.locator('[data-test-result]')).toContainText('Connected, folders:', { timeout: 30_000 });
        await expect(enRow.locator('[data-mailbox-state]')).toHaveText('On');
    });

    test('SC-193 zpráva se dvěma PDF a logem v podpisu dá po Stáhnout nyní 2 položky se štítkem odesílatele a předmětu, logo ne; zpráva je v Contexico/Processed, zpráva jen s textem zůstala nepřečtená; druhé stažení nic nepřidá; během dotazování stránky Import a skenu žádná odpověď 429 a Stáhnout nyní projde i s vyčerpaným limitem inbox-admin; anglicky „Email:“', async () => {
        test.setTimeout(30 * MINUTE);
        const page = admin!;
        const mail = server!;
        const token = code('mail');
        const invoice = mail.addMessage(mailFixture('dve-pdf-a-logo.eml', token));
        const text = mail.addMessage(mailFixture('jen-text.eml', token));
        const ours = named(token);

        const section = await openImport(page);
        await guardScenarioInbox(page);
        await guardAccount(page, mailboxId);
        const seen: { url: string; method: string; status: number }[] = [];
        const record = (response: Response): void => {
            if (response.url().includes('/api/')) seen.push({ url: response.url(), method: response.request().method(), status: response.status() });
        };
        page.on('response', record);
        try {
            await page.locator('#inbox-scan').click();
            await expect(page.locator('.success').filter({ hasText: /Sken byl spuštěn|Sken už běží/ })).toBeVisible();

            const row = mailboxRow(page, mailboxId);
            const stamped = page.waitForResponse((response) => response.url().endsWith(`/api/admin/mail-accounts/${mailboxId}/fetch`) && response.request().method() === 'POST');
            await row.locator('[data-action="fetch"]').click();
            expect((await stamped).status(), 'Stáhnout nyní je jen razítko').toBe(202);
            await expect(section.locator('#mailbox-message')).toHaveText('Schránka se stáhne do minuty při dalším běhu plánovače.');

            const other = english!;
            await fetchMail(mailboxId, async () => !pending(await account(other, mailboxId)) && (await items(other, 'new', ours)).length === 2);
            let reloads = 0;
            await expect(async () => {
                if (reloads++ > 0) await openImport(page);
                await expect(mailboxRow(page, mailboxId).locator('[data-mailbox-fetching]'), 'stránka při dotazování pozná dokončené stažení').toBeHidden({ timeout: 15_000 });
            }).toPass({ timeout: WAIT });
            await expect(page.locator('#inbox-scan-progress'), 'sken adresáře doběhl').toBeHidden({ timeout: WAIT });
        } finally {
            page.off('response', record);
        }
        expect(seen.filter((answer) => answer.status === 429), 'H6: dotazování sekce schránek a sken adresáře nenarazí na limit').toEqual([]);
        expect(seen.filter((answer) => answer.method === 'GET' && answer.url.includes('/api/admin/mail-accounts')).length, 'H6: sekce schránek se sama dotazuje na /api/admin/mail-accounts').toBeGreaterThanOrEqual(1);
        expect(seen.some((answer) => answer.method === 'GET' && answer.url.includes('/api/admin/inbox/status')), 'H6: stránka čte i stav skenu').toBe(true);

        await openImport(page);
        await expect(mailboxRow(page, mailboxId).locator('[data-mailbox-last-run]')).toContainText('zpráv 1, položek 2, chyb 0');

        const found = await items(page, 'new', ours);
        expect(found.map((item) => item.original_name).sort()).toEqual([`${token}-faktura-1.pdf`, `${token}-faktura-2.pdf`]);
        for (const item of found) {
            expect(item.source).toMatchObject({ kind: 'mail', from: { address: 'invoices@acme.example' }, subject: `Faktura ${token} listopad`, mailbox: { id: mailboxId, name: mailboxName } });
        }
        invoiceItems = found.map((item) => item.id).sort((a, b) => a - b);
        const ofMailbox = (item: Item): boolean => item.source.kind === 'mail' && item.source.mailbox?.id === mailboxId && item.original_name === 'logo.png';
        expect([...(await items(page, 'new', ofMailbox)), ...(await items(page, 'failed', ofMailbox))], 'logo v podpisu není položka').toEqual([]);

        const listRow = await inboxRow(page, invoiceItems[0]);
        await expect(listRow.locator('[data-source-label]')).toHaveText(`E-mail: invoices@acme.example · Faktura ${token} listopad`);
        expect(await listRow.locator('[data-source-label]').getAttribute('title')).toContain(`Schránka: ${mailboxName}`);
        await page.goto(`/inbox/${invoiceItems[0]}`);
        const details = page.locator('#inbox-details');
        for (const label of ['Odesílatel', 'Předmět', 'Datum zprávy', 'Schránka']) await expect(details.locator('dt').filter({ hasText: label }).first()).toBeVisible();
        await expect(page.locator('#inbox-mail-sender')).toHaveText('Acme <invoices@acme.example>');
        await expect(page.locator('#inbox-mail-subject')).toHaveText(`Faktura ${token} listopad`);
        await expect(page.locator('#inbox-mail-mailbox')).toHaveText(mailboxName);
        const date = await page.evaluate(() => new Date('2026-11-25T08:30:00.000Z').toLocaleString(document.documentElement.lang));
        await expect(page.locator('#inbox-mail-date'), 'hlavička Date zprávy').toHaveText(date);

        expect(mail.folders()).toContain('Contexico/Processed');
        expect(mail.messages('Contexico/Processed'), 'zpráva s položkami je přesunutá příkazem MOVE').toHaveLength(1);
        expect(mail.messages().map((message) => message.uid), 'v INBOX zůstala jen zpráva bez přílohy').toEqual([text.uid]);
        expect(mail.messages().map((message) => message.uid)).not.toContain(invoice.uid);
        expect(mail.flags(text.uid), 'a zůstala nepřečtená').toEqual([]);
        for (const message of [...mail.messages('Contexico/Processed'), ...mail.messages()]) expect(message.flags, 'nic se neoznačí ke smazání').not.toContain('\\Deleted');

        const usedUp = async (): Promise<boolean> => {
            for (let call = 0; call < 100; call++) {
                if ((await api(page, 'GET', '/admin/inbox/status')).status === 429) return true;
            }
            return false;
        };
        await expect(async () => {
            expect(await usedUp(), 'H6: limit inbox-admin tohoto správce (výchozí 30 za minutu) je vyčerpaný').toBe(true);
            await guardAccount(page, mailboxId);
            await requestFetch(page, mailboxId);
            expect((await api(page, 'GET', '/admin/mail-accounts')).status, 'H6: sekce schránek čte pod jiným limitem').toBe(200);
            expect((await api(page, 'GET', '/admin/inbox/status')).status, 'H6: Stáhnout nyní prošlo, zatímco byl limit inbox-admin vyčerpaný').toBe(429);
        }).toPass({ timeout: 3 * MINUTE });
        await fetchMail(mailboxId, async () => !pending(await account(page, mailboxId)));
        await openImport(page);
        await expect(mailboxRow(page, mailboxId).locator('[data-mailbox-last-run]'), 'druhé stažení nic nepřevzalo').toContainText('zpráv 0, položek 0, chyb 0');
        expect((await items(page, 'new', ours)).map((item) => item.id).sort((a, b) => a - b), 'druhé stažení nic nepřidá').toEqual(invoiceItems);
        expect(await items(page, 'failed', ours)).toEqual([]);
        expect(mail.messages().map((message) => message.uid)).toEqual([text.uid]);
        expect(mail.flags(text.uid)).toEqual([]);

        const enRow = await inboxRow(english!, invoiceItems[0]);
        await expect(enRow.locator('[data-source-label]')).toHaveText(`Email: invoices@acme.example · Faktura ${token} listopad`);
        await expect.poll(async () => (await api(page, 'GET', '/admin/inbox/status')).status, {
            timeout: 3 * MINUTE, intervals: [5000], message: 'Limit inbox-admin správce po minutě zase povolí (SC-195 čte Neúspěšné položky stránky Import)',
        }).toBe(200);
    });

    test('SC-194 kolega přepošle fakturu jako přílohu (message/rfc822) a přidá ZIP: 1 položka s PDF se štítkem dodavatele a „Přeposlal“, ZIP je chybová položka „Nepovolený typ souboru“ a nic se nerozbalilo; anglicky „Forwarded by“', async () => {
        test.setTimeout(30 * MINUTE);
        const page = admin!;
        const mail = server!;
        const token = code('fwd');
        const ours = named(token);
        const inner = mime('Acme <invoices@acme.example>', `Faktura ${token} od dodavatele`, `${token}.inner@acme.example`, [{ text: 'Faktura v priloze.' }, attachment(`${token}-faktura.pdf`, 'application/pdf', 'search-text.pdf')]);
        const forwarded = mail.addMessage(mime('Kolega <kolega@example.test>', `Fwd: Faktura ${token}`, `${token}.forward@example.test`, [
            { text: 'Posilam fakturu od dodavatele a archiv.' }, { message: inner }, attachment(`${token}-archiv.zip`, 'application/zip', 'plain.zip'),
        ]));

        await fetchNow(page, mailboxId, async () => (await items(page, 'new', ours)).length === 1 && (await items(page, 'failed', ours)).length === 1);

        const [pdf] = await items(page, 'new', ours);
        expect(pdf.original_name).toBe(`${token}-faktura.pdf`);
        expect(pdf.source, 'upřesnění 7: odesílatel a předmět přeposlané zprávy, Přeposlal podle obálky').toMatchObject({ kind: 'mail', from: { address: 'invoices@acme.example' }, subject: `Faktura ${token} od dodavatele`, forwarded_by: 'kolega@example.test' });
        const [zip] = await items(page, 'failed', ours);
        expect(zip).toMatchObject({ original_name: `${token}-archiv.zip`, error_code: 'unsupported_type', has_file: false });
        const unpacked = (item: Item): boolean => item.source.kind === 'mail' && item.source.mailbox?.id === mailboxId && item.original_name === 'a.txt';
        expect([...(await items(page, 'new', unpacked)), ...(await items(page, 'failed', unpacked))], 'ZIP se nerozbalil').toEqual([]);

        const pdfRow = await inboxRow(page, pdf.id);
        await expect(pdfRow.locator('[data-source-label]')).toHaveText(`E-mail: invoices@acme.example · Faktura ${token} od dodavatele`);
        await page.goto(`/inbox/${pdf.id}`);
        await expect(page.locator('#inbox-details dt').filter({ hasText: 'Přeposlal' })).toBeVisible();
        await expect(page.locator('#inbox-mail-forwarded')).toHaveText('kolega@example.test');
        await expect(page.locator('#inbox-mail-sender')).toHaveText('Acme <invoices@acme.example>');
        const zipRow = await inboxRow(page, zip.id, 'failed');
        await expect(zipRow).toContainText('Nepovolený typ souboru');
        expect(mail.messages().map((message) => message.uid), 'zpráva s položkami je přesunutá').not.toContain(forwarded.uid);

        const en = english!;
        await en.goto(`/inbox/${pdf.id}`);
        await expect(en.locator('#inbox-details dt').filter({ hasText: 'Forwarded by' })).toBeVisible();
        await expect(en.locator('#inbox-mail-forwarded')).toHaveText('kolega@example.test');
    });

    test('SC-195 spustitelný soubor pojmenovaný .pdf dá chybovou položku se štítkem odesílatele a předmětu bez Stáhnout a Zopakovat, je v Neúspěšných položkách Importu a zpráva je přesunutá; anglicky „Error“', async () => {
        test.setTimeout(30 * MINUTE);
        const page = admin!;
        const mail = server!;
        const token = code('podvrh');
        const ours = named(token);
        const processedBefore = mail.messages('Contexico/Processed').length;
        const spoofed = mail.addMessage(mime('Dodavatel <dodavatel@example.test>', `Podvrh ${token}`, `${token}.spoof@example.test`, [{ text: 'Faktura v priloze.' }, attachment(`${token}-faktura.pdf`, 'application/pdf', 'program.exe')]));

        await fetchNow(page, mailboxId, async () => (await items(page, 'failed', ours)).length === 1);

        const [failed] = await items(page, 'failed', ours);
        expect(failed).toMatchObject({ original_name: `${token}-faktura.pdf`, error_code: 'unsupported_type', has_file: false, permissions: { retry: false } });
        expect(failed.source).toMatchObject({ kind: 'mail', from: { address: 'dodavatel@example.test' }, subject: `Podvrh ${token}` });
        expect(await items(page, 'new', ours)).toEqual([]);

        const row = await inboxRow(page, failed.id, 'failed');
        await expect(row.locator('[data-source-label]')).toHaveText(`E-mail: dodavatel@example.test · Podvrh ${token}`);
        await expect(row.locator('.badge[data-status="failed"]')).toHaveText('Chyba');
        await page.goto(`/inbox/${failed.id}`);
        await expect(page.locator('#inbox-status-badge')).toHaveText('Chyba');
        await expect(page.locator('#inbox-mail-subject')).toHaveText(`Podvrh ${token}`);
        await expect(page.locator('#inbox-details').getByRole('button', { name: 'Zopakovat' }), 'chybová položka z e-mailu se nezopakuje').toHaveCount(0);
        await expect(page.locator('#inbox-details a.btn'), 'a nemá soubor ke stažení').toBeHidden();

        await openImport(page);
        const failedRow = page.locator(`#inbox-failed tbody tr[data-item="${failed.id}"]`);
        await expect(page.locator('#inbox-failed thead')).toContainText('Zdroj');
        await expect(failedRow.locator('[data-source]')).toHaveText(mailboxName);
        await expect(failedRow.locator('[data-origin]')).toHaveText(`dodavatel@example.test · Podvrh ${token}`);
        await expect(failedRow).toContainText('Nepovolený typ souboru');
        await expect(failedRow.getByRole('button')).toHaveCount(0);

        expect(mail.messages().map((message) => message.uid), 'zpráva s chybovou položkou dostala akci schránky').not.toContain(spoofed.uid);
        expect(mail.messages('Contexico/Processed')).toHaveLength(processedBefore + 1);

        const enRow = await inboxRow(english!, failed.id, 'failed');
        await expect(enRow.locator('.badge[data-status="failed"]')).toHaveText('Error');
    });

    test('SC-196 anglicky typ a pravidla „Sender contains invoices@acme.example“ a „Subject contains Invoice INV-2026-001“: zprávy dají položky s návrhem typu podle svého pravidla, nástroj Test s polem Sender ukáže vítězné pravidlo; česky zdroj „Odesílatel“ a „Předmět“', async () => {
        test.setTimeout(30 * MINUTE);
        const en = english!;
        const mail = server!;
        const token = code('pravidla');
        const ours = named(token);

        await en.goto('/document-types/create');
        await en.locator('#type-name').fill(typeName);
        await en.locator('#type-code').fill(typeCode);
        await en.getByRole('button', { name: 'Save', exact: true }).click();
        await en.waitForURL(/\/document-types$/);
        await expect(en.locator('tbody tr').filter({ hasText: typeName })).toBeVisible();

        for (const [name, source, value] of [[senderRule, 'Sender', 'invoices@acme.example'], [subjectRule, 'Subject', 'Invoice INV-2026-001']] as const) {
            await en.goto('/classification-rules');
            await en.locator('#rule-new').click();
            await en.locator('#rule-name').fill(name);
            const condition = en.locator('#rule-editor .condition').first();
            await condition.locator('select').nth(0).selectOption({ label: source });
            await condition.locator('select').nth(1).selectOption('contains_any');
            await condition.locator('textarea').fill(value);
            await en.locator('#rule-type').selectOption({ label: typeName });
            await en.getByRole('button', { name: 'Save rule' }).click();
            await expect(ruleRow(en, name)).toHaveCount(1);
        }

        const byRules = { [`${token}-faktura.pdf`]: senderRule, [`${token}-invoice.pdf`]: subjectRule };
        mail.addMessage(mime('Acme <invoices@acme.example>', `Faktura ${token}`, `${token}.sender@acme.example`, [{ text: 'Faktura v priloze.' }, attachment(`${token}-faktura.pdf`, 'application/pdf', 'search-text.pdf')]));
        mail.addMessage(mime('Dodavatel <dodavatel@example.test>', `Invoice INV-2026-001 ${token}`, `${token}.subject@example.test`, [{ text: 'Invoice attached.' }, attachment(`${token}-invoice.pdf`, 'application/pdf', 'klasifikace-faktura.pdf')]));
        await fetchNow(en, mailboxId, async () => (await items(en, 'new', ours)).length === 2);

        await expect.poll(async () => Object.fromEntries((await items(en, 'new', ours)).map((item) => [item.original_name, item.suggestion?.rule_name ?? null])), {
            timeout: WAIT, intervals: [2000, 5000], message: 'Návrhy pravidel u položek z e-mailu (text a zatřídění běží ve frontě; pojistka 10 minut)',
        }).toEqual(byRules);
        for (const item of await items(en, 'new', ours)) {
            expect(item.suggestion?.document_type?.name).toBe(typeName);
            const row = await inboxRow(en, item.id);
            await expect(row.locator('.suggestion-chip')).toHaveAttribute('title', `Suggested by the rule ${byRules[item.original_name]}`);
            await expect(row.locator('.suggestion-chip')).toContainText(typeName);
        }

        await en.goto('/classification-rules');
        await en.locator('#test-sender').fill('invoices@acme.example');
        await en.locator('#test-run').click();
        const sender = en.locator('#test-result tbody tr').filter({ hasText: senderRule });
        await expect(sender).toHaveAttribute('data-result', 'matched');
        await expect(sender, 'pravidlo podle odesílatele vyhrálo').toHaveClass(/winner/);
        await expect(en.locator('#test-result tbody tr').filter({ hasText: subjectRule })).toHaveAttribute('data-result', 'not_matched');
        await expect(en.locator('#test-winner')).toContainText(senderRule);

        const page = admin!;
        for (const [name, source, label] of [[senderRule, 'sender', 'Odesílatel'], [subjectRule, 'subject', 'Předmět']] as const) {
            await page.goto('/classification-rules');
            await ruleRow(page, name).getByRole('button', { name: 'Upravit' }).click();
            const select = page.locator('#rule-editor .condition select').first();
            await expect(select).toHaveValue(source);
            await expect(select.locator('option:checked')).toHaveText(label);
            await page.locator('#rule-editor').getByRole('button', { name: 'Zrušit' }).click();
        }
    });

    test('SC-197 pojistka odmítne cizí server i jiný port; adresa v místní síti a tento počítač bez volby se nepřipojí, bez šifrování mimo tento počítač nejde uložit a 169.254.169.254 nejde ani s volbou; anglicky', async () => {
        const mail = server!;
        expect(() => guardScenarioMailbox('imap.example.test', mail.port)).toThrow(/Refusing the mailbox/);
        expect(() => guardScenarioMailbox(SCENARIO_MAIL_HOST, mail.port + 1)).toThrow(/Refusing the mailbox/);
        expect(() => guardScenarioMailbox('localhost', mail.port)).toThrow(/Refusing the mailbox/);
        const before = mail.connections();

        const en = english!;
        const section = await openImport(en);
        const name = uid('Blocked mailbox');
        await section.locator('#mailbox-new').click();
        await section.locator('#mailbox-name').fill(name);
        await section.locator('#mailbox-username').fill(mail.user);
        await section.locator('#mailbox-secret').fill(mail.password);
        const result = section.locator('#mailbox-test-result');
        const target = async (host: string, encryption: 'ssl' | 'none', local: boolean): Promise<void> => {
            await section.locator('#mailbox-host').fill(host);
            await section.locator('#mailbox-encryption').selectOption(encryption);
            await section.locator('#mailbox-port').fill(String(mail.port));
            await section.locator('#mailbox-private-network').setChecked(local);
        };

        await target('10.0.0.5', 'ssl', false);
        await expect(section.locator('#mailbox-test')).toHaveText('Test connection');
        await section.locator('#mailbox-test').click();
        await expect(result).toHaveClass(/error/, { timeout: 30_000 });
        await expect(result, 'AddressGuard odmítne 10.0.0.5 bez volby dřív, než otevře spojení (pojistka scénáře tu neplatí; tests/Unit/AddressGuardHostTest.php)').toContainText('The server address is in the local network or on this computer.');

        await target(SCENARIO_MAIL_HOST, 'none', false);
        await guardForm(section);
        await section.locator('#mailbox-test').click();
        await expect(result).toHaveClass(/error/, { timeout: 30_000 });
        await expect(result).toContainText('The server address is in the local network or on this computer.');
        expect(mail.connections(), 'bez volby se nic nepřipojí ani k tomuto počítači').toBe(before);

        await target('10.0.0.5', 'none', true);
        await section.locator('#mailbox-save').click();
        await expect(section.locator('#mailbox-form-error')).toContainText('Without encryption only a server on this computer can be used');

        await target('169.254.169.254', 'ssl', true);
        await section.locator('#mailbox-test').click();
        await expect(result, 'AddressGuard odmítne 169.254.169.254 vždy, i s volbou, dřív než otevře spojení (pojistka scénáře tu neplatí; tests/Unit/AddressGuardHostTest.php)').toContainText('This server address is not allowed', { timeout: 30_000 });

        await section.locator('#mailbox-editor').getByRole('button', { name: 'Cancel' }).click();
        await expect(section.locator('#mailbox-editor')).toHaveCount(0);
        expect((await accounts(en)).filter((mailbox) => mailbox.name === name), 'nic se neuložilo').toEqual([]);
        expect(mail.connections(), 'testovací server nedostal žádné spojení').toBe(before);
    });

    test('SC-198 nedostupný server: řádek schránky ukáže chybu s časem a Stav systému varování; po obnovení serveru je schránka v pořádku a řádek ve Stavu systému jako na začátku; vypnutí a smazání schránky nechá položky se štítkem a názvem schránky; anglicky', async () => {
        test.setTimeout(30 * MINUTE);
        const page = admin!;
        const en = english!;
        const mailState = async (): Promise<{ errors: number; warnings: number }> => {
            const answer = await api<{ data: { mail: { errors: number; warnings: number } } }>(page, 'GET', '/admin/system-status');
            expect(answer.status, 'GET /api/admin/system-status').toBe(200);
            return { errors: answer.data.data.mail.errors, warnings: answer.data.data.mail.warnings };
        };
        const start = await (await systemRow(page)).getAttribute('data-check-status');
        expect(start).toMatch(/^(ok|warning)$/);
        const startMail = await mailState();
        expect(startMail.errors + startMail.warnings === 0, 'řádek E-mailové schránky na začátku odpovídá počtům schránek s chybou a varováním').toBe(start === 'ok');

        await guardAccount(page, mailboxId);
        const stopped = server!;
        const port = stopped.port;
        server = undefined;
        await stopped.stop();
        expect(await account(page, mailboxId), 'stahuje se jen vlastní schránka na 127.0.0.1 a portu právě zastaveného testovacího serveru').toMatchObject({ host: SCENARIO_MAIL_HOST, port });
        await requestFetch(page, mailboxId);
        await fetchMail(mailboxId, async () => {
            const mailbox = await account(page, mailboxId);
            return !pending(mailbox) && mailbox.last_error === 'connect_failed';
        });
        let section = await openImport(page);
        let row = mailboxRow(page, mailboxId);
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Chyba');
        await expect(row.locator('[data-mailbox-last-error]')).toHaveText(/^Chyba: Server je nedostupný .+ \(.+\d.+\)$/);
        await openImport(en);
        await expect(mailboxRow(en, mailboxId).locator('[data-mailbox-last-error]')).toContainText('Error: The server cannot be reached');

        await expect(async () => {
            const doctor = await systemRow(page);
            await expect(doctor, 'chybná schránka je ve Stavu systému varování').toHaveAttribute('data-check-status', 'warning', { timeout: 5000 });
            await expect(doctor.locator('td').first()).toHaveText('E-mailové schránky');
        }).toPass({ timeout: WAIT, intervals: [2000, 5000] });
        expect(await mailState(), 'přibyla právě chyba vlastní schránky').toEqual({ errors: startMail.errors + 1, warnings: startMail.warnings });
        const enDoctor = await systemRow(en);
        await expect(enDoctor.locator('td').first()).toHaveText('Mailboxes');
        await expect(enDoctor.locator('.badge')).toHaveText('warning');

        let restarted: TestMailServer;
        try {
            restarted = await startScenarioMailServer({ port });
        } catch {
            restarted = await startScenarioMailServer();
        }
        server = restarted;
        if (restarted.port !== port) {
            section = await openImport(page);
            await mailboxRow(page, mailboxId).locator('[data-action="edit"]').click();
            await section.locator('#mailbox-port').fill(String(restarted.port));
            await section.locator('#mailbox-secret').fill(restarted.password);
            await guardForm(section);
            await section.locator('#mailbox-save').click();
            await expect(section.locator('#mailbox-message')).toHaveText('Schránka je uložená.', { timeout: 30_000 });
        }
        await fetchNow(page, mailboxId, async () => (await account(page, mailboxId)).last_error === null);
        section = await openImport(page);
        row = mailboxRow(page, mailboxId);
        await expect(row.locator('[data-mailbox-state]')).toHaveText('Zapnuto');
        await expect(row.locator('[data-mailbox-last-error]')).toBeHidden();
        await expect(async () => {
            await expect(await systemRow(page), 'řádek ve Stavu systému je zase jako na začátku').toHaveAttribute('data-check-status', start!, { timeout: 5000 });
        }).toPass({ timeout: WAIT, intervals: [2000, 5000] });
        expect(await mailState(), 'počty schránek s chybou a varováním jsou zase jako na začátku').toEqual(startMail);

        const enSection = await openImport(en);
        const enRow = mailboxRow(en, mailboxId);
        await enRow.locator('[data-action="disable"]').click();
        await expect(enSection.locator('#mailbox-message')).toHaveText('The mailbox is switched off.');
        await expect(enRow.locator('[data-mailbox-state]')).toHaveText('Off');
        await enRow.locator('[data-action="delete"]').click();
        await confirmDialog(en);
        await expect(enSection.locator('#mailbox-message')).toHaveText('The mailbox is deleted.');
        await expect(enRow).toHaveCount(0);

        const listRow = await inboxRow(page, invoiceItems[0]);
        await expect(listRow.locator('[data-source-label]')).toContainText('E-mail: invoices@acme.example · Faktura');
        expect(await listRow.locator('[data-source-label]').getAttribute('title')).toContain(`Schránka: ${mailboxName}`);
        await page.goto(`/inbox/${invoiceItems[0]}`);
        await expect(page.locator('#inbox-mail-mailbox'), 'detail ukazuje název smazané schránky').toHaveText(mailboxName);
        await en.goto(`/inbox/${invoiceItems[1]}`);
        await expect(en.locator('#inbox-details dt').filter({ hasText: 'Mailbox' }).first()).toBeVisible();
        await expect(en.locator('#inbox-mail-mailbox')).toHaveText(mailboxName);
    });

    test('SC-199 formulář nabízí Microsoft 365 jen jako vlastní způsob přihlášení: u hesla neukáže žádné jeho pole a pole odebraná v milníku 31 se nevrátí ani u Microsoft 365; API dál odmítá starý typ m365, nic neuloží a tajemství nevrátí; anglicky stejně', async () => {
        const page = admin!;
        const en = english!;
        const mail = server!;
        const refused: string[] = [];
        const watch = (request: Request): void => {
            const url = request.url();
            if (url.endsWith('/api/admin/mail-accounts/test') || /\/api\/admin\/mail-accounts\/\d+(\/fetch|\/microsoft\/start)?$/.test(url) || /microsoftonline|office365/.test(url)) refused.push(`${request.method()} ${url}`);
        };
        page.on('request', watch);
        en.on('request', watch);
        try {
            for (const [viewer, texts] of [
                [page, { add: 'Přidat schránku', cancel: 'Zrušit', method: 'Způsob přihlášení', password: 'Heslo', username: 'Přihlašovací jméno', secret: 'Heslo', hint: 'Heslo se uloží šifrovaně a už se nikdy neukáže.', gmail: 'heslo aplikace' }],
                [en, { add: 'Add mailbox', cancel: 'Cancel', method: 'Sign-in method', password: 'Password', username: 'User name', secret: 'Password', hint: 'The password is stored encrypted and never shown again.', gmail: 'an app password' }],
            ] as const) {
                const section = await openImport(viewer);
                await section.getByRole('button', { name: texts.add }).click();
                const form = section.locator('#mailbox-editor');
                const method = form.getByLabel(texts.method);
                await expect(method, 'volba způsobu přihlášení').toBeVisible();
                await expect(method).toHaveValue('password');
                expect(await method.locator('option').evaluateAll((options) => options.map((option) => [(option as HTMLOptionElement).value, option.textContent?.trim()]))).toEqual([['password', texts.password], ['microsoft', 'Microsoft 365']]);
                await expect(form.locator('#mailbox-host'), 'server, port a šifrování zadává správce').toBeVisible();
                await expect(form.locator('#mailbox-microsoft'), 'u hesla žádné pole Microsoft 365').toBeHidden();
                const removed = ['#mailbox-m365', '#mailbox-m365-server', '#mailbox-tenant', '#mailbox-client', '#mailbox-secret-expires', '#mailbox-help-m365', '#mailbox-address-hint'];
                for (const id of removed) {
                    await expect(form.locator(id), `${id} ve formuláři není`).toHaveCount(0);
                }
                await expect(form.locator('label[for="mailbox-username"]')).toHaveText(texts.username);
                await expect(form.locator('label[for="mailbox-secret"]')).toHaveText(texts.secret);
                await expect(form.locator('#mailbox-secret-state')).toHaveText(texts.hint);
                await expect(form.locator('#mailbox-help li').first()).toContainText(texts.gmail);
                expect(await form.innerText(), 'formulář hesla nejmenuje žádné pole Microsoft 365').not.toMatch(/office365|tenant|Entra/i);

                await method.selectOption('microsoft');
                await expect(form.locator('#mailbox-microsoft')).toBeVisible();
                await expect(form.locator('#mailbox-host')).toBeHidden();
                await expect(form.locator('#mailbox-secret'), 'Microsoft 365 nemá pole hesla').toBeHidden();
                for (const id of removed) {
                    await expect(form.locator(id), `${id} se nevrátí ani u Microsoft 365`).toHaveCount(0);
                }
                await method.selectOption('password');
                await expect(form.locator('#mailbox-host')).toBeVisible();
                await expect(form.locator('#mailbox-microsoft')).toBeHidden();
                await form.getByRole('button', { name: texts.cancel }).click();
                await expect(section.locator('#mailbox-editor')).toHaveCount(0);
            }

            const before = (await accounts(page)).length;
            guardScenarioMailbox(SCENARIO_MAIL_HOST, mail.port);
            const answer = await api<{ errors?: Record<string, string[]> }>(page, 'POST', '/admin/mail-accounts', {
                name: microsoftName, auth: 'm365', host: SCENARIO_MAIL_HOST, port: mail.port, encryption: 'none', private_network: true, username: 'faktury@firma.example.test', secret: microsoftSecret,
                tenant_id: 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', client_id: '12345678-90ab-4cde-8f01-234567890abc', secret_expires_on: '2027-01-31',
            });
            expect(answer.status, 'starý typ přihlášení m365 API odmítne jako každý neznámý').toBe(422);
            expect(Object.keys(answer.data.errors ?? {})).toContain('auth');
            const after = await accounts(page);
            expect(after.length, 'nic se neuložilo').toBe(before);
            expect(after.some((mailbox) => mailbox.name === microsoftName)).toBe(false);
            expect(JSON.stringify(after).includes(microsoftSecret), 'tajemství není v API').toBe(false);
            const keys = after.flatMap((mailbox) => Object.keys(mailbox));
            for (const former of ['tenant_id', 'client_id', 'secret_expires_on', 'secret']) {
                expect(keys, `odpověď nemá pole ${former} starého přihlášení`).not.toContain(former);
            }
        } finally {
            page.off('request', watch);
            en.off('request', watch);
        }
        expect(refused, 'nikdy Vyzkoušet, změna, Stáhnout ani Připojit cizí schránky, nikdy spojení na Microsoft').toEqual([]);
    });
});
