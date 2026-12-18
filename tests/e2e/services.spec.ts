import { test, expect } from './support/fixtures';
import type { Locator, Page } from '@playwright/test';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';

// Nastavení → Služby při startu, řádek Fronta úloh (milník 28, část A): volba souběžně zpracovávaných příloh, stav
// workerů, připomenutí pro systemd a supervisor a upozornění na starý dohled. Stav dohledu čte server ze souborů
// stroje (živý dohled dev), proto jsou přehledy služeb v SVC-01 až SVC-03 podvržené přes page.route; SVC-04 uloží
// volbu skutečným API a vrátí Automaticky.

type Extraction = { setting: 'auto' | number; automatic: number; automatic_source: 'supervisor' | 'estimate'; effective: number; max: number; running: number; stopping: number; error: string | null };
type Service = { key: string; name: string | null; enabled: boolean; available: boolean; running: boolean; managed: boolean; restarts: number; error: string | null; extraction?: Extraction };
type Overview = { supervisor: { running: boolean; heartbeat_at: string | null; poll_seconds: number; generation: number; outdated: boolean }; services: Service[]; problems: string[] };

function overview(change: { supervisor?: Partial<Overview['supervisor']>; queue?: Partial<Service>; extraction?: Partial<Extraction> } = {}): Overview {
    return {
        supervisor: { running: true, heartbeat_at: new Date().toISOString(), poll_seconds: 0, generation: 2, outdated: false, ...change.supervisor },
        services: [
            {
                key: 'queue', name: null, enabled: true, available: true, running: true, managed: true, restarts: 0, error: null, ...change.queue,
                extraction: { setting: 'auto', automatic: 2, automatic_source: 'supervisor', effective: 2, max: 4, running: 2, stopping: 0, error: null, ...change.extraction },
            },
            { key: 'scheduler', name: null, enabled: true, available: true, running: true, managed: true, restarts: 0, error: null },
            { key: 'web', name: null, enabled: false, available: true, running: false, managed: false, restarts: 0, error: null },
        ],
        problems: [],
    };
}

type FakeState = {
    current: Overview;
    saved: unknown[];
    answers: Array<Overview | { status: number; json: unknown }>;
    gets?: number;
    failGets?: number;
    hold?: { arrived: () => void; release: Promise<void> };
};

/**
 * Serves the overview of services from `state.current`; a PUT is noted in `state.saved` and answered with the next of
 * `state.answers` (an overview, or a status with a body for a refused value). A GET is counted in `state.gets`; the
 * next `state.failGets` GETs fail as a network error, and with `state.hold` the next GET waits for its release and
 * then answers the overview of the moment it was asked.
 */
async function fakeServices(page: Page, state: FakeState): Promise<void> {
    await page.route('**/api/admin/services**', async (route) => {
        if (route.request().method() === 'PUT') {
            state.saved.push(route.request().postDataJSON());
            const answer = state.answers.shift() ?? state.current;
            if ('status' in answer) {
                return route.fulfill(answer);
            }
            state.current = answer;
            return route.fulfill({ json: { data: state.current } });
        }
        state.gets = (state.gets ?? 0) + 1;
        if ((state.failGets ?? 0) > 0) {
            state.failGets = (state.failGets ?? 0) - 1;
            return route.abort('failed');
        }
        const hold = state.hold;
        if (hold) {
            state.hold = undefined;
            const asked = state.current;
            hold.arrived();
            await hold.release;
            return route.fulfill({ json: { data: asked } });
        }
        return route.fulfill({ json: { data: state.current } });
    });
}

function queueRow(page: Page): { row: Locator; state: Locator; select: Locator } {
    const row = page.locator('#setting-services .service-row[data-service="queue"]');
    return { row, state: row.locator(':scope > span.hint'), select: row.locator('#service-queue-workers') };
}

