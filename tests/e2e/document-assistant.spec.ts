import { test, expect, pageAs } from './support/fixtures';
import type { Page, Route } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { createContract, fixture, uid } from './support/ui';

// Milník 25, část C: AI u dokladu v detailu na contexico_test. Skutečný AI modul se nikdy nevolá: /api/me, detail
// dokladu (klíč "assistant") a koncové body summary-proposal a questions jsou podvržené přes page.route; uložení
// souhrnu jde skutečným PUT /api/documents/{id}/summary. Doklad Alice s přílohami sample.pdf a sample.png vzniká
// jednou v beforeAll; souhrn si každý test nastavuje v podvrženém detailu sám. Snímky panelu vzniknou jen
// s DOCUMENT_ASSISTANT_SHOTS (cesta ke složce).

type Answer<T> = { ok: boolean; status: number; data: T };
type State = { summary: boolean; questions: boolean; reason: string | null };
type Citation = { file_id: number | null; file_name: string | null; quote: string };
type Reply = { status?: number; json: unknown; gate?: Promise<void> };
type Asked = { question: string; history: { question: string; answer: string }[] };

const ON: State = { summary: true, questions: true, reason: null };
const SHOTS = process.env.DOCUMENT_ASSISTANT_SHOTS ?? '';

let documentId = 0;
let pngId = 0;
let pdfId = 0;

function api<T>(page: Page, method: string, uri: string, body?: unknown): Promise<Answer<T>> {
    return page.evaluate(async ([m, u, b]) => (window as unknown as { dms: { request: (m: string, p: string, b?: unknown) => Promise<Answer<unknown>> } }).dms.request(m as string, u as string, b), [method, uri, body]) as Promise<Answer<T>>;
}

/** Podvrhne /api/me (meta.document_assistant) a GET detailu (klíč assistant, souhrn); first mění první odpověď detailu. */
async function stub(page: Page, options: { me?: boolean; assistant?: State | null; summary?: string | null; first?: (data: Record<string, unknown>) => void }): Promise<void> {
    await page.route('**/api/me', async (route) => {
        const response = await route.fetch();
        const json = await response.json();
        json.meta = { ...json.meta, document_assistant: options.me ?? true };
        await route.fulfill({ response, json });
    });
    let calls = 0;
    await page.route(`**/api/documents/${documentId}`, async (route) => {
        if (route.request().method() !== 'GET') {
            await route.fallback();
            return;
        }
        const response = await route.fetch();
        const json = await response.json();
        if (options.assistant === null) delete json.data.assistant;
        else json.data.assistant = options.assistant ?? ON;
        if (options.summary !== undefined) json.data.summary = options.summary;
        if (calls++ === 0 && options.first) options.first(json.data);
        await route.fulfill({ response, json });
    });
}

/** Odpovědi koncového bodu po řadě; gate odpověď podrží. Vrací zachycená těla dotazů. */
async function endpoint(page: Page, uri: 'summary-proposal' | 'questions', replies: Reply[]): Promise<Asked[]> {
    const asked: Asked[] = [];
    await page.route(`**/api/documents/${documentId}/${uri}`, async (route: Route) => {
        asked.push(JSON.parse(route.request().postData() ?? '{}') as Asked);
        const reply = replies.shift() ?? { status: 500, json: {} };
        if (reply.gate) await reply.gate;
        try {
            await route.fulfill({ status: reply.status ?? 200, contentType: 'application/json', body: JSON.stringify(reply.json) });
        } catch {
            // The browser already gave the request up (Zrušit, Nový rozhovor).
        }
    });
    return asked;
}

function answer(text: string, found: boolean, complete: boolean, leaves: string, citations: Citation[] = []): Reply {
    return { json: { data: { answer: text, found, complete, leaves, citations } } };
}

function gate(): { promise: Promise<void>; open: () => void } {
    let open = (): void => undefined;
    const promise = new Promise<void>((resolve) => { open = resolve; });
    return { promise, open };
}

/** Detail je načtený: /api/me layoutu i detailu odpověděly a init() doběhl. */
async function settled(page: Page): Promise<void> {
    await page.waitForFunction(() => {
        const element = document.querySelector('[x-data^="documentDetail"]');
        const alpine = (window as unknown as { Alpine?: { $data: (el: Element) => { loading: boolean; user: unknown } } }).Alpine;
        if (!element || !alpine) return false;
        const data = alpine.$data(element);
        return data.loading === false && data.user !== null;
    });
}

function dropServerError(problems: { list: string[] }, uri: string): void {
    const index = problems.list.findIndex((problem) => problem.startsWith('HTTP 502 POST') && problem.endsWith(uri));
    expect(index, 'the module error came as 502 like from the real endpoint').toBeGreaterThanOrEqual(0);
    problems.list.splice(index, 1);
}

async function ask(page: Page, question: string): Promise<void> {
    await page.locator('#document-assistant-question').fill(question);
    await page.locator('#document-assistant-question').press('Enter');
}

const exchanges = (page: Page) => page.locator('#document-assistant-exchanges li[data-found]');

