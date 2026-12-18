import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from './support/fixtures';
import { MODULES_ROOT } from './support/env';

function putManifest(directory: string, manifest: Record<string, unknown>): void {
    fs.mkdirSync(path.join(MODULES_ROOT, directory), { recursive: true });
    fs.writeFileSync(path.join(MODULES_ROOT, directory, 'manifest.json'), JSON.stringify(manifest));
}

test.describe('Administrace modulů', () => {
    test('MOD-01 obnovený seznam ukáže platný modul jako Neaktivní a neplatný se srozumitelným důvodem; aktivace ukáže token jen jednou', async ({ asAdmin }) => {
        test.setTimeout(120_000);
        putManifest('e2e-demo', {
            manifest_version: 1, id: 'e2e-demo', name: 'E2E demo', version: '1.0.0', author: 'E2E', homepage: 'https://example.org/e2e-demo',
            scopes: ['catalog:read', 'documents:read'], events: ['document.created'], webhook_url: 'https://example.org/hook', future_field: true,
        });
        putManifest('e2e-spatny', { manifest_version: 1, id: 'jiny-nazev', name: 'Špatný', version: '1.0.0', author: 'E2E' });

        await asAdmin.goto('/modules');
        await expect(asAdmin.getByRole('heading', { name: 'Moduly' })).toBeVisible();
        await asAdmin.locator('#modules-refresh').click();
        await expect(asAdmin.locator('#modules-message')).toHaveText('Seznam modulů je obnovený.', { timeout: 60_000 });

        const demo = asAdmin.locator('tr[data-module="e2e-demo"]');
        const invalid = asAdmin.locator('tr[data-module="e2e-spatny"]');
        await expect(demo.locator('[data-module-status]')).toHaveText('Neaktivní');
        await expect(invalid.locator('[data-module-status]')).toHaveText('Neplatný');

        await invalid.getByRole('button', { name: 'Detail' }).click();
        await expect(asAdmin.locator('#module-reason')).toHaveText('id se neshoduje s názvem adresáře.');

        await demo.getByRole('button', { name: 'Detail' }).click();
        await expect(asAdmin.locator('#module-detail [data-warning]')).toHaveText('Neznámé pole „future_field“ se ignoruje.');
        await expect(asAdmin.locator('#module-detail a[rel="noopener noreferrer"]')).toHaveAttribute('href', 'https://example.org/e2e-demo');

        await demo.getByRole('button', { name: 'Aktivovat' }).click();
        const dialog = asAdmin.locator('#module-activate-dialog');
        await expect(dialog.locator('[data-scope="documents:read"] .badge')).toHaveText('vysoké riziko');
        await expect(dialog.locator('[data-scope="catalog:read"] .badge')).toHaveText('nízké riziko');
        await expect(dialog.locator('[data-event="document.created"]')).toBeVisible();
        await expect(asAdmin.locator('#module-activate-submit')).toBeDisabled();
        await asAdmin.locator('#module-activate-confirm').check();
        await asAdmin.locator('#module-activate-submit').click();

        await expect(asAdmin.locator('#module-token')).toHaveText(/^ctx_/);
        await expect(asAdmin.locator('#module-webhook-secret')).toHaveText(/^whsec_/);
        await expect(demo.locator('[data-module-status]')).toHaveText('Aktivní');

        await asAdmin.reload();
        await expect(asAdmin.locator('tr[data-module="e2e-demo"] [data-module-status]')).toHaveText('Aktivní');
        await expect(asAdmin.locator('#module-token')).toBeHidden();
        expect(await asAdmin.content()).not.toContain('whsec_');

        await asAdmin.locator('tr[data-module="e2e-demo"]').getByRole('button', { name: 'Log doručení' }).click();
        await expect(asAdmin.locator('#module-deliveries')).toContainText('Zatím žádná doručení.');
        await asAdmin.screenshot({ path: 'storage/e2e/results/modules-page.png', fullPage: true });
    });
});
