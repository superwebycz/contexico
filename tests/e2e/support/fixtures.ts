import { test as base, expect, type Browser, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { STATE_DIR, type Account } from './env';

export type Seed = { bobDocument: number; aliceV1Document: number; aliceArchivedDocument: number; invoiceType: number; contractType: number };

type Problems = { list: string[] };

export async function watch(page: Page, problems: Problems): Promise<void> {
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

export async function untranslatedKeys(page: Page): Promise<string[]> {
    if (page.isClosed()) {
        return [];
    }
    const text = await page.locator('body').innerText().catch(() => '');
    return text.match(/\b(dms|validation|currencies)\.[a-z_]+\.[a-z_.]+\b/g) ?? [];
}

export async function pageAs(browser: Browser, role: Account, problems: Problems): Promise<Page> {
    const context = await browser.newContext({ storageState: path.join(STATE_DIR, `${role}.json`) });
    const page = await context.newPage();
    await watch(page, problems);
    return page;
}

export async function roleSession(browser: Browser, role: Account, problems: Problems, use: (page: Page) => Promise<void>): Promise<void> {
    const page = await pageAs(browser, role, problems);
    await use(page);
    problems.list.push(...(await untranslatedKeys(page)).map((key) => `untranslated key: ${key}`));
    await page.context().close();
}

export const test = base.extend<{
    problems: Problems;
    guard: void;
    seed: Seed;
    asAdmin: Page;
    asAlice: Page;
    asBob: Page;
    asCarol: Page;
    asDave: Page;
    asErin: Page;
    asFrank: Page;
}>({
    problems: async ({}, use) => {
        await use({ list: [] });
    },
    guard: [async ({ page, problems }, use) => {
        await watch(page, problems);
        await use();
        problems.list.push(...(await untranslatedKeys(page)).map((key) => `untranslated key: ${key}`));
        expect(problems.list, 'browser errors, server errors or untranslated keys').toEqual([]);
    }, { auto: true }],
    seed: async ({}, use) => {
        await use(JSON.parse(fs.readFileSync(path.join(STATE_DIR, 'seed.json'), 'utf8')) as Seed);
    },
    asAdmin: async ({ browser, problems }, use) => roleSession(browser, 'admin', problems, use),
    asAlice: async ({ browser, problems }, use) => roleSession(browser, 'alice', problems, use),
    asBob: async ({ browser, problems }, use) => roleSession(browser, 'bob', problems, use),
    asCarol: async ({ browser, problems }, use) => roleSession(browser, 'carol', problems, use),
    asDave: async ({ browser, problems }, use) => roleSession(browser, 'dave', problems, use),
    asErin: async ({ browser, problems }, use) => roleSession(browser, 'erin', problems, use),
    asFrank: async ({ browser, problems }, use) => roleSession(browser, 'frank', problems, use),
});

export { expect };
