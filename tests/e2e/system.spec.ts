import { test, expect } from './support/fixtures';
import type { Page } from '@playwright/test';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';

test.describe('Stav systému', () => {
    test('SYS-01 správce vidí verzi, tep, kontroly a počty; běžný uživatel položku nevidí a stránka je mu odepřena', async ({ asAdmin, asAlice }) => {
        await asAdmin.goto('/dashboard');
        await asAdmin.locator('nav.sidebar').getByRole('link', { name: 'Stav systému' }).click();
        await expect(asAdmin).toHaveURL(/\/system$/);
        await expect(asAdmin.getByRole('heading', { name: 'Stav systému' })).toBeVisible();
        await expect(asAdmin.locator('#system-version')).not.toBeEmpty();
        await expect(asAdmin.locator('[data-heartbeat="scheduler"]')).toBeVisible();
        await expect(asAdmin.locator('#system-checks tr[data-check="db_connection"] .badge')).toHaveText('v pořádku');
        await expect(asAdmin.locator('#system-checks tr[data-check="db_fulltext_fresh"] .badge')).toHaveText('v pořádku');
        await expect(asAdmin.locator('#system-checks tr[data-check="db_fulltext_fresh"]')).toContainText(/Fulltextový index najde zkoušené záznamy \(zkoušeno \d+\)\./);
        await expect(asAdmin.locator('#system-counts [data-count="documents"] dd')).toHaveText(/^\d+$/);
        await asAdmin.screenshot({ path: 'storage/e2e/results/system-page.png', fullPage: true });

        await asAlice.goto('/dashboard');
        await expect(asAlice.locator('nav.sidebar').getByRole('link', { name: 'Stav systému' })).toHaveCount(0);
        expect((await asAlice.goto('/system'))?.status()).toBe(403);
    });
});

// Sekce Fronty a varování „Fronta příloh stojí“ (milník 28, část C). E2E běží se spojením fronty sync, ve frontách
// tedy nic nečeká: počty, čas posledního začátku i varování jsou v SYS-02 a SYS-03 podvržené přes page.route;
// SYS-04 čte skutečné API.

type Check = { area: string; key: string; status: 'ok' | 'warning' | 'error'; message: string; advice: string | null };
type Queues = {
    default: { waiting: number; running: number; oldest_wait_seconds: number | null };
    extraction: { waiting: number; running: number; oldest_wait_seconds: number | null; last_started_at: string | null };
};

function snapshot(queues: Queues, checks: Check[]): Record<string, unknown> {
    const beat = { status: 'ok', at: new Date().toISOString(), age_seconds: 5 };
    return {
        version: '0.28.0', checks, heartbeat: { scheduler: beat, queue: beat }, queues,
        counts: { documents: 1, files: 1, queued_jobs: 18, failed_jobs: 0, inbox_new: 0, active_modules: 0 },
        last_inbox_scan: null, last_module_scan: null, modules: [], failed_jobs: [],
    };
}

/** Serves the status of the system from state.current; every load reads it again. */
async function fakeStatus(page: Page, state: { current: Record<string, unknown> }): Promise<void> {
    await page.route('**/api/admin/system-status', (route) => route.fulfill({ json: { data: state.current } }));
}

/** The time of day as the page shows the start of the last attachment job today, in the language of the page. */
async function timeOfDay(page: Page, iso: string): Promise<string> {
    return page.evaluate((value) => new Date(value).toLocaleTimeString(document.documentElement.lang, { hour: '2-digit', minute: '2-digit' }), iso);
}