test.describe('Nastavení — souběžně zpracovávané přílohy (milník 28)', () => {
    test('SVC-01 volba Automaticky a 1–4 se uloží hned, stav ukáže lehké úlohy a přílohy a stránka sleduje, až končící worker doběhne', async ({ asAdmin }) => {
        const state: FakeState = { current: overview(), saved: [], answers: [] };
        await fakeServices(asAdmin, state);
        await asAdmin.goto('/settings');
        const { row, state: text, select } = queueRow(asAdmin);

        await expect(row).toContainText('Fronta úloh');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 2');
        await expect(row.getByLabel('Souběžně zpracovávané přílohy')).toHaveValue('auto');
        await expect(select.locator('option')).toHaveText(['Automaticky (podle serveru: 2)', '1', '2', '3', '4']);
        await expect(row.locator('#service-queue-workers-help')).toHaveText('Kolik příloh se najednou čte a rozpoznává (text, OCR, náhledy). Víc znamená rychlejší velké dávky a větší zátěž serveru. Lehké úlohy (návrhy, Propojení, sken, webhooky) mají vlastní worker a na přílohy nečekají.');
        await expect(row.locator('#service-queue-workers-reminder')).toBeHidden();
        await expect(row.locator('#service-queue-workers-error')).toBeHidden();
        await expect(asAdmin.locator('#services-outdated')).toBeHidden();
        await expect(asAdmin.locator('#setting-services select')).toHaveCount(1);

        state.answers.push(overview({ extraction: { setting: 1, effective: 1, running: 1, stopping: 1 } }));
        await select.selectOption('1');
        await expect(asAdmin.locator('.success')).toHaveText('Nastavení bylo uloženo.');
        expect(state.saved).toEqual([{ extraction_workers: 1 }]);
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 1, 1 končí po dokončení přílohy');
        await expect(select).toHaveValue('1');

        state.current = overview({ extraction: { setting: 1, effective: 1, running: 1, stopping: 0 } });
        await expect(text, 'the page reloads the overview after poll_seconds + 1 s until the worker ended').toHaveText('běží: lehké úlohy 1, přílohy 1');

        state.answers.push({ status: 422, json: { message: 'The given data was invalid.', errors: { extraction_workers: ['Zvolte Automaticky nebo celé číslo od 1 do 4.'] } } });
        await select.selectOption('3');
        await expect(asAdmin.locator('div.error[x-text="error"]')).toHaveText('Zvolte Automaticky nebo celé číslo od 1 do 4.');
        await expect(select, 'a refused value shows the stored choice again').toHaveValue('1');

        state.answers.push(overview());
        await select.selectOption('auto');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 2');
        expect(state.saved).toEqual([{ extraction_workers: 1 }, { extraction_workers: 3 }, { extraction_workers: 'auto' }]);
    });

    test('SVC-02 bez dohledu odhad a připomenutí pro systemd, chyba workeru a upozornění na starý dohled', async ({ asAdmin }) => {
        const state = {
            current: overview({ supervisor: { running: false, heartbeat_at: null, generation: 1 }, queue: { managed: false }, extraction: { automatic: 1, automatic_source: 'estimate', effective: 1, running: 0, error: 'exited_1' } }),
            saved: [] as unknown[], answers: [],
        };
        await fakeServices(asAdmin, state);
        await asAdmin.goto('/settings');
        const { row, state: text, select } = queueRow(asAdmin);

        await expect(asAdmin.locator('#services-supervisor')).toContainText('Dohled neběží');
        await expect(select.locator('option').first()).toHaveText('Automaticky (odhad podle webového serveru: 1)');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 0');
        await expect(row.locator('#service-queue-workers-reminder')).toHaveText('Frontu spouští systemd nebo supervisor. Počet workerů pro přílohy nastavte tam podle příručky (Fronta a plánovač). Tady zvolte stejné číslo, aby Nastavení a Stav systému ukazovaly skutečný stav.');
        await expect(row.locator('#service-queue-workers-error')).toHaveText('Worker pro přílohy skončil s kódem 1; dohled ho spustí znovu.');
        await expect(asAdmin.locator('#services-outdated')).toBeHidden();

        state.current = overview({ supervisor: { generation: 1, outdated: true }, queue: { managed: false }, extraction: { running: 1, error: 'running_outside' } });
        await asAdmin.reload();
        await expect(asAdmin.locator('#services-outdated')).toHaveText('Dohled služeb běží se starší verzí, která nezná nové volby fronty. Restartujte ho (příručka, Aktualizace na 0.28).');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 1 (lehké úlohy spuštěné ručně, dohled je nechává být)');
        await expect(row.locator('#service-queue-workers-reminder'), 'the queue runs outside the supervisor').toBeVisible();
        await expect(row.locator('#service-queue-workers-error')).toHaveText('Worker pro přílohy se stejným číslem běží mimo dohled; dohled ho podruhé nespouští.');

        state.current = overview({ queue: { running: false, managed: false }, extraction: { running: 0 } });
        await asAdmin.reload();
        await expect(text).toHaveText('neběží');
        await expect(row.locator('#service-queue-workers-reminder')).toBeHidden();
    });

    test('SVC-03 anglicky: volba, stav, připomenutí i upozornění', async ({ asAdmin }) => {
        await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        const state = { current: overview({ supervisor: { outdated: true, generation: 1 }, queue: { managed: false }, extraction: { setting: 2, effective: 2, running: 1, stopping: 1 } }), saved: [] as unknown[], answers: [] };
        await fakeServices(asAdmin, state);
        await asAdmin.goto('/settings');
        const { row, state: text, select } = queueRow(asAdmin);

        await expect(row.getByLabel('Attachments processed at the same time')).toHaveValue('2');
        await expect(select.locator('option')).toHaveText(['Automatic (for this server: 2)', '1', '2', '3', '4']);
        await expect(text).toHaveText('running: light jobs 1, attachments 1, 1 stops after finishing its attachment (light jobs started by hand, the supervisor leaves them alone)');
        await expect(row.locator('#service-queue-workers-help')).toContainText('Light jobs (suggestions, links, scan, webhooks) have their own worker and do not wait for attachments.');
        await expect(row.locator('#service-queue-workers-reminder')).toContainText('Choose the same number here so that Settings and System status show the real state.');
        await expect(asAdmin.locator('#services-outdated')).toContainText('The services supervisor runs an older version that does not know the new queue options.');
    });

    test('SVC-04 skutečné API: zvolené číslo platí i po načtení stránky, Automaticky řádek smaže', async ({ asAdmin }) => {
        await asAdmin.goto('/settings');
        const { select } = queueRow(asAdmin);
        await expect(select).toHaveValue('auto');

        const saved = asAdmin.waitForResponse((response) => response.url().endsWith('/api/admin/services/queue') && response.request().method() === 'PUT');
        await select.selectOption('3');
        expect((await saved).status()).toBe(200);
        await asAdmin.reload();
        await expect(select).toHaveValue('3');

        const back = asAdmin.waitForResponse((response) => response.url().endsWith('/api/admin/services/queue') && response.request().method() === 'PUT');
        await select.selectOption('auto');
        expect((await back).status()).toBe(200);
        await asAdmin.reload();
        await expect(select).toHaveValue('auto');
    });

    test('SVC-05 sledování po uložení: výpadek sítě zmizí s dalším úspěšným načtením a starší odpověď nepřepíše novou volbu ani nesleduje dál', async ({ asAdmin }) => {
        const state: FakeState = { current: overview(), saved: [], answers: [] };
        await fakeServices(asAdmin, state);
        await asAdmin.goto('/settings');
        const { state: text, select } = queueRow(asAdmin);
        const banner = asAdmin.locator('div.error[x-text="error"]');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 2');

        state.failGets = 1;
        state.answers.push(overview({ extraction: { setting: 1, effective: 1, running: 1, stopping: 1 } }));
        await select.selectOption('1');
        await expect(banner, 'one reload of the overview failed').toHaveText('Server není dostupný.');
        await expect(banner, 'the next reload succeeded, the network is back').toBeHidden();
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 1, 1 končí po dokončení přílohy');

        let arrived = (): void => {};
        const asked = new Promise<void>((resolve) => { arrived = resolve; });
        let release = (): void => {};
        state.hold = { arrived: () => arrived(), release: new Promise<void>((resolve) => { release = resolve; }) };
        await asked;
        state.answers.push(overview({ extraction: { setting: 3, effective: 3, running: 3, stopping: 0 } }));
        await select.selectOption('3');
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 3');

        await text.evaluate((element) => {
            const seen: string[] = [];
            (window as unknown as { seenStates: string[] }).seenStates = seen;
            new MutationObserver(() => seen.push(element.textContent ?? '')).observe(element, { childList: true, characterData: true, subtree: true });
        });
        const gets = state.gets;
        release();
        await asAdmin.waitForTimeout(2500);
        const seen = await asAdmin.evaluate(() => (window as unknown as { seenStates: string[] }).seenStates);
        expect(seen, 'the reload asked before the save does not show the previous choice').not.toContain('běží: lehké úlohy 1, přílohy 1, 1 končí po dokončení přílohy');
        expect(state.gets, 'the following of the previous save ended, no second reloading runs').toBe(gets);
        await expect(text).toHaveText('běží: lehké úlohy 1, přílohy 3');
        await expect(select).toHaveValue('3');
        expect(state.saved).toEqual([{ extraction_workers: 1 }, { extraction_workers: 3 }]);
    });
});
