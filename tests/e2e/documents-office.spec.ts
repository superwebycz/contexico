import type { Page } from '@playwright/test';
import fs from 'node:fs';
import { test, expect } from './support/fixtures';
import { BASE_URL } from './support/env';
import { LOCALE_COOKIE } from './support/language';
import { createContract, fixture, uid } from './support/ui';

// Attachments from Word, Excel, PowerPoint and LibreOffice (milestone 27, part B): the icon follows the type the server
// recognised (also for packages finfo does not recognise), the states of the text read as for PDF, and a
// password-protected or old Office file gets its own message at upload.
const OFFICE: Array<[string, string]> = [
    ['package-text.docx', 'description'],
    ['package-sheet.xlsx', 'grid_on'],
    ['package-slides.pptx', 'slideshow'],
    ['package-text.odt', 'description'],
    ['package-sheet.ods', 'grid_on'],
    ['package-slides.odp', 'slideshow'],
    ['package-mac-layout.docx', 'description'],
    ['package-mimetype-late.ods', 'grid_on'],
];

type FileState = { text_status: string; error_code: string | null; has_text: boolean; content_truncated: boolean };

const STATES: Record<string, FileState & { cs: string; en: string; icon: string }> = {
    'package-text.docx': { text_status: 'done', error_code: null, has_text: true, content_truncated: false, cs: 'Zpracováno', en: 'Processed', icon: 'check_circle' },
    'package-sheet.xlsx': { text_status: 'failed', error_code: 'too_large', has_text: false, content_truncated: false, cs: 'Chyba: soubor je příliš velký nebo složitý na přečtení', en: 'Error: the file is too large or complex to read', icon: 'error' },
    'package-slides.pptx': { text_status: 'done', error_code: null, has_text: false, content_truncated: false, cs: 'Bez rozpoznatelného textu', en: 'No recognizable text', icon: 'check_circle' },
    'package-text.odt': { text_status: 'failed', error_code: 'password_protected', has_text: false, content_truncated: false, cs: 'Chyba: soubor je chráněn heslem', en: 'Error: the file is password protected', icon: 'error' },
    'package-sheet.ods': { text_status: 'failed', error_code: 'corrupt_file', has_text: false, content_truncated: false, cs: 'Chyba: soubor je poškozený', en: 'Error: the file is corrupt', icon: 'error' },
    'package-slides.odp': { text_status: 'done', error_code: null, has_text: true, content_truncated: true, cs: 'Zpracováno', en: 'Processed', icon: 'check_circle' },
};

const PROTECTED_CS = 'Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt). Uložte ho bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF.';
const PROTECTED_EN = 'The file is password protected or in an old Office format (.doc, .xls, .ppt). Save it without a password as .docx, .xlsx or .pptx, or as PDF.';

async function upload(page: Page, files: Parameters<Page['setInputFiles']>[1]): Promise<void> {
    await page.locator('#upload-files').setInputFiles(files);
    await page.locator('form.upload button[type="submit"]').click();
    await expect(page.locator('form.upload button[type="submit"]')).toBeEnabled();
}