test.describe('Stav systému — fronty (milník 28)', () => {
    test('SYS-02 fronty po jedné, nejdéle čekající a poslední začátek; varování „Fronta příloh stojí“ je jen varování s radou', async ({ asAdmin }) => {
        const startedAt = new Date().toISOString();
        const running: Queues = { default: { waiting: 3, running: 1, oldest_wait_seconds: 75 }, extraction: { waiting: 12, running: 2, oldest_wait_seconds: 1530, last_started_at: startedAt } };
        const fine: Check = { area: 'runtime', key: 'queue_extraction', status: 'ok', message: 'Fronta příloh se zpracovává, nebo je prázdná.', advice: null };
        const state = { current: snapshot(running, [fine]) };
        await fakeStatus(asAdmin, state);
        await asAdmin.goto('/system');

        const queues = asAdmin.locator('#system-queues');
        await expect(asAdmin.getByRole('heading', { name: 'Fronty', exact: true })).toBeVisible();
        await expect(queues.locator('[data-queue="default"] dt')).toHaveText('Lehké úlohy');
        await expect(queues.locator('[data-queue="default"] dd')).toHaveText('čeká 3, zpracovává se 1');
        await expect(queues.locator('[data-queue="extraction"] dt')).toHaveText('Přílohy (text, OCR, náhledy)');
        await expect(queues.locator('[data-queue="extraction"] dd > span')).toHaveText(`čeká 12, zpracovává se 2, nejdéle čeká 25 min, poslední začala ${await timeOfDay(asAdmin, startedAt)}`);
        await expect(asAdmin.locator('#system-queues-stuck')).toBeHidden();
        await expect(asAdmin.locator('#system-checks tr[data-check="queue_extraction"] .badge')).toHaveText('v pořádku');
        await expect(asAdmin.locator('#system-counts [data-count="queued_jobs"] dd'), 'the count of all jobs stays').toHaveText('18');

        const stuck: Check = {
            area: 'runtime', key: 'queue_extraction', status: 'warning',
            message: 'Fronta příloh stojí: 12 úloh čeká déle než 10 minut a žádná nezačala.',
            advice: 'Běží worker pro přílohy? Vestavěné služby: po aktualizaci na 0.28 restartujte dohled (contexico:services). systemd nebo supervisor: přidejte workery pro přílohy podle příručky (Aktualizace na 0.28).',
        };
        state.current = snapshot({ default: { waiting: 0, running: 0, oldest_wait_seconds: null }, extraction: { waiting: 12, running: 0, oldest_wait_seconds: 1530, last_started_at: null } }, [stuck]);
        await asAdmin.locator('#system-refresh').click();
        await expect(queues.locator('[data-queue="default"] dd')).toHaveText('čeká 0, zpracovává se 0');
        await expect(queues.locator('[data-queue="extraction"] dd > span')).toHaveText('čeká 12, zpracovává se 0, nejdéle čeká 25 min, zatím žádná nezačala');
        await expect(asAdmin.locator('#system-queues-stuck')).toHaveText(`${stuck.message} ${stuck.advice}`);
        await expect(asAdmin.locator('#system-checks tr[data-check="queue_extraction"] .badge'), 'a warning, never an error').toHaveText('varování');
        await expect(asAdmin.locator('#system-checks tr[data-check="queue_extraction"]')).toContainText(stuck.advice ?? '');

        const lastWeek = new Date(Date.now() - 7 * 24 * 3600 * 1000).toISOString();
        state.current = snapshot({ default: { waiting: 0, running: 0, oldest_wait_seconds: null }, extraction: { waiting: 1, running: 0, oldest_wait_seconds: 59, last_started_at: lastWeek } }, [fine]);
        await asAdmin.locator('#system-refresh').click();
        const longAgo = await asAdmin.evaluate((value) => new Date(value).toLocaleString(document.documentElement.lang), lastWeek);
        await expect(queues.locator('[data-queue="extraction"] dd > span'), 'a start on another day shows its date too').toHaveText(`čeká 1, zpracovává se 0, nejdéle čeká 0 min, poslední začala ${longAgo}`);
        await expect(asAdmin.locator('#system-queues-stuck')).toBeHidden();
    });

    test('SYS-03 anglicky: fronty, nejdéle čekající, poslední začátek a varování', async ({ asAdmin }) => {
        await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        const startedAt = new Date().toISOString();
        const stuck: Check = { area: 'runtime', key: 'queue_extraction', status: 'warning', message: 'The attachment queue is stuck: 4 jobs have been waiting for more than 10 minutes and none has started.', advice: 'Is a worker for attachments running?' };
        const state = { current: snapshot({ default: { waiting: 2, running: 1, oldest_wait_seconds: 10 }, extraction: { waiting: 4, running: 0, oldest_wait_seconds: 3600, last_started_at: startedAt } }, [stuck]) };
        await fakeStatus(asAdmin, state);
        await asAdmin.goto('/system');

        const queues = asAdmin.locator('#system-queues');
        await expect(asAdmin.getByRole('heading', { name: 'Queues', exact: true })).toBeVisible();
        await expect(queues.locator('[data-queue="default"] dt')).toHaveText('Light jobs');
        await expect(queues.locator('[data-queue="default"] dd')).toHaveText('waiting 2, in progress 1');
        await expect(queues.locator('[data-queue="extraction"] dt')).toHaveText('Attachments (text, OCR, thumbnails)');
        await expect(queues.locator('[data-queue="extraction"] dd > span')).toHaveText(`waiting 4, in progress 0, oldest waiting 60 min, last started ${await timeOfDay(asAdmin, startedAt)}`);
        await expect(asAdmin.locator('#system-queues-stuck')).toHaveText(`${stuck.message} ${stuck.advice}`);
        await expect(asAdmin.locator('#system-checks tr[data-check="queue_extraction"] .badge')).toHaveText('warning');

        state.current = snapshot({ default: { waiting: 0, running: 0, oldest_wait_seconds: null }, extraction: { waiting: 0, running: 0, oldest_wait_seconds: null, last_started_at: null } }, []);
        await asAdmin.locator('#system-refresh').click();
        await expect(queues.locator('[data-queue="extraction"] dd > span')).toHaveText('waiting 0, in progress 0, none started yet');
        await expect(asAdmin.locator('#system-queues-stuck')).toBeHidden();
    });

    test('SYS-04 skutečné API: sekce Fronty a kontrola fronty příloh v pořádku', async ({ asAdmin }) => {
        await asAdmin.goto('/system');

        await expect(asAdmin.locator('#system-queues [data-queue="default"] dd')).toHaveText(/^čeká \d+, zpracovává se \d+$/);
        await expect(asAdmin.locator('#system-queues [data-queue="extraction"] dd > span')).toHaveText(/^čeká \d+, zpracovává se \d+(, nejdéle čeká \d+ min)?, (poslední začala .+|zatím žádná nezačala)$/);
        await expect(asAdmin.locator('#system-checks tr[data-check="queue_extraction"] .badge')).toHaveText('v pořádku');
        await expect(asAdmin.locator('#system-queues-stuck')).toBeHidden();
    });
});
