import { test as base, expect, roleSession } from './support/fixtures';
import type { Page, Request, Route } from '@playwright/test';
import fs from 'node:fs';
import { BASE_URL, DROP_USER } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { createContract, fillContract, fixture, uid } from './support/ui';

type Payload = { name: string; type: string; bytes: number[] };
type Gate = { promise: Promise<void>; open: () => void };
type Answer = { status: number; headers?: Record<string, string>; body?: string } | 'hold' | 'abort' | 'continue';
type Recorded = { states: Record<string, string[]>; kinds: Record<string, string[]>; progress: Record<string, number[]>; positions: Record<string, number[]>; maxima: number[] };

const FILES_POST = /\/api\/documents\/\d+\/files$/;

const test = base.extend({
    asAlice: async ({ browser, problems }, use) => roleSession(browser, DROP_USER.account, problems, use),
});

function payload(name: string, type: string, source = name): Payload {
    return { name, type, bytes: Array.from(fs.readFileSync(fixture(source))) };
}

function text(name: string, content = 'Contexico drop test.\n'): Payload {
    return { name, type: 'text/plain', bytes: Array.from(Buffer.from(content)) };
}

function gate(): Gate {
    let open: () => void = () => undefined;
    const promise = new Promise<void>((resolve) => { open = resolve; });
    return { promise, open };
}

function fileName(request: Request): string {
    return /filename="([^"]*)"/.exec(request.postDataBuffer()?.toString('latin1') ?? '')?.[1] ?? '';
}

function posts(page: Page): string[] {
    const sent: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && FILES_POST.test(request.url())) sent.push(fileName(request));
    });
    return sent;
}

function documentPosts(page: Page): string[] {
    const sent: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && /\/api\/documents$/.test(request.url())) sent.push(request.url());
    });
    return sent;
}

async function answerUploads(page: Page, answers: Answer[], hold: Gate = gate()): Promise<string[]> {
    const routed: string[] = [];
    await page.route('**/api/documents/*/files', async (route: Route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        routed.push(fileName(route.request()));
        const answer = answers.shift() ?? 'continue';
        if (answer === 'continue') return route.continue();
        if (answer === 'abort') return route.abort('connectionreset');
        if (answer === 'hold') {
            await hold.promise;
            return route.abort().catch(() => undefined);
        }
        return route.fulfill({ status: answer.status, headers: { 'Content-Type': 'application/json', ...answer.headers }, body: answer.body ?? '{}' });
    });
    return routed;
}

async function recordStates(page: Page): Promise<void> {
    await page.evaluate(() => {
        const recorded: Recorded = { states: {}, kinds: {}, progress: {}, positions: {}, maxima: [] };
        const push = (list: string[], value: string) => { if (list[list.length - 1] !== value) list.push(value); };
        const note = () => {
            for (const row of Array.from(document.querySelectorAll('#upload-list li'))) {
                const name = row.querySelector('.upload-item-name')?.textContent ?? '';
                push(recorded.states[name] ??= [], row.querySelector('.upload-item-state')?.textContent ?? '');
                push(recorded.kinds[name] ??= [], row.getAttribute('data-state') ?? '');
                const bar = row.querySelector('progress');
                if (bar && row.getAttribute('data-state') === 'uploading') {
                    (recorded.progress[name] ??= []).push(bar.value);
                    (recorded.positions[name] ??= []).push(bar.position);
                    recorded.maxima.push(bar.max);
                }
            }
        };
        new MutationObserver(note).observe(document.getElementById('upload-list') as HTMLElement, { subtree: true, childList: true, characterData: true, attributes: true });
        (window as unknown as { recorded: Recorded }).recorded = recorded;
    });
}

async function recorded(page: Page): Promise<Recorded> {
    return page.evaluate(() => (window as unknown as { recorded: Recorded }).recorded);
}

async function markPage(page: Page): Promise<void> {
    await expect(page.locator('#upload-box')).toBeVisible();
    await page.evaluate(() => { (window as unknown as { dropMarker: number }).dropMarker = 1; });
}

async function openDraft(page: Page, name = uid('Přetažení')): Promise<number> {
    const id = await createContract(page, name);
    await markPage(page);
    return id;
}

async function stillSamePage(page: Page): Promise<void> {
    expect(await page.evaluate(() => (window as unknown as { dropMarker?: number }).dropMarker)).toBe(1);
}

async function drag(page: Page, selector: string, kinds: string[], files: Payload[], plain = ''): Promise<boolean[]> {
    return page.evaluate(([selector, kinds, files, plain]) => {
        const data = new DataTransfer();
        for (const file of files as Payload[]) data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
        if (plain !== '') data.setData('text/plain', plain as string);
        const target = document.querySelector(selector as string) as Element;
        return (kinds as string[]).map((kind) => target.dispatchEvent(new DragEvent(kind, { bubbles: true, cancelable: true, dataTransfer: data })));
    }, [selector, kinds, files, plain] as const);
}

async function dropInBox(page: Page, files: Payload[]): Promise<void> {
    expect(await drag(page, '#upload-box', ['dragenter', 'dragover', 'drop'], files)).toEqual([false, false, false]);
}

async function dropSized(page: Page, name: string, size: number): Promise<void> {
    await page.evaluate(([name, size]) => {
        const data = new DataTransfer();
        data.items.add(new File([new Uint8Array(size as number)], name as string, { type: 'text/plain' }));
        document.getElementById('upload-box')?.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: data }));
    }, [name, size] as const);
}

async function dropText(page: Page, name: string, bytes: number): Promise<void> {
    await page.evaluate(([name, bytes]) => {
        const line = 'Contexico upload progress line.\n';
        const data = new DataTransfer();
        data.items.add(new File([line.repeat(Math.ceil((bytes as number) / line.length))], name as string, { type: 'text/plain' }));
        const box = document.getElementById('upload-box') as HTMLElement;
        for (const kind of ['dragenter', 'dragover', 'drop']) box.dispatchEvent(new DragEvent(kind, { bubbles: true, cancelable: true, dataTransfer: data }));
    }, [name, bytes] as const);
}

async function paste(page: Page, files: Payload[], plain = '', onFocused = false): Promise<boolean> {
    return page.evaluate(([files, plain, onFocused]) => {
        const data = new DataTransfer();
        for (const file of files as Payload[]) data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
        if (plain !== '') data.setData('text/plain', plain as string);
        const target: EventTarget = onFocused && document.activeElement ? document.activeElement : document;
        return target.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data }));
    }, [files, plain, onFocused] as const);
}

function items(page: Page) {
    return page.locator('#upload-list li');
}

function item(page: Page, name: string | RegExp) {
    return items(page).filter({ has: page.locator('.upload-item-name', { hasText: name }) });
}

