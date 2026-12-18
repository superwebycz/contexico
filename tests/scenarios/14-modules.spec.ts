import { test, expect, request as playwrightRequest, type Page } from '@playwright/test';
import { execFile, execFileSync, spawn } from 'node:child_process';
import { promisify } from 'node:util';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import net, { type AddressInfo } from 'node:net';
import path from 'node:path';
import {
    PEOPLE, ROOT, activateModule, code, confirmDialog, createDepartment, createDocument, createRule, createType, decide, deleteRule, dropIntoInbox, ensureUsers, fixture, guardScenarioInbox,
    guardScenarioModules, login, moduleId, moduleRow, openInboxItem, pageAs, processQueue, putModule, refreshModules, scanInbox, setWorkflow, submitForApproval, uid,
} from './support';

type Received = { event: string; signature: string; body: string };

/**
 * A webhook receiver on 127.0.0.1 (the dev instance needs MODULES_ALLOW_PRIVATE_NETWORK=true).
 */
async function receiver(status: () => number): Promise<{ url: string; received: Received[]; close: () => Promise<void> }> {
    const received: Received[] = [];
    const server = http.createServer((request, response) => {
        let body = '';
        request.on('data', (chunk) => { body += chunk; });
        request.on('end', () => {
            received.push({ event: String(request.headers['x-contexico-event']), signature: String(request.headers['x-contexico-signature']), body });
            response.writeHead(status()).end();
        });
    });
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address() as AddressInfo;
    return { url: `http://127.0.0.1:${port}/hook`, received, close: () => new Promise((resolve) => server.close(() => resolve())) };
}

/**
 * Asynchronous on purpose: the receiver runs in this process and must answer while the dispatcher waits.
 */
async function dispatchWebhooks(): Promise<void> {
    await promisify(execFile)('php', ['artisan', 'contexico:webhooks-dispatch'], { cwd: ROOT, timeout: 60_000 });
}

/**
 * Runs the dispatcher until the condition holds; the dev scheduler may hold the dispatch lock for a while.
 */
async function deliverUntil(condition: () => boolean): Promise<void> {
    for (let i = 0; i < 45 && !condition(); i++) {
        await dispatchWebhooks();
        if (!condition()) await new Promise((resolve) => setTimeout(resolve, 2000));
    }
}

async function freePort(): Promise<number> {
    const server = net.createServer();
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address() as AddressInfo;
    await new Promise((resolve) => server.close(resolve));
    return port;
}

async function waitForPort(port: number): Promise<void> {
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

/**
 * The external API seen by a module token.
 */
async function ext(baseURL: string, token: string) {
    return playwrightRequest.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
}

async function internal<T>(admin: Page, method: string, uri: string): Promise<T> {
    return admin.evaluate(async ([m, u]) => (await (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: unknown }> } }).dms.request(m, u)).data, [method, uri]) as Promise<T>;
}

async function userId(admin: Page, email: string): Promise<number> {
    const result = await internal<{ data: { id: number; email: string }[] }>(admin, 'GET', '/admin/users?q=' + encodeURIComponent(email));
    const user = result.data.find((u) => u.email === email);
    if (!user) throw new Error(`User ${email} not found.`);
    return user.id;
}

async function deliveryCount(admin: Page, id: string): Promise<number> {
    return (await internal<{ data: unknown[] }>(admin, 'GET', `/admin/modules/${id}/deliveries`)).data.length;
}

function validSignature(secret: string, header: string, body: string): boolean {
    const match = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(header);
    return match !== null && crypto.createHmac('sha256', secret).update(`${match[1]}.${body}`).digest('hex') === match[2];
}

// Milník 9 (SC-73 až SC-82). Popisy modulů vznikají jen ve vyhrazeném adresáři SCENARIO_MODULES_PATH.

