import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import path from 'node:path';
import { code, confirmDialog, uid } from './support/ui';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';

// Milník 26, části B5–B6: blok Moje filtry v menu pod Dokumenty (pořadí, překreslení po uložení, přejmenování, smazání
// a přeřazení bez obnovení stránky, zvýraznění jen jednoho odkazu, skrytí se zavřenou sekcí a sbaleným panelem) a dialog
// Spravovat filtry (↑ ↓ myší i klávesnicí, Zrušit, Uložit pořadí jedním požadavkem, 422 z jiné karty, jiná chyba).
// Proti skutečnému API na contexico_test; každý test své filtry na začátku i na konci smaže přes API.
// S proměnnou M26_C_SHOTS (adresář) test MF-04 uloží snímky menu a dialogu při 1280 px (cs i en).

type Answer<T> = { ok: boolean; status: number; data: T };
type Item = { id: number; name: string };
type Me = { data: { navigation: { document_groups: Item[] } }; meta: { document_filters: Item[] } };

const LIST = /\/api\/documents\?/;
const SHOTS = process.env.M26_C_SHOTS ?? '';

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

/** Runs the action, waits for the request of the list it starts and for the page to finish it. */
async function listed(page: Page, action: () => Promise<unknown>): Promise<void> {
    const response = page.waitForResponse((r) => r.request().method() === 'GET' && LIST.test(r.url()));
    await action();
    await response;
    await expect(page.locator('#documents-title')).toBeVisible();
    await expect(page.locator('p', { hasText: /^(Načítám|Loading)/ }).first()).toBeHidden();
}

async function saveFilter(page: Page, criteria: Record<string, unknown>, name: string): Promise<Item> {
    const saved = await api<{ data: Item }>(page, 'POST', '/document-filters', { name, criteria });
    expect(saved.status, JSON.stringify(saved.data)).toBe(201);
    return { id: saved.data.data.id, name: saved.data.data.name };
}

async function forgetFilters(page: Page): Promise<void> {
    if (page.isClosed()) return;
    await page.goto('/dashboard');
    const list = await api<{ data: Item[] }>(page, 'GET', '/document-filters');
    for (const filter of list.data.data) await api(page, 'DELETE', `/document-filters/${filter.id}`);
}

async function stored(page: Page): Promise<string[]> {
    return (await api<{ data: Item[] }>(page, 'GET', '/document-filters')).data.data.map((filter) => filter.name);
}

async function nameDialog(page: Page, name: string): Promise<void> {
    await expect(page.locator('#filter-name-dialog')).toBeVisible();
    await page.locator('#filter-name').fill(name);
    await page.locator('#filter-name-save').click();
    await expect(page.locator('#filter-name-dialog')).toBeHidden();
}

async function menuNames(page: Page): Promise<string[]> {
    return (await page.locator('#nav-document-filters a').allInnerTexts()).map((text) => text.trim());
}

async function dialogNames(page: Page): Promise<string[]> {
    return (await page.locator('#filters-manage-list .manage-filter-name').allInnerTexts()).map((text) => text.trim());
}

/** The highlighted links under Dokumenty that are visible: documents, group:ID or filter:ID. */
function lit(page: Page): Promise<string[]> {
    return page.locator('nav.sidebar .nav-documents a.active').evaluateAll((links) => links
        .filter((link) => link.getClientRects().length > 0)
        .map((link) => link.id === 'nav-documents' ? 'documents' : ((link as HTMLElement).dataset.group ? `group:${(link as HTMLElement).dataset.group}` : `filter:${(link as HTMLElement).dataset.filter}`)));
}

function current(page: Page): Promise<string[]> {
    return page.locator('nav.sidebar [aria-current="page"]').evaluateAll((links) => links.map((link) => `filter:${(link as HTMLElement).dataset.filter}`));
}

function row(page: Page, name: string) {
    return page.locator('#filters-manage-list .manage-filter', { has: page.locator('.manage-filter-name', { hasText: name }) });
}

