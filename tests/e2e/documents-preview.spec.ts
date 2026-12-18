import { test, expect } from './support/fixtures';
import { confirmDialog, createContract, fixture, uid } from './support/ui';

test.describe('Náhled přílohy v detailu dokladu', () => {
    test('PRV-01 doklad bez příloh ukáže prázdný náhled a bez tlačítka Stáhnout', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Bez příloh'));
        await asAlice.goto(`/documents/${id}`);

        const panel = asAlice.locator('#preview-panel');
        await expect(panel.getByText('Doklad nemá žádné přílohy, není co zobrazit.')).toBeVisible();
        await expect(panel.getByRole('link', { name: 'Stáhnout' })).toBeHidden();
    });

    test('PRV-02 PDF se zobrazí v náhledu a lišta nabízí Stáhnout', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('S PDF'));
        await asAlice.goto(`/documents/${id}`);
        await asAlice.locator('#upload-files').setInputFiles(fixture('sample.pdf'));
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();

        const panel = asAlice.locator('#preview-panel');
        await expect(panel.locator('strong')).toHaveText('sample.pdf');
        await expect(panel.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);
        const [download] = await Promise.all([asAlice.waitForEvent('download', (item) => !item.url().startsWith('blob:')), panel.getByRole('link', { name: 'Stáhnout' }).click()]);
        expect(download.suggestedFilename()).toBe('sample.pdf');
    });

    test('PRV-03 více příloh: přepínání v liště, obrázek se zobrazí, nepodporovaný typ ukáže hlášku', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Víc příloh'));
        await asAlice.goto(`/documents/${id}`);
        await asAlice.locator('#upload-files').setInputFiles([fixture('sample.pdf'), fixture('sample.png'), fixture('sample.docx')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();

        const panel = asAlice.locator('#preview-panel');
        await expect(panel.locator('#preview-file option')).toHaveText(['sample.pdf', 'sample.png', 'sample.docx']);
        await expect(panel.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);

        await panel.locator('#preview-file').selectOption({ label: 'sample.png' });
        await expect(panel.locator('#preview-image')).toBeVisible();
        await expect.poll(() => panel.locator('#preview-image').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
        await expect(panel.locator('#preview-pdf')).toBeHidden();

        await panel.locator('#preview-file').selectOption({ label: 'sample.docx' });
        await expect(panel.getByText('Náhled tohoto typu souboru není k dispozici.')).toBeVisible();
        await expect(panel.locator('#preview-image')).toBeHidden();
        await expect(panel.getByRole('link', { name: 'Stáhnout' })).toBeVisible();
    });

    test('PRV-04 po odebrání zobrazené přílohy se náhled přepne na další', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Odebrání'));
        await asAlice.goto(`/documents/${id}`);
        await asAlice.locator('#upload-files').setInputFiles([fixture('sample.pdf'), fixture('sample.png')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const panel = asAlice.locator('#preview-panel');
        await expect(panel.locator('#preview-pdf')).toHaveAttribute('src', /^blob:/);

        await asAlice.locator('tbody tr').filter({ hasText: 'sample.pdf' }).getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(asAlice);

        await expect(panel.locator('strong')).toHaveText('sample.png');
        await expect(panel.locator('#preview-image')).toBeVisible();
    });

    test('PRV-05 potvrzení odebrání je dialog aplikace s ikonou závažnosti; Esc ho zruší a nic se nestane (M17)', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Potvrzení'));
        await asAlice.goto(`/documents/${id}`);
        await asAlice.locator('#upload-files').setInputFiles([fixture('sample.png')]);
        await asAlice.getByRole('button', { name: 'Nahrát' }).click();
        const files = asAlice.locator('tbody tr').filter({ hasText: 'sample.png' });
        await expect(files).toHaveCount(1);

        await files.getByRole('button', { name: 'Odebrat' }).click();
        const dialog = asAlice.getByRole('dialog', { name: 'Opravdu odebrat přílohu? Soubor zůstane archivován.' });
        await expect(dialog).toBeVisible();
        await expect(dialog).toHaveAttribute('data-severity', 'danger');
        await expect(dialog.locator('.confirm-icon use')).toHaveAttribute('href', /#error$/);
        await expect(asAlice.locator('#confirm-dialog-cancel')).toBeFocused();
        await asAlice.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(files).toHaveCount(1);

        await files.getByRole('button', { name: 'Odebrat' }).click();
        await confirmDialog(asAlice);
        await expect(files).toHaveCount(0);
    });
});