test.describe('Přílohy Office v detailu dokladu (M27)', () => {
    test('OFF-01 povolené typy vyjmenují Office a nahrané přílohy mají ikonu podle typu, i ty, které finfo nepozná', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Office ikony'));
        await asAlice.goto(`/documents/${id}`);
        await expect(asAlice.locator('form.upload .hint')).toContainText('Povolené typy: pdf, docx, xlsx, pptx, odt, ods, odp, png, jpg, txt.');

        await upload(asAlice, OFFICE.map(([name]) => fixture(name)));

        await expect(asAlice.locator('form.upload .field-error')).toHaveCount(0);
        const rows = asAlice.locator('.files-table tbody tr');
        await expect(rows).toHaveCount(OFFICE.length);
        for (const [name, icon] of OFFICE) {
            const row = rows.filter({ hasText: name });
            await expect(row).toHaveCount(1);
            await expect(row.locator('.file-thumb use'), name).toHaveAttribute('href', new RegExp(`#${icon}$`));
        }
        await expect(asAlice.locator('.files-table use[href$="#slideshow"]')).toHaveCount(2);
        const slideshow = await asAlice.locator('.files-table tbody tr').filter({ hasText: 'package-slides.pptx' }).locator('.file-thumb svg').boundingBox();
        expect(slideshow?.width ?? 0, 'the icon from the sprite is drawn').toBeGreaterThan(0);
    });

    test('OFF-02 stavy textu příloh Office včetně chyby too_large, česky i anglicky', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Office stavy'));
        await asAlice.goto(`/documents/${id}`);
        await upload(asAlice, Object.keys(STATES).map((name) => fixture(name)));
        await expect(asAlice.locator('.files-table tbody tr')).toHaveCount(Object.keys(STATES).length);

        await asAlice.route(`**/api/documents/${id}`, async (route) => {
            if (route.request().method() !== 'GET') {
                await route.fallback();
                return;
            }
            const response = await route.fetch();
            const json = await response.json();
            json.data.files = json.data.files.map((file: { name: string }) => {
                const state = STATES[file.name];
                return state === undefined ? file : { ...file, text_status: state.text_status, error_code: state.error_code, has_text: state.has_text, content_truncated: state.content_truncated };
            });
            await route.fulfill({ response, json });
        });

        for (const language of ['cs', 'en'] as const) {
            if (language === 'en') {
                await asAlice.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
            }
            await asAlice.goto(`/documents/${id}`);
            for (const [name, state] of Object.entries(STATES)) {
                const cell = asAlice.locator('.files-table tbody tr').filter({ hasText: name }).locator('td.text-status');
                await expect(cell, `${name} (${language})`).toHaveAttribute('data-text-status', state.text_status);
                await expect(cell.locator('.badge')).toHaveText(state[language]);
                await expect(cell.locator('.badge use')).toHaveAttribute('href', new RegExp(`#${state.icon}$`));
            }
            const truncated = asAlice.locator('.files-table tbody tr').filter({ hasText: 'package-slides.odp' }).locator('td.text-status .hint');
            await expect(truncated).toHaveText(language === 'cs' ? 'text byl zkrácen' : 'text was truncated');
        }
    });

    test('OFF-03 zaheslovaný nebo starý soubor Office dostane při nahrání srozumitelnou hlášku, česky i anglicky', async ({ asAlice }) => {
        const id = await createContract(asAlice, uid('Office heslo'));
        await asAlice.goto(`/documents/${id}`);
        const errors = asAlice.locator('form.upload .field-error');

        const asBuffer = (name: string) => ({ name, mimeType: 'application/octet-stream', buffer: fs.readFileSync(fixture(name)) });
        await upload(asAlice, [asBuffer('package-protected.docx'), asBuffer('package-protected.xlsx'), { name: 'stary.doc', mimeType: 'application/msword', buffer: Buffer.from('old Word file') }]);

        await expect(errors).toHaveText([
            `Soubor package-protected.docx se nepodařilo nahrát. ${PROTECTED_CS}`,
            `Soubor package-protected.xlsx se nepodařilo nahrát. ${PROTECTED_CS}`,
            'Soubor stary.doc se nepodařilo nahrát. Tento typ souboru není povolen.',
        ]);
        await expect(asAlice.locator('.files-table tbody tr')).toHaveCount(0);

        await asAlice.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
        await asAlice.goto(`/documents/${id}`);
        await upload(asAlice, [fixture('package-protected.docx')]);

        await expect(errors).toHaveText([`The file package-protected.docx could not be uploaded. ${PROTECTED_EN}`]);
        await expect(asAlice.locator('.files-table tbody tr')).toHaveCount(0);
    });
});

