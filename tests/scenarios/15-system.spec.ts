import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { PEOPLE, ROOT, confirmDialog, ensureUsers, login, pageAs, uid } from './support';

// Milník 10 (SC-83 až SC-85). Stav systému je jen ke čtení; SC-84 zopakuje jen svou vlastní neúspěšnou úlohu.

function tinker(code: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute', code], { cwd: ROOT, stdio: 'pipe' }).toString().trim();
}

test.describe.serial('Stav systému a soukromí', () => {
    let admin: Page;
    let baseURL: string;

    test.beforeAll(async ({ browser }, info) => {
        baseURL = String(info.project.use.baseURL);
        admin = await (await browser.newContext({ baseURL, viewport: { width: 1280, height: 800 }, locale: 'cs-CZ' })).newPage();
        await login(admin);
    });

    test('SC-83 správce vidí verzi, kontroly, tep fronty a plánovače a počty; běžný uživatel stránku nemá', async ({ browser }) => {
        test.setTimeout(240_000);
        await admin.locator('nav.sidebar').getByRole('link', { name: 'Stav systému' }).click();
        await expect(admin).toHaveURL(/\/system$/);
        await expect(admin.locator('#system-version')).toHaveText(/^\d+\.\d+\.\d+$/);
        await expect(admin.locator('#system-checks tr[data-check="db_connection"]')).toHaveAttribute('data-check-status', 'ok');
        await expect(admin.locator('#system-checks tr[data-check="db_fulltext"]')).toHaveAttribute('data-check-status', 'ok');
        await expect(admin.locator('#system-checks tr[data-check="db_fulltext_fresh"]')).toHaveAttribute('data-check-status', 'ok');
        await expect(admin.locator('#system-checks tr[data-check="tool_languages"]')).toHaveAttribute('data-check-status', 'ok');
        await expect(admin.locator('#system-counts [data-count="documents"] dd')).toHaveText(/^\d+$/);

        // composer dev runs the scheduler (heartbeat every minute) and the queue
        await expect.poll(async () => {
            await admin.reload();
            await admin.locator('#system-version').waitFor();
            return admin.locator('[data-heartbeat] .badge').allTextContents();
        }, { timeout: 150_000, intervals: [10_000] }).toEqual(['v pořádku', 'v pořádku']);

        ensureUsers([PEOPLE.author]);
        const author = await pageAs(browser, baseURL, PEOPLE.author);
        await expect(author.locator('nav.sidebar').getByRole('link', { name: 'Stav systému' })).toHaveCount(0);
        expect((await author.goto('/system'))?.status()).toBe(403);
        await author.context().close();
    });

    test('SC-84 selhaná úloha je vidět s krátkým kódem bez textu výjimky; zopakování ji zařadí a zapíše audit', async () => {
        const marker = uid('sc84').replace(/\W+/g, '');
        const others = Number(tinker('echo DB::table("failed_jobs")->count();'));
        test.skip(others > 0, 'The dev instance has failed jobs of its own; retrying would touch them.');

        const uuid = tinker(`$id = Queue::connection("database")->pushOn("${marker}", new App\\Jobs\\RecordQueueHeartbeat); $job = DB::table("jobs")->where("id", $id)->first(); $uuid = json_decode($job->payload, true)["uuid"]; DB::table("failed_jobs")->insert(["uuid" => $uuid, "connection" => "database", "queue" => "default", "payload" => $job->payload, "exception" => "RuntimeException: Simulated failure ${marker} in /srv/scenario/secret/Worker.php:12\\nStack trace:\\n#0 /var/www/vendor/x.php", "failed_at" => now()]); DB::table("jobs")->where("id", $id)->delete(); echo $uuid;`);
        expect(uuid).toMatch(/^[0-9a-f-]{36}$/);

        await admin.goto('/system');
        const row = admin.locator('#system-failed tr[data-failed-job]').first();
        await expect(row).toContainText('RecordQueueHeartbeat');
        await expect(row.locator('code')).toHaveText('RuntimeException');
        const page = await admin.content();
        expect(page).not.toContain('/srv/scenario');
        expect(page).not.toContain(marker);

        await admin.locator('#system-retry').click();
        await confirmDialog(admin);
        await expect(admin.locator('#system-message')).toHaveText('Znovu zařazeno úloh: 1.');
        await expect(admin.locator('#system-failed-none')).toBeVisible();
        expect(tinker(`echo DB::table("failed_jobs")->where("uuid", "${uuid}")->count();`)).toBe('0');

        await admin.goto('/audit');
        await admin.locator('#audit-event').fill('system.');
        await admin.locator('#audit-filters').getByRole('button', { name: 'Filtrovat' }).click();
        await expect(admin.getByText('opětovné zařazení 1 neúspěšných úloh fronty').first()).toBeVisible();
    });

    test('SC-85 rozhraní nenačítá nic z cizích adres', async () => {
        test.setTimeout(240_000);
        const outside: string[] = [];
        admin.on('request', (request) => {
            const url = request.url();
            if (!url.startsWith(baseURL) && !url.startsWith('blob:') && !url.startsWith('data:')) outside.push(url);
        });

        for (const uri of ['/dashboard', '/documents', '/documents?q=smlouva', '/search?q=smlouva', '/approvals', '/inbox', '/inbox/import', '/document-types',
            '/departments', '/classification-rules', '/audit', '/users', '/modules', '/system', '/settings']) {
            await admin.goto(uri);
            await expect(admin.locator('nav.sidebar')).toBeVisible();
            await admin.waitForLoadState('networkidle');
        }

        expect(outside).toEqual([]);
    });
});