async function noHorizontalScroll(page: Page, width: number): Promise<void> {
    await page.setViewportSize({ width, height: 900 });
    for (const id of ['document-summary', 'document-assistant']) {
        const box = await page.locator(`#${id}`).evaluate((element) => ({ right: element.getBoundingClientRect().right, scroll: element.scrollWidth - element.clientWidth, viewport: document.documentElement.clientWidth }));
        expect(box.scroll, `#${id} has no horizontal scroll at ${width} px`).toBeLessThanOrEqual(0);
        expect(box.right, `#${id} fits the window at ${width} px`).toBeLessThanOrEqual(box.viewport + 0.5);
    }
    const main = await page.locator('main.content').evaluate((element) => element.scrollWidth - element.clientWidth);
    expect(main, `the content has no horizontal scroll at ${width} px`).toBeLessThanOrEqual(0);
    const outside = await page.evaluate(() => {
        const limit = document.documentElement.clientWidth + 0.5;
        const clipped = (element: Element): boolean => {
            for (let parent = element.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
                if (getComputedStyle(parent).overflowX !== 'visible' && parent.getBoundingClientRect().right <= limit) return true;
            }
            return false;
        };
        return Array.from(document.querySelectorAll('body *'))
            .filter((element) => !element.closest('.topbar') && element.getBoundingClientRect().width > 0 && element.getBoundingClientRect().right > limit && !clipped(element))
            .map((element) => `${element.tagName.toLowerCase()}#${element.id}.${String(element.className)}`);
    });
    expect(outside, `nothing below the top bar sticks out of the window at ${width} px (a wide table scrolls inside its panel; the user row of the top bar is ~19 px too wide at 375 px since M24, CP-164)`).toEqual([]);
    if (width >= 1024) {
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `the page has no horizontal scroll at ${width} px`).toBeLessThanOrEqual(0);
    }
}