test.describe.serial('Moduly a externí API', () => {
    let admin: Page;
    let baseURL: string;

    const reader = moduleId('ctenar');
    const broken = moduleId('rozbity');
    let readerToken = '';

    test.beforeAll(async ({ browser }, info) => {
        baseURL = String(info.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
        await guardScenarioModules(admin);
    });

    test('SC-73 obnovený seznam ukáže platný modul jako Neaktivní s požadavky a neplatný se srozumitelným důvodem', async () => {
        test.setTimeout(120_000);
        putModule(reader, { name: `Čtenář ${reader}`, scopes: ['catalog:read', 'documents:read'] });
        putModule(broken, { name: `Rozbitý ${broken}`, scopes: ['neexistuje:read'] });

        await refreshModules(admin);
        await expect(admin.locator('.sidebar').getByRole('link', { name: 'Moduly' })).toHaveClass(/active/);
        await expect(admin.getByText('Připravujeme')).toHaveCount(0);
        await expect(moduleRow(admin, reader).locator('[data-module-status]')).toHaveText('Neaktivní');
        await expect(moduleRow(admin, broken).locator('[data-module-status]')).toHaveText('Neplatný');

        await moduleRow(admin, broken).getByRole('button', { name: 'Detail' }).click();
        await expect(admin.locator('#module-reason')).toHaveText('Modul žádá neznámé oprávnění.');
        await moduleRow(admin, reader).getByRole('button', { name: 'Detail' }).click();
        await expect(admin.locator('#module-detail [data-scope="documents:read"] .badge')).toHaveText('vysoké riziko');
    });

    test('SC-74 aktivace vypíše rizika, token a tajemství se ukážou jen jednou', async () => {
        await moduleRow(admin, reader).getByRole('button', { name: 'Aktivovat' }).click();
        await expect(admin.locator('#module-activate-dialog [data-scope="catalog:read"] .badge')).toHaveText('nízké riziko');
        await expect(admin.locator('#module-activate-dialog [data-scope="documents:read"] .badge')).toHaveText('vysoké riziko');
        await admin.locator('#module-activate-dialog').getByRole('button', { name: 'Zrušit' }).click();

        readerToken = (await activateModule(admin, reader)).token;
        expect(readerToken).toMatch(/^ctx_/);

        await admin.reload();
        await expect(moduleRow(admin, reader).locator('[data-module-status]')).toHaveText('Aktivní');
        await expect(admin.locator('#module-token')).toBeHidden();
        expect(await admin.content()).not.toContain(readerToken);
    });

    test('SC-77 externí API: token modulu projde jen se schválenými scopes, tokeny se nezaměňují', async () => {
        const api = await playwrightRequest.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${readerToken}`, Accept: 'application/json' } });

        const me = await api.get('/api/ext/v1/me');
        expect(me.status()).toBe(200);
        expect((await me.json()).data.scopes).toEqual(['catalog:read', 'documents:read']);
        expect((await api.get('/api/ext/v1/documents?limit=5')).status()).toBe(200);

        const search = await api.get('/api/ext/v1/search?q=smlouva');
        expect(search.status()).toBe(403);
        expect((await search.json()).error.code).toBe('scope_missing');

        expect((await api.get('/api/documents')).status(), 'A module token does not open the internal API.').toBe(401);
        const sessionOnExt = await admin.evaluate(async () => (await fetch('/api/ext/v1/me', { headers: { Accept: 'application/json' } })).status);
        expect(sessionOnExt, 'A user session does not open the external API.').toBe(401);
        await api.dispose();
    });

    test('SC-75 přijímač dostane podepsané webhooky jen pro schválené události, bez jmen a hodnot', async ({ browser }) => {
        test.setTimeout(240_000);
        const hook = await receiver(() => 204);
        const id = moduleId('prijemce');
        const department = uid('Středisko webhooků');
        const typeName = uid('Typ webhooků');
        const documentName = uid('Doklad pro webhook');
        ensureUsers([PEOPLE.author, PEOPLE.chief]);
        await createDepartment(admin, department);
        await createType(admin, typeName, code('webhook'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        await setWorkflow(admin, department, [{ name: 'Vedoucí', approvers: [PEOPLE.chief.name] }]);
        putModule(id, { name: `Příjemce ${id}`, scopes: ['documents:read'], events: ['document.created', 'document.approved'], webhook_url: hook.url });
        await refreshModules(admin);
        const { secret } = await activateModule(admin, id);
        expect(secret).toMatch(/^whsec_/);

        const [author, chief] = await Promise.all([PEOPLE.author, PEOPLE.chief].map((person) => pageAs(browser, baseURL, person)));
        const documentId = await createDocument(author, typeName, department, documentName, { note: 'tajná hodnota' });
        await submitForApproval(author, documentId);
        await decide(chief, documentId, 'Schválit');
        const mineOf = () => hook.received.filter((r) => JSON.parse(r.body).data.document_id === documentId);
        await deliverUntil(() => mineOf().length >= 2);

        const mine = mineOf();
        expect(mine.map((r) => r.event).sort()).toEqual(['document.approved', 'document.created']);
        for (const delivery of mine) {
            expect(validSignature(secret, delivery.signature, delivery.body)).toBe(true);
            expect(delivery.body).not.toContain(documentName);
            expect(delivery.body).not.toContain('tajná hodnota');
        }

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Log doručení' }).click();
        await expect(admin.locator('#module-deliveries tr[data-delivery-status="delivered"]')).toHaveCount(hook.received.length);
        await Promise.all([author, chief].map((page) => page.context().close()));
        await hook.close();
    });

    test('SC-76 při chybě přijímače se doručení opakuje a selhání je vidět, po opravě se doručí', async () => {
        test.setTimeout(240_000);
        let status = 500;
        const hook = await receiver(() => status);
        const id = moduleId('padajici');
        putModule(id, { name: `Padající ${id}`, scopes: ['documents:read'], events: ['document.created'], webhook_url: hook.url });
        await refreshModules(admin);
        await activateModule(admin, id);

        const department = uid('Středisko opakování');
        const typeName = uid('Typ opakování');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('opakovani'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        await createDocument(admin, typeName, department, uid('Doklad pro opakování'), {});
        await deliverUntil(() => hook.received.length > 0);
        expect(hook.received.length).toBeGreaterThan(0);

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Log doručení' }).click();
        await expect(admin.locator('#module-deliveries tr[data-delivery-status="pending"]').first()).toContainText('500');

        status = 204;
        execFileSync('php', ['artisan', 'tinker', '--execute', `App\\Models\\WebhookDelivery::query()->whereHas('module', fn ($q) => $q->where('slug', ${JSON.stringify(id)}))->where('status', 'pending')->update(['next_attempt_at' => now()]);`], { cwd: ROOT, stdio: 'pipe' });
        const before = hook.received.length;
        await deliverUntil(() => hook.received.length > before);
        await admin.reload();
        await moduleRow(admin, id).getByRole('button', { name: 'Log doručení' }).click();
        await expect(admin.locator('#module-deliveries tr[data-delivery-status="delivered"]')).not.toHaveCount(0);
        await expect(admin.locator('#module-deliveries tr[data-delivery-status="pending"]')).toHaveCount(0);
        await hook.close();
    });

    test('SC-78 ukázkový modul suggest-demo navrhne typ; pravidlo má přednost a modul doplní jen chybějící pole', async () => {
        test.setTimeout(360_000);
        await guardScenarioInbox(admin);
        const id = moduleId('navrhy');
        const department = uid('Středisko návrhů');
        const typeName = uid('Typ návrhů');
        const marker = moduleId('soubor');
        const fileByModule = `modul-${marker}.pdf`;
        const fileByRule = `pravidlo-${marker}.pdf`;
        const ruleName = uid('Pravidlo před modulem');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('navrhy'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);

        const port = await freePort();
        const demo = JSON.parse(fs.readFileSync(path.join(ROOT, 'examples/modules/suggest-demo/manifest.json'), 'utf8')) as Record<string, unknown>;
        putModule(id, { ...demo, id, name: `Návrhy ${id}`, webhook_url: `http://127.0.0.1:${port}/hook` });
        await refreshModules(admin);
        const { token, secret } = await activateModule(admin, id);
        const server = spawn('php', ['-S', `127.0.0.1:${port}`, path.join(ROOT, 'examples/modules/suggest-demo/server.php')], {
            env: { ...process.env, CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: token, CONTEXICO_WEBHOOK_SECRET: secret, SUGGEST_KEYWORD: 'daňový doklad', SUGGEST_TYPE: typeName },
            stdio: 'ignore',
        });
        try {
            await waitForPort(port);
            dropIntoInbox(fileByModule, 'klasifikace-faktura.pdf');
            await scanInbox(admin, [fileByModule]);
            processQueue();
            await expect.poll(async () => {
                await dispatchWebhooks();
                processQueue();
                expect(await openInboxItem(admin, fileByModule)).toBe(true);
                // the notice appears only after the item and its suggestion have loaded through the API
                const notice = admin.locator('#suggestion-notice');
                return notice.waitFor({ state: 'visible', timeout: 5_000 }).then(() => notice.innerText(), () => '');
            }, { timeout: 150_000, intervals: [3000] }).toContain(`Navrženo modulem Návrhy ${id}`);
            await expect(admin.locator('#document-type option:checked')).toHaveText(typeName);
        } finally {
            server.kill();
        }

        await createRule(admin, { name: ruleName, conditions: [{ source: 'filename', operator: 'contains_any', value: `pravidlo-${marker}` }], type: typeName, department });
        try {
            dropIntoInbox(fileByRule, 'klasifikace-faktura.pdf');
            await scanInbox(admin, [fileByRule]);
            processQueue();
            expect(await openInboxItem(admin, fileByRule)).toBe(true);
            const itemId = Number(admin.url().split('/').pop());
            const api = await ext(baseURL, token);
            const types = (await (await api.get('/api/ext/v1/catalog/document-types')).json()).data as { id: number; name: string }[];
            const typeId = types.find((type) => type.name === typeName)?.id;
            const put = await api.put(`/api/ext/v1/inbox/${itemId}/suggestion`, { data: { document_type_id: typeId, fields: [{ key: 'note', value: 'doplněno modulem', evidence: 'daňový doklad' }] } });
            expect(put.status()).toBe(200);
            await api.dispose();
            processQueue();

            await admin.reload();
            await expect(admin.locator('#suggestion-notice')).toContainText('Navrženo pravidlem');
            await expect(admin.locator('#meta-note')).toHaveValue('doplněno modulem');
            await expect(admin.locator('label[for="meta-note"] .badge.suggested')).toHaveAttribute('title', new RegExp(`Navrženo modulem Návrhy ${id}`));
            await expect(admin.locator('label[for="meta-note"] .badge.suggested')).toHaveText('navrženo modulem');
        } finally {
            await deleteRule(admin, ruleName).catch(() => undefined);
        }

        await admin.goto('/modules');
        await moduleRow(admin, id).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Neaktivní');
        processQueue();
        expect(await openInboxItem(admin, fileByModule)).toBe(true);
        await expect(admin.locator('#suggestion-notice')).toBeHidden();
    });

    test('SC-79 přidaný scope čeká na schválení a do potvrzení nefunguje; token zůstane stejný', async () => {
        test.setTimeout(180_000);
        const id = moduleId('rozsireni');
        putModule(id, { name: `Rozšíření ${id}`, scopes: ['catalog:read'] });
        await refreshModules(admin);
        const { token } = await activateModule(admin, id);
        const api = await ext(baseURL, token);
        expect((await api.get('/api/ext/v1/search?q=smlouva')).status()).toBe(403);

        putModule(id, { name: `Rozšíření ${id}`, scopes: ['catalog:read', 'search:read'] });
        await refreshModules(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Vyžaduje schválení');
        const before = await api.get('/api/ext/v1/search?q=smlouva');
        expect(before.status()).toBe(403);
        expect((await before.json()).error.code).toBe('scope_missing');

        const again = await activateModule(admin, id, 'Potvrdit nové požadavky');
        expect(again.token, 'Re-approval does not issue a new token.').toBe('');
        expect((await api.get('/api/ext/v1/search?q=smlouva')).status()).toBe(200);
        await api.dispose();
    });

    test('SC-80 obnovení tokenu zneplatní starý, deaktivace zneplatní token a zastaví doručování', async () => {
        test.setTimeout(240_000);
        const hook = await receiver(() => 204);
        const id = moduleId('rotace');
        putModule(id, { name: `Rotace ${id}`, scopes: ['documents:read'], events: ['document.created'], webhook_url: hook.url });
        await refreshModules(admin);
        const old = (await activateModule(admin, id)).token;

        await moduleRow(admin, id).getByRole('button', { name: 'Obnovit token' }).click();
        await confirmDialog(admin);
        await expect(admin.locator('#module-token')).toHaveText(/^ctx_/);
        const renewed = (await admin.locator('#module-token').textContent()) ?? '';
        expect(renewed).not.toBe(old);
        const oldApi = await ext(baseURL, old);
        const newApi = await ext(baseURL, renewed);
        expect((await oldApi.get('/api/ext/v1/me')).status()).toBe(401);
        expect((await newApi.get('/api/ext/v1/me')).status()).toBe(200);

        await moduleRow(admin, id).getByRole('button', { name: 'Deaktivovat' }).click();
        await confirmDialog(admin);
        await expect(moduleRow(admin, id).locator('[data-module-status]')).toHaveText('Neaktivní');
        expect((await newApi.get('/api/ext/v1/me')).status()).toBe(401);

        const department = uid('Středisko po deaktivaci');
        const typeName = uid('Typ po deaktivaci');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('deakt'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        const before = await deliveryCount(admin, id);
        await createDocument(admin, typeName, department, uid('Doklad po deaktivaci'), {});
        await dispatchWebhooks();
        expect(await deliveryCount(admin, id)).toBe(before);
        expect(hook.received).toHaveLength(0);
        await Promise.all([oldApi.dispose(), newApi.dispose(), hook.close()]);
    });

    test('SC-81 modul založí koncept jménem uživatele, upraví jen vlastní a Idempotency-Key vrátí tentýž doklad', async ({ browser }) => {
        test.setTimeout(240_000);
        ensureUsers([PEOPLE.author]);
        const id = moduleId('zapisovac');
        const department = uid('Středisko modulu');
        const typeName = uid('Typ modulu');
        const name = uid('Koncept od modulu');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('zapis'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        const foreign = await createDocument(admin, typeName, department, uid('Cizí doklad'), {});
        putModule(id, { name: `Zapisovač ${id}`, scopes: ['catalog:read', 'documents:create', 'documents:update', 'files:write'] });
        await refreshModules(admin);
        const api = await ext(baseURL, (await activateModule(admin, id)).token);

        const types = (await (await api.get('/api/ext/v1/catalog/document-types')).json()).data as { id: number; name: string }[];
        const departments = (await (await api.get('/api/ext/v1/catalog/departments')).json()).data as { id: number; name: string }[];
        const body = {
            name, document_type_id: types.find((t) => t.name === typeName)?.id, department_id: departments.find((d) => d.name === department)?.id,
            metadata: { note: 'od modulu' }, on_behalf_of_user_id: await userId(admin, PEOPLE.author.email),
        };
        const key = moduleId('klic');
        const created = await api.post('/api/ext/v1/documents', { data: body, headers: { 'Idempotency-Key': key } });
        expect(created.status()).toBe(201);
        const documentId = (await created.json()).data.id as number;
        const repeated = await api.post('/api/ext/v1/documents', { data: body, headers: { 'Idempotency-Key': key } });
        expect(repeated.status()).toBe(200);
        expect((await repeated.json()).data.id).toBe(documentId);

        const renamed = `${name} upraveno`;
        expect((await api.put(`/api/ext/v1/documents/${documentId}`, { data: { name: renamed, department_id: body.department_id, metadata: { note: 'upraveno' } } })).status()).toBe(200);
        const upload = await api.post(`/api/ext/v1/documents/${documentId}/files`, { multipart: { file: { name: 'sample.pdf', mimeType: 'application/pdf', buffer: fs.readFileSync(fixture('sample.pdf')) } } });
        expect(upload.status()).toBe(201);
        expect((await api.put(`/api/ext/v1/documents/${foreign}`, { data: { name: 'X', department_id: body.department_id } })).status()).toBe(404);
        await api.dispose();

        const author = await pageAs(browser, baseURL, PEOPLE.author);
        await author.goto(`/documents/${documentId}`);
        await expect(author.getByRole('heading', { name: renamed })).toBeVisible();
        await expect(author.getByRole('cell', { name: 'sample.pdf' })).toBeVisible();
        await author.goto('/documents');
        await expect(author.getByRole('link', { name: renamed })).toBeVisible();
        await author.context().close();

        const audit = await internal<{ data: { event: string; sentence: string }[] }>(admin, 'GET', `/audit?document_id=${documentId}`);
        expect(audit.data.find((row) => row.event === 'document.created')?.sentence).toContain(`Modul Zapisovač ${id} jménem ${PEOPLE.author.name}`);
    });

    test('SC-82 modul nedostane událost, kterou sám vyvolal; jiný modul ano', async () => {
        test.setTimeout(240_000);
        ensureUsers([PEOPLE.author]);
        const loopHook = await receiver(() => 204);
        const otherHook = await receiver(() => 204);
        const loop = moduleId('smycka');
        const other = moduleId('pozorovatel');
        const department = uid('Středisko smyčky');
        const typeName = uid('Typ smyčky');
        await createDepartment(admin, department);
        await createType(admin, typeName, code('smycka'), [{ name: 'Poznámka', key: 'note', type: 'Text' }]);
        putModule(loop, { name: `Smyčka ${loop}`, scopes: ['catalog:read', 'documents:read', 'documents:create'], events: ['document.created'], webhook_url: loopHook.url });
        putModule(other, { name: `Pozorovatel ${other}`, scopes: ['documents:read'], events: ['document.created'], webhook_url: otherHook.url });
        await refreshModules(admin);
        const api = await ext(baseURL, (await activateModule(admin, loop)).token);
        await activateModule(admin, other);

        const types = (await (await api.get('/api/ext/v1/catalog/document-types')).json()).data as { id: number; name: string }[];
        const departments = (await (await api.get('/api/ext/v1/catalog/departments')).json()).data as { id: number; name: string }[];
        const before = await deliveryCount(admin, loop);
        const created = await api.post('/api/ext/v1/documents', { data: {
            name: uid('Doklad ze smyčky'), document_type_id: types.find((t) => t.name === typeName)?.id, department_id: departments.find((d) => d.name === department)?.id,
            metadata: {}, on_behalf_of_user_id: await userId(admin, PEOPLE.author.email),
        } });
        expect(created.status()).toBe(201);
        const documentId = (await created.json()).data.id as number;

        const seen = (hook: { received: Received[] }) => hook.received.some((r) => JSON.parse(r.body).data.document_id === documentId);
        await deliverUntil(() => seen(otherHook));
        expect(seen(otherHook)).toBe(true);
        expect(seen(loopHook)).toBe(false);
        expect(await deliveryCount(admin, loop)).toBe(before);
        await Promise.all([api.dispose(), loopHook.close(), otherHook.close()]);
    });
});
