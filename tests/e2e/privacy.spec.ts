import fs from 'node:fs';
import path from 'node:path';
import type { Page } from '@playwright/test';
import { test, expect } from './support/fixtures';
import { BASE_URL, INBOX_ROOT } from './support/env';
import { code, fixture, uid } from './support/ui';

type Answer<T> = { ok: boolean; status: number; data: T };

const OUR_COMPANY = [{ ico: '87654321', dic: null }];
const PARTNER_ICO = '16180339';

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body] as const) as Promise<Answer<T>>;
}

function listen(page: Page, outside: string[], violations: string[]): void {
    page.on('request', (request) => {
        const url = request.url();
        if (!url.startsWith(BASE_URL) && !url.startsWith('blob:') && !url.startsWith('data:')) outside.push(url);
    });
    page.on('console', (message) => {
        if (/Content Security Policy|Refused to/i.test(message.text())) violations.push(message.text());
    });
}

function expectStrictScripts(csp: string, uri: string): void {
    const scriptSrc = csp.split(';').map((directive) => directive.trim()).find((directive) => directive.startsWith('script-src ')) ?? '';
    expect(scriptSrc, uri).toMatch(/^script-src 'self' 'nonce-[A-Za-z0-9+/=]+'$/);
    expect(csp, uri).not.toContain('unsafe-eval');
}

async function documentWithPartner(admin: Page): Promise<{ document: number; type: number; party: number }> {
    const type = await api<{ data: { id: number } }>(admin, 'POST', '/document-types', {
        name: uid('Faktura soukromí'), code: code('faktura_soukromi'), counterparties: true,
        fields: [{ name: 'IČO dodavatele', key: 'supplier_ico', data_type: 'text', required: false }],
    });
    expect(type.status).toBe(201);
    const finance = (await api<{ data: { id: number; name: string }[] }>(admin, 'GET', '/departments')).data.data.find((department) => department.name === 'Finance');
    const document = await api<{ data: { id: number } }>(admin, 'POST', '/documents', {
        document_type_id: type.data.data.id, department_id: finance?.id, name: uid('Doklad soukromí'), metadata: { supplier_ico: PARTNER_ICO },
    });
    expect(document.status).toBe(201);
    const party = await api<{ data: { id: number }[] }>(admin, 'GET', `/counterparties?q=${PARTNER_ICO}`);
    expect(party.data.data).toHaveLength(1);
    return { document: document.data.data.id, type: type.data.data.id, party: party.data.data[0].id };
}

async function inboxItem(admin: Page): Promise<number> {
    const name = uid('soukromi').replace(/\s/g, '-') + '.pdf';
    const target = path.join(INBOX_ROOT, name);
    fs.copyFileSync(fixture('sample.pdf'), target);
    const past = new Date(Date.now() - 120_000);
    fs.utimesSync(target, past, past);
    expect((await api(admin, 'POST', '/admin/inbox/scan')).ok).toBe(true);
    let id = 0;
    await expect.poll(async () => {
        const items = await api<{ data: { id: number; original_name: string }[] }>(admin, 'GET', '/inbox');
        id = items.data.data.find((item) => item.original_name === name)?.id ?? 0;
        return id;
    }, { timeout: 30_000 }).toBeGreaterThan(0);
    return id;
}

test.describe('Soukromí a bezpečnostní hlavičky', () => {
    test('PRIV-01 hlavní obrazovky načítají jen z adresy aplikace a CSP nic neblokuje', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        const outside: string[] = [];
        const violations: string[] = [];
        listen(asAdmin, outside, violations);

        await asAdmin.goto('/dashboard');
        expect((await api(asAdmin, 'PUT', '/admin/settings', { our_company: OUR_COMPANY })).ok).toBe(true);
        try {
            const { document, type, party } = await documentWithPartner(asAdmin);
            const item = await inboxItem(asAdmin);

            for (const uri of ['/dashboard', '/documents', '/documents/create', '/documents?q=smlouva', '/search?q=smlouva', '/approvals', '/inbox', '/inbox/import',
                '/document-types', '/departments', '/indexing', '/classification-rules', '/audit', '/users', '/modules', '/system', '/settings', '/password',
                `/documents/${document}`, `/documents/${document}/edit`, '/counterparties', `/counterparties/${party}`, '/roles', '/reports', `/inbox/${item}`,
                '/document-types/create', `/document-types/${type}/edit`]) {
                const response = await asAdmin.goto(uri);
                expect(response?.status(), uri).toBe(200);
                await expect(asAdmin.locator('nav.sidebar')).toBeVisible();
                const csp = response?.headers()['content-security-policy'] ?? '';
                expect(csp, uri).toContain("frame-ancestors 'none'");
                expectStrictScripts(csp, uri);
                expect(response?.headers()['x-content-type-options'], uri).toBe('nosniff');
            }
        } finally {
            await asAdmin.goto('/dashboard');
            expect((await api(asAdmin, 'PUT', '/admin/settings', { our_company: [] })).ok).toBe(true);
        }

        expect(outside).toEqual([]);
        expect(violations).toEqual([]);
    });

    test('PRIV-02 přihlašovací stránka bez přihlášení načítá jen z adresy aplikace a CSP nic neblokuje', async ({ page }) => {
        const outside: string[] = [];
        const violations: string[] = [];
        listen(page, outside, violations);

        const response = await page.goto('/login');
        expect(response?.status()).toBe(200);
        await expect(page.locator('#login-submit')).toBeVisible();
        expect(response?.headers()['content-security-policy'] ?? '').toContain("frame-ancestors 'none'");
        expectStrictScripts(response?.headers()['content-security-policy'] ?? '', '/login');
        expect(response?.headers()['x-content-type-options']).toBe('nosniff');

        expect(outside).toEqual([]);
        expect(violations).toEqual([]);
    });
});