test.describe('AI u dokladu v detailu (milník 25, část C)', () => {
    test.beforeAll(async ({ browser }) => {
        const page = await pageAs(browser, 'alice', { list: [] });
        documentId = await createContract(page, uid('AI u dokladu'));
        await page.locator('#upload-files').setInputFiles([fixture('sample.pdf'), fixture('sample.png')]);
        await page.getByRole('button', { name: 'Nahrát' }).click();
        await expect(page.locator('#preview-file option')).toHaveText(['sample.pdf', 'sample.png']);
        const detail = await api<{ data: { files: { id: number; name: string }[] } }>(page, 'GET', `/documents/${documentId}`);
        pdfId = detail.data.data.files.find((file) => file.name === 'sample.pdf')?.id ?? 0;
        pngId = detail.data.data.files.find((file) => file.name === 'sample.png')?.id ?? 0;
        expect(pdfId * pngId).toBeGreaterThan(0);
        await page.context().close();
    });

    test('DAS-01 bez schopnosti, bez klíče assistant a u vyloučeného dokladu nic AI a žádný dotaz; se schopností a klíčem tlačítko i panel', async ({ asAlice }) => {
        const sent: string[] = [];
        asAlice.on('request', (request) => {
            if (/\/summary-proposal$|\/questions$|\/summary$|\/modules|\/ext\//.test(request.url())) sent.push(`${request.method()} ${request.url()}`);
        });
        const hidden = async (label: string): Promise<void> => {
            await asAlice.goto(`/documents/${documentId}`);
            await settled(asAlice);
            await expect(asAlice.locator('#document-metadata'), label).toBeVisible();
            await expect(asAlice.locator('#document-summary-propose'), label).toHaveCount(0);
            await expect(asAlice.locator('#document-assistant'), label).toHaveCount(0);
            await expect(asAlice.locator('#document-summary'), label).toBeHidden();
        };

        await hidden('the real e2e instance has no module: /api/me says false and the detail has no key');
        await stub(asAlice, { me: true, assistant: null, summary: null });
        await hidden('the capability without the key of the document');
        await asAlice.unrouteAll({ behavior: 'wait' });
        await stub(asAlice, { me: false, assistant: ON, summary: null });
        await hidden('the key of the document without the capability of /api/me');
        await asAlice.unrouteAll({ behavior: 'wait' });
        await stub(asAlice, { me: true, assistant: { summary: false, questions: false, reason: 'excluded' }, summary: null });
        await hidden('reason excluded');
        await asAlice.unrouteAll({ behavior: 'wait' });
        await stub(asAlice, { me: true, assistant: { summary: true, questions: true, reason: 'excluded' }, summary: 'Uložené shrnutí.' });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('#document-summary p'), 'a saved summary still shows').toHaveText('Uložené shrnutí.');
        await expect(asAlice.locator('#document-summary-propose'), 'excluded hides the button whatever the flags say').toHaveCount(0);
        await expect(asAlice.locator('#document-assistant')).toHaveCount(0);
        expect(sent, 'nothing is asked without the assistant and the page never asks a module').toEqual([]);

        await asAlice.unrouteAll({ behavior: 'wait' });
        await stub(asAlice, { me: true, assistant: ON, summary: null });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('#document-summary')).toBeVisible();
        await expect(asAlice.locator('#document-summary p'), 'no summary yet').toBeHidden();
        await expect(asAlice.locator('#document-summary-propose')).toHaveText('Shrnout pomocí AI');
        await expect(asAlice.locator('#document-summary-propose')).toBeEnabled();
        await expect(asAlice.locator('#document-assistant-title')).toHaveText('Otázky k dokladu');
        await expect(asAlice.locator('#document-assistant-warning')).toHaveText('Odpověď AI může být chybná. Ověřte ji v dokladu.');
        await expect(asAlice.locator('#document-assistant-privacy')).toHaveText('Text dokladu se odešle AI modulu, který nastavil správce.');
        await expect(asAlice.locator('#document-assistant-data-only')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-question')).toHaveAttribute('maxlength', '500');
        await expect(asAlice.locator('#document-assistant-new')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-cancel')).toBeHidden();
        expect(sent, 'opening the detail asks the AI nothing').toEqual([]);
    });

    test('DAS-02 návrh souhrnu: průběh, neúplný text, Zahodit, Uložit bez potvrzení i přes uložený souhrn, historie', async ({ asAlice }) => {
        await stub(asAlice, { summary: null });
        const release = gate();
        const third = gate();
        const proposals = await endpoint(asAlice, 'summary-proposal', [
            { json: { data: { summary: 'První návrh shrnutí smlouvy.', complete: false, leaves: 'cloud' } }, gate: release.promise },
            { json: { data: { summary: 'Smlouva o dodávce granulí na rok 2026.', complete: true, leaves: 'local' } } },
            { json: { data: { summary: 'Novější shrnutí: dodávka granulí pro služební psy.', complete: true, leaves: 'remote' } }, gate: third.promise },
        ]);
        const saved: unknown[] = [];
        await asAlice.route(`**/api/documents/${documentId}/summary`, async (route) => {
            saved.push(JSON.parse(route.request().postData() ?? 'null'));
            const response = await route.fetch();
            const json = await response.json();
            if (response.ok()) json.data.assistant = ON;
            await route.fulfill({ response, json });
        });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        const updates = asAlice.locator('#history-panel li[data-event="document.updated"]');
        await expect(asAlice.locator('#history-panel li').first()).toBeVisible();
        const before = await updates.count();
        const propose = asAlice.locator('#document-summary-propose');
        const status = asAlice.locator('#document-summary-status');
        const announcer = () => status.evaluate((element) => ({ role: element.getAttribute('role'), rendered: element.checkVisibility(), text: element.textContent }));
        expect(await announcer(), 'the live region of the summary is in the page before anything happens, so a screen reader announces its changes').toEqual({ role: 'status', rendered: true, text: '' });
        await expect(asAlice.locator('#document-summary-working'), 'the visible hint is no second live region').not.toHaveAttribute('role');

        await propose.focus();
        await propose.press('Enter');
        await expect(asAlice.locator('#document-summary-working')).toHaveText('AI připravuje návrh shrnutí…');
        await expect(status, 'the progress is announced').toHaveText('AI připravuje návrh shrnutí…');
        await expect(propose, 'one proposal at a time').toBeDisabled();
        release.open();
        const proposal = asAlice.locator('#document-summary-proposal');
        await expect(proposal.locator('h4')).toHaveText('Návrh AI');
        await expect(proposal.locator('h4'), 'the focus moves to the proposal, a screen reader reads its heading').toBeFocused();
        await expect(status).toHaveText('');
        await expect(asAlice.locator('#document-summary-proposal-text')).toHaveText('První návrh shrnutí smlouvy.');
        await expect(asAlice.locator('#document-summary-partial')).toHaveText('AI viděla jen část dokladu.');
        await expect(asAlice.locator('#document-summary-leaves')).toHaveText('Zpracoval poskytovatel AI v cloudu.');
        await expect(asAlice.locator('#document-summary-replaces'), 'nothing to replace yet').toBeHidden();
        await expect(asAlice.locator('#document-summary-working')).toBeHidden();

        await asAlice.locator('#document-summary-discard').focus();
        await asAlice.locator('#document-summary-discard').press('Enter');
        await expect(proposal).toBeHidden();
        await expect(asAlice.locator('#document-summary p')).toBeHidden();
        await expect(propose, 'Zahodit gives the focus back to the button').toBeFocused();
        expect(saved, 'Zahodit saves nothing').toEqual([]);

        await propose.click();
        await expect(asAlice.locator('#document-summary-proposal-text')).toHaveText('Smlouva o dodávce granulí na rok 2026.');
        await expect(asAlice.locator('#document-summary-partial')).toBeHidden();
        await expect(asAlice.locator('#document-summary-leaves')).toHaveText('Zpracoval model ve vaší síti.');
        await expect(proposal.locator('h4')).toBeFocused();
        await asAlice.locator('#document-summary-save').click();
        await expect(asAlice.locator('#document-summary p')).toHaveText('Smlouva o dodávce granulí na rok 2026.');
        await expect(proposal).toBeHidden();
        await expect(propose, 'Uložit gives the focus back to the button').toBeFocused();
        await expect(status, 'the saved summary is announced').toHaveText('Shrnutí bylo uloženo.');
        expect(saved).toEqual([{ summary: 'Smlouva o dodávce granulí na rok 2026.' }]);
        await expect(updates, 'the history shows the change at once').toHaveCount(before + 1);

        await propose.click();
        await expect(status).toHaveText('AI připravuje návrh shrnutí…');
        await asAlice.locator('#document-assistant-question').focus();
        third.open();
        await expect(asAlice.locator('#document-summary-proposal-text')).toHaveText('Novější shrnutí: dodávka granulí pro služební psy.');
        await expect(asAlice.locator('#document-assistant-question'), 'a proposal never takes the focus from elsewhere').toBeFocused();
        await expect(status, 'it is announced instead').toHaveText('Návrh AI je připravený.');
        await expect(asAlice.locator('#document-summary p'), 'the proposal shows next to the saved summary').toHaveText('Smlouva o dodávce granulí na rok 2026.');
        await expect(asAlice.locator('#document-summary-replaces')).toHaveText('Uložení nahradí současné shrnutí návrhem.');
        await expect(asAlice.locator('#document-summary-leaves')).toHaveText('Zpracoval server mimo vaši síť.');
        await asAlice.locator('#document-summary-save').click();
        await expect(asAlice.locator('#document-summary p')).toHaveText('Novější shrnutí: dodávka granulí pro služební psy.');
        await expect(asAlice.locator('#confirm-dialog'), 'saving over a summary asks no confirmation').not.toHaveAttribute('open', '');
        await expect(updates).toHaveCount(before + 2);
        expect(saved).toHaveLength(2);
        expect(proposals, 'the proposal is asked with an empty body').toHaveLength(3);
        expect(asAlice.url()).toBe(`${BASE_URL}/documents/${documentId}`);

        await asAlice.unrouteAll({ behavior: 'wait' });
        expect((await api(asAlice, 'PUT', `/documents/${documentId}/summary`, { summary: null })).status).toBe(200);
    });

    test('DAS-03 bez textu příloh: Shrnout nedostupné s důvodem, otázky jen nad údaji; po zpracování textu se tlačítko odemkne', async ({ asAlice }) => {
        await stub(asAlice, { assistant: { summary: true, questions: true, reason: 'no_text' }, summary: null });
        const proposals = await endpoint(asAlice, 'summary-proposal', []);
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('#document-summary-propose')).toBeDisabled();
        await expect(asAlice.locator('#document-summary-reason')).toHaveText('Přílohy nemají čitelný text.');
        await expect(asAlice.locator('#document-summary-propose')).toHaveAttribute('aria-describedby', 'document-summary-reason');
        await expect(asAlice.locator('#document-assistant-data-only')).toHaveText('AI uvidí jen údaje dokladu, ne text příloh.');
        await expect(asAlice.locator('#document-assistant-send'), 'questions still work').toBeDisabled();
        await asAlice.locator('#document-assistant-question').fill('Kdo je autor?');
        await expect(asAlice.locator('#document-assistant-send')).toBeEnabled();
        expect(proposals).toEqual([]);

        await asAlice.unrouteAll({ behavior: 'wait' });
        const details: string[] = [];
        asAlice.on('request', (request) => { if (request.method() === 'GET' && request.url().endsWith(`/api/documents/${documentId}`)) details.push(request.url()); });
        await stub(asAlice, {
            assistant: ON, summary: null,
            first: (data) => {
                data.assistant = { summary: true, questions: true, reason: 'text_pending' };
                data.files = (data.files as Record<string, unknown>[]).map((file) => ({ ...file, text_status: 'pending' }));
            },
        });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('#document-summary-reason')).toHaveText('Text příloh ještě není připravený.');
        await expect(asAlice.locator('#document-summary-propose')).toBeDisabled();
        await expect(asAlice.locator('#document-assistant-data-only')).toBeVisible();
        await expect(asAlice.locator('#document-summary-propose'), 'the texts are ready (4 s): the state of the detail is read again').toBeEnabled({ timeout: 15_000 });
        await expect(asAlice.locator('#document-summary-reason')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-data-only')).toBeHidden();
        expect(details, 'the detail once more, never the module').toHaveLength(2);

        await asAlice.unrouteAll({ behavior: 'wait' });
        await stub(asAlice, { assistant: { summary: false, questions: true, reason: null }, summary: null });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('#document-assistant'), 'whoever sees the document may ask').toBeVisible();
        await expect(asAlice.locator('#document-summary-propose'), 'only the author or an administrator may summarize').toHaveCount(0);
        await expect(asAlice.locator('#document-summary'), 'no summary and no button: no panel').toBeHidden();
        expect(proposals).toEqual([]);
    });

    test('DAS-04 otázka, odpověď s citacemi, klik na citaci vybere náhled, stavy odpovědi, historie nejvýš 3 výměny a odpovědi zkrácené na 1000 znaků', async ({ asAlice }) => {
        await stub(asAlice, { summary: null });
        const long = 'á'.repeat(999) + '😀' + 'b'.repeat(600);
        const quote = 'Výpovědní lhůta je tři měsíce a začíná prvním dnem měsíce následujícího po doručení výpovědi. '.repeat(3).trim();
        const second = gate();
        const fifth = gate();
        const asked = await endpoint(asAlice, 'questions', [
            answer('Výpovědní lhůta je tři měsíce.', true, true, 'fake', [{ file_id: pngId, file_name: 'sample.png', quote }, { file_id: null, file_name: null, quote: 'Typ dokumentu: Smlouva' }]),
            { ...answer('', false, true, 'remote'), gate: second.promise },
            answer('Nic takového jsem nenašel.', false, false, 'local'),
            answer(long, true, false, 'cloud'),
            { ...answer('Ano.', true, true, 'cloud', [{ file_id: pdfId, file_name: 'sample.pdf', quote: 'PDF' }]), gate: fifth.promise },
        ]);
        const marker = uid('otazkaznacka');
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        const url = asAlice.url();
        await expect(asAlice.locator('#preview-file')).toHaveValue(String(pdfId));

        const field = asAlice.locator('#document-assistant-question');
        const liveRegion = await asAlice.evaluate(() => {
            const live = document.getElementById('document-assistant-exchanges')?.closest('[aria-live]');
            return live ? { politeness: live.getAttribute('aria-live'), rendered: live.checkVisibility(), nested: live.querySelectorAll('[aria-live], [role="status"], [role="alert"]').length } : null;
        });
        expect(liveRegion, 'the live region of the conversation is in the page before the first question and has no live region inside').toEqual({ politeness: 'polite', rendered: true, nested: 0 });
        await field.press('Enter');
        expect(asked, 'Enter on an empty field sends nothing').toHaveLength(0);
        await field.fill(`Jaká je výpovědní lhůta? ${marker}`);
        await field.press('Shift+Enter');
        await field.pressSequentially('Druhý řádek');
        await expect(field, 'Shift+Enter starts a new line').toHaveValue(`Jaká je výpovědní lhůta? ${marker}\nDruhý řádek`);
        expect(asked).toHaveLength(0);
        await field.press('Enter');
        await expect(exchanges(asAlice)).toHaveCount(1);
        await expect(field, 'the field is ready for the next question').toHaveValue('');
        expect(asked[0]).toEqual({ question: `Jaká je výpovědní lhůta? ${marker}\nDruhý řádek`, history: [] });
        const first = exchanges(asAlice).nth(0);
        await expect(first.locator('.ai-question')).toHaveText(`Jaká je výpovědní lhůta? ${marker}\nDruhý řádek`);
        await expect(first.locator('.ai-answer').first()).toHaveText('Výpovědní lhůta je tři měsíce.');
        await expect(first.locator('.ai-not-found')).toBeHidden();
        const chips = first.locator('.ai-citations li');
        await expect(chips).toHaveCount(2);
        await expect(chips.nth(0).locator('button.ai-citation')).toHaveText(`sample.png: ${quote}`);
        await expect(chips.nth(0).locator('button.ai-citation')).toHaveAttribute('aria-label', `Zobrazit přílohu sample.png v náhledu: ${quote}`);
        await expect(chips.nth(1).locator('button'), 'the data of the document are no link').toHaveCount(0);
        await expect(chips.nth(1).locator('.ai-citation')).toHaveText('Údaje dokladu: Typ dokumentu: Smlouva');
        await expect(first.locator('[data-note="no-citation"]')).toBeHidden();
        await expect(first.locator('[data-note="partial"]')).toBeHidden();
        await expect(first.locator('.ai-leaves')).toHaveText('Zpracoval testovací poskytovatel.');
        const chipBox = await chips.nth(0).boundingBox();
        expect(chipBox?.height ?? 0, 'a long quote wraps and is clamped').toBeLessThan(120);

        await chips.nth(0).locator('button').click();
        await expect(asAlice.locator('#preview-file')).toHaveValue(String(pngId));
        await expect(asAlice.locator('#preview-image')).toBeVisible();
        await expect(asAlice.locator('#preview-panel')).toBeInViewport();

        await ask(asAlice, 'Kdo podepsal dodatek?');
        await asAlice.locator('#document-assistant-cancel').focus();
        second.open();
        await expect(exchanges(asAlice)).toHaveCount(2);
        await expect(asAlice.locator('#document-assistant-cancel')).toBeHidden();
        await expect(field, 'the answer hides Zrušit and the focus goes back to the question').toBeFocused();
        await expect(exchanges(asAlice).nth(1).locator('.ai-not-found')).toHaveText('V dokladu to není.');
        await expect(exchanges(asAlice).nth(1).locator('.ai-leaves')).toHaveText('Zpracoval server mimo vaši síť.');
        await expect(exchanges(asAlice).nth(1).locator('[data-note="no-citation"]'), 'not found is its own state').toBeHidden();

        await ask(asAlice, 'Je tam pokuta?');
        await expect(exchanges(asAlice)).toHaveCount(3);
        await expect(exchanges(asAlice).nth(2).locator('.ai-not-found')).toHaveText('V části dokladu, kterou AI viděla, to není.');
        await expect(exchanges(asAlice).nth(2).locator('.ai-answer').first(), 'the answer of the model is not shown for not found').toBeHidden();
        await expect(exchanges(asAlice).nth(2).locator('.ai-leaves')).toHaveText('Zpracoval model ve vaší síti.');

        await ask(asAlice, 'Shrň podmínky.');
        await expect(exchanges(asAlice)).toHaveCount(4);
        const fourth = exchanges(asAlice).nth(3);
        await expect(fourth.locator('[data-note="no-citation"]')).toHaveText('AI neuvedla místo v dokladu, které by šlo ověřit.');
        await expect(fourth.locator('[data-note="partial"]')).toHaveText('AI viděla jen část dokladu.');
        await expect(fourth.locator('.ai-leaves')).toHaveText('Zpracoval poskytovatel AI v cloudu.');
        await expect(fourth.locator('.ai-citations')).toBeHidden();

        await field.fill('Je to v PDF?');
        await asAlice.locator('#document-assistant-send').focus();
        await asAlice.locator('#document-assistant-send').press('Enter');
        await expect(asAlice.locator('#document-assistant-working')).toBeVisible();
        await expect(field, 'Odeslat from the keyboard leaves the focus in the field while the AI works, not on the disabled button').toBeFocused();
        fifth.open();
        await expect(exchanges(asAlice)).toHaveCount(5);
        await expect(field).toBeFocused();
        expect(asked[1].history).toEqual([{ question: `Jaká je výpovědní lhůta? ${marker}\nDruhý řádek`, answer: 'Výpovědní lhůta je tři měsíce.' }]);
        expect(asked[4].history.map((exchange) => exchange.question), 'at most the last 3 exchanges').toEqual(['Kdo podepsal dodatek?', 'Je tam pokuta?', 'Shrň podmínky.']);
        expect(asked[4].history[0].answer).toBe('');
        expect(asked[4].history[1].answer).toBe('Nic takového jsem nenašel.');
        const cut = asked[4].history[2].answer;
        expect(Array.from(cut).length, 'the answer cut to 1000 characters').toBe(1000);
        expect(cut, 'cut by characters, never inside one').toBe('á'.repeat(999) + '😀');

        await asAlice.setViewportSize({ width: 900, height: 700 });
        const pdfChip = exchanges(asAlice).nth(4).locator('button.ai-citation');
        await pdfChip.scrollIntoViewIfNeeded();
        await expect(asAlice.locator('#preview-panel'), 'under 1100 px the preview is below all the cards').not.toBeInViewport();
        await pdfChip.click();
        await expect(asAlice.locator('#preview-file')).toHaveValue(String(pdfId));
        await expect(asAlice.locator('#preview-pdf')).toBeVisible();
        await expect(asAlice.locator('#preview-panel'), 'the citation scrolls to the preview').toBeInViewport();

        expect(asAlice.url(), 'nothing goes to the address').toBe(url);
        const stored = await asAlice.evaluate(() => JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage), document.cookie]));
        expect(stored, 'nothing goes to the storage of the browser or a cookie').not.toContain('otazkaznacka');
        expect(stored).not.toContain('výpovědní');

        await asAlice.reload();
        await settled(asAlice);
        await expect(asAlice.locator('#document-assistant')).toBeVisible();
        await expect(exchanges(asAlice), 'the conversation is gone after a reload').toHaveCount(0);
    });

    test('DAS-05 chyby: 429 vlastním textem, limit_reached a jiné chyby textem jádra, výpadek sítě, excluded skryje panel i tlačítko', async ({ asAlice, problems }) => {
        await stub(asAlice, { summary: 'Uložené shrnutí.' });
        const asked = await endpoint(asAlice, 'questions', [
            { status: 429, json: { message: 'Too Many Attempts.' } },
            { status: 502, json: { error: { code: 'limit_reached', message: 'Limit AI modulu je vyčerpaný. Zkuste to později.' } } },
            { status: 422, json: { message: 'The question field is required.', errors: { question: ['Pole otázka je povinné.'] } } },
        ]);
        const proposals = await endpoint(asAlice, 'summary-proposal', [
            { status: 404, json: { message: 'Not Found.' } },
        ]);
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        const error = asAlice.locator('#document-assistant-error');
        const field = asAlice.locator('#document-assistant-question');

        await ask(asAlice, 'Otázka do limitu');
        await expect(error).toHaveText('Příliš mnoho dotazů na AI za minutu. Zkuste to za chvíli.');
        await expect(field, 'the question comes back to the field').toHaveValue('Otázka do limitu');
        await expect(exchanges(asAlice)).toHaveCount(0);

        await field.press('Enter');
        await expect(error).toHaveText('Limit AI modulu je vyčerpaný. Zkuste to později.');
        dropServerError(problems, `/api/documents/${documentId}/questions`);

        await field.press('Enter');
        await expect(error).toHaveText('Pole otázka je povinné.');

        await asAlice.locator('#document-summary-propose').click();
        await expect(asAlice.locator('#document-summary-error')).toHaveText('Doklad nebyl nalezen.');

        await asAlice.unroute(`**/api/documents/${documentId}/questions`);
        await asAlice.route(`**/api/documents/${documentId}/questions`, (route) => route.abort('failed'));
        await field.press('Enter');
        await expect(error, 'a network failure shows a text of the core').toHaveText('Server není dostupný.');
        await expect(asAlice.locator('#document-assistant-working')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-send')).toBeEnabled();

        await asAlice.unroute(`**/api/documents/${documentId}/questions`);
        await asAlice.route(`**/api/documents/${documentId}/questions`, (route) => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Server Error</h1>' }));
        await field.press('Enter');
        await expect(error, 'an answer without a message of the core').toHaveText('AI modul vrátil chybu. Zkuste to později.');
        const index = problems.list.findIndex((problem) => problem.startsWith('HTTP 500 POST') && problem.endsWith('/questions'));
        expect(index).toBeGreaterThanOrEqual(0);
        problems.list.splice(index, 1);

        await asAlice.unroute(`**/api/documents/${documentId}/questions`);
        await asAlice.route(`**/api/documents/${documentId}/questions`, (route) => route.fulfill({ status: 422, json: { error: { code: 'excluded', message: 'AI u dokladu se pro doklady tohoto oddělení nebo typu nepoužívá.' } } }));
        await field.press('Enter');
        await expect(asAlice.locator('#document-assistant'), '422 excluded hides the panel').toHaveCount(0);
        await expect(asAlice.locator('#document-summary-propose'), 'and the button').toHaveCount(0);
        await expect(asAlice.locator('#document-summary p'), 'the saved summary stays').toHaveText('Uložené shrnutí.');
        expect(proposals).toHaveLength(1);
        expect(asked.map((body) => body.question), 'every attempt sent the same question again').toEqual(['Otázka do limitu', 'Otázka do limitu', 'Otázka do limitu']);
    });

    test('DAS-06 Zrušit během pomalé odpovědi a Nový rozhovor zahodí čekající odpověď; další otázka jde bez historie', async ({ asAlice }) => {
        await stub(asAlice, { summary: null });
        const slow = gate();
        const slower = gate();
        const asked = await endpoint(asAlice, 'questions', [
            { ...answer('Pozdní odpověď po zrušení.', true, true, 'cloud'), gate: slow.promise },
            answer('První odpověď.', true, true, 'cloud'),
            { ...answer('Pozdní odpověď po novém rozhovoru.', true, true, 'cloud'), gate: slower.promise },
            answer('Odpověď v novém rozhovoru.', true, true, 'local'),
        ]);
        const aborted: string[] = [];
        asAlice.on('requestfailed', (request) => { if (request.url().endsWith('/questions')) aborted.push(request.failure()?.errorText ?? ''); });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);

        await ask(asAlice, 'Pomalá otázka');
        await expect(asAlice.locator('#document-assistant-working')).toHaveText('AI hledá odpověď…');
        await expect(asAlice.locator('#document-assistant-pending .ai-question')).toHaveText('Pomalá otázka');
        await expect(asAlice.locator('#document-assistant-send')).toBeDisabled();
        await asAlice.locator('#document-assistant-cancel').click();
        await expect(asAlice.locator('#document-assistant-working')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-cancel')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-question'), 'the question comes back to the field').toHaveValue('Pomalá otázka');
        await expect(asAlice.locator('#document-assistant-question')).toBeFocused();
        await expect.poll(() => aborted.length, 'the browser stops waiting').toBe(1);
        slow.open();
        await asAlice.waitForTimeout(500);
        await expect(exchanges(asAlice), 'the late answer is discarded').toHaveCount(0);
        await expect(asAlice.locator('#document-assistant-error')).toBeHidden();

        await ask(asAlice, 'První otázka');
        await expect(exchanges(asAlice)).toHaveCount(1);
        await ask(asAlice, 'Druhá pomalá otázka');
        await expect(asAlice.locator('#document-assistant-working')).toBeVisible();
        await asAlice.locator('#document-assistant-question').pressSequentially('Rozepsaná další otázka');
        await asAlice.locator('#document-assistant-new').click();
        await expect(exchanges(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('#document-assistant-working')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-question'), 'the question being typed stays, only the conversation is cleared').toHaveValue('Rozepsaná další otázka');
        await expect(asAlice.locator('#document-assistant-question')).toBeFocused();
        await expect(asAlice.locator('#document-assistant-new')).toBeHidden();
        slower.open();
        await asAlice.waitForTimeout(500);
        await expect(exchanges(asAlice)).toHaveCount(0);

        await ask(asAlice, 'Otázka nového rozhovoru');
        await expect(exchanges(asAlice)).toHaveCount(1);
        await expect(exchanges(asAlice).nth(0).locator('.ai-answer').first()).toHaveText('Odpověď v novém rozhovoru.');
        expect(asked.map((body) => body.question)).toEqual(['Pomalá otázka', 'První otázka', 'Druhá pomalá otázka', 'Otázka nového rozhovoru']);
        expect(asked[2].history, 'the slow question still had the first exchange').toHaveLength(1);
        expect(asked[3].history, 'New conversation starts without history').toEqual([]);
    });

    test('DAS-07 odpověď, kterou prohlížeč nestihl zastavit, stránka zahodí podle tokenu (zrušení, nový rozhovor, novější dotaz)', async ({ asAlice }) => {
        await asAlice.addInitScript(() => { AbortController.prototype.abort = function abort(): void { /* the request keeps running */ }; });
        await stub(asAlice, { summary: null });
        const late = gate();
        const later = gate();
        await endpoint(asAlice, 'questions', [
            { ...answer('Pozdní odpověď 1.', true, true, 'cloud'), gate: late.promise },
            answer('Odpověď na novější dotaz.', true, true, 'cloud'),
            { ...answer('Pozdní odpověď 2.', true, true, 'cloud'), gate: later.promise },
        ]);
        const arrived: string[] = [];
        asAlice.on('response', (response) => { if (response.url().endsWith('/questions')) arrived.push(response.url()); });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);

        await ask(asAlice, 'Zrušená otázka');
        await asAlice.locator('#document-assistant-cancel').click();
        await ask(asAlice, 'Novější otázka');
        await expect(exchanges(asAlice)).toHaveCount(1);
        late.open();
        await expect.poll(() => arrived.length, 'the late answer reached the page').toBe(2);
        await asAlice.waitForTimeout(300);
        await expect(exchanges(asAlice)).toHaveCount(1);
        await expect(exchanges(asAlice).nth(0).locator('.ai-question')).toHaveText('Novější otázka');

        await ask(asAlice, 'Otázka před novým rozhovorem');
        await expect(asAlice.locator('#document-assistant-working')).toBeVisible();
        await asAlice.locator('#document-assistant-new').click();
        later.open();
        await expect.poll(() => arrived.length).toBe(3);
        await asAlice.waitForTimeout(300);
        await expect(exchanges(asAlice)).toHaveCount(0);
        await expect(asAlice.locator('#document-assistant-working')).toBeHidden();
        await expect(asAlice.locator('#document-assistant-error')).toBeHidden();
    });

    test('DAS-08 anglicky: texty panelu, tlačítka, stavů odpovědi, zdroje zpracování a 429', async ({ asAlice }) => {
        await asAlice.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        await stub(asAlice, { assistant: { summary: true, questions: true, reason: 'no_text' }, summary: null });
        await endpoint(asAlice, 'questions', [
            answer('', false, false, 'cloud'),
            answer('Three months.', true, true, 'remote', [{ file_id: null, file_name: null, quote: 'Status: Draft' }]),
            answer('Yes.', true, false, 'fake'),
            { status: 429, json: { message: 'Too Many Attempts.' } },
        ]);
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await expect(asAlice.locator('html')).toHaveAttribute('lang', 'en');
        await expect(asAlice.locator('#document-summary-propose')).toHaveText('Summarize with AI');
        await expect(asAlice.locator('#document-summary-reason')).toHaveText('The attachments have no readable text.');
        await expect(asAlice.locator('#document-assistant-title')).toHaveText('Questions about the document');
        await expect(asAlice.locator('#document-assistant-warning')).toHaveText('The AI answer may be wrong. Check it in the document.');
        await expect(asAlice.locator('#document-assistant-privacy')).toHaveText('The text of the document is sent to the AI module set up by the administrator.');
        await expect(asAlice.locator('#document-assistant-data-only')).toHaveText('The AI will see only the document data, not the text of the attachments.');
        await expect(asAlice.locator('label[for="document-assistant-question"]')).toHaveText('Your question');
        await expect(asAlice.locator('#document-assistant-send')).toHaveText('Send');

        await ask(asAlice, 'What is the notice period?');
        await expect(exchanges(asAlice).nth(0).locator('.ai-not-found')).toHaveText('It is not in the part of the document the AI saw.');
        await expect(exchanges(asAlice).nth(0).locator('.ai-leaves')).toHaveText('Processed by a cloud AI provider.');
        await ask(asAlice, 'How long?');
        await expect(exchanges(asAlice).nth(1).locator('.ai-citation')).toHaveText('Document data: Status: Draft');
        await expect(exchanges(asAlice).nth(1).locator('.ai-leaves')).toHaveText('Processed by a server outside your network.');
        await ask(asAlice, 'Signed?');
        await expect(exchanges(asAlice).nth(2).locator('[data-note="no-citation"]')).toHaveText('The AI did not cite a place in the document that could be checked.');
        await expect(exchanges(asAlice).nth(2).locator('[data-note="partial"]')).toHaveText('The AI saw only part of the document.');
        await expect(exchanges(asAlice).nth(2).locator('.ai-leaves')).toHaveText('Processed by the test provider.');
        await expect(asAlice.locator('#document-assistant-new')).toHaveText('New conversation');
        await ask(asAlice, 'Again?');
        await expect(asAlice.locator('#document-assistant-error')).toHaveText('Too many AI requests per minute. Try again in a moment.');
    });

    test('DAS-09 vzhled: panel a návrh bez vodorovného posuvu při 1280, 1024 a 375 px', async ({ asAlice }) => {
        await stub(asAlice, { summary: 'Smlouva o dodávce granulí pro služební psy na rok 2026 s výpovědní lhůtou tři měsíce.' });
        const pending = gate();
        const quote = 'Výpovědní lhůta je tři měsíce a začíná prvním dnem měsíce následujícího po doručení výpovědi druhé smluvní straně. '.repeat(3).trim();
        await endpoint(asAlice, 'questions', [
            answer('Výpovědní lhůta je tři měsíce a začíná prvním dnem měsíce následujícího po doručení výpovědi.', true, true, 'cloud', [{ file_id: pngId, file_name: 'sample.png', quote }, { file_id: pdfId, file_name: 'sample.pdf', quote: 'Smlouva o dodávce' }, { file_id: null, file_name: null, quote: 'Oddělení: Finance' }]),
            answer('', false, false, 'local'),
            answer('Pokuta za prodlení je 0,05 % denně.', true, false, 'remote'),
            { ...answer('Pozdě.', true, true, 'cloud'), gate: pending.promise },
        ]);
        await endpoint(asAlice, 'summary-proposal', [{ json: { data: { summary: 'Smlouva o pravidelné dodávce granulí pro služební psy na rok 2026; výpovědní lhůta tři měsíce, pokuta za prodlení 0,05 % denně.', complete: false, leaves: 'cloud' } } }]);
        await asAlice.setViewportSize({ width: 1280, height: 900 });
        await asAlice.goto(`/documents/${documentId}`);
        await settled(asAlice);
        await asAlice.locator('#document-summary-propose').click();
        await expect(asAlice.locator('#document-summary-proposal')).toBeVisible();
        await ask(asAlice, 'Jaká je výpovědní lhůta a od kdy běží?');
        await expect(exchanges(asAlice)).toHaveCount(1);
        await ask(asAlice, 'Kdo smlouvu podepsal za dodavatele?');
        await expect(exchanges(asAlice)).toHaveCount(2);
        await ask(asAlice, 'Jaká je pokuta za prodlení?');
        await expect(exchanges(asAlice)).toHaveCount(3);
        await ask(asAlice, 'Je smlouva na dobu určitou?');
        await expect(asAlice.locator('#document-assistant-working')).toBeVisible();

        for (const width of [1280, 1024, 375]) {
            await noHorizontalScroll(asAlice, width);
            if (width === 375) {
                const chip = exchanges(asAlice).nth(0).locator('button.ai-citation').first();
                await expect(chip, 'the whole quote stays in the tooltip').toHaveAttribute('title', `sample.png: ${quote}`);
                const text = await chip.locator('span').evaluate((element) => {
                    const style = getComputedStyle(element);
                    const line = parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4;
                    return { lines: element.getBoundingClientRect().height / line, cut: element.scrollHeight > element.clientHeight + 1 };
                });
                expect(text.cut, 'the long quote would need more than 4 lines at 375 px').toBe(true);
                expect(text.lines, 'the quote is clamped to 4 lines').toBeLessThanOrEqual(4.05);
            }
            if (SHOTS !== '') {
                fs.mkdirSync(SHOTS, { recursive: true });
                await asAlice.locator('#document-summary').screenshot({ path: path.join(SHOTS, `summary-${width}.png`) });
                await asAlice.locator('#document-assistant').screenshot({ path: path.join(SHOTS, `questions-${width}.png`) });
            }
        }
        if (SHOTS !== '') {
            await asAlice.setViewportSize({ width: 1280, height: 900 });
            for (const theme of ['light', 'dark']) {
                await asAlice.evaluate((name) => { document.documentElement.dataset.theme = name; }, theme);
                await asAlice.locator('#document-summary').screenshot({ path: path.join(SHOTS, `summary-1280-${theme}.png`) });
                await asAlice.locator('#document-assistant').screenshot({ path: path.join(SHOTS, `questions-1280-${theme}.png`) });
            }
        }
        await asAlice.locator('#document-assistant-cancel').click();
        pending.open();
    });
});