function attachments(page: Page) {
    return page.locator('.files-table tbody tr');
}

function uploadedEvents(page: Page) {
    return page.locator('#history-panel li[data-event="document.file_uploaded"]');
}

async function limitsOf(page: Page): Promise<{ bytes: number; count: number }> {
    const hint = (await page.locator('form.upload .hint').textContent()) ?? '';
    const size = Number(/(\d+(?:[.,]\d+)?) MB/.exec(hint)?.[1].replace(',', '.') ?? 0);
    const count = Number(/(\d+) příloh/.exec(hint)?.[1] ?? 0);
    expect(size * count).toBeGreaterThan(0);
    return { bytes: Math.round(size * 1048576), count };
}

test.describe('Nahrávání příloh přetažením v detailu dokladu (M32)', () => {
    test('DROP-01 pole s ikonou otevře výběr souborů jednou, z klávesnice jen tlačítkem Vybrat soubory', async ({ asAlice }) => {
        await openDraft(asAlice);
        const box = asAlice.locator('#upload-box');
        await expect(box).toContainText('Přetáhněte soubory sem nebo');
        await expect(box.locator('use')).toHaveAttribute('href', /#file_upload$/);
        await expect(asAlice.locator('form.upload .hint')).toContainText('Povolené typy:');
        await expect(asAlice.locator('#upload-files')).toHaveAttribute('accept', /^\.pdf,.*\.jpg,.*\.jpeg$/);
        await expect(asAlice.locator('#upload-files')).toHaveAttribute('tabindex', '-1');
        expect(await box.getAttribute('tabindex')).toBeNull();
        await expect(asAlice.getByRole('button', { name: 'Nahrát' })).toBeEnabled();

        let choosers = 0;
        asAlice.on('filechooser', () => { choosers += 1; });
        await box.locator('.upload-box-text').click();
        await expect.poll(() => choosers).toBe(1);
        await asAlice.getByRole('button', { name: 'Vybrat soubory' }).click();
        await expect.poll(() => choosers).toBe(2);
        await asAlice.getByRole('button', { name: 'Vybrat soubory' }).focus();
        await asAlice.keyboard.press('Enter');
        await expect.poll(() => choosers).toBe(3);
        await asAlice.keyboard.press('Space');
        await expect.poll(() => choosers).toBe(4);
        await asAlice.waitForTimeout(300);
        expect(choosers).toBe(4);
    });

    test('DROP-02 soubory puštěné do pole jdou do seznamu, mimo pole se nestane nic; pole se zvýrazní jen pro soubory', async ({ asAlice }) => {
        await openDraft(asAlice);
        const sent = posts(asAlice);
        const box = asAlice.locator('#upload-box');

        expect(await drag(asAlice, 'h2', ['dragenter'], [text('mimo.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'page');
        expect(await drag(asAlice, '#upload-box .upload-box-text', ['dragover'], [text('mimo.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'box');
        expect(await drag(asAlice, 'h2', ['dragover', 'drop'], [text('mimo.txt')])).toEqual([false, false]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        await expect(items(asAlice)).toHaveCount(0);

        expect(await drag(asAlice, 'h2', ['dragenter', 'dragover', 'drop'], [], 'jen text')).toEqual([true, true, true]);
        await expect(box).not.toHaveAttribute('data-drag', /./);

        expect(await drag(asAlice, 'h2', ['dragenter'], [text('mimo.txt')])).toEqual([false]);
        expect(await drag(asAlice, '#upload-box .upload-box-text', ['dragenter'], [text('mimo.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'box');
        expect(await drag(asAlice, 'h2', ['dragleave'], [text('mimo.txt')])).toEqual([true]);
        await expect(box).toHaveAttribute('data-drag', 'box');
        expect(await drag(asAlice, '#upload-box .upload-box-text', ['dragleave'], [text('mimo.txt')])).toEqual([true]);
        await expect(box).not.toHaveAttribute('data-drag', /./);

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png')]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.pdf', 'sample.png']);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Připraveno', 'Připraveno']);
        await expect(item(asAlice, 'sample.pdf')).toContainText('191 B');
        await stillSamePage(asAlice);
        expect(sent).toEqual([]);
    });

    test('DROP-03 výběr přes vstup přidá soubory do seznamu a vyprázdní vstup, křížek soubor odebere, prázdný seznam ukáže nápovědu', async ({ asAlice }) => {
        await openDraft(asAlice);
        const sent = posts(asAlice);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('#upload-notice')).toHaveText('Nejdřív vyberte nebo přetáhněte soubory.');

        await asAlice.locator('#upload-files').setInputFiles([fixture('sample.txt'), fixture('sample.png')]);
        expect(await asAlice.locator('#upload-files').evaluate((input: HTMLInputElement) => input.files?.length)).toBe(0);
        await expect(asAlice.locator('#upload-notice')).toHaveText('');
        await expect(items(asAlice)).toHaveCount(2);

        const remove = item(asAlice, 'sample.txt').getByRole('button', { name: 'Odebrat ze seznamu' });
        await expect(remove).toHaveAttribute('title', 'Odebrat ze seznamu');
        await remove.click();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.png']);
        await item(asAlice, 'sample.png').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(asAlice)).toHaveCount(0);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('#upload-notice')).toHaveText('Nejdřív vyberte nebo přetáhněte soubory.');
        await expect(attachments(asAlice)).toHaveCount(0);
        expect(sent).toEqual([]);
    });

    test('DROP-04 předkontrola odmítne nepovolený typ, prázdný a velký soubor i soubor nad počet příloh hned a stejným textem jako server', async ({ asAlice }) => {
        await openDraft(asAlice);
        const sent = posts(asAlice);
        const limits = await limitsOf(asAlice);

        await asAlice.locator('#upload-files').setInputFiles([
            { name: 'program.exe', mimeType: 'application/octet-stream', buffer: fs.readFileSync(fixture('program.exe')) },
            { name: 'prazdny.txt', mimeType: 'text/plain', buffer: Buffer.alloc(0) },
            { name: 'obrazek.JPEG ', mimeType: 'image/jpeg', buffer: fs.readFileSync(fixture('sample.jpg')) },
        ]);
        await dropSized(asAlice, 'velky.txt', limits.bytes + 1048576);
        await dropInBox(asAlice, Array.from({ length: limits.count }, (_, index) => text(`pocet-${String(index + 1).padStart(2, '0')}.txt`)));

        const errors = asAlice.locator('form.upload .field-error');
        await expect(errors).toHaveText([
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
            'Soubor velky.txt se nepodařilo nahrát. Soubor je větší než povolený limit.',
            `Soubor pocet-${String(limits.count).padStart(2, '0')}.txt se nepodařilo nahrát. Doklad už má nejvyšší povolený počet příloh.`,
        ]);
        await expect(item(asAlice, 'obrazek.JPEG')).toHaveAttribute('data-state', 'ready');
        await expect(items(asAlice).filter({ has: asAlice.locator('.upload-retry:visible') })).toHaveCount(0);
        await expect(item(asAlice, 'program.exe').locator('.upload-item-state')).toHaveText('Chyba');
        await expect(item(asAlice, 'program.exe').getByRole('button', { name: 'Odebrat ze seznamu' })).toBeVisible();
        await item(asAlice, 'program.exe').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(errors).toHaveCount(3);
        expect(sent).toEqual([]);
    });

    test('DROP-05 soubory se nahrávají po jednom v pořadí seznamu s průběhem, pak se objeví v tabulce, historii a náhledu bez obnovení stránky', async ({ asAlice }) => {
        await openDraft(asAlice);
        await expect(uploadedEvents(asAlice)).toHaveCount(0);
        const gates = [gate(), gate()];
        const routed: string[] = [];
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            const index = routed.push(fileName(route.request())) - 1;
            await gates[index]?.promise;
            return route.continue();
        });

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png'), payload('sample.txt', 'text/plain')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('form.upload button[type="submit"]')).toBeDisabled();
        await expect(asAlice.locator('form.upload button[type="submit"]')).toHaveText('Nahrávám…');
        await expect.poll(() => routed).toEqual(['sample.pdf']);
        await expect(item(asAlice, 'sample.pdf').locator('.upload-item-state')).toHaveText(/^Nahrává se \d+ %$/);
        await expect(item(asAlice, 'sample.pdf').locator('progress')).toBeVisible();
        await expect(item(asAlice, 'sample.pdf').getByRole('button', { name: 'Odebrat ze seznamu' })).toBeHidden();
        await expect(item(asAlice, 'sample.png').locator('.upload-item-state')).toHaveText('Čeká');
        await expect(item(asAlice, 'sample.txt').locator('.upload-item-state')).toHaveText('Čeká');
        await expect(item(asAlice, 'sample.png').getByRole('button', { name: 'Odebrat ze seznamu' })).toBeVisible();
        await item(asAlice, 'sample.txt').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.pdf', 'sample.png']);
        await asAlice.waitForTimeout(500);
        expect(routed).toEqual(['sample.pdf']);

        gates[0].open();
        await expect(item(asAlice, 'sample.pdf').locator('.upload-item-state')).toHaveText('Hotovo');
        await expect(item(asAlice, 'sample.pdf')).toHaveAttribute('data-state', 'done');
        await expect.poll(() => routed).toEqual(['sample.pdf', 'sample.png']);
        await expect(item(asAlice, 'sample.png').locator('.upload-item-state')).toHaveText(/^Nahrává se \d+ %$/);
        await expect(attachments(asAlice)).toHaveCount(0);

        gates[1].open();
        await expect(items(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('form.upload button[type="submit"]')).toBeEnabled();
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.pdf', 'sample.png']);
        await expect(uploadedEvents(asAlice)).toHaveCount(2);
        await expect(asAlice.locator('#preview-panel #preview-file option')).toHaveText(['sample.pdf', 'sample.png']);
        await expect(asAlice.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        expect(routed).toEqual(['sample.pdf', 'sample.png']);
        await stillSamePage(asAlice);
    });

    test('DROP-06 první příloha se ukáže v náhledu; odmítnutí serverem u prvního souboru nezastaví druhý', async ({ asAlice }) => {
        await openDraft(asAlice);
        await asAlice.locator('#upload-files').setInputFiles([
            { name: 'faktura.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><body>neni pdf</body></html>') },
            { name: 'sample.png', mimeType: 'image/png', buffer: fs.readFileSync(fixture('sample.png')) },
        ]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();

        await expect(asAlice.locator('form.upload .field-error')).toHaveText(['Soubor faktura.pdf se nepodařilo nahrát. Obsah souboru neodpovídá jeho příponě.']);
        await expect(asAlice.getByText('Soubor faktura.pdf se nepodařilo nahrát.')).toBeVisible();
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(attachments(asAlice)).toContainText('sample.png');
        await expect(asAlice.locator('#preview-panel strong')).toHaveText('sample.png');
        await expect(asAlice.locator('#preview-image')).toBeVisible();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['faktura.pdf']);
        await expect(item(asAlice, 'faktura.pdf').getByRole('button', { name: 'Zkusit znovu' })).toBeHidden();
        await expect(item(asAlice, 'faktura.pdf').getByRole('button', { name: 'Odebrat ze seznamu' })).toBeVisible();
        await expect(uploadedEvents(asAlice)).toHaveCount(1);
    });

    test('DROP-07 při limitu nahrávání soubor počká s odpočtem a nahraje se sám', async ({ asAlice }) => {
        await openDraft(asAlice);
        let calls = 0;
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            calls += 1;
            if (calls === 1) return route.fulfill({ status: 429, headers: { 'Retry-After': '3', 'Content-Type': 'application/json' }, body: JSON.stringify({ message: 'Too Many Attempts.' }) });
            return route.continue();
        });
        await recordStates(asAlice);

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), text('druhy.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const first = item(asAlice, 'sample.pdf');
        await expect(first.locator('.upload-item-state')).toHaveText(/^Čeká [123] s \(limit\)$/);
        await expect(item(asAlice, 'druhy.txt').locator('.upload-item-state')).toHaveText('Čeká');
        await expect(asAlice.locator('form.upload .field-error')).toHaveCount(0);

        await expect(items(asAlice)).toHaveCount(0, { timeout: 10_000 });
        await expect(attachments(asAlice)).toHaveCount(2);
        expect(calls).toBe(3);
        const { states, kinds } = await recorded(asAlice);
        expect(states['sample.pdf'].filter((state) => state.endsWith('(limit)'))).toEqual(['Čeká 3 s (limit)', 'Čeká 2 s (limit)', 'Čeká 1 s (limit)']);
        expect(states['sample.pdf'].slice(states['sample.pdf'].indexOf('Čeká 1 s (limit)'))).toContain('Hotovo');
        expect(kinds['sample.pdf']).toContain('limit');
        expect(kinds['druhy.txt']).not.toContain('limit');
    });

    test('DROP-08 třikrát po sobě limit: soubor skončí chybou se Zkusit znovu, fronta pokračuje a nové zkoušení soubor nahraje', async ({ asAlice }) => {
        await openDraft(asAlice);
        const routed: string[] = [];
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            routed.push(fileName(route.request()));
            if (routed.length <= 3) return route.fulfill({ status: 429, headers: { 'Retry-After': '1', 'Content-Type': 'application/json' }, body: JSON.stringify({ message: 'Too Many Attempts.' }) });
            return route.continue();
        });

        await dropInBox(asAlice, [payload('sample.png', 'image/png'), text('dalsi.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const limited = item(asAlice, 'sample.png');
        await expect(limited.locator('.field-error')).toHaveText('Soubor sample.png se nepodařilo nahrát. Server teď přijímá příliš mnoho souborů. Zkuste to znovu za chvíli.', { timeout: 10_000 });
        await expect(limited.locator('.upload-item-state')).toHaveText('Chyba');
        await expect(asAlice.locator('form.upload button[type="submit"]')).toBeEnabled();
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(attachments(asAlice)).toContainText('dalsi.txt');
        expect(routed).toEqual(['sample.png', 'sample.png', 'sample.png', 'dalsi.txt']);

        await limited.getByRole('button', { name: 'Zkusit znovu' }).click();
        await expect(items(asAlice)).toHaveCount(0);
        await expect(attachments(asAlice)).toHaveCount(2);
        expect(routed).toEqual(['sample.png', 'sample.png', 'sample.png', 'dalsi.txt', 'sample.png']);
    });

    test('DROP-14 výpadek sítě nechá soubor se Zkusit znovu a fronta pokračuje; Nahrát ho zkusí znovu, příliš velký soubor ze serveru jen odebrat', async ({ asAlice }) => {
        await openDraft(asAlice);
        const routed: string[] = [];
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            routed.push(fileName(route.request()));
            if (routed.length === 1) return route.abort('connectionreset');
            if (routed.length === 2) return route.fulfill({ status: 413, headers: { 'Content-Type': 'text/html' }, body: '<html>413</html>' });
            return route.continue();
        });

        await dropInBox(asAlice, [text('sit.txt'), text('velky.txt'), text('treti.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('form.upload .field-error')).toHaveText([
            'Soubor sit.txt se nepodařilo nahrát. Server není dostupný.',
            'Soubor velky.txt se nepodařilo nahrát. Soubor je příliš velký.',
        ]);
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(attachments(asAlice)).toContainText('treti.txt');
        await expect(item(asAlice, 'sit.txt').getByRole('button', { name: 'Zkusit znovu' })).toBeVisible();
        await expect(item(asAlice, 'velky.txt').getByRole('button', { name: 'Zkusit znovu' })).toBeHidden();
        await expect(item(asAlice, 'sit.txt').getByRole('button', { name: 'Odebrat ze seznamu' })).toBeVisible();

        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['velky.txt']);
        await expect(asAlice.locator('#upload-notice')).toHaveText('');
        await expect(attachments(asAlice)).toHaveCount(2);
        expect(routed).toEqual(['sit.txt', 'velky.txt', 'treti.txt', 'sit.txt']);

        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(asAlice.locator('#upload-notice')).toHaveText('Nejdřív vyberte nebo přetáhněte soubory.');
        await asAlice.waitForTimeout(300);
        expect(routed).toHaveLength(4);
    });

    test('DROP-09 doklad odeslaný mezitím ke schválení zastaví nahrávání a pole zmizí', async ({ asAlice }) => {
        const id = await openDraft(asAlice);
        const hold = gate();
        const routed: string[] = [];
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            routed.push(fileName(route.request()));
            if (routed.length === 2) await hold.promise;
            return route.continue();
        });
        await asAlice.locator('#upload-files').setInputFiles([fixture('sample.txt'), fixture('sample.png'), fixture('sample.pdf')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect.poll(() => routed).toEqual(['sample.txt', 'sample.png']);

        const other = await asAlice.context().newPage();
        await other.goto(`/documents/${id}`);
        await other.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(other.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
        await other.close();
        hold.open();

        await expect(asAlice.locator('#upload-files')).toBeHidden();
        await expect(asAlice.locator('#upload-box')).toBeHidden();
        await expect(asAlice.locator('form.upload')).toBeHidden();
        await expect(asAlice.locator('#upload-list')).toBeHidden();
        await expect(asAlice.getByText('V tomto stavu nelze doklad upravovat ani měnit jeho přílohy.')).toBeVisible();
        await expect(asAlice.locator('form.upload .field-error')).toHaveText([
            'Soubor sample.png se nepodařilo nahrát. Doklad už nejde upravit.',
            'Soubor sample.pdf se nepodařilo nahrát. Doklad už nejde upravit.',
        ]);
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(attachments(asAlice)).toContainText('sample.txt');
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
        expect(routed).toEqual(['sample.txt', 'sample.png']);
        await stillSamePage(asAlice);
    });

    test('DROP-10 Ctrl+V vloží soubor mimo textové pole a oznámí ho; v poli hledání se soubor nevloží', async ({ asAlice }) => {
        await openDraft(asAlice);
        const before = new Date();
        expect(await paste(asAlice, [payload('image.png', 'image/png', 'sample.png')])).toBe(false);
        const pasted = items(asAlice).locator('.upload-item-name');
        await expect(pasted).toHaveText([/^pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png$/]);
        const name = (await pasted.textContent()) ?? '';
        const stamp = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
        expect([stamp(before), stamp(new Date())]).toContain(name.slice(7, 17));
        await expect(asAlice.locator('#upload-live')).toHaveText(`Vloženo ze schránky: ${name}`);
        await expect(asAlice.locator('#upload-live')).toHaveAttribute('aria-live', 'polite');

        expect(await paste(asAlice, [payload('sken.png', 'image/png', 'sample.png'), { name: '', type: 'image/png', bytes: Array.from(fs.readFileSync(fixture('sample.png'))) }])).toBe(false);
        await expect(pasted).toHaveCount(3);
        await expect(pasted.nth(1)).toHaveText('sken.png');
        await expect(pasted.nth(2)).toHaveText(/^pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png$/);
        await expect(asAlice.locator('#upload-live')).toHaveText(/^Vloženo ze schránky: sken\.png, pasted-.+\.png$/);

        expect(await paste(asAlice, [{ name: '', type: 'image/svg+xml', bytes: Array.from(Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"></svg>')) }])).toBe(false);
        await expect(pasted).toHaveCount(4);
        await expect(pasted.nth(3)).toHaveText(/^pasted-\d{4}-\d{2}-\d{2}-\d{6}$/);
        await expect(items(asAlice).nth(3).locator('.field-error')).toHaveText(/^Soubor pasted-\d{4}-\d{2}-\d{2}-\d{6} se nepodařilo nahrát\. Tento typ souboru není povolen\.$/);
        await items(asAlice).nth(3).getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(pasted).toHaveCount(3);

        await asAlice.locator('#topsearch-q').focus();
        expect(await paste(asAlice, [payload('image.png', 'image/png', 'sample.png')], 'hledany text', true)).toBe(true);
        expect(await paste(asAlice, [text('poznamka.txt')], '', true)).toBe(true);
        await expect(pasted).toHaveCount(3);
        await asAlice.locator('#topsearch-q').blur();
        expect(await paste(asAlice, [], 'jen text')).toBe(true);
        await expect(pasted).toHaveCount(3);

        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(items(asAlice)).toHaveCount(0);
        await expect(attachments(asAlice)).toHaveCount(3);
        await expect(attachments(asAlice).filter({ hasText: /pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png/ })).toHaveCount(2);
        await expect(attachments(asAlice).filter({ hasText: 'sken.png' })).toHaveCount(1);
        await expect(attachments(asAlice).filter({ hasText: 'image.png' })).toHaveCount(0);
    });

    test('DROP-11 odchod ze stránky s nenahranými soubory nebo během nahrávání se zeptá, bez nich ne', async ({ asAlice }) => {
        await openDraft(asAlice);
        const hold = gate();
        const routed: string[] = [];
        await asAlice.route('**/api/documents/*/files', async (route: Route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            routed.push(fileName(route.request()));
            await hold.promise;
            return route.continue();
        });
        const dialogs: string[] = [];
        asAlice.on('dialog', async (dialog) => {
            dialogs.push(dialog.type());
            await dialog.dismiss();
        });
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.txt'));
        await asAlice.locator('h2').first().click();

        await asAlice.close({ runBeforeUnload: true });
        await expect.poll(() => dialogs).toEqual(['beforeunload']);
        await asAlice.waitForTimeout(300);
        expect(asAlice.isClosed()).toBe(false);
        await expect(items(asAlice)).toHaveCount(1);

        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect.poll(() => routed).toEqual(['sample.txt']);
        await expect(item(asAlice, 'sample.txt').locator('.upload-item-state')).toHaveText(/^Nahrává se \d+ %$/);
        await asAlice.close({ runBeforeUnload: true });
        await expect.poll(() => dialogs).toEqual(['beforeunload', 'beforeunload']);
        await asAlice.waitForTimeout(300);
        expect(asAlice.isClosed()).toBe(false);

        hold.open();
        await expect(items(asAlice)).toHaveCount(0);
        await expect(attachments(asAlice)).toHaveCount(1);
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.png'));
        await item(asAlice, 'sample.png').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(asAlice)).toHaveCount(0);
        const closed = asAlice.waitForEvent('close');
        await asAlice.close({ runBeforeUnload: true });
        await closed;
        expect(dialogs).toEqual(['beforeunload', 'beforeunload']);
    });

    test('DROP-12 neupravitelný doklad nemá pole, nezvýrazní se, puštění ani vložení nic nepošle', async ({ asAlice }) => {
        await openDraft(asAlice);
        await asAlice.getByRole('button', { name: 'Odeslat ke schválení' }).click();
        await expect(asAlice.locator('.details dd').filter({ hasText: 'Ve schvalování' })).toBeVisible();
        await expect(asAlice.locator('#upload-box')).toBeHidden();
        await expect(asAlice.locator('#upload-files')).toBeHidden();
        const sent = posts(asAlice);

        expect(await drag(asAlice, 'h2', ['dragenter', 'dragover'], [text('zamceny.txt')])).toEqual([true, true]);
        await expect(asAlice.locator('#upload-box')).not.toHaveAttribute('data-drag', /./);
        expect(await drag(asAlice, '#upload-box', ['dragenter', 'dragover', 'drop'], [text('zamceny.txt')])).toEqual([true, true, true]);
        expect(await paste(asAlice, [payload('image.png', 'image/png', 'sample.png')])).toBe(true);
        await asAlice.waitForTimeout(300);
        await expect(items(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('#upload-live')).toHaveText('');
        expect(sent).toEqual([]);
    });

    test('DROP-15 počet příloh: předkontrola počítá přílohy dokladu a nahrané soubory jen jednou, i během obnovy detailu po nahrání', async ({ asAlice }) => {
        await openDraft(asAlice);
        const limits = await limitsOf(asAlice);
        const sent = posts(asAlice);
        const preview = gate();
        let previews = 0;
        await asAlice.route(/\/api\/documents\/\d+\/files\/\d+$/, async (route: Route) => {
            if (route.request().method() !== 'GET') return route.fallback();
            previews += 1;
            await preview.promise;
            return route.continue();
        });

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), text('druha.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(attachments(asAlice)).toHaveCount(2);
        await expect.poll(() => previews).toBe(1);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Hotovo', 'Hotovo']);

        const names = Array.from({ length: limits.count - 1 }, (_, index) => `dalsi-${String(index + 1).padStart(2, '0')}.txt`);
        await dropInBox(asAlice, names.map((name) => text(name)));
        await expect(asAlice.locator('form.upload .field-error')).toHaveText([`Soubor ${names[names.length - 1]} se nepodařilo nahrát. Doklad už má nejvyšší povolený počet příloh.`]);

        preview.open();
        await expect(items(asAlice)).toHaveCount(names.length);
        await expect(items(asAlice).filter({ has: asAlice.locator('.upload-item-state', { hasText: 'Připraveno' }) })).toHaveCount(names.length - 1);
        await dropInBox(asAlice, [text('navic.txt')]);
        await expect(item(asAlice, 'navic.txt').locator('.field-error')).toHaveText('Soubor navic.txt se nepodařilo nahrát. Doklad už má nejvyšší povolený počet příloh.');
        await item(asAlice, names[0]).getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await dropInBox(asAlice, [text('posledni.txt')]);
        await expect(item(asAlice, 'posledni.txt')).toHaveAttribute('data-state', 'ready');
        expect(sent).toEqual(['sample.pdf', 'druha.txt']);
    });

    test('DROP-16 průběh nahrávání: procenta z xhr.upload rostou až na 100 a soubor skončí Hotovo', async ({ asAlice }) => {
        await openDraft(asAlice);
        const limits = await limitsOf(asAlice);
        const bytes = 1048576;
        expect(bytes).toBeLessThan(limits.bytes);
        await recordStates(asAlice);

        await dropText(asAlice, 'prubeh.txt', bytes);
        await expect(item(asAlice, 'prubeh.txt')).toHaveAttribute('data-state', 'ready');
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(items(asAlice)).toHaveCount(0);

        const { states, progress, positions, maxima } = await recorded(asAlice);
        const uploading = states['prubeh.txt'].filter((state) => state.startsWith('Nahrává se'));
        expect(positions['prubeh.txt'][0]).toBe(0);
        expect(positions['prubeh.txt'].every((position) => position >= 0)).toBe(true);
        expect(states['prubeh.txt'][0]).toBe('Připraveno');
        expect(uploading[0]).toBe('Nahrává se 0 %');
        expect(uploading).toContain('Nahrává se 100 %');
        expect(states['prubeh.txt'].indexOf('Hotovo')).toBeGreaterThan(states['prubeh.txt'].indexOf('Nahrává se 100 %'));
        expect(uploading.every((state) => /^Nahrává se (\d|[1-9]\d|100) %$/.test(state))).toBe(true);
        expect(Math.max(...progress['prubeh.txt'])).toBe(100);
        expect(progress['prubeh.txt']).toEqual([...progress['prubeh.txt']].sort((a, b) => a - b));
        expect(new Set(maxima)).toEqual(new Set([100]));
    });

    test('DROP-17 dms.upload: Retry-After jen v celých sekundách, přerušení vrátí stav 0, 401 a vynucená změna hesla přesměrují; bez hlavičky čeká 60 s, nula jako 1 s', async ({ asAlice }) => {
        const id = await openDraft(asAlice);
        const hold = gate();
        const limited = (header?: string): Answer => ({ status: 429, headers: header === undefined ? {} : { 'Retry-After': header }, body: JSON.stringify({ message: 'Too Many Attempts.' }) });
        const answers: Answer[] = [limited('7'), limited(), limited('abc'), limited('1.5'), limited('-1'), limited('0'), 'hold'];
        const routed = await answerUploads(asAlice, answers, hold);

        const results = await asAlice.evaluate(async (id) => {
            const helper = (window as unknown as { dms: { upload: (path: string, file: File, options?: { signal?: AbortSignal }) => Promise<{ ok: boolean; status: number; data: unknown; retryAfter: number | null }> } }).dms;
            const file = new File(['Contexico.\n'], 'pomocnik.txt', { type: 'text/plain' });
            const list: Array<[boolean, number, number | null]> = [];
            for (let index = 0; index < 6; index += 1) {
                const r = await helper.upload('/documents/' + id + '/files', file);
                list.push([r.ok, r.status, r.retryAfter]);
            }
            const before = new AbortController();
            before.abort();
            const r = await helper.upload('/documents/' + id + '/files', file, { signal: before.signal });
            list.push([r.ok, r.status, r.retryAfter]);
            const live = new AbortController();
            (window as unknown as { pending: Promise<unknown>; stop: () => void }).pending = helper.upload('/documents/' + id + '/files', file, { signal: live.signal }).then((answer) => [answer.ok, answer.status, answer.retryAfter, answer.data]);
            (window as unknown as { stop: () => void }).stop = () => live.abort();
            return list;
        }, id);
        expect(results).toEqual([[false, 429, 7], [false, 429, null], [false, 429, null], [false, 429, null], [false, 429, null], [false, 429, 0], [false, 0, null]]);
        await expect.poll(() => routed.length).toBe(7);
        expect(await asAlice.evaluate(() => { (window as unknown as { stop: () => void }).stop(); return (window as unknown as { pending: Promise<unknown> }).pending; })).toEqual([false, 0, null, null]);
        hold.open();

        answers.push({ status: 403, body: JSON.stringify({ message: 'Password change required.', code: 'password_change_required' }) });
        await asAlice.evaluate((id) => { void (window as unknown as { dms: { upload: (path: string, file: File) => Promise<unknown> } }).dms.upload('/documents/' + id + '/files', new File(['x'], 'heslo.txt', { type: 'text/plain' })); }, id);
        await asAlice.waitForURL(/\/password$/);
        await asAlice.goto(`/documents/${id}`);
        await markPage(asAlice);
        answers.push({ status: 401, body: JSON.stringify({ message: 'Unauthenticated.' }) });
        await asAlice.evaluate((id) => { void (window as unknown as { dms: { upload: (path: string, file: File) => Promise<unknown> } }).dms.upload('/documents/' + id + '/files', new File(['x'], 'prihlaseni.txt', { type: 'text/plain' })); }, id);
        await asAlice.waitForURL(/\/(login|dashboard)$/);
        await asAlice.goto(`/documents/${id}`);
        await markPage(asAlice);
        expect(routed).toHaveLength(9);
        await expect(attachments(asAlice)).toHaveCount(0);

        await recordStates(asAlice);
        answers.push(limited('0'), 'continue');
        await dropInBox(asAlice, [text('nula.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(items(asAlice)).toHaveCount(0);
        expect(routed.slice(9)).toEqual(['nula.txt', 'nula.txt']);
        expect((await recorded(asAlice)).states['nula.txt'].filter((state) => state.endsWith('(limit)'))).toEqual(['Čeká 1 s (limit)']);

        answers.push(limited());
        await dropInBox(asAlice, [text('bez-hlavicky.txt')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const waiting = item(asAlice, 'bez-hlavicky.txt').locator('.upload-item-state');
        await expect(waiting).toHaveText(/^Čeká (60|59) s \(limit\)$/);
        await expect(waiting).toHaveText(/^Čeká 5\d s \(limit\)$/);
        expect(routed.slice(11)).toEqual(['bez-hlavicky.txt']);
    });

    test('DROP-19 obrázek tažený uvnitř stránky (náhled přílohy) pole nezvýrazní a do seznamu se nepřidá; další soubor zvenku ano, i když se zdroj tažení mezitím překreslil', async ({ asAlice }) => {
        await openDraft(asAlice);
        const sent = await answerUploads(asAlice, []);
        const box = asAlice.locator('#upload-box');
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.png'));
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        await expect(attachments(asAlice)).toHaveCount(1);
        await expect(asAlice.locator('#preview-image')).toBeVisible();
        const image = [payload('sample.png', 'image/png')];

        expect(await drag(asAlice, '#preview-image', ['dragstart'], image)).toEqual([true]);
        expect(await drag(asAlice, 'h2', ['dragenter', 'dragover'], image)).toEqual([true, true]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        expect(await drag(asAlice, '#upload-box', ['dragenter', 'dragover', 'drop'], image)).toEqual([true, true, true]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        await expect(items(asAlice)).toHaveCount(0);

        expect(await drag(asAlice, '#preview-image', ['dragstart'], image)).toEqual([true]);
        expect(await drag(asAlice, '#upload-box', ['dragenter'], image)).toEqual([true]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        expect(await drag(asAlice, '#preview-image', ['dragend'], image)).toEqual([true]);
        expect(await drag(asAlice, 'h2', ['dragenter'], [text('zvenku.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'page');
        await dropInBox(asAlice, [text('zvenku.txt')]);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['zvenku.txt']);
        await expect(box).not.toHaveAttribute('data-drag', /./);

        await expect(asAlice.locator('#history-panel li .timeline-text').first()).toBeVisible();
        expect(await asAlice.evaluate(async () => {
            const source = document.querySelector('#history-panel li .timeline-text') as HTMLElement;
            source.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: new DataTransfer() }));
            window.dispatchEvent(new CustomEvent('document-files-changed'));
            for (let i = 0; i < 100 && source.isConnected; i++) await new Promise((resolve) => setTimeout(resolve, 50));
            source.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: new DataTransfer() }));
            return source.isConnected;
        })).toBe(false);
        await expect(asAlice.locator('#history-panel li .timeline-text').first()).toBeVisible();
        expect(await drag(asAlice, 'h2', ['dragenter'], [text('po-obnove.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'page');
        await dropInBox(asAlice, [text('po-obnove.txt')]);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['zvenku.txt', 'po-obnove.txt']);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        expect(sent).toEqual(['sample.png']);
        await stillSamePage(asAlice);
    });

    test('DROP-13 anglicky: přetažení tří souborů, odebrání jednoho, Upload, chyba předkontroly a historie bez obnovení', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Drop in English'));
        await asAlice.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        await asAlice.goto(`/documents/${id}`);
        await markPage(asAlice);
        await expect(asAlice.locator('#upload-box')).toContainText('Drag files here or');
        await expect(asAlice.getByRole('button', { name: 'Choose files' })).toBeVisible();

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png'), payload('sample.txt', 'text/plain'), payload('program.exe', 'application/octet-stream')]);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Ready', 'Ready', 'Ready', 'Error']);
        await expect(asAlice.locator('form.upload .field-error')).toHaveText(['The file program.exe could not be uploaded. This file type is not allowed.']);
        await item(asAlice, 'sample.png').getByRole('button', { name: 'Remove from list' }).click();
        await expect(items(asAlice)).toHaveCount(3);

        await asAlice.getByRole('button', { name: 'Upload' }).click();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['program.exe']);
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.pdf', 'sample.txt']);
        await expect(uploadedEvents(asAlice)).toHaveCount(2);
        await expect(asAlice.getByRole('button', { name: 'Upload' })).toBeEnabled();
        await stillSamePage(asAlice);
    });
});

test.describe('Formulář nového dokladu: pole se seznamem, potvrzuje Uložit (M32, část B)', () => {
    function failure(page: Page) {
        return page.locator('.error').filter({ has: page.getByRole('link', { name: /^(Detail dokladu|Document details)$/ }) });
    }

    test('DROP-18 výpadek sítě při nahrání přílohy po Uložit dá u souboru důvod, další soubor se nahraje; Enter v poli Název doklad znovu nezaloží, odchod se zeptá, Zkusit znovu soubor nahraje a přejde na detail', async ({ asAlice }) => {
        await fillContract(asAlice, uid('Formulář bez sítě'));
        const routed = await answerUploads(asAlice, ['abort']);
        const created = documentPosts(asAlice);
        await asAlice.locator('#document-files').setInputFiles([fixture('sample.txt'), fixture('sample.png')]);
        await asAlice.getByRole('button', { name: 'Uložit' }).click();

        const failed = failure(asAlice);
        await expect(asAlice.locator('.error').first()).toHaveText('Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.');
        await expect(failed.locator('div')).toHaveText(['Soubor sample.txt se nepodařilo nahrát. Server není dostupný.']);
        await expect(asAlice.getByText('Server není dostupný.')).toHaveCount(1);
        expect(routed).toEqual(['sample.txt', 'sample.png']);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.txt']);
        await expect(item(asAlice, 'sample.txt').locator('.upload-item-state')).toHaveText('Chyba');
        await expect(asAlice.locator('#upload-box')).toBeHidden();
        await expect(asAlice.getByRole('button', { name: 'Uložit' })).toBeHidden();
        expect(created).toHaveLength(1);

        await asAlice.locator('#document-name').press('Enter');
        await asAlice.waitForTimeout(500);
        expect(created).toHaveLength(1);
        await expect(asAlice).toHaveURL(/\/documents\/create$/);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.txt']);
        expect(routed).toEqual(['sample.txt', 'sample.png']);

        const dialogs: string[] = [];
        asAlice.on('dialog', async (dialog) => {
            dialogs.push(dialog.type());
            await dialog.dismiss();
        });
        await failed.getByRole('link', { name: 'Detail dokladu' }).click();
        await expect.poll(() => dialogs).toEqual(['beforeunload']);
        await expect(asAlice).toHaveURL(/\/documents\/create$/);

        await item(asAlice, 'sample.txt').getByRole('button', { name: 'Zkusit znovu' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.png', 'sample.txt']);
        expect(routed).toEqual(['sample.txt', 'sample.png', 'sample.txt']);
        expect(dialogs).toEqual(['beforeunload']);
    });

    test('DROP-20 dva soubory puštěné do pole, jeden odebraný křížkem, Uložit: detail má jednu přílohu; puštění mimo pole formulář nezahodí', async ({ asAlice }) => {
        const name = uid('Formulář s přetažením');
        await fillContract(asAlice, name);
        await markPage(asAlice);
        const sent = await answerUploads(asAlice, []);
        const box = asAlice.locator('#upload-box');
        await expect(box).toContainText('Přetáhněte soubory sem nebo');
        await expect(asAlice.locator('#document-files')).toHaveAttribute('accept', /^\.pdf,.*\.jpg,.*\.jpeg$/);
        await expect(asAlice.locator('form.upload')).toHaveCount(0);

        expect(await drag(asAlice, '#document-name', ['dragenter', 'dragover', 'drop'], [text('mimo.txt')])).toEqual([false, false, false]);
        expect(await drag(asAlice, 'h2', ['dragenter', 'dragover', 'drop'], [text('mimo.txt')])).toEqual([false, false, false]);
        await expect(items(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('#document-name')).toHaveValue(name);
        await stillSamePage(asAlice);

        expect(await drag(asAlice, 'h2', ['dragenter'], [text('mimo.txt')])).toEqual([false]);
        await expect(box).toHaveAttribute('data-drag', 'page');
        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), payload('sample.png', 'image/png')]);
        await expect(box).not.toHaveAttribute('data-drag', /./);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Připraveno', 'Připraveno']);
        await item(asAlice, 'sample.png').getByRole('button', { name: 'Odebrat ze seznamu' }).click();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['sample.pdf']);
        expect(sent).toEqual([]);

        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name })).toBeVisible();
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.pdf']);
        expect(sent).toEqual(['sample.pdf']);
    });

    test('DROP-21 chyby po Uložit: předkontrola, server i síť zůstanou na formuláři s hláškou, jeden řádek na soubor, seznam se Zkusit znovu pod ní', async ({ asAlice }) => {
        await fillContract(asAlice, uid('Formulář s chybami'));
        const routed = await answerUploads(asAlice, ['continue', 'continue', 'abort']);
        await asAlice.locator('#document-files').setInputFiles([
            { name: 'sample.txt', mimeType: 'text/plain', buffer: fs.readFileSync(fixture('sample.txt')) },
            { name: 'faktura.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><body>neni pdf</body></html>') },
            { name: 'program.exe', mimeType: 'application/octet-stream', buffer: fs.readFileSync(fixture('program.exe')) },
            { name: 'prazdny.txt', mimeType: 'text/plain', buffer: Buffer.alloc(0) },
            { name: 'sit.txt', mimeType: 'text/plain', buffer: Buffer.from('Contexico network test.\n') },
        ]);
        await expect(asAlice.locator('.upload .field-error')).toHaveText([
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
        ]);
        await asAlice.getByRole('button', { name: 'Uložit' }).click();

        await expect(asAlice.locator('.error').first()).toHaveText('Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.');
        await expect(failure(asAlice).locator('div')).toHaveText([
            'Soubor faktura.pdf se nepodařilo nahrát. Obsah souboru neodpovídá jeho příponě.',
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
            'Soubor sit.txt se nepodařilo nahrát. Server není dostupný.',
        ]);
        await expect(asAlice.locator('.upload .field-error')).toHaveCount(0);
        await expect(asAlice.getByText('Soubor program.exe se nepodařilo nahrát.')).toBeVisible();
        expect(routed).toEqual(['sample.txt', 'faktura.pdf', 'sit.txt']);
        await expect(asAlice).toHaveURL(/\/documents\/create$/);
        await expect(asAlice.getByRole('button', { name: 'Uložit' })).toBeHidden();
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['faktura.pdf', 'program.exe', 'prazdny.txt', 'sit.txt']);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Chyba', 'Chyba', 'Chyba', 'Chyba']);
        await expect(items(asAlice).filter({ has: asAlice.locator('.upload-retry:visible') }).locator('.upload-item-name')).toHaveText(['sit.txt']);
        const order = await asAlice.evaluate(() => {
            const message = document.querySelector('.error a')?.closest('.error') as Element;
            return message.compareDocumentPosition(document.getElementById('upload-list') as Element) & Node.DOCUMENT_POSITION_FOLLOWING;
        });
        expect(order).toBeTruthy();
        expect(await asAlice.evaluate(() => !!document.getElementById('upload-list')?.closest('.error'))).toBe(false);

        await item(asAlice, 'sit.txt').getByRole('button', { name: 'Zkusit znovu' }).click();
        await expect(failure(asAlice).locator('div')).toHaveText([
            'Soubor faktura.pdf se nepodařilo nahrát. Obsah souboru neodpovídá jeho příponě.',
            'Soubor program.exe se nepodařilo nahrát. Tento typ souboru není povolen.',
            'Soubor prazdny.txt se nepodařilo nahrát. Soubor je prázdný.',
        ]);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['faktura.pdf', 'program.exe', 'prazdny.txt']);
        expect(routed).toEqual(['sample.txt', 'faktura.pdf', 'sit.txt', 'sit.txt']);
        await expect(asAlice).toHaveURL(/\/documents\/create$/);

        await failure(asAlice).getByRole('link', { name: 'Detail dokladu' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.txt', 'sit.txt']);
    });

    test('DROP-22 Ctrl+V ve formuláři: do pole Název jen text, mimo textové pole snímek do seznamu, po Uložit je příloha', async ({ asAlice }) => {
        await asAlice.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: BASE_URL });
        const name = uid('Formulář se schránkou');
        await fillContract(asAlice, name);
        await asAlice.bringToFront();
        const sent = posts(asAlice);
        const writeImage = () => asAlice.evaluate(async () => {
            const canvas = document.createElement('canvas');
            canvas.width = 48; canvas.height = 32;
            (canvas.getContext('2d') as CanvasRenderingContext2D).fillRect(0, 0, 48, 32);
            const blob: Blob = await new Promise((resolve) => canvas.toBlob((made) => resolve(made as Blob), 'image/png'));
            await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        });

        await asAlice.evaluate(() => navigator.clipboard.writeText(' vlozeny text'));
        await asAlice.locator('#document-name').focus();
        await asAlice.keyboard.press('End');
        await asAlice.keyboard.press('Control+V');
        await expect(asAlice.locator('#document-name')).toHaveValue(`${name} vlozeny text`);
        await writeImage();
        await asAlice.locator('#document-name').focus();
        await asAlice.keyboard.press('Control+V');
        await asAlice.waitForTimeout(300);
        await expect(asAlice.locator('#document-name')).toHaveValue(`${name} vlozeny text`);
        await expect(items(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('#upload-live')).toHaveText('');

        await asAlice.locator('#document-name').fill(name);
        await asAlice.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        await asAlice.keyboard.press('Control+V');
        const pasted = items(asAlice).locator('.upload-item-name');
        await expect(pasted).toHaveText([/^pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png$/]);
        const file = (await pasted.textContent()) ?? '';
        await expect(asAlice.locator('#upload-live')).toHaveText(`Vloženo ze schránky: ${file}`);
        expect(sent).toEqual([]);

        await asAlice.getByRole('button', { name: 'Uložit' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(asAlice.getByRole('heading', { name })).toBeVisible();
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText([file]);
    });

    test('DROP-23 anglicky: pole formuláře, předkontrola, Save zůstane na formuláři s hláškou a odkazem na detail', async ({ asAlice }) => {
        await asAlice.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        await fillContract(asAlice, uid('Form drop in English'));
        await expect(asAlice.locator('#upload-box')).toContainText('Drag files here or');
        await expect(asAlice.getByRole('button', { name: 'Choose files' })).toBeVisible();

        await dropInBox(asAlice, [payload('sample.pdf', 'application/pdf'), payload('sample.txt', 'text/plain'), payload('program.exe', 'application/octet-stream')]);
        await expect(items(asAlice).locator('.upload-item-state')).toHaveText(['Ready', 'Ready', 'Error']);
        await expect(asAlice.locator('.upload .field-error')).toHaveText(['The file program.exe could not be uploaded. This file type is not allowed.']);
        await item(asAlice, 'sample.txt').getByRole('button', { name: 'Remove from list' }).click();

        await asAlice.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(asAlice.locator('.error').first()).toHaveText('The document was saved, but some attachments could not be uploaded.');
        await expect(failure(asAlice).locator('div')).toHaveText(['The file program.exe could not be uploaded. This file type is not allowed.']);
        await expect(items(asAlice).locator('.upload-item-name')).toHaveText(['program.exe']);
        await failure(asAlice).getByRole('link', { name: 'Document details' }).click();
        await asAlice.waitForURL(/\/documents\/\d+$/);
        await expect(attachments(asAlice).locator('.file-name-text > span:first-child')).toHaveText(['sample.pdf']);
    });
});