async function noHorizontalScroll(page: Page, label: string): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${label}: no horizontal scroll`).toBeLessThanOrEqual(0);
}

function overflow(page: Page): Promise<number> {
    return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
}

/**
 * With the panel open the page may scroll because of its own content (a wide table beside the panel); the menu must not
 * stick out of the panel and must add nothing to that: the same page without filters in /api/me scrolls as much.
 */
async function menuAddsNoScroll(page: Page, label: string, open: () => Promise<unknown>): Promise<void> {
    const panel = page.locator('nav.sidebar');
    await expect(page.locator('#nav-document-filters')).toBeVisible();
    expect(await panel.evaluate((nav) => nav.scrollWidth - nav.clientWidth), `${label}: nothing of the menu sticks out of the panel`).toBeLessThanOrEqual(0);
    const withMenu = await overflow(page);
    if (withMenu <= 0) return;
    await changeMe(page, (me) => { me.meta.document_filters = []; });
    try {
        await open();
        await expect(panel).toBeVisible();
        await page.waitForLoadState('networkidle');
        if (await panel.evaluate((nav) => nav.classList.contains('collapsed'))) await panel.locator('.nav-collapse').click();
        await expect(panel).not.toHaveClass(/collapsed/);
        await expect(page.locator('#nav-document-filters')).toBeHidden();
        await expect.poll(() => overflow(page), `${label}: Moje filtry add no horizontal scroll (${withMenu} px with them)`).toBeGreaterThanOrEqual(withMenu);
    } finally {
        await page.unroute('**/api/me');
    }
}

async function shot(page: Page, name: string): Promise<void> {
    if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${name}.png`) });
}

/** Counts the requests that change the order of the filters. */
function reorders(page: Page): string[] {
    const bodies: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/api/document-filters/reorder')) bodies.push(request.postData() ?? '');
    });
    return bodies;
}

/** Answers /api/me with a changed copy of the real answer. */
async function changeMe(page: Page, change: (me: Me) => void): Promise<void> {
    await page.route('**/api/me', async (route) => {
        const response = await route.fetch();
        const json = await response.json() as Me;
        change(json);
        await route.fulfill({ response, json });
    });
}

async function groupWithType(admin: Page): Promise<Item> {
    await admin.goto('/dashboard');
    const name = uid('Skupina menu');
    const group = await api<{ data: { id: number } }>(admin, 'POST', '/admin/document-groups', { name });
    expect(group.status).toBe(201);
    const type = await api(admin, 'POST', '/document-types', { name: uid('Typ menu'), code: code('typ_menu'), group_id: group.data.data.id });
    expect(type.status, JSON.stringify(type.data)).toBe(201);
    return { id: group.data.data.id, name };
}