// The Indexing page of the administrator (milestone 27, part C): a warning when the PHP of the reader lacks zip or
// xmlreader or does not start under its limits, and a note with the counts and the command when old Office files wait
// for their text. The server's own answer is checked first, then the states come through page.route.
const OFFICE_WARNINGS = {
    cs: {
        extensions: 'PHP, které čte text Office, nemá rozšíření zip nebo xmlreader; text dokumentů Office (DOCX, XLSX, PPTX, ODT, ODS, ODP) se nepřečte. Nainstalujte php8.3-zip a php8.3-xml a restartujte frontu (php artisan queue:restart); s více verzemi PHP nastavte PHP_CLI_BIN v .env.',
        start: 'PHP, které čte text Office, nejde spustit (chybná cesta PHP_CLI_BIN, nebo PHP nenastartuje pod limitem paměti); text dokumentů Office se nepřečte. Zkontrolujte PHP_CLI_BIN v .env.',
        note: (attachments: number, items: number) => `Text Office čeká na doplnění – přílohy: ${attachments}, nové položky Příchozích: ${items}. Doplníte ho příkazem php artisan contexico:index-files --skipped`,
        ok: 'Všechny potřebné nástroje jsou dostupné.',
    },
    en: {
        extensions: 'The PHP that reads Office text lacks the zip or xmlreader extension; the text of Office documents (DOCX, XLSX, PPTX, ODT, ODS, ODP) is not read. Install php8.3-zip and php8.3-xml and restart the queue (php artisan queue:restart); with several PHP versions, set PHP_CLI_BIN in .env.',
        start: 'The PHP that reads Office text cannot be started (a wrong PHP_CLI_BIN path, or PHP does not start under the memory limit); the text of Office documents is not read. Check PHP_CLI_BIN in .env.',
        note: (attachments: number, items: number) => `Office text waits to be filled in – attachments: ${attachments}, new incoming items: ${items}. Fill it in with the command php artisan contexico:index-files --skipped`,
        ok: 'All required tools are available.',
    },
};

type OfficeState = { available: boolean; problem: 'extensions' | 'start' | null; skipped: { attachments: number; inbox_items: number } };

test.describe('Indexace a text Office (M27)', () => {
    test('OFF-04 Indexace varuje, když PHP čtečky nemá rozšíření nebo nenastartuje, a ukáže poznámku s příkazem doplnění, česky i anglicky', async ({ asAdmin }) => {
        await asAdmin.goto('/indexing');
        const real = await asAdmin.evaluate(async () => (window as unknown as { dms: { request: (m: string, p: string) => Promise<{ data: { data: { office: OfficeState } } }> } }).dms.request('GET', '/admin/indexing'));
        const office = real.data.data.office;
        expect(Object.keys(office)).toEqual(['available', 'problem', 'skipped']);
        expect(Object.keys(office.skipped)).toEqual(['attachments', 'inbox_items']);
        expect(office.problem === null).toBe(office.available);
        expect(JSON.stringify(office), 'no path of the PHP or of the script').not.toMatch(/\/|php/);

        let state: OfficeState = { available: true, problem: null, skipped: { attachments: 0, inbox_items: 0 } };
        await asAdmin.route('**/api/admin/indexing', async (route) => {
            if (route.request().method() !== 'GET') {
                await route.fallback();
                return;
            }
            const response = await route.fetch();
            const json = await response.json();
            json.data = {
                ...json.data, extraction_enabled: true, ocr_enabled: true, tools: { pdftotext: true, pdftoppm: true, tesseract: true },
                ocr_languages: { required: ['ces', 'eng'], installed: ['ces', 'eng'], missing: [] }, office: state,
            };
            await route.fulfill({ response, json });
        });

        const warnings = asAdmin.locator('.indexing-warnings .soon');
        const ok = asAdmin.locator('.indexing-warnings .success');
        const note = asAdmin.locator('#indexing-office-note');
        for (const language of ['cs', 'en'] as const) {
            if (language === 'en') {
                await asAdmin.context().addCookies([{ name: LOCALE_COOKIE, value: 'en', url: BASE_URL }]);
            }
            const texts = OFFICE_WARNINGS[language];

            state = { available: false, problem: 'extensions', skipped: { attachments: 3, inbox_items: 2 } };
            await asAdmin.goto('/indexing');
            await expect(warnings).toHaveText([texts.extensions]);
            await expect(ok).toBeHidden();
            await expect(note).toHaveText(texts.note(3, 2));
            await expect(note.locator('code')).toHaveText('php artisan contexico:index-files --skipped');

            state = { available: false, problem: 'start', skipped: { attachments: 0, inbox_items: 0 } };
            await asAdmin.goto('/indexing');
            await expect(warnings).toHaveText([texts.start]);
            await expect(note, 'nothing to fill in, no note').toBeHidden();

            state = { available: true, problem: null, skipped: { attachments: 0, inbox_items: 1 } };
            await asAdmin.goto('/indexing');
            await expect(warnings).toHaveCount(0);
            await expect(ok).toHaveText(texts.ok);
            await expect(note).toHaveText(texts.note(0, 1));

            state = { available: true, problem: null, skipped: { attachments: 0, inbox_items: 0 } };
            await asAdmin.goto('/indexing');
            await expect(ok).toBeVisible();
            await expect(note).toBeHidden();
        }
    });
});
