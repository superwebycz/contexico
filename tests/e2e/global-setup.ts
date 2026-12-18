import { chromium, type FullConfig } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { BASE_URL, DOCUMENTS_ROOT, DROP_USER, INBOX_ROOT, MODULES_ROOT, PASSWORD, ROOT, STATE_DIR, THUMBNAILS_ROOT, USERS, serverEnv } from './support/env';
import { LANGUAGE_DOCUMENT_NAME, LANGUAGE_SEED, LANGUAGE_USERS, languageState, type LanguageAccount } from './support/language';

function artisan(...args: string[]): string {
    return execFileSync('php', ['artisan', ...args], { cwd: ROOT, env: serverEnv(), encoding: 'utf8' });
}

export default async function globalSetup(_config: FullConfig): Promise<void> {
    fs.rmSync(DOCUMENTS_ROOT, { recursive: true, force: true });
    fs.rmSync(THUMBNAILS_ROOT, { recursive: true, force: true });
    fs.rmSync(STATE_DIR, { recursive: true, force: true });
    fs.rmSync(INBOX_ROOT, { recursive: true, force: true });
    fs.mkdirSync(INBOX_ROOT, { recursive: true });
    fs.rmSync(MODULES_ROOT, { recursive: true, force: true });
    fs.mkdirSync(MODULES_ROOT, { recursive: true });
    fs.mkdirSync(STATE_DIR, { recursive: true });

    artisan('migrate:fresh', '--force', '--seed', '--seeder=Database\\Seeders\\E2eSeeder');

    const ids = artisan('tinker', '--execute', [
        'echo json_encode([',
        '"bobDocument" => App\\Models\\Document::where("name", "Bobova tajná faktura")->value("id"),',
        '"aliceV1Document" => App\\Models\\Document::where("name", "Faktura na verzi 1")->value("id"),',
        '"aliceArchivedDocument" => App\\Models\\Document::where("name", "Smlouva v archivu")->value("id"),',
        '"invoiceType" => App\\Models\\DocumentType::where("code", "invoice")->value("id"),',
        '"contractType" => App\\Models\\DocumentType::where("code", "contract")->value("id"),',
        ']);',
    ].join(''));
    fs.writeFileSync(path.join(STATE_DIR, 'seed.json'), ids.trim().split('\n').pop() ?? '{}');

    const language = JSON.parse(artisan('tinker', '--execute', [
        'echo json_encode([',
        ...(Object.keys(LANGUAGE_USERS) as LanguageAccount[]).map((account) => {
            const user = LANGUAGE_USERS[account];
            const role = user.admin ? 'App\\Models\\Role::administrator()->id' : 'App\\Models\\Role::defaultRole()?->id';
            return `"${account}" => App\\Models\\User::create(["name" => "${user.name}", "email" => "${user.email}", "password" => "${PASSWORD}", "role_id" => ${role}])->id,`;
        }),
        '"invoiceType" => App\\Models\\DocumentType::where("code", "invoice")->value("id"),',
        '"finance" => App\\Models\\Department::where("name", "Finance")->value("id"),',
        ']);',
    ].join('')).trim().split('\n').pop() ?? '{}') as { invoiceType: number; finance: number };

    const dropUser = artisan('tinker', '--execute', `echo App\\Models\\User::create(["name" => "${DROP_USER.name}", "email" => "${DROP_USER.email}", "password" => "${PASSWORD}", "role_id" => App\\Models\\Role::defaultRole()?->id])->id;`).trim().split('\n').pop() ?? '';
    if (!/^\d+$/.test(dropUser)) {
        throw new Error(`The e2e account ${DROP_USER.email} was not created: ${dropUser}`);
    }

    const browser = await chromium.launch();
    for (const [account, user] of [...Object.entries(USERS), [DROP_USER.account, DROP_USER] as const]) {
        const context = await browser.newContext({ baseURL: BASE_URL });
        const page = await context.newPage();
        await page.goto('/login');
        await page.locator('#email').fill(user.email);
        await page.locator('#password').fill(PASSWORD);
        await page.getByRole('button', { name: 'Přihlásit' }).click();
        await page.waitForURL('**/dashboard');
        await context.storageState({ path: path.join(STATE_DIR, `${account}.json`) });
        await context.close();
    }
    for (const account of Object.keys(LANGUAGE_USERS) as LanguageAccount[]) {
        const context = await browser.newContext({ baseURL: BASE_URL });
        const page = await context.newPage();
        await page.goto('/login');
        await page.locator('#email').fill(LANGUAGE_USERS[account].email);
        await page.locator('#password').fill(PASSWORD);
        await page.locator('#login-submit').click();
        await page.waitForURL('**/dashboard');
        if (!LANGUAGE_USERS[account].admin) {
            const created = await page.evaluate(async (body) => {
                const dms = (window as unknown as { dms: { request: (method: string, path: string, body?: unknown) => Promise<{ status: number; data: { data?: { id?: number } } | null }> } }).dms;
                const r = await dms.request('POST', '/documents', body);
                return { status: r.status, id: r.data?.data?.id ?? null, body: JSON.stringify(r.data) };
            }, {
                name: LANGUAGE_DOCUMENT_NAME, document_type_id: language.invoiceType, department_id: language.finance,
                metadata: { invoice_number: 'LANG-1', variable_symbol: '2110', quantity: 12000, due_date: '2026-10-17', amount_total: { value: 1250.5, currency: 'CZK' } },
            });
            if (created.status !== 201 || created.id === null) {
                throw new Error(`The document of ${account} was not created: POST /api/documents answered ${created.status} ${created.body}`);
            }
            fs.writeFileSync(LANGUAGE_SEED, JSON.stringify({ document: created.id }));
        }
        await context.storageState({ path: languageState(account) });
        await context.close();
    }
    await browser.close();
}