test.describe('Moje filtry v menu a Spravovat filtry (milník 26, části B5–B6)', () => {
    test('MF-01 menu: filtry v uloženém pořadí, uložení, přejmenování a smazání bez obnovení stránky, celý název v title', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        await forgetFilters(asAdmin);
        try {
            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect(asAdmin.locator('#nav-document-filters'), 'no filter, no block').toBeHidden();
            await expect(asAdmin.locator('#documents-manage-filters')).toBeHidden();

            await listed(asAdmin, () => asAdmin.goto('/documents?status=draft'));
            await asAdmin.locator('#documents-save-filter').click();
            const first = uid('Koncepty');
            await nameDialog(asAdmin, first);
            await expect.poll(() => menuNames(asAdmin), 'the new filter is in the menu without a reload').toEqual([first]);
            const firstId = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            const firstLink = asAdmin.locator(`#nav-document-filters a[data-filter="${firstId}"]`);
            await expect(firstLink).toHaveAttribute('href', new RegExp(`/documents\\?filter=${firstId}$`));
            await expect(firstLink).toHaveAttribute('title', first);
            await expect(firstLink.locator('svg use')).toHaveAttribute('href', /#filter_list$/);
            await expect(asAdmin.locator('#nav-document-filters-title')).toHaveText('Moje filtry');
            await expect.poll(() => lit(asAdmin), 'only the link of the open filter').toEqual([`filter:${firstId}`]);
            await expect.poll(() => current(asAdmin)).toEqual([`filter:${firstId}`]);
            await expect(asAdmin.locator('#documents-manage-filters'), 'one filter: nothing to order').toBeHidden();

            await asAdmin.locator('#filter-status').selectOption('approved');
            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Filtrovat' }).click());
            await asAdmin.locator('#saved-filter-save-as').click();
            const second = uid('Schválené');
            await nameDialog(asAdmin, second);
            await expect.poll(() => menuNames(asAdmin), 'a new filter goes to the end').toEqual([first, second]);
            const secondId = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            await expect.poll(() => lit(asAdmin), 'the page switched to the new filter').toEqual([`filter:${secondId}`]);
            await expect.poll(() => current(asAdmin)).toEqual([`filter:${secondId}`]);
            await expect(asAdmin.locator('#documents-manage-filters'), 'two filters, a filter open').toBeVisible();

            await asAdmin.locator('#saved-filter-rename').click();
            const renamed = uid('Schválené přejmenované');
            await nameDialog(asAdmin, renamed);
            await expect.poll(() => menuNames(asAdmin), 'a renamed filter keeps its place').toEqual([first, renamed]);
            await expect(asAdmin.locator(`#nav-document-filters a[data-filter="${secondId}"]`)).toHaveAttribute('title', renamed);

            const long = `Faktury ve schvalování od dodavatele Netkraj a spol ${Date.now()}`.slice(0, 60);
            const third = await saveFilter(asAdmin, { status: 'rejected' }, long);
            await listed(asAdmin, () => asAdmin.reload());
            await expect.poll(() => menuNames(asAdmin), 'after a reload in the stored order').toEqual([first, renamed, long]);
            expect(await stored(asAdmin)).toEqual([first, renamed, long]);
            const longLink = asAdmin.locator(`#nav-document-filters a[data-filter="${third.id}"]`);
            await expect(longLink).toHaveAttribute('title', long);
            expect(await longLink.locator('.nav-label').evaluate((label) => label.scrollWidth > label.clientWidth), 'a long name is cut by CSS').toBe(true);
            await noHorizontalScroll(asAdmin, 'long name in the menu');

            await asAdmin.locator('#saved-filter-delete').click();
            await confirmDialog(asAdmin);
            await expect.poll(() => menuNames(asAdmin), 'a deleted filter leaves the menu without a reload').toEqual([first, long]);
            await expect.poll(() => lit(asAdmin), 'no filter open: Dokumenty').toEqual(['documents']);
            await expect.poll(() => current(asAdmin)).toEqual([]);

            await listed(asAdmin, () => firstLink.click());
            expect(new URL(asAdmin.url()).searchParams.get('filter')).toBe(String(firstId));
            await expect(asAdmin.locator('#documents-title')).toHaveText(first);
            await expect.poll(() => lit(asAdmin)).toEqual([`filter:${firstId}`]);
            await expect(asAdmin.locator('#nav-document-filters a .count')).toHaveCount(0);
        } finally {
            await forgetFilters(asAdmin);
        }
    });

    test('MF-02 zvýraznění: filtr se skupinou, skupina po zavření filtru, Dokumenty při zavřené sekci, sbaleném panelu a filtru či skupině mimo menu; šipka sekce', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        await forgetFilters(asAdmin);
        const group = await groupWithType(asAdmin);
        const filter = await saveFilter(asAdmin, { group_id: String(group.id), status: 'draft' }, uid('Koncepty skupiny'));
        const groupLink = asAdmin.locator(`nav.sidebar a[data-group="${group.id}"]`);
        const toggle = asAdmin.locator('nav.sidebar .nav-toggle');
        try {
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${filter.id}`));
            await expect(groupLink).toBeVisible();
            await expect.poll(() => lit(asAdmin), 'the filter of a group: only the filter, not the group').toEqual([`filter:${filter.id}`]);
            await expect(groupLink).not.toHaveClass(/active/);

            await listed(asAdmin, () => asAdmin.getByRole('button', { name: 'Zrušit filtry' }).click());
            expect(new URL(asAdmin.url()).search, 'the group stays after the filter closes').toBe(`?group=${group.id}`);
            await expect.poll(() => lit(asAdmin), 'the group, learnt from the page without a reload').toEqual([`group:${group.id}`]);

            await listed(asAdmin, () => asAdmin.locator(`#nav-document-filters a[data-filter="${filter.id}"]`).click());
            await expect.poll(() => lit(asAdmin)).toEqual([`filter:${filter.id}`]);

            await expect(toggle).toHaveAttribute('aria-label', 'Skrýt skupiny dokumentů a Moje filtry');
            await toggle.click();
            await expect(asAdmin.locator('#nav-document-filters'), 'hidden with the groups when the section is closed').toBeHidden();
            await expect(groupLink).toBeHidden();
            await expect.poll(() => lit(asAdmin), 'closed section: Dokumenty').toEqual(['documents']);
            await expect(toggle).toHaveAttribute('aria-label', 'Zobrazit skupiny dokumentů a Moje filtry');
            await toggle.click();
            await expect(asAdmin.locator('#nav-document-filters')).toBeVisible();
            await expect.poll(() => lit(asAdmin)).toEqual([`filter:${filter.id}`]);

            await asAdmin.locator('nav.sidebar .nav-collapse').click();
            await expect(asAdmin.locator('nav.sidebar')).toHaveClass(/collapsed/);
            await expect(asAdmin.locator('#nav-document-filters'), 'hidden in the collapsed panel').toBeHidden();
            await expect(toggle).toBeHidden();
            await expect.poll(() => lit(asAdmin), 'collapsed panel: Dokumenty').toEqual(['documents']);
            await asAdmin.locator('nav.sidebar .nav-collapse').click();
            await expect(asAdmin.locator('nav.sidebar')).not.toHaveClass(/collapsed/);
            await expect.poll(() => lit(asAdmin)).toEqual([`filter:${filter.id}`]);

            await changeMe(asAdmin, (me) => { me.meta.document_filters = me.meta.document_filters.filter((item) => item.id !== filter.id); });
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${filter.id}`));
            await expect(asAdmin.locator('#documents-title')).toHaveText(filter.name);
            await expect.poll(() => lit(asAdmin), 'the open filter is not in the menu: Dokumenty, not the group').toEqual(['documents']);
            await asAdmin.unroute('**/api/me');

            await changeMe(asAdmin, (me) => { me.data.navigation.document_groups = []; });
            await listed(asAdmin, () => asAdmin.goto(`/documents?group=${group.id}`));
            await expect(toggle, 'filters alone show the arrow').toBeVisible();
            await expect(toggle).toHaveAttribute('aria-label', 'Skrýt Moje filtry');
            await expect.poll(() => lit(asAdmin), 'the active group is not in the menu: Dokumenty').toEqual(['documents']);
            await asAdmin.unroute('**/api/me');

            await changeMe(asAdmin, (me) => { me.meta.document_filters = []; });
            await listed(asAdmin, () => asAdmin.goto(`/documents?group=${group.id}`));
            await expect(toggle).toHaveAttribute('aria-label', 'Skrýt skupiny dokumentů');
            await expect(asAdmin.locator('#nav-document-filters')).toBeHidden();
            await expect.poll(() => lit(asAdmin)).toEqual([`group:${group.id}`]);
            await asAdmin.unroute('**/api/me');

            await asAdmin.goto('/documents?group=999999');
            await expect(asAdmin.locator('div.error')).toBeVisible();
            await expect.poll(() => lit(asAdmin), 'a group that is not in the menu: Dokumenty').toEqual(['documents']);

            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect.poll(() => lit(asAdmin), 'no group, no filter: Dokumenty').toEqual(['documents']);

            await asAdmin.goto('/dashboard');
            await expect(asAdmin.locator('#nav-document-filters a')).toHaveCount(1);
            await expect.poll(() => lit(asAdmin), 'another page: nothing under Dokumenty').toEqual([]);
        } finally {
            await asAdmin.unroute('**/api/me');
            await forgetFilters(asAdmin);
        }
    });

    test('MF-03 Spravovat filtry: od dvou filtrů, ↑ ↓ myší i klávesnicí, Zrušit nic nezmění, Uložit pořadí jedním požadavkem, menu bez obnovení i po něm, 422 z jiné karty, jiná chyba', async ({ asAdmin }) => {
        test.setTimeout(150_000);
        await forgetFilters(asAdmin);
        const a = await saveFilter(asAdmin, { status: 'draft' }, uid('Alfa'));
        const button = asAdmin.locator('#documents-manage-filters');
        const dialog = asAdmin.locator('#filters-manage-dialog');
        const posted = reorders(asAdmin);
        try {
            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect.poll(() => menuNames(asAdmin)).toEqual([a.name]);
            await expect(button, 'one filter: hidden').toBeHidden();
            await listed(asAdmin, () => asAdmin.goto('/documents?status=approved'));
            await asAdmin.locator('#documents-save-filter').click();
            const b = { id: 0, name: uid('Beta') };
            await nameDialog(asAdmin, b.name);
            b.id = Number(new URL(asAdmin.url()).searchParams.get('filter'));
            await expect(button, 'the second filter shows the button without a reload, with a filter open').toBeVisible();
            await expect(button).toHaveText('Spravovat filtry');
            const c = await saveFilter(asAdmin, { status: 'rejected' }, uid('Gama'));
            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect(button, 'no filter open').toBeVisible();
            await expect.poll(() => menuNames(asAdmin)).toEqual([a.name, b.name, c.name]);

            await button.click();
            await expect(dialog).toBeVisible();
            await expect(asAdmin.locator('#filters-manage-title')).toHaveText('Spravovat filtry');
            await expect(asAdmin.locator('#filters-manage-hint')).toHaveText('Pořadí filtrů platí v menu Moje filtry. Posuňte filtr šipkami a uložte pořadí.');
            await expect.poll(() => dialogNames(asAdmin)).toEqual([a.name, b.name, c.name]);
            await expect(asAdmin.locator('#filters-manage-list .manage-filter-position')).toHaveText(['1', '2', '3']);
            await expect(asAdmin.getByRole('list', { name: 'Moje filtry v pořadí menu' }).getByRole('listitem')).toHaveCount(3);
            expect(await asAdmin.locator('#filters-manage-list').evaluate((list) => [list.getAttribute('role'), ...Array.from(list.querySelectorAll(':scope > li')).map((item) => item.getAttribute('role'))]), 'explicit roles: Safari drops the list of an ol without markers').toEqual(['list', 'listitem', 'listitem', 'listitem']);
            await expect(row(asAdmin, a.name).locator('.manage-up'), 'the first cannot go up').toBeDisabled();
            await expect(row(asAdmin, c.name).locator('.manage-down'), 'the last cannot go down').toBeDisabled();
            await expect(row(asAdmin, b.name).locator('.manage-up')).toBeEnabled();
            await expect(row(asAdmin, a.name).locator('.manage-down'), 'the dialog starts on the first arrow that works').toBeFocused();
            await expect(row(asAdmin, c.name).locator('.manage-up')).toHaveAccessibleName(`Posunout výš: ${c.name}`);
            await expect(row(asAdmin, c.name).locator('.manage-down')).toHaveAccessibleName(`Posunout níž: ${c.name}`);

            await row(asAdmin, c.name).locator('.manage-up').click();
            await expect.poll(() => dialogNames(asAdmin)).toEqual([a.name, c.name, b.name]);
            await expect(row(asAdmin, c.name).locator('.manage-up'), 'the focus stays on the moved filter').toBeFocused();
            await expect(asAdmin.locator('#filters-manage-status')).toHaveText(`Filtr „${c.name}“ je teď na 2. místě z 3.`);
            await expect(asAdmin.locator('#filters-manage-status')).toHaveAttribute('role', 'status');
            await asAdmin.keyboard.press('Enter');
            await expect.poll(() => dialogNames(asAdmin), 'the keyboard moves the filter too').toEqual([c.name, a.name, b.name]);
            await expect(row(asAdmin, c.name).locator('.manage-up')).toBeDisabled();
            await expect(row(asAdmin, c.name).locator('.manage-down'), 'at the top the focus goes to the other arrow of the same filter').toBeFocused();
            await expect(asAdmin.locator('#filters-manage-status')).toHaveText(`Filtr „${c.name}“ je teď na 1. místě z 3.`);
            await asAdmin.locator('#filters-manage-cancel').click();
            await expect(dialog).toBeHidden();
            await expect(button, 'the focus goes back to the button').toBeFocused();
            expect(posted, 'Zrušit sends nothing').toEqual([]);
            expect(await menuNames(asAdmin), 'Zrušit changes nothing').toEqual([a.name, b.name, c.name]);
            expect(await stored(asAdmin)).toEqual([a.name, b.name, c.name]);

            await asAdmin.keyboard.press('Enter');
            await expect(dialog).toBeVisible();
            await expect.poll(() => dialogNames(asAdmin), 'the dialog starts from the stored order again').toEqual([a.name, b.name, c.name]);
            await expect(row(asAdmin, a.name).locator('.manage-down')).toBeFocused();
            await asAdmin.keyboard.press('Space');
            await expect.poll(() => dialogNames(asAdmin)).toEqual([b.name, a.name, c.name]);
            await expect(row(asAdmin, a.name).locator('.manage-down')).toBeFocused();
            await asAdmin.keyboard.press('Space');
            await expect.poll(() => dialogNames(asAdmin)).toEqual([b.name, c.name, a.name]);
            await expect(row(asAdmin, a.name).locator('.manage-up'), 'at the end the focus goes to the up arrow').toBeFocused();
            await expect(asAdmin.locator('#filters-manage-status')).toHaveText(`Filtr „${a.name}“ je teď na 3. místě z 3.`);
            await asAdmin.keyboard.press('Tab');
            await expect(asAdmin.locator('#filters-manage-save')).toBeFocused();
            await expect(asAdmin.locator('#filters-manage-save')).toHaveText('Uložit pořadí');
            await asAdmin.keyboard.press('Enter');
            await expect(dialog).toBeHidden();
            await expect.poll(() => menuNames(asAdmin), 'the new order in the menu without a reload').toEqual([b.name, c.name, a.name]);
            expect(posted.map((body) => JSON.parse(body)), 'one reorder with every id').toEqual([{ ids: [b.id, c.id, a.id] }]);
            await expect(asAdmin.locator('#saved-filter-status')).toHaveText('Pořadí filtrů bylo uloženo.');
            await expect(button).toBeFocused();
            expect(await stored(asAdmin)).toEqual([b.name, c.name, a.name]);

            await listed(asAdmin, () => asAdmin.reload());
            await expect.poll(() => menuNames(asAdmin), 'the new order after a reload').toEqual([b.name, c.name, a.name]);
            await button.click();
            await expect.poll(() => dialogNames(asAdmin)).toEqual([b.name, c.name, a.name]);
            await asAdmin.locator('#filters-manage-save').click();
            await expect(dialog, 'an unchanged order just closes').toBeHidden();
            expect(posted).toHaveLength(1);

            await button.click();
            await expect(dialog).toBeVisible();
            const d = await saveFilter(asAdmin, { status: 'in_approval' }, uid('Delta jinde'));
            await row(asAdmin, b.name).locator('.manage-down').click();
            await asAdmin.locator('#filters-manage-save').click();
            await expect(asAdmin.locator('#filters-manage-error'), 'another tab added a filter: 422').toHaveText('Seznam filtrů se mezitím změnil. Zkontrolujte pořadí a uložte ho znovu.');
            await expect(asAdmin.locator('#filters-manage-error')).toHaveAttribute('role', 'alert');
            await expect(dialog, 'the dialog stays open').toBeVisible();
            await expect.poll(() => dialogNames(asAdmin), 'the list is read again').toEqual([b.name, c.name, a.name, d.name]);
            await expect.poll(() => menuNames(asAdmin), 'the menu shows the same filters as the dialog').toEqual([b.name, c.name, a.name, d.name]);
            await expect(asAdmin.locator('#filters-manage-save')).toBeFocused();
            await row(asAdmin, d.name).locator('.manage-up').click();
            await expect(asAdmin.locator('#filters-manage-error'), 'a move clears the message').toBeHidden();
            await asAdmin.keyboard.press('Enter');
            await asAdmin.keyboard.press('Enter');
            await expect.poll(() => dialogNames(asAdmin)).toEqual([d.name, b.name, c.name, a.name]);

            await asAdmin.route('**/api/document-filters/reorder', (route) => route.fulfill({ status: 429, contentType: 'application/json', body: JSON.stringify({ message: 'Too Many Attempts.' }) }));
            await asAdmin.locator('#filters-manage-save').click();
            await expect(asAdmin.locator('#filters-manage-error'), 'another error in the dialog').toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
            await expect(dialog).toBeVisible();
            await asAdmin.unroute('**/api/document-filters/reorder');
            await asAdmin.locator('#filters-manage-save').click();
            await expect(dialog).toBeHidden();
            await expect.poll(() => menuNames(asAdmin)).toEqual([d.name, b.name, c.name, a.name]);
            expect(await stored(asAdmin)).toEqual([d.name, b.name, c.name, a.name]);

            await button.click();
            await expect(dialog).toBeVisible();
            await asAdmin.keyboard.press('Escape');
            await expect(dialog, 'Escape closes like Zrušit').toBeHidden();
            expect(await stored(asAdmin)).toEqual([d.name, b.name, c.name, a.name]);

            await asAdmin.route('**/api/document-filters', (route) => route.request().method() === 'GET'
                ? route.fulfill({ status: 429, contentType: 'application/json', body: JSON.stringify({ message: 'Too Many Attempts.' }) })
                : route.continue());
            await button.click();
            await expect(dialog).toBeVisible();
            await expect(asAdmin.locator('#filters-manage-error'), 'a list that cannot be read: the error in the dialog').toHaveText('Příliš mnoho pokusů, zkuste to za chvíli.');
            await expect(asAdmin.locator('#filters-manage-list')).toBeHidden();
            await expect(asAdmin.locator('#filters-manage-save')).toBeDisabled();
            await expect(asAdmin.locator('#filters-manage-cancel')).toBeFocused();
            await asAdmin.locator('#filters-manage-cancel').click();
            await expect(dialog).toBeHidden();
            await asAdmin.unroute('**/api/document-filters');
            expect(await menuNames(asAdmin), 'a failed read leaves the menu alone').toEqual([d.name, b.name, c.name, a.name]);
        } finally {
            await asAdmin.unroute('**/api/document-filters');
            await asAdmin.unroute('**/api/document-filters/reorder');
            await forgetFilters(asAdmin);
        }
    });

    test('MF-05 Spravovat filtry v zastaralé kartě: jiná karta smazala filtry, dialog to vysvětlí, Uložit pořadí zakázané a fokus se neztratí', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        await forgetFilters(asAdmin);
        const button = asAdmin.locator('#documents-manage-filters');
        const dialog = asAdmin.locator('#filters-manage-dialog');
        const error = asAdmin.locator('#filters-manage-error');
        const save = asAdmin.locator('#filters-manage-save');
        const cancel = asAdmin.locator('#filters-manage-cancel');
        const title = asAdmin.locator('#documents-title');
        const few = 'Seznam filtrů se mezitím změnil. Pořadí jde měnit, až budete mít aspoň dva filtry.';
        const posted = reorders(asAdmin);
        const remove = async (filter: Item) => expect((await api(asAdmin, 'DELETE', `/document-filters/${filter.id}`)).status, `another tab deletes ${filter.name}`).toBe(204);
        try {
            const a = await saveFilter(asAdmin, { status: 'draft' }, uid('Alfa'));
            const b = await saveFilter(asAdmin, { status: 'approved' }, uid('Beta'));
            await listed(asAdmin, () => asAdmin.goto('/documents'));
            await expect(button).toBeVisible();
            await remove(b);
            await button.click();
            await expect(dialog).toBeVisible();
            await expect(error, 'one filter left: the dialog says why nothing can move').toHaveText(few);
            await expect(error).toHaveAttribute('role', 'alert');
            await expect.poll(() => dialogNames(asAdmin)).toEqual([a.name]);
            await expect(row(asAdmin, a.name).locator('.manage-up')).toBeDisabled();
            await expect(row(asAdmin, a.name).locator('.manage-down')).toBeDisabled();
            await expect(save, 'one filter has no order to save').toBeDisabled();
            await expect(cancel).toBeFocused();
            await expect.poll(() => menuNames(asAdmin), 'the menu shows the same filters as the dialog').toEqual([a.name]);
            await cancel.click();
            await expect(dialog).toBeHidden();
            await expect(button, 'one filter: the button hides').toBeHidden();
            await expect(title, 'the focus does not get lost with the hidden button').toBeFocused();

            const c = await saveFilter(asAdmin, { status: 'rejected' }, uid('Gama'));
            await listed(asAdmin, () => asAdmin.reload());
            await expect(button).toBeVisible();
            await remove(a);
            await remove(c);
            await button.click();
            await expect(dialog).toBeVisible();
            await expect(error, 'every filter deleted elsewhere: not an empty dialog').toHaveText(few);
            await expect(asAdmin.locator('#filters-manage-list')).toBeHidden();
            await expect(save).toBeDisabled();
            await expect(cancel).toBeFocused();
            await expect.poll(() => menuNames(asAdmin)).toEqual([]);
            await asAdmin.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
            await expect(button).toBeHidden();
            await expect(title, 'Escape: the focus does not get lost either').toBeFocused();

            const d = await saveFilter(asAdmin, { status: 'draft' }, uid('Delta'));
            const e = await saveFilter(asAdmin, { status: 'approved' }, uid('Epsilon'));
            await listed(asAdmin, () => asAdmin.reload());
            await button.click();
            await expect.poll(() => dialogNames(asAdmin)).toEqual([d.name, e.name]);
            await expect(error).toBeHidden();
            await remove(e);
            await row(asAdmin, d.name).locator('.manage-down').click();
            await save.click();
            await expect(error, 'a 422 that leaves one filter').toHaveText(few);
            await expect(dialog).toBeVisible();
            await expect.poll(() => dialogNames(asAdmin)).toEqual([d.name]);
            await expect(save).toBeDisabled();
            await expect(cancel, 'Uložit pořadí is disabled: the focus goes to Zrušit').toBeFocused();
            expect(posted.map((body) => JSON.parse(body))).toEqual([{ ids: [e.id, d.id] }]);
            await cancel.click();
            await expect(dialog).toBeHidden();
            await expect(button).toBeHidden();
            await expect(title).toBeFocused();
            expect(await stored(asAdmin)).toEqual([d.name]);
        } finally {
            await forgetFilters(asAdmin);
        }
    });

    test('MF-04 anglické texty, snímky menu a dialogu, bez vodorovného posuvu při 1280 a 1024 px (cs i en) a menu při 375 px', async ({ asAdmin }) => {
        test.setTimeout(180_000);
        await forgetFilters(asAdmin);
        const m = Date.now().toString(36);
        const long = `Faktury ve schvalování od dodavatele Netkraj ${m}`.slice(0, 60);
        const first = await saveFilter(asAdmin, { status: 'in_approval' }, long);
        const second = await saveFilter(asAdmin, { status: 'draft' }, uid('Koncepty'));
        const third = await saveFilter(asAdmin, { status: 'approved' }, uid('Schválené'));
        const texts = {
            cs: { heading: 'Moje filtry', manage: 'Spravovat filtry', save: 'Uložit pořadí', cancel: 'Zrušit', up: 'Posunout výš', down: 'Posunout níž', moved: `Filtr „${third.name}“ je teď na 2. místě z 3.`, hint: 'Pořadí filtrů platí v menu Moje filtry. Posuňte filtr šipkami a uložte pořadí.', hide: 'Skrýt', show: 'Zobrazit' },
            en: { heading: 'My filters', manage: 'Manage filters', save: 'Save order', cancel: 'Cancel', up: 'Move up', down: 'Move down', moved: `The filter “${third.name}” is now in position 2 of 3.`, hint: 'The order of the filters applies to the My filters menu. Move a filter with the arrows and save the order.', hide: 'Hide', show: 'Show' },
        };
        const panel = asAdmin.locator('nav.sidebar');
        try {
            for (const locale of ['en', 'cs'] as const) {
                const text = texts[locale];
                await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: locale, url: BASE_URL }]);
                for (const width of [1280, 1024]) {
                    const label = `${locale} ${width}`;
                    await asAdmin.setViewportSize({ width, height: 900 });
                    await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${second.id}`));
                    await expect(asAdmin.locator('html')).toHaveAttribute('lang', locale);
                    await expect(asAdmin.locator('#documents-manage-filters')).toHaveText(text.manage);
                    if (width === 1024) {
                        await expect(panel, 'up to 1100 px the panel starts collapsed').toHaveClass(/collapsed/);
                        await expect(asAdmin.locator('#nav-document-filters')).toBeHidden();
                        await noHorizontalScroll(asAdmin, `${label} Dokumenty with Spravovat filtry`);
                    }

                    await asAdmin.locator('#documents-manage-filters').click();
                    await expect(asAdmin.locator('#filters-manage-title')).toHaveText(text.manage);
                    await expect(asAdmin.locator('#filters-manage-hint')).toHaveText(text.hint);
                    await expect(asAdmin.locator('#filters-manage-save')).toHaveText(text.save);
                    await expect(asAdmin.locator('#filters-manage-cancel')).toHaveText(text.cancel);
                    await expect(row(asAdmin, third.name).locator('.manage-up')).toHaveAccessibleName(`${text.up}: ${third.name}`);
                    await expect(row(asAdmin, third.name).locator('.manage-down')).toHaveAccessibleName(`${text.down}: ${third.name}`);
                    await row(asAdmin, third.name).locator('.manage-up').click();
                    await expect(asAdmin.locator('#filters-manage-status')).toHaveText(text.moved);
                    await noHorizontalScroll(asAdmin, `${label} dialog`);
                    const box = await asAdmin.locator('#filters-manage-dialog').boundingBox();
                    expect(box && box.x >= 0 && box.x + box.width <= width, `${label}: the dialog fits`).toBe(true);
                    if (width === 1280) await shot(asAdmin, `${locale}-1280-dialog`);
                    await asAdmin.locator('#filters-manage-cancel').click();
                    await expect(asAdmin.locator('#filters-manage-dialog')).toBeHidden();

                    if (width === 1024) await panel.locator('.nav-collapse').click();
                    await expect(panel).not.toHaveClass(/collapsed/);
                    await expect(asAdmin.locator('#nav-document-filters-title')).toHaveText(text.heading);
                    await expect.poll(() => menuNames(asAdmin)).toEqual([long, second.name, third.name]);
                    await expect.poll(() => lit(asAdmin)).toEqual([`filter:${second.id}`]);
                    await expect(panel.locator('.nav-toggle')).toHaveAttribute('aria-label', new RegExp(`^${text.hide} `));
                    if (width === 1280) {
                        await noHorizontalScroll(asAdmin, `${label} menu`);
                        await shot(asAdmin, `${locale}-1280-menu`);
                    } else await menuAddsNoScroll(asAdmin, `${label} open panel`, () => listed(asAdmin, () => asAdmin.goto(`/documents?filter=${second.id}`)));
                }
            }

            await asAdmin.setViewportSize({ width: 375, height: 812 });
            await listed(asAdmin, () => asAdmin.goto(`/documents?filter=${first.id}`));
            await expect(panel).toHaveClass(/collapsed/);
            await expect(asAdmin.locator('#nav-document-filters')).toBeHidden();
            await expect(asAdmin.locator('#documents-manage-filters')).toBeVisible();
            await noHorizontalScroll(asAdmin, '375 Dokumenty with the collapsed panel and Spravovat filtry');
            await panel.locator('.nav-collapse').click();
            await expect(asAdmin.locator('#nav-document-filters')).toBeVisible();
            await expect.poll(() => lit(asAdmin)).toEqual([`filter:${first.id}`]);
            const link = asAdmin.locator(`#nav-document-filters a[data-filter="${first.id}"]`);
            const linkBox = await link.boundingBox();
            const panelBox = await panel.boundingBox();
            expect(linkBox && panelBox && linkBox.x + linkBox.width <= panelBox.x + panelBox.width + 1, '375: the long name stays inside the panel').toBe(true);
            expect(await panel.evaluate((nav) => nav.scrollWidth - nav.clientWidth), '375: nothing of the menu sticks out of the panel').toBeLessThanOrEqual(0);
            await asAdmin.goto('/dashboard');
            await expect(panel).toHaveClass(/collapsed/);
            await noHorizontalScroll(asAdmin, '375 dashboard with the collapsed panel');
            await panel.locator('.nav-collapse').click();
            await expect.poll(() => menuNames(asAdmin)).toEqual([long, second.name, third.name]);
            await asAdmin.evaluate(() => window.scrollTo(0, 0));
            await shot(asAdmin, 'cs-375-menu');
            await menuAddsNoScroll(asAdmin, '375 dashboard with the open panel', () => asAdmin.goto('/dashboard', { waitUntil: 'networkidle' }));
        } finally {
            await asAdmin.unroute('**/api/me');
            await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'cs', url: BASE_URL }]);
            await forgetFilters(asAdmin);
        }
    });
});
