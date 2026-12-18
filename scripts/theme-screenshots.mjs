// Screenshots of the main screens for every appearance theme (milestone 17, part H), for the user to approve, with the
// checks of part H: no horizontal scroll bar at 1280 and 1024 px (the page and every panel that scrolls on its own, on
// the main screens and on the other administration pages), a visible keyboard focus, print always light.
// Usage: PLAYWRIGHT_BROWSERS_PATH=0 node scripts/theme-screenshots.mjs <output dir> [theme,…] [document id]
// Logs in with the scenario account from .env.scenarios against the running dev instance (SCENARIO_URL or
// http://localhost:8000). The theme is switched only in the browser (data-theme, on Settings by clicking the card for
// a preview), the saved setting is untouched. Attachment downloads are blocked, so the document audit stays as it is.
// Without themes it takes the screens as they are (reference before milestone 17). Exits with 1 when a check fails.
// With M18_SCREENS=1 it adds the screens of linked documents (milestone 18) for the data the scenario file
// 29-document-links.spec.ts leaves in storage/e2e/m18-screens.json, with M19_SCREENS=1 the screens of milestone 19
// (search by type, Naše firma and remembered names, checks of a link, why a link exists, the list to check, hints of AI
// with one, two and no candidates, the row in Příchozí, proposals of words for a type) for the data of
// 30-type-search-and-hints.spec.ts in storage/e2e/m19-screens.json. For the proposals it runs the scenario's own module
// (modules/ai-suggest serve with the fake provider) on the address the scenario registered, and stops it at the end.
// With M20_SCREENS=1 the screens of the Reports page (milestone 20: the menu item, R1 to R3, Počítám…, not set up,
// module unreachable, no module) for the module copy of 31-reports.spec.ts in storage/e2e/m20-screens.json: the copy is
// activated again (a new token), its serve and worker run from here, a state is made by stopping them, clearing the due
// date field for a moment or deactivating the copy, which stays deactivated at the end.
// With M22_SCREENS=1 the screens of counterparties (milestone 22) for the data on the dev instance, picked through the
// API at run time: the register and its search, a counterparty with a proposed name, a foreign one with a twin and the
// merge dialog (never merged), an unnamed one, the panel of a document (from the document, gives none, the picker
// open), the list filtered by a counterparty and the switch of a type. These screens send nothing but GET (anything
// else is refused and reported). A state the data does not have is skipped, or made in the browser only by changing an
// answer of the API (a regular user, a counterparty chosen manually, no Naše firma, no type with the switch).
// With M23_SCREENS=1 the screens of the filters of the Dokumenty list (milestone 23) for the data on the dev instance,
// picked through the API at run time: the list with the panel Další filtry closed and open, the control of each data
// type (date range, amount and number, choice, text), chips from the address, the business partner picker and Bez
// obchodního partnera, an empty result with filters, the filter assistant (question, waiting, proposal, several
// partners, error) and the Search page with the found document above Propojené s. These screens too send nothing but
// GET (a filter comes from the address, the typed ones are never applied). The assistant exists only in the browser
// (-podvrzeno): a changed /api/me switches it on and page.route answers POST /api/documents/filter-assistant before it
// leaves the browser.
import { chromium } from 'playwright';
import { execFileSync, spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';

const [outDir = 'storage/e2e/visual/after', themeList = '', documentArg = ''] = process.argv.slice(2);
const themes = themeList === '' ? [''] : themeList.split(',');
const locales = [...new Set((process.env.SCREENSHOT_LOCALES || 'cs,en').split(',').map((code) => code.trim()).filter((code) => code !== ''))];
if (locales.length === 0) throw new Error('SCREENSHOT_LOCALES names no language.');
for (const code of locales) {
    if (!/^[a-z]{2}$/.test(code) || !fs.existsSync(path.join('lang', code))) throw new Error(`SCREENSHOT_LOCALES: ${code} is not a language of Contexico (no folder lang/${code}).`);
}
const env = Object.fromEntries(fs.readFileSync('.env.scenarios', 'utf8').split('\n')
    .filter((line) => /^[A-Z_]+=/.test(line))
    .map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const baseURL = process.env.SCENARIO_URL ?? 'http://localhost:8000';

const screens = [
    ['01-prihlaseni', '/login', false],
    ['47-prihlaseni-volba-jazyka', '/login', false, chooseOnLogin, '.login-stack'],
    ['02-prehled', '/dashboard', true],
    ['03-faktury', '/documents?group=2', true],
    ['03-faktury-karty', '/documents?group=2', true],
    ['04-detail', `/documents/${documentArg || 'first'}`, true],
    ['05-prichozi', '/inbox', true],
    ['06-hledani', '/documents?q=faktura&literal=1', true],
    ['07-typy-dokumentu', '/document-types', true],
    ['08-nastaveni-vzhled', '/settings', true],
    ['46-jazyk-nabidka', '/dashboard', true, openLocaleMenu, ['.topbar', '#locale-menu']],
    ['48-zmena-hesla-jazyk', '/password', true, openLocaleMenu],
    ['49-nastaveni-vychozi-jazyk', '/settings', true, null, '#setting-locale'],
];
const m18 = process.env.M18_SCREENS === '1' ? JSON.parse(fs.readFileSync('storage/e2e/m18-screens.json', 'utf8')) : null;
const api = (page, url) => page.evaluate(async (path) => (await window.dms.request('GET', path)).data, url);
const typeId = async (page, name) => ((await api(page, '/document-types')).data.find((type) => type.name === name) ?? {}).id;
if (m18) {
    const ids = m18.ids;
    screens.push(
        ['12-propojeni-doporuceni', async (page) => `/document-types/${await typeId(page, 'Faktura')}/edit`, true, null, '#type-linking'],
        ['13-propojeni-nastaveni', async (page) => `/document-types/${await typeId(page, m18.invoiceType)}/edit`, true, null, '#type-linking'],
        ['14-detail-faktury', `/documents/${ids.invoice}`, true],
        ['15-detail-objednavky', `/documents/${ids.order}`, true],
        ['16-detail-smlouvy', `/documents/${ids.contract}`, true],
        ['17-odkaz-nenalezeny', `/documents/${ids.missing}`, true],
        ['18-odkaz-nejednoznacny', `/documents/${ids.ambiguousOpen}`, true],
        ['19-dialog-pridat', `/documents/${ids.ambiguousOpen}`, true, async (page) => {
            await page.locator('#related-add-open').click();
            await page.locator('#related-add-query').fill('Objednávka Gama');
            await page.locator('#related-add button[type="submit"]').click();
            await page.locator('#related-add-hits li').first().waitFor({ timeout: 10_000 }).catch(() => {});
        }, '#related-add'],
        ['20-doklad-bez-vazeb', `/documents/${ids.plain}`, true],
        ['21-seznam-souvisejici', '/documents', true, async (page) => {
            await page.locator('#filter-department').selectOption({ label: m18.department });
            await page.locator('#filter-linked').selectOption({ value: 'with' });
            await page.locator('form.filters button[type="submit"]').click();
            await page.waitForLoadState('networkidle');
        }],
        ['22-prichozi-nahled', async (page) => `/inbox/${(await api(page, '/inbox?per_page=100')).data.find((item) => item.original_name === m18.inboxPreview).id}`, true, async (page) => {
            await page.locator('#document-type').selectOption({ label: m18.invoiceType });
            await page.locator('#inbox-related').waitFor();
            await page.waitForLoadState('networkidle');
        }],
    );
}
const m19 = process.env.M19_SCREENS === '1' ? JSON.parse(fs.readFileSync('storage/e2e/m19-screens.json', 'utf8')) : null;
if (m19) {
    const query = (q, extra = '') => `/documents?q=${encodeURIComponent(q)}${extra}`;
    screens.push(
        ['23-hledani-stitek-typu', query(`${m19.words.contract} ${m19.subject}`), true],
        ['24-hledani-nabidka-typu', query(`${m19.words.otherForm} ${m19.subject}`), true],
        ['25-hledani-jen-typ', query(m19.words.contract), true],
        ['26-hledani-doslovne', query(`${m19.words.contract} ${m19.subject}`, '&literal=1'), true],
    );
    if (m19.checks?.invoice) {
        screens.push(
            ['27-nastaveni-nase-firma', '/settings', true, null, ['#setting-our-company', '#setting-remembered-names']],
            ['28-detail-protistrana-odznaky', `/documents/${m19.checks.invoice}`, true],
            ['29-seznam-k-overeni', '/documents', true, async (page) => {
                await page.locator('#filter-department').selectOption({ label: m19.checks.department });
                await page.locator('#filter-linked').selectOption({ value: 'review' });
                await page.locator('form.filters button[type="submit"]').click();
                await page.waitForLoadState('networkidle');
            }],
        );
    }
    if (m19.checks?.manual) screens.push(['30-vazba-rucne-podle-cisla', `/documents/${m19.checks.manual}`, true]);
    if (m19.hints?.linked) {
        screens.push(
            ['31-vazba-z-navrhu-ai', `/documents/${m19.hints.linked}`, true],
            ['32-navrh-ai-jeden-kandidat', `/documents/${m19.hints.one}`, true],
            ['33-navrh-ai-dva-kandidati', `/documents/${m19.hints.two}`, true],
            ['34-navrh-ai-bez-kandidata', `/documents/${m19.hints.none}`, true],
            ['35-prichozi-ai-zminuje', async (page) => `/inbox/${(await api(page, '/inbox?per_page=100')).data.find((item) => item.original_name === m19.hints.inbox).id}`, true, async (page) => {
                await page.locator('#inbox-hints .inbox-hint').first().waitFor();
                await page.waitForLoadState('networkidle');
            }],
        );
    }
    if (m19.words_module) {
        screens.push(['36-propojeni-navrh-slov-ai', async (page) => `/document-types/${await typeId(page, m19.words_module.invoiceType)}/edit`, true, async (page) => {
            const panel = page.locator('#type-linking');
            await panel.locator('#linking-words-module').selectOption({ value: m19.words_module.module });
            await panel.locator('#linking-suggest').click();
            await panel.locator('#linking-proposals').waitFor({ timeout: 40_000 });
            await page.waitForLoadState('networkidle');
        }, '#type-linking']);
    }
}

const m20 = process.env.M20_SCREENS === '1' ? JSON.parse(fs.readFileSync('storage/e2e/m20-screens.json', 'utf8')) : null;
const request = (page, method, url, body = null) => page.evaluate(async ([m, p, b]) => {
    const answer = await window.dms.request(m, p, b === null ? undefined : b);
    return { ok: answer.ok, status: answer.status, data: answer.data };
}, [method, url, body]);
if (m20) {
    const report = (key, extra = '') => `/reports?module=${encodeURIComponent(m20.module)}&report=${key}${extra}`;
    const running = async (page) => {
        await reportsState(page, { active: true, serve: true, worker: true });
        return report('overdue_invoices');
    };
    const period = async (page, key) => {
        await reportsState(page, { active: true, serve: true, worker: true });
        const department = (await api(page, '/departments')).data.find((item) => item.name === m20.department).id;
        return report(key, `&from=${m20.from}&to=${m20.to}&department_id=${department}`);
    };
    const ready = async (page) => {
        await page.locator('#report-updated').waitFor({ timeout: 90_000 });
        await page.locator('#report-computing').waitFor({ state: 'hidden', timeout: 90_000 });
    };
    screens.push(
        ['37-reporty-menu', running, true, ready, 'nav.sidebar'],
        ['38-reporty-r1', running, true, ready],
        ['39-reporty-r1-anglicky', running, true, ready, null, 'en'],
        ['40-reporty-r2-oddeleni', (page) => period(page, 'documents_created'), true, ready],
        ['41-reporty-r3', (page) => period(page, 'approvals_by_person'), true, ready],
        ['50-moduly-nazev-a-nastaveni', async (page) => {
            await reportsState(page, { active: true, serve: true, worker: true });
            return `/modules?settings=${encodeURIComponent(m20.module)}`;
        }, true, moduleTexts],
        ['42-reporty-pocitam', async (page) => {
            await reportsState(page, { active: true, serve: true, worker: false });
            return report('overdue_invoices');
        }, true, async (page) => {
            await page.locator('#report-updated').waitFor({ timeout: 30_000 });
            await page.locator('#report-refresh').click();
            await page.locator('#report-computing').waitFor({ timeout: 30_000 });
        }],
        ['43-reporty-nenastaveno', async (page) => {
            await reportsState(page, { active: true, serve: true, worker: false, unset: 'due_date_field' });
            return report('overdue_invoices');
        }, true, (page) => page.locator('#report-state-error[data-error="not_configured"]').waitFor({ timeout: 30_000 })],
        ['44-reporty-modul-neodpovida', async (page) => {
            await reportsState(page, { active: true, serve: false, worker: false });
            return report('overdue_invoices');
        }, true, (page) => page.locator('#reports-list-error').waitFor({ timeout: 30_000 })],
        ['45-reporty-bez-modulu', async (page, pass) => {
            await reportsState(page, { active: false });
            const others = (await request(page, 'GET', '/admin/reports')).data?.data?.modules ?? [];
            if (others.length > 0) {
                console.log(`${pass} 45-reporty-bez-modulu  skipped: another active reports module (${others.map((item) => item.slug).join(', ')}) is listed, so the page cannot show the state without a module`);
                return null;
            }
            return '/reports';
        }, true, (page) => page.locator('#reports-empty').waitFor({ timeout: 30_000 })],
    );
}

const m22 = process.env.M22_SCREENS === '1' ? { picked: null, lang: {} } : null;
if (m22) {
    const counterpartyPage = (waitFor = '#counterparty-chips') => async (page) => {
        await page.locator(waitFor).waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
    };
    const panel = async (page) => {
        await page.locator('#document-counterparty').waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
    };
    screens.push(
        ['51-partneri-registr', (page) => m22Open(page, '/counterparties'), true, async (page, pass) => {
            await page.locator('#counterparties-table tbody tr').first().waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '51-partneri-registr', [['#nav-counterparties .nav-label', 'nav.counterparties'], ['label.check:has(#counterparties-without-documents)', 'counterparties.without_documents']]);
        }],
        ['52-partneri-hledani', (page) => m22Open(page, '/counterparties'), true, async (page) => {
            const { word } = await m22Pick(page);
            await page.locator('#counterparties-table tbody tr').first().waitFor({ timeout: 30_000 });
            const found = page.waitForResponse((response) => /\/api\/counterparties\?.*q=/.test(response.url()));
            await page.locator('#counterparties-q').fill(word);
            await found;
            await page.waitForLoadState('networkidle');
        }],
        ['53-partner-navrh-jmena', async (page, pass) => {
            const { proposed } = await m22Pick(page);
            if (!proposed) return m22Skip(pass, '53-partner-navrh-jmena', 'no counterparty with a proposed name and documents');
            return m22Open(page, `/counterparties/${proposed.id}`);
        }, true, async (page, pass) => {
            await counterpartyPage('#counterparty-confirm-name')(page);
            await m22Texts(page, pass, '53-partner-navrh-jmena', [['#counterparty-proposed > span', 'counterparties.proposed'], ['#counterparty-confirm-name', 'common.confirm'], ['#counterparty-edit-name', 'common.edit']]);
        }],
        ['54-partner-bezny-uzivatel-podvrzeno', async (page, pass) => {
            const { proposed } = await m22Pick(page);
            if (!proposed) return m22Skip(pass, '54-partner-bezny-uzivatel-podvrzeno', 'no counterparty with a proposed name and documents');
            const roles = (await api(page, '/admin/roles')).data;
            const role = roles.find((item) => !item.is_admin && item.is_default) ?? roles.find((item) => !item.is_admin) ?? null;
            const url = await m22Open(page, `/counterparties/${proposed.id}`);
            await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, data: { ...body.data, is_admin: false, can_process_inbox: role ? role.can_process_inbox : false, role: role ? { id: role.id, name: role.name } : body.data.role } }));
            await m22Fake(page, new RegExp(`/api/counterparties/${proposed.id}(\\?.*)?$`), (body) => ({ ...body, data: { ...body.data, can_rename: false, can_manage: false } }));
            return url;
        }, true, async (page, pass) => {
            await counterpartyPage('#counterparty-confirm-name')(page);
            for (const selector of ['#counterparty-rename', '#counterparty-merge', '#counterparty-identifier-add', '#nav-users']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} 54-partner-bezny-uzivatel-podvrzeno: ${selector} is shown, only the administrator gets it`);
            }
        }],
        ['55-partner-zahranicni', async (page, pass) => {
            const { twin } = await m22Pick(page);
            if (!twin) return m22Skip(pass, '55-partner-zahranicni', 'no two counterparties with the same name');
            return m22Open(page, `/counterparties/${twin.id}`);
        }, true, counterpartyPage()],
        ['56-partner-dialog-slouceni', async (page, pass) => {
            const { twin } = await m22Pick(page);
            if (!twin) return m22Skip(pass, '56-partner-dialog-slouceni', 'no two counterparties with the same name');
            return m22Open(page, `/counterparties/${twin.id}`);
        }, true, async (page, pass) => {
            const { word } = await m22Pick(page);
            await counterpartyPage('#counterparty-merge')(page);
            await page.locator('#counterparty-merge').click();
            await page.locator('#counterparty-merge-dialog[open]').waitFor();
            await page.locator('#counterparty-merge-hits li').first().waitFor({ timeout: 30_000 });
            const found = page.waitForResponse((response) => /\/api\/counterparties\?.*q=/.test(response.url()));
            await page.locator('#counterparty-merge-query').fill(word);
            await found;
            await page.locator('#counterparty-merge-hits li').first().waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '56-partner-dialog-slouceni', [['#counterparty-merge-title', 'counterparties.merge_into']]);
        }],
        ['57-partner-bez-jmena', async (page, pass) => {
            const { unnamed } = await m22Pick(page);
            if (!unnamed) return m22Skip(pass, '57-partner-bez-jmena', 'no counterparty without a name');
            return m22Open(page, `/counterparties/${unnamed.id}`);
        }, true, async (page, pass) => {
            await counterpartyPage('#counterparty-naming')(page);
            await m22Texts(page, pass, '57-partner-bez-jmena', [['#counterparty-title', 'counterparties.unnamed_title'], ['#counterparty-name-save', 'counterparties.name_action']]);
        }],
        ['58-detail-partner-podle-dokladu', async (page, pass) => {
            const { auto } = await m22Pick(page);
            if (!auto) return m22Skip(pass, '58-detail-partner-podle-dokladu', 'no document with a counterparty from the document');
            return m22Open(page, `/documents/${auto.id}`);
        }, true, async (page, pass) => {
            await panel(page);
            await page.locator('#document-counterparty-source').waitFor();
            await m22Texts(page, pass, '58-detail-partner-podle-dokladu', [['#document-counterparty h3', 'document_counterparty.title'], ['#document-counterparty-source', 'document_counterparty.auto']]);
        }],
        ['59-detail-partner-rucne-podvrzeno', async (page, pass) => {
            const { auto } = await m22Pick(page);
            if (!auto) return m22Skip(pass, '59-detail-partner-rucne-podvrzeno', 'no document with a counterparty to show as chosen manually');
            const me = (await api(page, '/me')).data;
            const url = await m22Open(page, `/documents/${auto.id}`);
            await m22Fake(page, new RegExp(`/api/documents/${auto.id}/counterparty(\\?.*)?$`), (body) => ({ ...body, data: { ...body.data, state: 'manual', set_by: { id: me.id, name: me.name }, set_at: new Date().toJSON() } }));
            return url;
        }, true, async (page) => {
            await panel(page);
            await page.locator('#document-counterparty-restore').waitFor();
        }],
        ['60-detail-partner-neuvadi', async (page, pass) => {
            const { none } = await m22Pick(page);
            if (!none) return m22Skip(pass, '60-detail-partner-neuvadi', 'no document of a type with the switch that gives no counterparty');
            return m22Open(page, `/documents/${none.id}`);
        }, true, async (page, pass) => {
            await panel(page);
            await page.locator('#document-counterparty-none').waitFor();
            await m22Texts(page, pass, '60-detail-partner-neuvadi', [['#document-counterparty-none', 'document_counterparty.none']]);
        }],
        ['61-detail-partner-vyber', async (page, pass) => {
            const { auto } = await m22Pick(page);
            if (!auto) return m22Skip(pass, '61-detail-partner-vyber', 'no document with a counterparty from the document');
            return m22Open(page, `/documents/${auto.id}`);
        }, true, async (page) => {
            const { word } = await m22Pick(page);
            await panel(page);
            await page.locator('#document-counterparty-change').click();
            const found = page.waitForResponse((response) => /\/api\/counterparties\?.*q=/.test(response.url()));
            await page.locator('#document-counterparty-query').fill(word);
            await found;
            await page.locator('#document-counterparty-options li').first().waitFor({ timeout: 30_000 });
        }],
        ['62-dokumenty-filtr-partnera', async (page, pass) => {
            const { proposed } = await m22Pick(page);
            if (!proposed) return m22Skip(pass, '62-dokumenty-filtr-partnera', 'no counterparty with documents');
            return m22Open(page, `/documents?counterparty_id=${proposed.id}`);
        }, true, async (page, pass) => {
            await page.locator('#counterparty-filter').waitFor({ timeout: 30_000 });
            await page.locator('table.documents-table tbody tr').first().waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m22Texts(page, pass, '62-dokumenty-filtr-partnera', [['table.documents-table thead th:nth-child(4)', 'documents.counterparty']]);
        }],
        ['63-typ-prepinac-partneri', async (page, pass) => {
            const { type } = await m22Pick(page);
            if (!type) return m22Skip(pass, '63-typ-prepinac-partneri', 'no document type with the switch');
            return m22Open(page, `/document-types/${type.id}/edit`);
        }, true, async (page, pass) => {
            await page.locator('#type-counterparties').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m22Texts(page, pass, '63-typ-prepinac-partneri', [['label[for="type-counterparties"]', 'document_types.counterparties']]);
        }, '.form-panel:has(#type-counterparties)'],
        ['64-odznak-zvoleny-partner', async (page, pass) => {
            const { manual } = await m22Pick(page);
            if (!manual) return m22Skip(pass, '64-odznak-zvoleny-partner', 'no document has a counterparty chosen manually, so no link shows „Zvolený obchodní partner“ (nothing is created for it)');
            return m22Open(page, `/documents/${manual.id}`);
        }, true, async (page) => {
            await panel(page);
            await page.locator('#document-counterparty-restore').waitFor();
        }],
        ['65-partneri-bez-nasi-firmy-podvrzeno', async (page) => {
            const url = await m22Open(page, '/counterparties');
            await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, counterparties_available: false } }));
            await m22Fake(page, /\/api\/counterparties(\?.*)?$/, (body) => ({ data: [], meta: { ...body.meta, current_page: 1, last_page: 1, total: 0, our_company_missing: true } }));
            return url;
        }, true, async (page, pass) => {
            await page.locator('#counterparties-our-company').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '65-partneri-bez-nasi-firmy-podvrzeno', [['#counterparties-our-company .empty-title', 'counterparties.our_company_missing']]);
        }],
        ['66-partneri-bez-typu-podvrzeno', async (page) => {
            const url = await m22Open(page, '/counterparties');
            await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, counterparties_available: false } }));
            await m22Fake(page, /\/api\/counterparties(\?.*)?$/, (body) => ({ data: [], meta: { ...body.meta, current_page: 1, last_page: 1, total: 0, our_company_missing: false } }));
            return url;
        }, true, async (page, pass) => {
            await page.locator('#counterparties-no-types').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '66-partneri-bez-typu-podvrzeno', [['#counterparties-no-types .empty-title', 'counterparties.no_types']]);
        }],
    );
}

const m23 = process.env.M23_SCREENS === '1' ? { picked: null, lang: {}, release: () => {} } : null;
if (m23) {
    const day = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const now = new Date();
    const lastMonth = [day(new Date(now.getFullYear(), now.getMonth() - 1, 1)), day(new Date(now.getFullYear(), now.getMonth(), 0))];
    const list = (pairs) => `/documents${pairs.length > 0 ? `?${m23Query(pairs)}` : ''}`;
    const typeList = (type) => list(type ? [['document_type_id', String(type.id)]] : []);
    const loaded = async (page) => {
        await page.locator('table.documents-table tbody tr:visible, #documents-empty:visible, #documents-empty-filtered:visible').first().waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
    };
    const openPanel = async (page, waitFor) => {
        await loaded(page);
        if ((await page.locator('#documents-more-filters').getAttribute('aria-expanded')) !== 'true') await page.locator('#documents-more-filters').click();
        await page.locator('#documents-filters-panel').waitFor({ timeout: 30_000 });
        await page.locator(waitFor).first().waitFor({ timeout: 30_000 });
    };
    const chipCreated = (t) => t('documents.filters.chip_created').replace(':value', () => t('documents.filters.periods.this_year'));
    const question = (lang, word, only) => {
        const from = word ? (lang === 'cs' ? ` od ${word}` : ` from ${word}`) : '';
        if (lang === 'cs') return `faktury${from}${only ? '' : ' splatné minulý měsíc, založené letos, nad 1 000'}`;
        return `invoices${from}${only ? '' : ' due last month, created this year, over 1,000'}`;
    };
    const aiModule = { slug: 'ai-suggest', name: 'AI' };
    const assistantPage = async (page, answer = null, hold = false) => {
        const url = await m22Open(page, '/documents', 23);
        await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, filter_assistant: true } }));
        if (answer !== null) await m23Assistant(page, answer, hold);
        return url;
    };
    const ask = async (page, { send = true, only = false } = {}) => {
        const { word } = await m23Pick(page);
        await loaded(page);
        await page.locator('#documents-assistant').click();
        await page.locator('#assistant-question').fill(question((await page.locator('html').getAttribute('lang')) ?? '', word, only));
        if (send) await page.locator('#assistant-suggest').click();
    };
    screens.push(
        ['67-dokumenty-panel-zavreny', (page) => m22Open(page, '/documents', 23), true, async (page, pass) => {
            await loaded(page);
            if (await page.locator('#documents-filters-panel').isVisible() || (await page.locator('#documents-more-filters').getAttribute('aria-expanded')) !== 'false') {
                failures.push(`${pass} 67-dokumenty-panel-zavreny: the panel Další filtry is open without a filter in the address`);
            }
            await m23Texts(page, pass, '67-dokumenty-panel-zavreny', [['#documents-more-filters', (t) => t('documents.filters.more'), true]]);
        }],
        ['68-dokumenty-panel-otevreny', async (page, pass) => {
            const { invoice } = await m23Pick(page);
            if (!invoice) return m22Skip(pass, '68-dokumenty-panel-otevreny', 'no document type Faktura');
            return m22Open(page, typeList(invoice), 23);
        }, true, async (page, pass) => {
            const { invoice, fields, partners } = await m23Pick(page);
            await openPanel(page, fields.length > 0 ? '#documents-filters-panel [data-field]' : '#filters-fields-title');
            await m22Texts(page, pass, '68-dokumenty-panel-otevreny', [['#filters-created-title', 'documents.filters.created'], ...(partners ? [['#filters-counterparty-title', 'documents.filters.counterparty']] : [])]);
            await m23Texts(page, pass, '68-dokumenty-panel-otevreny', [['#documents-more-filters', (t) => t('documents.filters.more'), true], ['#filters-fields-title', (t) => `${t('documents.filters.fields')}: ${invoice.name}`]]);
        }],
        ['69-filtr-datum-rozsah', async (page, pass) => {
            const { invoice, date } = await m23Pick(page);
            if (!date) return m22Skip(pass, '69-filtr-datum-rozsah', 'no document type Faktura with a date field');
            return m22Open(page, typeList(invoice), 23);
        }, true, async (page, pass) => {
            const { date } = await m23Pick(page);
            await openPanel(page, `#filter-field-${date.key}`);
            await page.locator('#filter-created').selectOption('custom');
            await page.locator('#filter-created-from').fill(`${now.getFullYear()}-01-01`);
            await page.locator('#filter-created-to').fill(day(now));
            await page.locator(`#filter-field-${date.key}`).selectOption('custom');
            await page.locator(`#filter-field-${date.key}-from`).fill(lastMonth[0]);
            await page.locator(`#filter-field-${date.key}-to`).fill(lastMonth[1]);
            await m22Texts(page, pass, '69-filtr-datum-rozsah', [['#filter-created option[value="custom"]', 'documents.filters.custom_range'], ['label[for="filter-created-from"]', 'documents.filters.from'], ['label[for="filter-created-to"]', 'documents.filters.to']]);
        }, 'form.filters'],
        ['70-filtr-castka-a-cislo', async (page, pass) => {
            const { invoice, amount, number } = await m23Pick(page);
            if (!amount && !number) return m22Skip(pass, '70-filtr-castka-a-cislo', 'no document type Faktura with an amount or number field');
            return m22Open(page, typeList(invoice), 23);
        }, true, async (page, pass) => {
            const { amount, number } = await m23Pick(page);
            await openPanel(page, `#filter-field-${(amount ?? number).key}-min`);
            for (const [field, min, max] of [[amount, '1000', '5000'], [number, '500', '20000']]) {
                if (!field) continue;
                await page.locator(`#filter-field-${field.key}-min`).fill(min);
                await page.locator(`#filter-field-${field.key}-max`).fill(max);
            }
            if (amount) {
                if ((await page.locator(`#filter-field-${amount.key}-currency`).inputValue()) === '') failures.push(`${pass} 70-filtr-castka-a-cislo: typing the amount from–to preselects no currency`);
                await m22Texts(page, pass, '70-filtr-castka-a-cislo', [[`#filter-field-${amount.key}-currency option[value=""]`, 'documents.filters.currency']]);
            }
        }, 'form.filters'],
        ['71-filtr-vyber', async (page, pass) => {
            const { contract, choice } = await m23Pick(page);
            if (!choice) return m22Skip(pass, '71-filtr-vyber', 'no document type Smlouva with a choice field that has options');
            return m22Open(page, typeList(contract), 23);
        }, true, async (page, pass) => {
            const { choice } = await m23Pick(page);
            await openPanel(page, `#filter-field-${choice.key}`);
            await page.locator(`#filter-field-${choice.key}`).selectOption(String(choice.options[0]));
            await m22Texts(page, pass, '71-filtr-vyber', [[`#filter-field-${choice.key} option[value=""]`, 'documents.filters.any_choice']]);
        }, 'form.filters'],
        ['72-filtr-text-obsahuje', async (page, pass) => {
            const { invoice, text } = await m23Pick(page);
            if (!text) return m22Skip(pass, '72-filtr-text-obsahuje', 'no document type Faktura with a text field');
            return m22Open(page, typeList(invoice), 23);
        }, true, async (page, pass) => {
            const { text, word } = await m23Pick(page);
            await openPanel(page, `#filter-field-${text.key}`);
            await page.locator(`#filter-field-${text.key}`).fill(word ?? 'servis');
            await m22Texts(page, pass, '72-filtr-text-obsahuje', [[`#filter-field-${text.key}-op option[value="contains"]`, 'documents.filters.contains'], [`#filter-field-${text.key}-op option[value="equals"]`, 'documents.filters.equals'], ['#filters-text-hint', 'documents.filters.text_hint']]);
        }, 'form.filters'],
        ['73-filtry-stitky', async (page, pass) => {
            const { chips } = await m23Pick(page);
            if (!chips) return m22Skip(pass, '73-filtry-stitky', 'no document type Faktura with a date field or an amount field and a currency');
            return m22Open(page, list(chips.pairs), 23);
        }, true, async (page, pass) => {
            const { date, chips } = await m23Pick(page);
            await loaded(page);
            await page.locator('#active-filters [data-filter="created"]').waitFor({ timeout: 30_000 });
            await m23Texts(page, pass, '73-filtry-stitky', [
                ['[data-filter="created"] .filter-chip', chipCreated],
                ...(chips.period ? [[`[data-filter="field:${date.key}"] .filter-chip`, (t) => t('documents.filters.chip_field').replace(':field', () => date.name).replace(':value', () => t(`documents.filters.periods.${chips.period}`))]] : []),
            ]);
        }],
        ['74-filtr-partner-naseptavac', async (page, pass) => {
            const { invoice, partners, word } = await m23Pick(page);
            if (!partners || !word) return m22Skip(pass, '74-filtr-partner-naseptavac', 'business partners are not in use, or no name of one gives a word to search');
            return m22Open(page, typeList(invoice?.counterparties ? invoice : null), 23);
        }, true, async (page, pass) => {
            const { word } = await m23Pick(page);
            await openPanel(page, '#filter-counterparty');
            const input = page.locator('#filter-counterparty');
            await input.focus();
            await page.locator('#filter-counterparty-option-0').waitFor({ timeout: 30_000 });
            const found = page.waitForResponse((response) => /\/api\/counterparties\?.*q=/.test(response.url()));
            await input.fill(word);
            await found;
            await page.locator('#filter-counterparty-option-1').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '74-filtr-partner-naseptavac', [['label[for="filter-counterparty"]', 'documents.filters.counterparty_search'], ['#filter-counterparty-option-0', 'documents.filters.no_counterparty']]);
        }],
        ['75-filtr-bez-partnera', async (page, pass) => {
            const { partners } = await m23Pick(page);
            if (!partners) return m22Skip(pass, '75-filtr-bez-partnera', 'business partners are not in use (Naše firma is empty)');
            return m22Open(page, list([['counterparty_id', 'none']]), 23);
        }, true, async (page, pass) => {
            await loaded(page);
            await page.locator('#counterparty-filter').waitFor({ timeout: 30_000 });
            await page.locator('#filter-counterparty-chosen').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '75-filtr-bez-partnera', [['#counterparty-filter > .chip > span', 'documents.filters.no_counterparty'], ['#filter-counterparty-chosen > span', 'documents.filters.no_counterparty']]);
        }],
        ['76-filtry-prazdny-vysledek', async (page, pass) => {
            const { empty } = await m23Pick(page);
            if (!empty) return m22Skip(pass, '76-filtry-prazdny-vysledek', 'every filter tried finds a document');
            return m22Open(page, list(empty), 23);
        }, true, async (page, pass) => {
            await page.locator('#documents-empty-filtered').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '76-filtry-prazdny-vysledek', [['#documents-empty-filtered .empty-title', 'documents.filters.empty'], ['#documents-empty-reset', 'documents.filters.clear_all']]);
        }],
        ['77-asistent-pole-podvrzeno', (page) => assistantPage(page), true, async (page, pass) => {
            await ask(page, { send: false });
            await m22Texts(page, pass, '77-asistent-pole-podvrzeno', [['#documents-assistant', 'documents.assistant.button'], ['label[for="assistant-question"]', 'documents.assistant.question'], ['#assistant-suggest', 'documents.assistant.suggest'], ['#assistant-hint', 'documents.assistant.question_hint'], ['#assistant-privacy', 'documents.assistant.privacy']]);
        }],
        ['78-asistent-ceka-podvrzeno', (page) => assistantPage(page, { body: { data: { params: {}, partner: null, dropped: 0, module: aiModule } } }, true), true, async (page, pass) => {
            await ask(page);
            await page.locator('#assistant-working').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '78-asistent-ceka-podvrzeno', [['#assistant-working', 'documents.assistant.working']]);
        }],
        ['79-asistent-navrh-podvrzeno', async (page, pass) => {
            const { invoice, date, amount, currency, partners, candidates, word } = await m23Pick(page);
            if (!invoice) return m22Skip(pass, '79-asistent-navrh-podvrzeno', 'no document type Faktura');
            const fields = { ...(date ? { [date.key]: { period: 'last_month' } } : {}), ...(amount && currency ? { [amount.key]: { currency, min: '1000' } } : {}) };
            const found = partners && invoice.counterparties && candidates.length > 0 ? candidates[0] : null;
            const params = { document_type_id: String(invoice.id), ...(found ? { counterparty_id: String(found.id) } : {}), created_period: 'this_year', ...(Object.keys(fields).length > 0 ? { fields } : {}) };
            return assistantPage(page, { body: { data: { params, partner: found ? { query: word, state: 'found', more: false, candidates: [found] } : null, dropped: 1, module: aiModule } } });
        }, true, async (page, pass) => {
            const { date } = await m23Pick(page);
            await ask(page);
            await page.locator('#assistant-proposal').waitFor({ timeout: 30_000 });
            if (date) await page.locator(`#filter-field-${date.key}`).waitFor({ timeout: 30_000 });
            const search = new URL(page.url()).search;
            if (search !== '') failures.push(`${pass} 79-asistent-navrh-podvrzeno: the address changed before Použít filtry (${search})`);
            await m22Texts(page, pass, '79-asistent-navrh-podvrzeno', [['#assistant-proposal-label', 'documents.assistant.proposal'], ['#assistant-apply', 'documents.assistant.apply'], ['#assistant-discard', 'documents.assistant.discard']]);
            await m23Texts(page, pass, '79-asistent-navrh-podvrzeno', [['#assistant-dropped', (t) => t('documents.assistant.dropped').replace(':count', '1')], ['[data-filter="created"] .filter-chip', chipCreated]]);
        }],
        ['80-asistent-vice-partneru-podvrzeno', async (page, pass) => {
            const { partners, candidates, word } = await m23Pick(page);
            if (!partners || candidates.length < 2) return m22Skip(pass, '80-asistent-vice-partneru-podvrzeno', 'business partners are not in use, or no word of a name matches two of them');
            return assistantPage(page, { body: { data: { params: {}, partner: { query: word, state: 'several', more: true, candidates }, dropped: 0, module: aiModule } } });
        }, true, async (page, pass) => {
            const { candidates } = await m23Pick(page);
            await ask(page, { only: true });
            await page.locator(`#filter-counterparty-option-${candidates.length}`).waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '80-asistent-vice-partneru-podvrzeno', [['#assistant-note', 'documents.assistant.partner_more'], ['#filter-counterparty-option-0', 'documents.filters.no_counterparty']]);
        }],
        ['81-asistent-chyba-podvrzeno', async (page) => {
            const message = m22Translation((await page.locator('html').getAttribute('lang')) ?? '', 'documents.assistant.errors.timeout');
            return assistantPage(page, { status: 502, body: { error: { code: 'timeout', message } } });
        }, true, async (page, pass) => {
            await ask(page);
            await page.locator('#assistant-error').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, '81-asistent-chyba-podvrzeno', [['#assistant-error', 'documents.assistant.errors.timeout']]);
        }],
        ['82-hledani-nalezeny-nad-propojenymi', async (page, pass) => {
            const { search } = await m23Pick(page);
            if (search === null) return m22Skip(pass, '82-hledani-nalezeny-nad-propojenymi', 'no own number of a linked document finds a document and a block Propojené s');
            return m22Open(page, `/documents?q=${encodeURIComponent(search)}`, 23);
        }, true, async (page, pass) => {
            const result = page.locator('table.documents-table tbody tr').first();
            const block = page.locator('section.search-linked[data-anchor]').first();
            await result.waitFor({ timeout: 30_000 });
            await block.waitFor({ timeout: 30_000 });
            const [above, below] = [await result.boundingBox(), await block.boundingBox()];
            if (above === null || below === null || above.y >= below.y) failures.push(`${pass} 82-hledani-nalezeny-nad-propojenymi: the found document is not above the block Propojené s`);
            await m22Texts(page, pass, '82-hledani-nalezeny-nad-propojenymi', [['#documents-q-hint', 'search.hint']]);
        }],
    );
}

const translations = { lang: {} };
if (process.env.M24_SCREENS === '1') {
    const searched = (keys) => async (page, pass, name) => {
        await page.locator('#documents-search-total:visible, #documents-empty-search:visible').first().waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
        const q = (new URL(page.url()).searchParams.get('q') ?? '').trim();
        if (await page.locator('input[type=search]').count() !== 1) failures.push(`${pass} ${name}: the list has a search field besides the one in the header`);
        if (await page.locator('#topsearch-q').inputValue() !== q) failures.push(`${pass} ${name}: the header search field does not show the searched text „${q}“`);
        await m22Texts(page, pass, name, keys);
    };
    const sort = [['label[for="documents-sort"]', 'search.sort'], ['#documents-sort option[value=""]', 'search.sort_relevance']];
    screens.push(
        ['83-hledani-v-seznamu', '/documents?q=servis', true, (page, pass) => searched(sort)(page, pass, '83-hledani-v-seznamu')],
        ['84-hledani-v-seznamu-karty', '/documents?q=servis', true, (page, pass) => searched([])(page, pass, '84-hledani-v-seznamu-karty')],
        ['85-hledani-ve-skupine-se-stitkem-typu', `/documents?group=2&q=${encodeURIComponent('faktura servis')}`, true, (page, pass) => searched([['#search-literal-now', 'search.literal']])(page, pass, '85-hledani-ve-skupine-se-stitkem-typu')],
        ['86-hledani-nic-nenalezeno', '/documents?q=zadnytakovytext', true, (page, pass) => searched([['#documents-empty-search .empty-title', 'search.list_empty']])(page, pass, '86-hledani-nic-nenalezeno')],
    );
}

// With M25_SCREENS=1 the screens of AI u dokladu (milestone 25) for a document of the dev instance picked through the
// API at run time (preferably a contract whose attachments have text; never changed): the saved summary with a proposal
// of the AI, a question answered with citations of an attachment and of the document data, the answers „not in the
// document“ and without a citation, and Shrnout unavailable without text of the attachments. The assistant exists only
// in the browser (-podvrzeno): a changed /api/me and detail switch it on and page.route answers POST summary-proposal
// and questions before they leave the browser; anything else but GET is refused, so Uložit never saves.
const m25 = process.env.M25_SCREENS === '1' ? { picked: undefined } : null;
if (m25) {
    const ui = (key) => `documents.document_assistant.ui.${key}`;
    const ready = async (page) => {
        await page.locator('#document-metadata').waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
    };
    const ask = async (page, question, count) => {
        await page.locator('#document-assistant-question').fill(question);
        await page.locator('#document-assistant-question').press('Enter');
        await page.locator('#document-assistant-exchanges > li[data-found]').nth(count - 1).waitFor({ timeout: 30_000 });
        await page.locator('#document-assistant-pending').waitFor({ state: 'hidden', timeout: 30_000 });
    };
    const shown = async (page, pass, name, selectors) => {
        for (const selector of selectors) {
            if (!(await page.locator(selector).first().isVisible())) failures.push(`${pass} ${name}: ${selector} is not shown`);
        }
    };
    const exchange = (index) => `#document-assistant-exchanges > li:nth-of-type(${index})`;
    /** The preview column shows an attachment (its thumbnail), not the message that it could not be loaded. */
    const previewed = async (page, pass, name) => {
        const shownPreview = await page.locator('#preview-pdf:visible, #preview-image:visible').first().waitFor({ timeout: 30_000 }).then(() => true).catch(() => false);
        if (!shownPreview || await page.locator('#preview-panel .preview-message.error').isVisible()) failures.push(`${pass} ${name}: the preview of the attachment is not shown`);
    };
    const on = { summary: true, questions: true, reason: null };
    screens.push(
        ['87-ai-souhrn-navrh-podvrzeno', (page, pass) => m25Open(page, pass, '87-ai-souhrn-navrh-podvrzeno', (texts, picked) => ({
            summary: picked.summary ?? texts.saved, assistant: on,
            'summary-proposal': [{ data: { summary: texts.proposal, complete: true, leaves: 'cloud' } }],
        })), true, async (page, pass) => {
            const name = '87-ai-souhrn-navrh-podvrzeno';
            await ready(page);
            await page.locator('#document-summary-propose').click();
            await page.locator('#document-summary-proposal').waitFor({ timeout: 30_000 });
            await shown(page, pass, name, ['#document-summary > p', '#document-summary-proposal-text', '#document-summary-leaves', '#document-summary-replaces', '#document-summary-save', '#document-summary-discard']);
            await m22Texts(page, pass, name, [['#document-summary-propose', ui('summarize')], ['#document-summary-proposal-title', ui('proposal')], ['#document-summary-leaves', ui('leaves.cloud')], ['#document-summary-replaces', ui('replaces')], ['#document-summary-save', ui('save')], ['#document-summary-discard', ui('discard')]]);
            await previewed(page, pass, name);
        }, ['nav.breadcrumb', '.doc-header', '#document-summary']],
        ['88-ai-otazka-citace-podvrzeno', (page, pass) => m25Open(page, pass, '88-ai-otazka-citace-podvrzeno', (texts, picked) => ({
            summary: picked.summary, assistant: on,
            questions: [{ data: { answer: texts.cited.answer, found: true, complete: true, leaves: 'cloud', citations: texts.cited.citations } }],
        })), true, async (page, pass) => {
            const name = '88-ai-otazka-citace-podvrzeno';
            const texts = m25Texts(m25.picked, pass.split(' ').pop());
            await ready(page);
            await ask(page, texts.cited.question, 1);
            await page.evaluate(() => document.activeElement?.blur());
            if (await page.locator(`${exchange(1)} button.ai-citation`).count() !== 1 || await page.locator(`${exchange(1)} span.ai-citation[data-file="data"]`).count() !== 1) {
                failures.push(`${pass} ${name}: the answer does not show one citation of an attachment (a button) and one of the document data`);
            }
            await shown(page, pass, name, ['#document-assistant-warning', '#document-assistant-privacy', `${exchange(1)} .ai-answer`, `${exchange(1)} .ai-citations`, `${exchange(1)} .ai-leaves`, '#document-assistant-new']);
            await m22Texts(page, pass, name, [['#document-assistant-title', ui('title')], ['#document-assistant-warning', ui('warning')], ['#document-assistant-privacy', ui('privacy')], [`${exchange(1)} .ai-leaves`, ui('leaves.cloud')], ['#document-assistant-new', ui('new_conversation')], ['#document-assistant-send', ui('send')]]);
            const [file, data] = texts.cited.citations;
            await m23Texts(page, pass, name, [[`${exchange(1)} .ai-question`, () => texts.cited.question], [`${exchange(1)} button.ai-citation > span`, () => `${file.file_name}: ${file.quote}`], [`${exchange(1)} span.ai-citation[data-file="data"] > span`, (t) => `${t(ui('document_data'))}: ${data.quote}`]]);
            await page.locator(`${exchange(1)} button.ai-citation`).click();
            await previewed(page, pass, name);
            if (await page.locator('#preview-file').inputValue() !== String(file.file_id)) failures.push(`${pass} ${name}: the citation does not open ${file.file_name} in the preview`);
            await page.evaluate(() => document.activeElement?.blur());
            await page.mouse.move(0, 0);
        }, '#document-assistant'],
        ['89-ai-v-dokladu-neni-podvrzeno', (page, pass) => m25Open(page, pass, '89-ai-v-dokladu-neni-podvrzeno', (texts, picked) => ({
            summary: picked.summary, assistant: on,
            questions: [
                { data: { answer: '', found: false, complete: true, leaves: 'remote', citations: [] } },
                { data: { answer: texts.uncited.answer, found: true, complete: true, leaves: 'remote', citations: [] } },
                { data: { answer: '', found: false, complete: false, leaves: 'remote', citations: [] } },
            ],
        })), true, async (page, pass) => {
            const name = '89-ai-v-dokladu-neni-podvrzeno';
            const texts = m25Texts(m25.picked, pass.split(' ').pop());
            await ready(page);
            await ask(page, texts.missing, 1);
            await ask(page, texts.uncited.question, 2);
            await ask(page, texts.missingPart, 3);
            await page.evaluate(() => document.activeElement?.blur());
            await shown(page, pass, name, [`${exchange(1)} .ai-not-found`, `${exchange(2)} [data-note="no-citation"]`, `${exchange(3)} .ai-not-found`]);
            for (const [index, selector] of [[1, '.ai-citations'], [2, '.ai-not-found'], [3, '[data-note="no-citation"]']]) {
                if (await page.locator(`${exchange(index)} ${selector}`).isVisible()) failures.push(`${pass} ${name}: the exchange ${index} shows ${selector}`);
            }
            await m22Texts(page, pass, name, [[`${exchange(1)} .ai-not-found`, ui('not_found')], [`${exchange(2)} [data-note="no-citation"]`, ui('no_citation')], [`${exchange(3)} .ai-not-found`, ui('not_found_part')], [`${exchange(3)} .ai-leaves`, ui('leaves.remote')]]);
        }, '#document-assistant'],
        ['90-ai-bez-textu-priloh-podvrzeno', (page, pass) => m25Open(page, pass, '90-ai-bez-textu-priloh-podvrzeno', (texts) => ({
            summary: null, assistant: { summary: true, questions: true, reason: 'no_text' },
            questions: [{ data: { answer: texts.dataOnly.answer, found: true, complete: false, leaves: 'local', citations: texts.dataOnly.citations } }],
        })), true, async (page, pass) => {
            const name = '90-ai-bez-textu-priloh-podvrzeno';
            const texts = m25Texts(m25.picked, pass.split(' ').pop());
            await ready(page);
            await page.locator('#document-summary-propose').waitFor({ timeout: 30_000 });
            if (!(await page.locator('#document-summary-propose').isDisabled())) failures.push(`${pass} ${name}: Shrnout pomocí AI is not unavailable without text of the attachments`);
            await ask(page, texts.dataOnly.question, 1);
            await page.evaluate(() => document.activeElement?.blur());
            await shown(page, pass, name, ['#document-summary-reason', '#document-assistant-data-only', `${exchange(1)} span.ai-citation[data-file="data"]`, `${exchange(1)} [data-note="partial"]`]);
            await m22Texts(page, pass, name, [['#document-summary-reason', 'documents.document_assistant.errors.no_text'], ['#document-assistant-data-only', ui('data_only')], [`${exchange(1)} [data-note="partial"]`, ui('partial')], [`${exchange(1)} .ai-leaves`, ui('leaves.local')]]);
        }, ['#document-summary', '#document-assistant']],
    );
}

// With M26_SCREENS=1 the screens of Moje filtry (milestone 26): the list with a saved filter opened from the menu, the
// dialog Uložit tento filtr, a saved filter with struck-out conditions and the dialog Spravovat filtry. The saved
// filters exist only in the browser (-podvrzeno): a changed /api/me lists three of them and page.route answers GET
// /api/document-filters; their conditions use a type and a status of the dev instance picked through the API. Anything
// else but GET is refused, so nothing is saved, renamed, reordered or deleted.
const m26 = process.env.M26_SCREENS === '1' ? { picked: undefined, calls: [] } : null;
if (m26) {
    const ui = (key) => `document_filters.page.${key}`;
    const loaded = async (page) => {
        await page.locator('table.documents-table tbody tr:visible, #documents-empty:visible, #documents-empty-filtered:visible').first().waitFor({ timeout: 30_000 });
        await page.waitForLoadState('networkidle');
    };
    const check = async (page, pass, name, wanted) => {
        for (const [selector, visible] of wanted) {
            if (await page.locator(selector).first().isVisible() !== visible) failures.push(`${pass} ${name}: ${selector} is ${visible ? 'not shown' : 'shown'}`);
        }
    };
    const menu = async (page, pass, name, filters, active) => {
        const links = page.locator('#nav-document-filters a.sub');
        const names = (await links.evaluateAll((items) => items.map((item) => item.textContent.replace(/\s+/g, ' ').trim()))).join(' | ');
        if (names !== filters.map((filter) => filter.name).join(' | ')) failures.push(`${pass} ${name}: Moje filtry in the menu lists „${names}“`);
        const lit = await page.locator('#nav-document-filters a.sub.active').evaluateAll((items) => items.map((item) => `${item.dataset.filter}:${item.getAttribute('aria-current')}`));
        if (lit.join() !== (active ? `${active.id}:page` : '')) failures.push(`${pass} ${name}: the lit link of Moje filtry is ${lit.join() || 'none'}, not ${active ? active.id : 'none'}`);
        if ((await page.locator('#nav-documents.active').count() === 1) !== !active) failures.push(`${pass} ${name}: Dokumenty in the menu is ${active ? 'lit beside the opened filter' : 'not lit'}`);
        if (await page.locator('#nav-document-groups a.sub[data-group].active').count() > 0) failures.push(`${pass} ${name}: a group in the menu is lit`);
        await m22Texts(page, pass, name, [['#nav-document-filters-title', 'nav.my_filters']]);
    };
    const titled = (filter) => [['#documents-title', () => filter.name], ['nav.breadcrumb [aria-current="page"]', () => filter.name], ['#saved-filter-name', () => filter.name]];
    screens.push(
        ['91-moje-filtry-otevreny-podvrzeno', (page, pass) => m26Open(page, pass, '91-moje-filtry-otevreny-podvrzeno', (filters) => `/documents?filter=${filters[0].id}`), true, async (page, pass) => {
            const name = '91-moje-filtry-otevreny-podvrzeno';
            const filters = m26Filters(m26.picked, pass.split(' ').pop());
            await page.locator('#saved-filter-bar').waitFor({ timeout: 30_000 });
            await loaded(page);
            await check(page, pass, name, [['#saved-filter-bar', true], ['#saved-filter-save-as', true], ['#saved-filter-rename', true], ['#saved-filter-delete', true], ['#documents-manage-filters', true],
                ['#saved-filter-changed', false], ['#saved-filter-update', false], ['#documents-save-filter', false], ['#saved-filter-problems', false], ['#saved-filter-note', false], ['#nav-document-filters', true]]);
            for (const [selector, value] of [['#filter-type', String(m26.picked.list.type.id)], ['#filter-status', m26.picked.list.status]]) {
                if (await page.locator(selector).inputValue() !== value) failures.push(`${pass} ${name}: ${selector} is not ${value} of the opened filter`);
            }
            if (!m26.calls.includes(`GET /document-filters/${filters[0].id}`)) failures.push(`${pass} ${name}: the opened filter was not read`);
            await menu(page, pass, name, filters, filters[0]);
            await m22Texts(page, pass, name, [['#saved-filter-save-as', ui('save_as_new')], ['#saved-filter-rename', ui('rename')], ['#saved-filter-delete', ui('delete')], ['#documents-manage-filters', ui('manage.button')], ['nav.breadcrumb > a', 'nav.documents']]);
            await m23Texts(page, pass, name, titled(filters[0]));
        }],
        ['92-ulozit-tento-filtr-podvrzeno', (page, pass) => m26Open(page, pass, '92-ulozit-tento-filtr-podvrzeno', () => m26.picked.save.url), true, async (page, pass) => {
            const name = '92-ulozit-tento-filtr-podvrzeno';
            const locale = pass.split(' ').pop();
            const { save } = m26.picked;
            await loaded(page);
            await page.locator('#documents-save-filter').waitFor({ timeout: 30_000 });
            await m22Texts(page, pass, name, [['#documents-save-filter', ui('save_this')]]);
            await check(page, pass, name, [['#saved-filter-bar', false], ['nav.breadcrumb', false], ['#documents-manage-filters', true]]);
            await menu(page, pass, name, m26Filters(m26.picked, locale), null);
            await page.locator('#documents-save-filter').click();
            await page.locator('#filter-name-dialog[open]').waitFor({ timeout: 30_000 });
            await page.locator('#filter-name').fill(m26Named(save.type, locale));
            await check(page, pass, name, [['#filter-name-not-stored', save.anchor !== null], ['#filter-name-pending', false], ['#filter-name-error', false]]);
            await m22Texts(page, pass, name, [['#filter-name-title', ui('save_this')], ['label[for="filter-name"]', ui('name')], ['#filter-name-save', 'common.save'], ['#filter-name-cancel', 'common.cancel']]);
            if (save.anchor) {
                const anchor = `${save.anchor.document_type.name} – ${save.anchor.name}`;
                await m23Texts(page, pass, name, [['#filter-name-not-stored', (t) => t(ui('not_stored')).replace(':conditions', () => t(ui('not_stored_keys.related_to')).replace(':name', () => anchor))]]);
            }
        }, 'viewport'],
        ['93-filtr-preskrtnute-podminky-podvrzeno', (page, pass) => m26Open(page, pass, '93-filtr-preskrtnute-podminky-podvrzeno', (filters) => `/documents?filter=${filters[1].id}`), true, async (page, pass) => {
            const name = '93-filtr-preskrtnute-podminky-podvrzeno';
            const filters = m26Filters(m26.picked, pass.split(' ').pop());
            const struck = filters[1];
            await page.locator('#saved-filter-problems').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await check(page, pass, name, [['#saved-filter-bar', true], ['#saved-filter-rename', true], ['#saved-filter-delete', true], ['#saved-filter-save-as', false], ['#saved-filter-update', false], ['#documents-save-filter', false],
                ['#documents-empty', false], ['#documents-empty-filtered', false], ['#documents-empty-search', false], ['table.documents-table tbody tr', false], ['#counterparty-filter', false]]);
            if (await page.locator('#saved-filter-problems .filter-chip-group').count() !== struck.problems.length) failures.push(`${pass} ${name}: not ${struck.problems.length} struck-out conditions`);
            const asked = m26.calls.filter((call) => /^GET \/(documents|document-groups\/\d+|counterparties\/\d+)$/.test(call));
            if (asked.length > 0) failures.push(`${pass} ${name}: a filter with struck-out conditions asked for ${asked.join(', ')}`);
            for (const [selector, value] of [['#filter-type', String(m26.picked.contract.id)], ['#filter-status', 'approved']]) {
                if (await page.locator(selector).inputValue() !== value) failures.push(`${pass} ${name}: ${selector} is not ${value}, the condition without a problem`);
            }
            await menu(page, pass, name, filters, struck);
            await m22Texts(page, pass, name, [['#saved-filter-problems-title', ui('problems_title')], ['#saved-filter-problems > .hint', ui('problems_hint')], ['[data-problem="group_id"] s', ui('struck.group')], ['[data-problem="counterparty_id"] s', ui('struck.counterparty')]]);
            const [key, ops] = Object.entries(struck.criteria.fields)[0];
            await m23Texts(page, pass, name, [
                ...titled(struck),
                [`[data-problem="fields.${key}"] s`, (t) => t('documents.filters.chip_contains').replace(':field', () => key).replace(':value', () => ops.contains)],
                ...struck.problems.map((problem) => [`[data-problem="${problem.key}"] .struck-note`, () => problem.message]),
            ]);
        }],
        ['94-spravovat-filtry-podvrzeno', (page, pass) => m26Open(page, pass, '94-spravovat-filtry-podvrzeno', (filters) => `/documents?filter=${filters[0].id}`), true, async (page, pass) => {
            const name = '94-spravovat-filtry-podvrzeno';
            const filters = m26Filters(m26.picked, pass.split(' ').pop());
            await page.locator('#saved-filter-bar').waitFor({ timeout: 30_000 });
            await loaded(page);
            await page.locator('#documents-manage-filters').click();
            await page.locator('#filters-manage-dialog[open]').waitFor({ timeout: 30_000 });
            await page.locator('#filters-manage-list li').nth(filters.length - 1).waitFor({ timeout: 30_000 });
            if (!m26.calls.includes('GET /document-filters')) failures.push(`${pass} ${name}: the list of filters was not read`);
            const rows = page.locator('#filters-manage-list li');
            const names = (await rows.locator('.manage-filter-name').allTextContents()).map((text) => text.trim()).join(' | ');
            if (names !== filters.map((filter) => filter.name).join(' | ')) failures.push(`${pass} ${name}: the dialog lists „${names}“`);
            const disabled = await rows.evaluateAll((items) => items.map((item) => `${item.querySelector('.manage-up').disabled ? 1 : 0}${item.querySelector('.manage-down').disabled ? 1 : 0}`).join(' '));
            if (disabled !== filters.map((filter, index) => `${index === 0 ? 1 : 0}${index === filters.length - 1 ? 1 : 0}`).join(' ')) failures.push(`${pass} ${name}: the disabled ↑ ↓ are ${disabled}, not only the first ↑ and the last ↓`);
            await check(page, pass, name, [['#filters-manage-error', false], ['#filters-manage-save', true]]);
            if (await page.locator('#filters-manage-save').isDisabled()) failures.push(`${pass} ${name}: Uložit pořadí is disabled`);
            await m22Texts(page, pass, name, [['#filters-manage-title', ui('manage.title')], ['#filters-manage-hint', ui('manage.hint')], ['#filters-manage-save', ui('manage.save')], ['#filters-manage-cancel', 'common.cancel']]);
            const label = async (selector, key, filter) => {
                const shown = await page.locator(selector).getAttribute('aria-label');
                const wanted = (m22Translation(pass.split(' ').pop(), ui(`manage.${key}`)) ?? '').replace(':name', () => filter.name);
                if (shown !== wanted) failures.push(`${pass} ${name}: ${selector} is labelled „${shown}“, not „${wanted}“`);
            };
            await label('#filters-manage-list li:first-of-type .manage-down', 'down', filters[0]);
            await label('#filters-manage-list li:last-of-type .manage-up', 'up', filters[filters.length - 1]);
        }, 'viewport'],
    );
}

// With M27_SCREENS=1 the screens of the text of Office documents (milestone 27): the detail of a document of the dev
// instance picked through the API (preferably a contract that can be edited, never changed) with DOCX, XLSX and PPTX
// attachments in the state Zpracováno, and Indexace with the warning about the PHP of the Office reader and the note
// with the command --skipped. The attachments and the state of the reader exist only in the browser (-podvrzeno):
// page.route changes the answers of GET /api/documents/{id} and /api/admin/indexing. Anything else but GET is refused.
const m27 = process.env.M27_SCREENS === '1' ? { picked: undefined, office: null } : null;
if (m27) {
    const m27Office = { available: false, problem: 'extensions', skipped: { attachments: 14, inbox_items: 3 } };
    const command = 'php artisan contexico:index-files --skipped';
    screens.push(
        ['95-detail-prilohy-office-podvrzeno', (page, pass) => m27Open(page, pass, '95-detail-prilohy-office-podvrzeno'), true, async (page, pass) => {
            const name = '95-detail-prilohy-office-podvrzeno';
            const files = m27Files(pass.split(' ').pop());
            const rows = page.locator('.files-table tbody tr');
            await rows.nth(files.length - 1).waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            if (await rows.count() !== files.length) failures.push(`${pass} ${name}: the attachments list ${await rows.count()} rows, not ${files.length}`);
            for (const file of files) {
                const row = page.locator(`.files-table tbody tr[data-file="${file.id}"]`);
                if (await row.count() !== 1) { failures.push(`${pass} ${name}: ${file.name} is not listed`); continue; }
                const shown = ((await row.locator('.file-name-text > span').first().textContent()) ?? '').trim();
                if (shown !== file.name) failures.push(`${pass} ${name}: the attachment ${file.id} is named „${shown}“, not „${file.name}“`);
                const icon = (await row.locator('.file-thumb use').getAttribute('href')) ?? '';
                if (!icon.endsWith(`#${file.icon}`)) failures.push(`${pass} ${name}: ${file.name} has the icon ${icon}, not ${file.icon}`);
                const drawn = await row.locator('.file-thumb use').evaluate((use) => { const box = use.getBBox(); return box.width * box.height; });
                if (!(drawn > 0)) failures.push(`${pass} ${name}: the icon ${file.icon} of ${file.name} is not drawn from the sprite`);
                if (await row.locator('td.text-status').getAttribute('data-text-status') !== 'done') failures.push(`${pass} ${name}: ${file.name} is not in the state done`);
                if (!((await row.locator('td.text-status .badge use').getAttribute('href')) ?? '').endsWith('#check_circle')) failures.push(`${pass} ${name}: the state of ${file.name} has not the icon check_circle`);
                if (await row.locator('td.text-status .hint').isVisible()) failures.push(`${pass} ${name}: ${file.name} says its text was truncated`);
            }
            await m22Texts(page, pass, name, [
                ...files.map((file) => [`.files-table tbody tr[data-file="${file.id}"] td.text-status .badge`, 'files.text_statuses.done']),
                ['#preview-panel .preview-message:visible', 'files.preview_unsupported'],
            ]);
            const options = (await page.locator('#preview-file option').allTextContents()).map((text) => text.trim()).join(' | ');
            if (options !== files.map((file) => file.name).join(' | ')) failures.push(`${pass} ${name}: the preview offers „${options}“`);
            const missing = await page.evaluate(async (names) => {
                const sprite = await (await fetch(window.dms.iconSprite)).text();
                return names.filter((icon) => !sprite.includes(`<symbol id="${icon}"`));
            }, files.map((file) => file.icon));
            if (missing.length > 0) failures.push(`${pass} ${name}: the icon sprite has no symbol ${missing.join(', ')}`);
            if (await page.locator('form.upload').isVisible()) {
                const hint = (await page.locator('form.upload .hint').textContent()) ?? '';
                const absent = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'].filter((type) => !new RegExp(`\\b${type}\\b`).test(hint));
                if (absent.length > 0) failures.push(`${pass} ${name}: the allowed types „${hint.trim()}“ do not name ${absent.join(', ')}`);
            }
            await page.locator('#document-files-panel').evaluate((panel) => panel.scrollIntoView({ block: 'center' }));
        }, 'viewport'],
        ['96-indexace-office-varovani-podvrzeno', (page) => m27Indexing(page, m27Office), true, async (page, pass) => {
            const name = '96-indexace-office-varovani-podvrzeno';
            await page.locator('#indexing-office-note').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const lang = (await page.locator('html').getAttribute('lang')) ?? '';
            const warnings = (await page.locator('.indexing-warnings .soon').allTextContents()).map((text) => text.replace(/\s+/g, ' ').trim());
            const office = m22Translation(lang, 'indexing.warning_office_extensions');
            if (warnings.at(-1) !== office) failures.push(`${pass} ${name}: the last warning is „${warnings.at(-1) ?? ''}“, not the one about the PHP of the Office reader`);
            if (warnings.length > 1) console.log(`${pass} ${name}: the dev instance adds the warnings ${warnings.slice(0, -1).map((text) => `„${text}“`).join(', ')}`);
            if (await page.locator('.indexing-warnings .success').isVisible()) failures.push(`${pass} ${name}: Indexace says all tools are available`);
            await m23Texts(page, pass, name, [
                ['#indexing-office-note', (t) => `${t('indexing.office_note').replace(':attachments', () => String(m27Office.skipped.attachments)).replace(':items', () => String(m27Office.skipped.inbox_items))} ${command}`],
                ['#indexing-office-note code', () => command],
            ]);
        }],
    );
}

// With M28_SCREENS=1 the screens of the parallel processing of attachments (milestone 28): Nastavení → Služby při
// startu with the row Fronta úloh (the choice of attachments processed at the same time on Automaticky, its help, the
// state of the light jobs and two attachment workers under the supervisor, no reminder for systemd or supervisor), Stav
// systému with the section Fronty as the dev instance has it, and the warning that the attachment queue is stuck. The
// row and the stuck queue exist only in the browser: page.route changes the answers of GET /api/admin/services and
// /api/admin/system-status. Anything else but GET is refused.
const m28 = process.env.M28_SCREENS === '1' ? {
    workers: { setting: 'auto', automatic: 2, automatic_source: 'supervisor', effective: 2, running: 2, stopping: 0, error: null },
    stuck: { waiting: 12, oldest_wait_seconds: 1530, minutes: 10 },
    services: undefined, status: null,
} : null;
if (m28) {
    screens.push(
        ['97-nastaveni-fronta-prilohy', (page) => m28Services(page), true, async (page, pass) => {
            const name = '97-nastaveni-fronta-prilohy';
            const row = page.locator('#setting-services .service-row[data-service="queue"]');
            const select = row.locator('#service-queue-workers');
            await select.waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#setting-services > h3', (t) => t('settings.services.title')],
                ['#setting-services .service-row[data-service="queue"] > span.hint', (t) => m28Fill(t('settings.services.workers.state'), { light: 1, attachments: m28.workers.running })],
                ['label[for="service-queue-workers"]', (t) => t('settings.services.workers.label')],
                ['#service-queue-workers-help', (t) => t('settings.services.workers.help')],
            ]);
            if (await select.inputValue() !== 'auto') failures.push(`${pass} ${name}: the choice is ${await select.inputValue()}, not Automaticky`);
            const lang = (await page.locator('html').getAttribute('lang')) ?? '';
            const max = m28.services?.max ?? 4;
            const wanted = [m28Fill(m22Translation(lang, 'settings.services.workers.automatic') ?? '', { count: m28.workers.automatic }), ...Array.from({ length: max }, (_, index) => String(index + 1))].join(' | ');
            const options = (await select.locator('option').allTextContents()).map((text) => text.trim()).join(' | ');
            if (options !== wanted) failures.push(`${pass} ${name}: the choice offers „${options}“, not „${wanted}“`);
            for (const selector of ['#service-queue-workers-reminder', '#service-queue-workers-error', '#services-outdated']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} ${name}: ${selector} is shown`);
            }
            const cut = await select.evaluate((element) => element.scrollWidth > element.clientWidth + 1 || element.getBoundingClientRect().right > element.closest('.form-panel').getBoundingClientRect().right);
            if (cut) failures.push(`${pass} ${name}: the choice is cut or wider than its panel`);
        }, '#setting-services'],
        ['98-stav-systemu-fronty', (page) => m28Status(page, null), true, async (page, pass) => {
            const name = '98-stav-systemu-fronty';
            await page.locator('#system-queues [data-queue="extraction"] dd > span').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const status = m28.status;
            if (status === null || !status.queues) {
                failures.push(`${pass} ${name}: the dev instance answered no queues`);
                return;
            }
            await m28Queues(page, pass, name, status.queues);
            const check = status.checks.find((item) => item.key === 'queue_extraction') ?? null;
            if (check === null) failures.push(`${pass} ${name}: the dev instance has no check queue_extraction`);
            const stuck = check !== null && check.status !== 'ok';
            if (await page.locator('#system-queues-stuck').isVisible() !== stuck) failures.push(`${pass} ${name}: the warning under Přílohy is ${stuck ? 'not shown' : 'shown'} for the check ${check?.status ?? 'missing'}`);
            console.log(`${pass} ${name}: the queues of the dev instance ${JSON.stringify(status.queues)}, check queue_extraction ${check?.status ?? 'missing'}`);
        }],
        ['99-stav-systemu-fronta-stoji-podvrzeno', (page, pass) => m28Status(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '99-stav-systemu-fronta-stoji-podvrzeno';
            await page.locator('#system-queues-stuck').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m28Queues(page, pass, name, m28.status.queues);
            const check = m28.status.checks.find((item) => item.key === 'queue_extraction');
            await m23Texts(page, pass, name, [
                ['#system-queues-stuck', () => `${check.message} ${check.advice}`],
                ['#system-checks tr[data-check="queue_extraction"] .badge', (t) => t('system.statuses.warning')],
                ['#system-checks tr[data-check="queue_extraction"] td:last-child > span', () => check.message],
                ['#system-checks tr[data-check="queue_extraction"] td:last-child .hint', () => check.advice],
                ['#system-counts [data-count="queued_jobs"] dd', () => String(m28.stuck.waiting)],
            ]);
            if (await page.locator('#system-checks tr[data-check="queue_extraction"]').getAttribute('data-check-status') !== 'warning') failures.push(`${pass} ${name}: the check queue_extraction is not a warning`);
        }],
    );
}

// With M29_SCREENS=1 the screens of the archive check (milestone 29): Stav systému with the section Kontrola archivu as
// the dev instance has it, the same section with made-up findings (a missing file, a different size and content, a
// lost thumbnail, an original missing from the incoming archive; the row Archiv an error), Indexace with made-up stuck
// and unprocessed texts and a failure whose file is missing, Nastavení → Noční kontrola archivu as the dev instance has
// it, and the detail of a document of the dev instance whose attachment file is missing. The made-up states exist only
// in the browser: page.route changes the answers of GET /api/admin/archive-check, /api/admin/system-status and
// /api/admin/indexing, and answers HEAD and GET of the attachment file with 410 file_missing before they leave the
// browser. Anything else but GET is refused.
const m29 = process.env.M29_SCREENS === '1' ? { picked: undefined, report: null, settings: null } : null;
if (m29) {
    screens.push(
        ['100-stav-systemu-kontrola-archivu', (page) => m29Status(page, null), true, async (page, pass) => {
            const name = '100-stav-systemu-kontrola-archivu';
            await page.locator('#archive-overview').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#system-archive > h3', (t) => t('system.archive.title'), true],
                ['#archive-last dt', (t) => t('system.archive.last')],
                ['#archive-next dt', (t) => t('system.archive.next_run')],
                ['#archive-run', (t) => t('system.archive.run')],
                ['#archive-thumbnails', (t) => t('system.archive.thumbnails')],
                ['#system-archive [data-archive-row="texts"] dt', (t) => t('system.archive.rows.texts')],
                ['#system-checks tr[data-check="archive_check"] td:first-child', (t) => t('system.areas.archive')],
            ]);
            if (await page.locator('#system-archive').getByText(/[0-9a-f]{2}\/[0-9a-f-]{36}/).count() > 0) failures.push(`${pass} ${name}: the section shows a storage key`);
            const report = m29.report;
            console.log(`${pass} ${name}: the archive check of the dev instance: last ${report?.last ? `${report.last.kind} ${report.last.finished_at} ${JSON.stringify(report.last.totals)}` : 'never'}, running ${report?.running ? report.running.status : 'none'}, findings ${report?.findings?.meta?.total ?? '?'}, texts ${JSON.stringify(report?.texts ?? null)}`);
        }],
        ['101-stav-systemu-kontrola-archivu-nalezy-podvrzeno', (page, pass) => m29Status(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '101-stav-systemu-kontrola-archivu-nalezy-podvrzeno';
            await page.locator('#archive-findings tbody tr').first().waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const findings = m29.report.findings.data;
            const rows = page.locator('#archive-findings tbody tr');
            if (await rows.count() !== findings.length) failures.push(`${pass} ${name}: ${await rows.count()} findings shown, not ${findings.length}`);
            await m23Texts(page, pass, name, [
                ['#system-archive > h3', (t) => t('system.archive.title'), true],
                ['#archive-status', (t) => t('system.statuses.error')],
                ...findings.map((finding, index) => [`#archive-findings tbody tr:nth-of-type(${index + 1}) td:first-child`, (t) => t(`system.archive.kinds.${finding.kind}`)]),
                ...findings.map((finding, index) => [`#archive-findings tbody tr:nth-of-type(${index + 1}) .badge`, (t) => t(`system.archive.severities.${finding.severity}`)]),
                ...findings.map((finding, index) => [`#archive-findings tbody tr:nth-of-type(${index + 1}) a.archive-finding-link`, () => finding.name]),
                ['#system-archive [data-archive-row="files"] dt', (t) => t('system.archive.rows.files')],
                ['#system-archive [data-archive-row="files"] .badge', (t) => t('system.statuses.error')],
                ['#system-archive [data-archive-row="texts"] .archive-row-text', (t) => m28Fill(t('system.archive.texts_text'), { stuck: 2, unprocessed: 1 })],
                ['#system-checks tr[data-check="archive_check"] .badge', (t) => t('system.statuses.error')],
            ]);
            const links = await page.locator('#archive-findings a.archive-finding-link').evaluateAll((items) => items.map((item) => new URL(item.href).pathname));
            const wanted = findings.map((finding) => (finding.document_id !== null ? `/documents/${finding.document_id}` : `/inbox/${finding.inbox_item_id}`));
            if (links.join(' ') !== wanted.join(' ')) failures.push(`${pass} ${name}: the findings link to ${links.join(', ')}, not to ${wanted.join(', ')}`);
            if (await page.locator('#archive-findings tr[data-finding="orphan_files"]').count() > 0) failures.push(`${pass} ${name}: orphan files are listed`);
        }, '#system-archive'],
        ['102-indexace-uvizle-podvrzeno', (page, pass) => m29Indexing(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '102-indexace-uvizle-podvrzeno';
            await page.locator('#indexing-stuck-counts').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#indexing-stuck h3', (t) => t('indexing.stuck.title')],
                ['#indexing-stuck-counts', (t) => m28Fill(t('indexing.stuck.counts'), { attachments: 3, items: 1 })],
                ['#indexing-requeue', (t) => t('indexing.stuck.requeue')],
                ['#indexing-retry-missing', (t) => t('indexing.retry_skips_missing')],
                ['a.archive-check-link', (t) => t('indexing.archive_check')],
            ]);
            if (await page.locator('#indexing-requeue').isDisabled()) failures.push(`${pass} ${name}: the button to requeue is disabled with stuck texts`);
            if (await page.locator('a.archive-check-link:visible').count() !== 1) failures.push(`${pass} ${name}: not exactly one failure links to the archive check`);
        }],
        ['103-nastaveni-nocni-kontrola', (page) => m29Settings(page), true, async (page, pass) => {
            const name = '103-nastaveni-nocni-kontrola';
            await page.locator('#archive-check-time').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const settings = m29.settings;
            if (settings === null) {
                failures.push(`${pass} ${name}: the dev instance answered no settings of the nightly check`);
                return;
            }
            await m23Texts(page, pass, name, [
                ['#setting-archive-check h3', (t) => t('settings.archive_check.title')],
                ['label.inline:has(#archive-check-enabled)', (t) => t('settings.archive_check.enabled'), true],
                ['label[for="archive-check-time"]', (t) => t('settings.archive_check.time')],
                ['#archive-check-zone', (t) => m28Fill(t('settings.archive_check.zone'), { zone: settings.timezone })],
                ['label[for="archive-check-limit"]', (t) => t('settings.archive_check.limit')],
                ['#archive-check-limit option[value="auto"]', (t) => m28Fill(t('settings.archive_check.limit_auto'), { count: settings.limit.automatic_gb })],
            ]);
            if (await page.locator('#archive-check-time').inputValue() !== settings.time) failures.push(`${pass} ${name}: the time is not ${settings.time}`);
            if (await page.locator('#archive-check-enabled').isChecked() !== settings.enabled) failures.push(`${pass} ${name}: the switch is not ${settings.enabled ? 'on' : 'off'}`);
            const services = await page.locator('#setting-archive-check').evaluate((panel) => panel.previousElementSibling?.id ?? '');
            if (services !== 'setting-services') failures.push(`${pass} ${name}: the panel follows #${services}, not Služby při startu`);
            console.log(`${pass} ${name}: the nightly check of the dev instance ${JSON.stringify(settings)}`);
        }, '#setting-archive-check'],
        ['104-detail-soubor-chybi-podvrzeno', (page, pass) => m29Detail(page, pass), true, async (page, pass) => {
            const name = '104-detail-soubor-chybi-podvrzeno';
            const picked = m29.picked;
            const preview = page.locator('#preview-panel .preview-message.error');
            await preview.waitFor({ timeout: 30_000 });
            await page.locator(`tr[data-file="${picked.file}"] .file-actions a.btn`).click();
            await page.locator('#document-error').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#preview-panel .preview-message.error', (t) => t('files.file_missing')],
                ['#document-error', (t) => t('files.file_missing')],
            ]);
            if (await page.locator('body').textContent().then((text) => (text ?? '').includes('"code"'))) failures.push(`${pass} ${name}: the page shows the raw answer`);
        }, 'viewport'],
    );
}

// With M30_SCREENS=1 the screens of the import from email (milestone 30): Import with the section E-mailové schránky
// (two mailboxes that run, one whose login fails with the hint about accented characters, a new one switched off) and
// a failed item from email in Položky Příchozích, the form of a mailbox with a password after Vyzkoušet připojení
// (the screen 107 of the form of Microsoft 365 is gone with its sign-in), Příchozí with the label of the items from
// email, the detail of an item from email (sender, forwarded by, subject, date, mailbox and a preview of a
// made-up scan) and Pravidla zatřídění with a rule on the sender, the subject and the mailbox tried out on a message.
// None of it exists on the dev instance and no mailbox is contacted: page.route changes the answers of GET
// /api/admin/mail-accounts, /api/admin/inbox/status and /api/classification-rules, answers GET /api/inbox,
// /api/inbox/{id} and its file, POST /api/admin/mail-accounts/test and POST /api/classification/test before they leave
// the browser. Only fictional domains (example.test, acme.example). Anything else but GET is refused.
const m30 = process.env.M30_SCREENS === '1' ? { now: Date.now(), type: undefined, meta: null, rules: null, scans: {} } : null;
if (m30) {
    screens.push(
        ['105-import-schranky', (page, pass) => m30Import(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '105-import-schranky';
            const locale = pass.split(' ').pop();
            const accounts = m30Accounts(locale);
            const [invoices, accounting, failing, off] = accounts;
            const failed = m30Failed(locale)[0];
            const row = (account) => `#mailboxes-table tr[data-mailbox="${account.id}"]`;
            await page.locator(row(off)).waitFor({ timeout: 30_000 });
            await page.locator(`#inbox-failed tr[data-item="${failed.id}"]`).waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const shown = await page.locator('#mailboxes-table tbody tr[data-mailbox]').count();
            if (shown !== accounts.length) failures.push(`${pass} ${name}: ${shown} mailboxes listed, not ${accounts.length}`);
            const limits = m30.meta?.limits ?? null;
            if (limits === null) failures.push(`${pass} ${name}: the dev instance answered no limits of the mailboxes`);
            const lastRun = await m30Format(page, 'time', invoices.last_run_at);
            const errorAt = await m30Format(page, 'time', failing.last_error_at);
            const states = ['on', 'on', 'error', 'off'];
            await m23Texts(page, pass, name, [
                ['.content > div > .toolbar h2', (t) => t('inbox.import.title')],
                ['#mailboxes > .toolbar h3', (t) => t('inbox.import.mailboxes.title')],
                ['#mailbox-new', (t) => t('inbox.import.mailboxes.add')],
                ...(limits ? [['#mailbox-limits', (t) => m28Fill(t('inbox.import.mailboxes.limits'), {
                    minutes: limits.fetch_minutes, messages: limits.messages_per_run, attachments: limits.attachments_per_message, depth: limits.mime_depth, attachment_mb: limits.attachment_mb, message_mb: limits.message_mb,
                })]] : []),
                ['#mailboxes-table thead th:nth-child(1)', (t) => t('inbox.import.mailboxes.columns.mailbox')],
                ...accounts.map((account, index) => [`${row(account)} [data-mailbox-state]`, (t) => t(`inbox.import.mailboxes.states.${states[index]}`)]),
                [`${row(invoices)} [data-mailbox-name]`, () => invoices.name],
                [`${row(invoices)} [data-mailbox-last-run]`, (t) => `${lastRun} – ${m28Fill(t('inbox.import.mailboxes.summary'), invoices.last_summary)}`],
                [`${row(accounting)} td:first-child .hint`, () => `${accounting.username} · ${accounting.host}:${accounting.port}`],
                [`${row(failing)} td:first-child .hint`, () => `${failing.username} · ${failing.host}:${failing.port}`],
                [`${row(failing)} [data-mailbox-last-error]`, (t) => m28Fill(t('inbox.import.mailboxes.error_at'), { error: t('inbox.import.mailboxes.errors.login_failed'), time: errorAt })],
                [`${row(failing)} [data-mailbox-hint]`, (t) => t('inbox.import.mailboxes.hints.non_ascii_secret')],
                [`${row(off)} [data-mailbox-last-run]`, (t) => t('inbox.import.mailboxes.never_run')],
                [`${row(invoices)} [data-action="fetch"]`, (t) => t('inbox.import.mailboxes.fetch')],
                [`${row(off)} [data-action="enable"]`, (t) => t('inbox.import.mailboxes.enable')],
                ['#import-items h3', (t) => t('inbox.import.items_part')],
                ['#inbox-failed thead th:nth-child(3)', (t) => t('inbox.import.source')],
                [`#inbox-failed tr[data-item="${failed.id}"] td:nth-child(2) span`, (t) => t(`inbox.errors.${failed.error_code}`)],
                [`#inbox-failed tr[data-item="${failed.id}"] [data-source]`, () => invoices.name],
                [`#inbox-failed tr[data-item="${failed.id}"] [data-origin]`, () => `${failed.source.from.address} · ${failed.source.subject}`],
            ]);
            for (const account of accounts) {
                for (const [action, wanted] of [['fetch', account.enabled], ['disable', account.enabled], ['enable', !account.enabled]]) {
                    if (await page.locator(`${row(account)} [data-action="${action}"]`).isVisible() !== wanted) failures.push(`${pass} ${name}: the button ${action} of ${account.name} is ${wanted ? 'not shown' : 'shown'}`);
                }
            }
            for (const selector of ['#mailbox-error', '#mailbox-scheduler', '#mailbox-fetch-waiting', '#mailboxes-empty', '#mailbox-editor']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} ${name}: ${selector} is shown`);
            }
            if (await page.locator(`#inbox-failed tr[data-item="${failed.id}"] button`).isVisible()) failures.push(`${pass} ${name}: the failed item from email offers Zopakovat`);
            await m30Clean(page, pass, name);
        }],
        ['106-schranka-formular', (page, pass) => m30Import(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '106-schranka-formular';
            const locale = pass.split(' ').pop();
            const account = m30Accounts(locale)[0];
            const folders = m30Folders(locale);
            await m30Edit(page, account);
            await page.locator('#mailbox-test').click();
            await page.locator('#mailbox-test-result.success').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#mailbox-editor h4', (t) => t('inbox.import.mailboxes.edit_title')],
                ['label[for="mailbox-host"]', (t) => t('inbox.import.mailboxes.fields.host')],
                ['label[for="mailbox-username"]', (t) => t('inbox.import.mailboxes.fields.username')],
                ['label[for="mailbox-secret"]', (t) => t('inbox.import.mailboxes.fields.secret')],
                ['#mailbox-secret-state', (t) => t('inbox.import.mailboxes.fields.secret_set')],
                ['#mailbox-test', (t) => t('inbox.import.mailboxes.test')],
                ['#mailbox-test-result', (t) => m28Fill(t('inbox.import.mailboxes.connected'), { folders: folders.join(', ') })],
                ['label[for="mailbox-folder"]', (t) => t('inbox.import.mailboxes.fields.folder')],
                ['#mailbox-after-action legend', (t) => t('inbox.import.mailboxes.fields.after_action')],
                ['label[for="mailbox-processed-folder"]', (t) => t('inbox.import.mailboxes.fields.processed_folder')],
                ['#mailbox-help li:nth-child(1)', (t) => t('inbox.import.mailboxes.help.gmail')],
                ['#mailbox-save', (t) => t('inbox.import.mailboxes.save')],
            ]);
            await m30Values(page, pass, name, [
                ['#mailbox-name', account.name], ['#mailbox-host', account.host], ['#mailbox-encryption', account.encryption], ['#mailbox-port', String(account.port)],
                ['#mailbox-username', account.username], ['#mailbox-secret', ''], ['#mailbox-folder', account.folder], ['#mailbox-processed-folder', ''],
            ]);
            if (!(await page.locator('#mailbox-after-move').isChecked())) failures.push(`${pass} ${name}: Po zpracování is not Přesunout do složky`);
            if (await page.locator('#mailbox-secret').getAttribute('placeholder') === '') failures.push(`${pass} ${name}: the password field does not show that a password is set`);
            if (await page.locator('#mailbox-secret').getAttribute('autocomplete') !== 'new-password') failures.push(`${pass} ${name}: the password field may be filled in by the browser`);
            const options = await page.locator('#mailbox-folders option').evaluateAll((items) => items.map((item) => item.value).join(' | '));
            if (options !== folders.join(' | ')) failures.push(`${pass} ${name}: the folders offered are „${options}“`);
            for (const [selector, wanted] of [['#mailbox-server', true], ['#mailbox-form-error', false], ['#mailbox-test-hint', false]]) {
                if (await page.locator(selector).isVisible() !== wanted) failures.push(`${pass} ${name}: ${selector} is ${wanted ? 'not shown' : 'shown'}`);
            }
            await m30Clean(page, pass, name);
        }, '#mailbox-editor'],
        ['108-prichozi-e-mail', (page, pass) => m30Inbox(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '108-prichozi-e-mail';
            const lang = pass.split(' ').pop();
            const items = m30Items(lang, m30.type);
            await page.locator(`#inbox-table tr[data-item="${items.at(-1).id}"]`).waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const shown = await page.locator('#inbox-table tbody tr[data-item]').count();
            if (shown !== items.length) failures.push(`${pass} ${name}: ${shown} items listed, not ${items.length}`);
            const text = (key) => m22Translation(lang, key) ?? '';
            for (const item of items) {
                const chip = page.locator(`#inbox-table tr[data-item="${item.id}"] [data-source-label]`);
                if (item.source.kind !== 'mail') {
                    if (await chip.isVisible()) failures.push(`${pass} ${name}: the item from the folder ${item.original_name} has the label of email`);
                    continue;
                }
                const label = m28Fill(text('inbox.source.label'), { details: [item.source.from.address, item.source.subject].join(' · ') });
                const shownLabel = ((await chip.textContent()) ?? '').replace(/\s+/g, ' ').trim();
                if (shownLabel !== label) failures.push(`${pass} ${name}: the label of ${item.original_name} is „${shownLabel}“, not „${label}“`);
                const title = [label, m28Fill(text('inbox.source.mailbox_title'), { name: item.source.mailbox.name })].join('\n');
                if (await chip.getAttribute('title') !== title) failures.push(`${pass} ${name}: the title of the label of ${item.original_name} is „${await chip.getAttribute('title')}“`);
                const icon = (await chip.locator('use').getAttribute('href')) ?? '';
                if (!icon.endsWith('#mail')) failures.push(`${pass} ${name}: the label of ${item.original_name} has the icon ${icon}, not mail`);
                const outside = await chip.evaluate((element) => element.getBoundingClientRect().right > element.closest('td').getBoundingClientRect().right + 0.5);
                if (outside) failures.push(`${pass} ${name}: the label of ${item.original_name} reaches out of its cell`);
            }
            await m23Texts(page, pass, name, [
                ['.content > div > .toolbar h2', (t) => t('inbox.title')],
                ['#inbox-table thead th:nth-child(1)', (t) => t('inbox.file_name')],
                ...(m30.type ? [[`#inbox-table tr[data-item="${items[0].id}"] .suggestion-chip`, (t) => m28Fill(t('classification.suggestion.type_badge'), { type: m30.type.name })]] : []),
                [`#inbox-table tr[data-item="${items[2].id}"] td:nth-child(5)`, () => items[2].assigned_to.name],
            ]);
            await m30Clean(page, pass, name);
        }],
        ['109-detail-polozky-e-mail', (page, pass) => m30Detail(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '109-detail-polozky-e-mail';
            const lang = pass.split(' ').pop();
            const item = m30Items(lang, m30.type)[0];
            await page.locator('#inbox-mail-sender').waitFor({ timeout: 30_000 });
            await page.locator('#preview-image').waitFor({ state: 'visible', timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const date = await m30Format(page, 'time', item.source.date);
            await m23Texts(page, pass, name, [
                ['.content > div > .toolbar h2', () => item.original_name],
                ['#inbox-mail-sender', () => `${item.source.from.name} <${item.source.from.address}>`],
                ['#inbox-mail-forwarded', () => item.source.forwarded_by],
                ['#inbox-mail-subject', () => item.source.subject],
                ['#inbox-mail-date', () => date],
                ['#inbox-mail-mailbox', () => item.source.mailbox.name],
            ]);
            const labels = await page.locator('#inbox-details dt').evaluateAll((items) => items.filter((dt) => dt.offsetParent !== null).map((dt) => dt.textContent.replace(/\s+/g, ' ').trim()));
            const wanted = ['sender', 'forwarded_by', 'subject', 'date', 'mailbox'].map((key) => m22Translation(lang, `inbox.source.${key}`));
            const from = labels.indexOf(wanted[0]);
            if (from < 0 || labels.slice(from, from + wanted.length).join(' | ') !== wanted.join(' | ')) failures.push(`${pass} ${name}: the details show „${labels.join(' | ')}“, not the rows ${wanted.join(', ')} together`);
            const drawn = await page.locator('#preview-image').evaluate((image) => image.complete && image.naturalWidth > 0);
            if (!drawn) failures.push(`${pass} ${name}: the preview of the scan is not drawn`);
            if (await page.locator('#inbox-details [x-show="item.permissions.retry"]').isVisible()) failures.push(`${pass} ${name}: the item from email offers Zopakovat`);
            console.log(`${pass} ${name}: the suggestion by the rule is ${await page.locator('#suggestion-notice').isVisible() ? 'shown' : 'not shown (classification off or no type)'}`);
            await m30Clean(page, pass, name);
        }, 'viewport'],
        ['110-pravidla-odesilatel', (page, pass) => m30Rules(page, pass), true, async (page, pass) => {
            const name = '110-pravidla-odesilatel';
            const lang = pass.split(' ').pop();
            const rule = m30Rule(lang, m30.type);
            const sample = m30Sample(lang);
            const row = page.locator(`#rules-table tr[data-rule="${rule.id}"]`);
            await row.waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await row.locator('button.small:not(.secondary):not(.danger)').click();
            await page.locator('#rule-editor .condition').nth(rule.conditions.length - 1).waitFor({ timeout: 30_000 });
            await page.locator('#test-sender').fill(sample.sender);
            await page.locator('#test-subject').fill(sample.subject);
            await page.locator('#test-mailbox').fill(sample.mailbox);
            await page.locator('#test-run').click();
            await page.locator('#test-result').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const sources = await page.locator('#rule-editor .condition select:first-of-type').evaluateAll((selects) => selects.map((select) => select.value).join(' '));
            if (sources !== rule.conditions.map((condition) => condition.source).join(' ')) failures.push(`${pass} ${name}: the conditions have the sources ${sources}`);
            await m23Texts(page, pass, name, [
                ['#rule-editor h3', (t) => t('classification.edit_rule')],
                ...rule.conditions.map((condition, index) => [`#rule-editor .condition[data-condition="${index}"] select:first-of-type option:checked`, (t) => t(`classification.sources.${condition.source}`)]),
                ...rule.conditions.map((condition, index) => [`#rule-editor .condition[data-condition="${index}"] [data-source-hint]`, (t) => t(`classification.source_hints.${condition.source}`)]),
                ['#rules-help-sender', (t) => t('classification.help.sender')],
                ['label[for="test-sender"]', (t) => t('classification.test.sender')],
                ['label[for="test-subject"]', (t) => t('classification.test.subject')],
                ['label[for="test-mailbox"]', (t) => t('classification.test.mailbox')],
                ['#rule-test > p.hint:last-of-type', (t) => t('classification.test.mail_hint')],
                ['#test-winner span', () => rule.name],
                ['#test-result tr.winner td:first-child', () => rule.name],
                ['#test-result tr.winner td:nth-child(2) > span:first-child', (t) => t('classification.test.outcomes.matched')],
            ]);
            await m30Values(page, pass, name, [['#rule-name', rule.name], ['#rule-type', String(rule.document_type.id)], ['#test-sender', sample.sender]]);
            const values = await page.locator('#rule-editor .condition textarea').evaluateAll((areas) => areas.map((area) => area.value));
            if (values.join('|') !== rule.conditions.map((condition) => condition.value).join('|')) failures.push(`${pass} ${name}: the values of the conditions are ${JSON.stringify(values)}`);
            if (await page.locator('#test-sender').getAttribute('placeholder') !== m22Translation(lang, 'classification.test.sender_placeholder')) failures.push(`${pass} ${name}: the placeholder of Odesílatel is not the one of the language file`);
            await m30Clean(page, pass, name);
        }],
    );
}

// With M31_SCREENS=1 the screens of the bulk changes (milestone 31) for a document type of the dev instance picked
// through the API at run time (the one with most documents, at least 3, not of a scenario run): the Dokumenty list of
// the type with its page ticked and the bar of the selection (111), the dialog of a change of the department with a
// made-up preview of the ticked documents (112), a made-up change in the queue with its progress in the strip and in
// the dialog (113), the dialog Hromadné změny with made-up last changes (114), the history of a document of the type
// with two made-up events, of a change and of its undo (115), and Nastavení with the panel Hromadné změny as the dev
// instance has it (116). Nothing is changed and no bulk change runs: page.route changes the answers of GET
// /api/document-batches and /api/documents/{id}/history and answers GET /api/document-batches/{id} and POST
// /api/document-batches/preview before they leave the browser. Anything else but GET is refused.
const m31 = process.env.M31_SCREENS === '1' ? { now: Date.now(), picked: undefined, meta: null, settings: null } : null;
if (m31) {
    screens.push(
        ['111-dokumenty-vyber', (page, pass) => m31List(page, pass, '111-dokumenty-vyber'), true, async (page, pass) => {
            const name = '111-dokumenty-vyber';
            const { type } = m31.picked;
            const { items, ticked } = await m31Tick(page);
            const all = ticked.length === items.length && type.total > items.length && type.total <= (m31.meta?.limit ?? Infinity);
            await m23Texts(page, pass, name, [
                ['#documents-batches', (t) => t('document_batches.ui.button')],
                ['#documents-batch-count', (t) => m28Fill(t('document_batches.ui.selected'), { count: ticked.length })],
                ['#documents-batch-clear', (t) => t('document_batches.ui.clear')],
                ['#documents-batch-department', (t) => t('document_batches.ui.action_department')],
                ['#documents-batch-field', (t) => t('document_batches.ui.action_field')],
                ...(all ? [['#documents-batch-all', (t) => m28Choice(t('document_batches.ui.select_all'), type.total)]] : []),
            ]);
            const lang = pass.split(' ').pop();
            if (await page.locator('#documents-select-page').getAttribute('aria-label') !== m22Translation(lang, 'document_batches.ui.select_page')) failures.push(`${pass} ${name}: the checkbox of the page has another label`);
            const label = m28Fill(m22Translation(lang, 'document_batches.ui.select_document') ?? '', { name: items[0].name });
            if (await page.locator(`table.documents-table input.batch-pick[data-document="${items[0].id}"]`).getAttribute('aria-label') !== label) failures.push(`${pass} ${name}: the checkbox of a document is not labelled „${label}“`);
            if (await page.locator('#documents-batch-all').isVisible() !== all) failures.push(`${pass} ${name}: Vybrat všech N podle filtru is ${all ? 'not shown' : 'shown'} (${type.total} documents, ${items.length} on the page, limit ${m31.meta?.limit ?? '?'})`);
            const checked = await page.locator('table.documents-table input.batch-pick:checked').count();
            if (checked !== ticked.length) failures.push(`${pass} ${name}: ${checked} documents ticked, not ${ticked.length}`);
            if (await page.locator('#documents-batch-field').isDisabled()) failures.push(`${pass} ${name}: Změnit hodnotu pole is disabled in the list of one type`);
            console.log(`${pass} ${name}: type #${type.id} ${type.name} with ${type.total} documents, ${ticked.length} ticked, limit ${m31.meta?.limit ?? '?'}`);
            await m30Clean(page, pass, name);
        }, 'viewport'],
        ['112-hromadna-zmena-nahled', (page, pass) => m31List(page, pass, '112-hromadna-zmena-nahled'), true, async (page, pass) => {
            const name = '112-hromadna-zmena-nahled';
            const { ticked } = await m31Tick(page);
            const preview = m31Preview(ticked);
            await page.route(/\/api\/document-batches\/preview(\?.*)?$/, (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: preview }) }) : route.fallback()));
            await page.locator('#documents-batch-department').click();
            const select = page.locator('#batch-department');
            await select.waitFor({ timeout: 30_000 });
            const department = m31.picked.department;
            if (department !== null) await select.selectOption(String(department.id));
            else await select.selectOption({ index: 1 });
            await page.locator('#batch-dialog-dry-run').click();
            await page.locator('#batch-preview-counts').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const skipped = ticked.length - preview.change;
            await m23Texts(page, pass, name, [
                ['#batch-dialog-title', (t) => t('document_batches.ui.action_department')],
                ['#batch-dialog-scope', (t) => m28Fill(t('document_batches.ui.selected'), { count: m28Choice(t('document_batches.ui.documents'), ticked.length) })],
                ['#batch-preview-counts [data-count="change"]', (t) => m28Fill(t('document_batches.ui.will_change'), { count: preview.change })],
                ['#batch-preview-counts [data-count="skipped"]', (t) => m28Fill(t('document_batches.ui.will_skip'), { count: skipped })],
                ...Object.entries(preview.skipped).map(([reason, count]) => [`#batch-preview-reasons [data-reason="${reason}"]`, (t) => `${t(`document_batches.reasons.${reason}`)}: ${count}`]),
                ...preview.samples.skipped.map((doc) => [`#batch-preview-skipped li[data-document="${doc.id}"] .hint`, (t) => t(`document_batches.reasons.${doc.reason}`)]),
                ['#batch-dialog-confirm', (t) => t('common.confirm')],
            ]);
            const names = await page.locator('#batch-preview-change li .related-name').allTextContents();
            if (names.map((text) => text.trim()).join(' | ') !== preview.samples.change.map((doc) => doc.name).join(' | ')) failures.push(`${pass} ${name}: the documents to change are „${names.join(' | ')}“`);
            if (await page.locator('#batch-dialog table, #batch-dialog thead, #batch-dialog tbody').count() > 0) failures.push(`${pass} ${name}: the dialog renders a table`);
            if (await page.locator('#batch-dialog-confirm').isDisabled()) failures.push(`${pass} ${name}: Potvrdit is disabled`);
            await m30Clean(page, pass, name);
        }, '#batch-dialog'],
        ['113-hromadna-zmena-prubeh', (page, pass) => m31Progress(page, pass, '113-hromadna-zmena-prubeh'), true, async (page, pass) => {
            const name = '113-hromadna-zmena-prubeh';
            const change = m31Running(pass.split(' ').pop());
            const progress = (t) => m28Fill(t('document_batches.ui.progress'), { processed: change.processed, total: change.total });
            await page.locator('#documents-batch-progress[data-status="running"]').waitFor({ timeout: 30_000 });
            await page.locator('#documents-batch-progress-details').click();
            await page.locator('#batch-state-text').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#documents-batch-progress-summary', () => change.summary],
                ['#documents-batch-progress-state', progress],
                ['#documents-batch-progress-stop', (t) => t('document_batches.ui.stop')],
                ['#documents-batch-progress-details', (t) => t('document_batches.ui.details')],
                ['#batch-dialog-summary', () => change.summary],
                ['#batch-state-text', progress],
                ['#batch-dialog-stop', (t) => t('document_batches.ui.stop')],
            ]);
            for (const bar of ['#documents-batch-progress-bar', '#batch-state-bar']) {
                const shown = [await page.locator(bar).getAttribute('value'), await page.locator(bar).getAttribute('max')];
                if (shown.join('/') !== `${change.processed}/${change.total}`) failures.push(`${pass} ${name}: ${bar} shows ${shown.join(' of ')}`);
            }
            for (const selector of ['#documents-batch-progress-worker', '#batch-state-worker', '#batch-dialog-undo', '#documents-batch-progress-close']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} ${name}: ${selector} is shown while the change runs with a working queue`);
            }
            await m30Clean(page, pass, name);
        }, 'viewport'],
        ['114-hromadne-zmeny-seznam', (page, pass) => m31History(page, pass, '114-hromadne-zmeny-seznam'), true, async (page, pass) => {
            const name = '114-hromadne-zmeny-seznam';
            const changes = m31Changes(pass.split(' ').pop());
            await page.locator('#documents-batches').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await page.locator('#documents-batches').click();
            await page.locator(`#batches-list li.batch-change[data-batch="${changes.at(-1).id}"]`).waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const shown = await page.locator('#batches-list li.batch-change').count();
            if (shown !== changes.length) failures.push(`${pass} ${name}: ${shown} changes listed, not ${changes.length}`);
            const counts = (t, change) => [
                m28Fill(t(change.undo_of ? 'document_batches.ui.undone_count' : 'document_batches.ui.changed'), { count: change.counts.changed }),
                m28Fill(t('document_batches.ui.unchanged_count'), { count: change.counts.unchanged }),
                m28Fill(t('document_batches.ui.skipped_count'), { count: Object.values(change.counts.skipped).reduce((sum, count) => sum + count, 0) }),
            ].join(' · ');
            const row = (change) => `#batches-list li.batch-change[data-batch="${change.id}"]`;
            await m23Texts(page, pass, name, [
                ['#batches-dialog-title', (t) => t('document_batches.ui.list_title')],
                ['#batches-dialog-hint', (t) => t(m31.picked.me.admin ? 'document_batches.ui.list_hint_admin' : 'document_batches.ui.list_hint')],
                ...changes.map((change) => [`${row(change)} .related-name`, () => change.summary]),
                ...changes.map((change) => [`${row(change)} .batch-status`, (t) => t(`document_batches.ui.statuses.${change.status}`)]),
                ...changes.map((change) => [`${row(change)} .batch-change-counts`, (t) => counts(t, change)]),
                ...(m31.picked.me.admin ? changes.map((change) => [`${row(change)} .batch-change-meta span`, (t) => `· ${m28Fill(t('document_batches.ui.author'), { name: change.user.name })}`]) : []),
                ...changes.filter((change) => change.undone_by !== null).map((change) => [`${row(change)} .batch-status >> nth=1`, (t) => t('document_batches.ui.undone')]),
                ...changes.filter((change) => change.can_undo).map((change) => [`${row(change)} .batch-change-undo`, (t) => t('document_batches.ui.undo')]),
                ['#batches-dialog-close', (t) => t('document_batches.ui.close')],
            ]);
            for (const change of changes) {
                const skipped = Object.keys(change.counts.skipped).length > 0;
                for (const [selector, wanted] of [['.batch-change-undo', change.can_undo], ['.batch-change-skipped', skipped], ['.batch-change-stop', false], ['.batch-change-details', true]]) {
                    if (await page.locator(`${row(change)} ${selector}`).isVisible() !== wanted) failures.push(`${pass} ${name}: ${selector} of the change ${change.id} is ${wanted ? 'not shown' : 'shown'}`);
                }
            }
            if (await page.locator('#batches-dialog table, #batches-dialog thead, #batches-dialog tbody').count() > 0) failures.push(`${pass} ${name}: the dialog renders a table`);
            await m30Clean(page, pass, name);
        }, '#batches-dialog'],
        ['115-historie-hromadna-zmena', (page, pass) => m31Timeline(page, pass, '115-historie-hromadna-zmena'), true, async (page, pass) => {
            const name = '115-historie-hromadna-zmena';
            const events = m31Events(pass.split(' ').pop());
            const [undo, change] = events;
            await page.locator(`#history-panel .batch-chip[data-batch="${undo.batch.id}"]`).waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            await m23Texts(page, pass, name, [
                ['#history-panel h3', (t) => t('audit.history')],
                [`#history-panel .batch-chip[data-batch="${undo.batch.id}"]`, (t) => t('document_batches.ui.label_undo')],
                [`#history-panel .batch-chip[data-batch="${change.batch.id}"]`, (t) => t('document_batches.ui.label')],
                ['#history-panel li[data-event] .timeline-text', () => undo.sentence],
            ]);
            for (const event of events) {
                const chip = page.locator(`#history-panel .batch-chip[data-batch="${event.batch.id}"]`);
                const outside = await chip.evaluate((element) => element.getBoundingClientRect().right > element.closest('li').getBoundingClientRect().right + 0.5);
                if (outside) failures.push(`${pass} ${name}: the label of the change ${event.batch.id} reaches out of its row`);
            }
            await m30Clean(page, pass, name);
        }, '#history-panel'],
        ['116-nastaveni-hromadne-zmeny', (page) => m31Settings(page), true, async (page, pass) => {
            const name = '116-nastaveni-hromadne-zmeny';
            await page.locator('#document-batches-limit').waitFor({ timeout: 30_000 });
            await page.waitForLoadState('networkidle');
            const settings = m31.settings;
            if (settings === null) {
                failures.push(`${pass} ${name}: the dev instance answered no limit of the bulk changes`);
                return;
            }
            await m23Texts(page, pass, name, [
                ['#setting-document-batches h3', (t) => t('settings.document_batches.title')],
                ['#setting-document-batches > p.hint', (t) => t('settings.document_batches.intro')],
                ['label[for="document-batches-limit"]', (t) => t('settings.document_batches.limit')],
                ['#document-batches-limit-help', (t) => m28Fill(t('settings.document_batches.limit_help'), { max: settings.max, default: settings.default })],
            ]);
            if (await page.locator('#document-batches-limit').inputValue() !== String(settings.limit)) failures.push(`${pass} ${name}: the limit is not ${settings.limit}`);
            const before = await page.locator('#setting-document-batches').evaluate((panel) => panel.previousElementSibling?.id ?? '');
            if (before !== 'setting-archive-check') failures.push(`${pass} ${name}: the panel follows #${before}, not Noční kontrola archivu`);
            console.log(`${pass} ${name}: the limit of the dev instance ${JSON.stringify(settings)}`);
        }, '#setting-document-batches'],
    );
}

const m32 = process.env.M32_SCREENS === '1' ? { picked: undefined, faked: false } : null;
if (m32) {
    screens.push(
        ['117-prilohy-pole', (page, pass) => m32Detail(page, pass, '117-prilohy-pole'), true, async (page, pass) => {
            const name = '117-prilohy-pole';
            await m32Box(page);
            await m23Texts(page, pass, name, [
                ['#upload-box .upload-box-text', (t) => t('files.drop_here')],
                ['#upload-choose', (t) => t('files.choose')],
                ['form.upload button[type="submit"]', (t) => t('files.upload')],
            ]);
            if (!((await page.locator('#upload-box use').getAttribute('href')) ?? '').endsWith('#file_upload')) failures.push(`${pass} ${name}: the box has not the icon file_upload`);
            if (await page.locator('#upload-box').getAttribute('data-drag') !== null) failures.push(`${pass} ${name}: the box is highlighted without dragging`);
            if (await page.locator('#upload-list').isVisible()) failures.push(`${pass} ${name}: the list is shown while empty`);
            const accept = (await page.locator('#upload-files').getAttribute('accept')) ?? '';
            if (!/^\.[a-z0-9]+(,\.[a-z0-9]+)*$/.test(accept)) failures.push(`${pass} ${name}: the input accepts „${accept}“`);
            const hint = ((await page.locator('form.upload .hint').textContent()) ?? '').trim();
            const absent = accept.split(',').map((type) => type.slice(1)).filter((type) => type !== 'jpeg' && !new RegExp(`\\b${type}\\b`).test(hint));
            if (absent.length > 0) failures.push(`${pass} ${name}: the hint „${hint}“ does not name ${absent.join(', ')}`);
            await m30Clean(page, pass, name);
        }, '#document-files-panel'],
        ['118-prilohy-tazeni', (page, pass) => m32Detail(page, pass, '118-prilohy-tazeni'), true, async (page, pass) => {
            const name = '118-prilohy-tazeni';
            await m32Box(page);
            const files = [m32File('smlouva.pdf', 'application/pdf', 'sample.pdf')];
            const page1 = await m32Drag(page, 'h2', ['dragenter'], files);
            const highlighted = await page.locator('#upload-box').getAttribute('data-drag');
            const style = await page.locator('#upload-box').evaluate((box) => getComputedStyle(box).borderStyle);
            const box = await m32Drag(page, '#upload-box .upload-box-text', ['dragover'], files);
            if (page1.join() !== 'false' || highlighted !== 'page' || style !== 'dashed') failures.push(`${pass} ${name}: dragging over the page gives ${highlighted} with a ${style} border`);
            if (box.join() !== 'false' || await page.locator('#upload-box').getAttribute('data-drag') !== 'box') failures.push(`${pass} ${name}: dragging over the box does not highlight it as the target`);
            const target = await page.locator('#upload-box').evaluate((element) => getComputedStyle(element).borderStyle);
            if (target !== 'solid') failures.push(`${pass} ${name}: the box under the files has a ${target} border`);
            if (await page.locator('#upload-list li').count() !== 0) failures.push(`${pass} ${name}: dragging added a file to the list`);
            await m30Clean(page, pass, name);
        }, '#document-files-panel'],
        ['119-prilohy-seznam', (page, pass) => m32Detail(page, pass, '119-prilohy-seznam'), true, async (page, pass) => {
            const name = '119-prilohy-seznam';
            const lang = pass.split(' ').pop();
            await m32Box(page);
            const names = lang === 'cs' ? ['smlouva-o-dilo.pdf', 'podpis.png', 'poznamky.txt'] : ['service-agreement.pdf', 'signature.png', 'notes.txt'];
            const files = [m32File(names[0], 'application/pdf', 'sample.pdf'), m32File(names[1], 'image/png', 'sample.png'), m32File(names[2], 'text/plain', 'sample.txt'), m32File('program.exe', 'application/octet-stream', 'program.exe')];
            await m32Drag(page, '#upload-box .upload-box-text', ['dragenter', 'dragover', 'drop'], files);
            await page.locator('#upload-list li').nth(3).waitFor({ timeout: 30_000 });
            const ready = await page.locator('#upload-list li').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-state')));
            if (ready.join() !== 'ready,ready,ready,rejected') failures.push(`${pass} ${name}: the dropped files are ${ready.join(', ')}`);
            await page.evaluate(() => {
                const view = window.Alpine.$data(document.getElementById('upload-box'));
                const [first, second, third] = view.up.items;
                Object.assign(first, { state: 'done', percent: 100 });
                Object.assign(second, { state: 'uploading', percent: 45 });
                Object.assign(third, { state: 'waiting' });
                view.up.busy = true;
            });
            await page.locator('#upload-list li[data-state="uploading"] progress').waitFor({ timeout: 30_000 });
            await m23Texts(page, pass, name, [
                ['#upload-list li:nth-of-type(1) .upload-item-state', (t) => t('files.states.done')],
                ['#upload-list li:nth-of-type(2) .upload-item-state', (t) => m28Fill(t('files.states.uploading'), { percent: 45 })],
                ['#upload-list li:nth-of-type(3) .upload-item-state', (t) => t('files.states.waiting')],
                ['#upload-list li:nth-of-type(4) .upload-item-state', (t) => t('files.states.error')],
                ['#upload-list li:nth-of-type(4) .field-error', (t) => `${m28Fill(t('files.upload_failed'), { name: 'program.exe' })} ${t('validation.file_type_not_allowed')}`],
                ['form.upload button[type="submit"]', (t) => t('files.uploading')],
            ]);
            const bar = await page.locator('#upload-list li:nth-of-type(2) progress').evaluate((progress) => [progress.value, progress.max, progress.position]);
            if (bar.join('/') !== '45/100/0.45') failures.push(`${pass} ${name}: the progress shows ${bar.join('/')}`);
            if (!(await page.locator('form.upload button[type="submit"]').isDisabled())) failures.push(`${pass} ${name}: Nahrát is enabled while uploading`);
            const removable = await page.locator('#upload-list li').evaluateAll((rows) => rows.map((row) => getComputedStyle(row.querySelector('.upload-remove')).display !== 'none'));
            if (removable.join() !== 'false,false,true,true') failures.push(`${pass} ${name}: the cross is shown at ${removable.join(', ')}`);
            if (await page.locator('#upload-list .upload-retry:visible').count() !== 0) failures.push(`${pass} ${name}: Zkusit znovu is offered`);
            if (await page.locator('#upload-list').evaluate((list) => list.tagName !== 'UL' || list.querySelector('table, tr') !== null)) failures.push(`${pass} ${name}: the list is no ul or holds a table`);
            if (await page.locator('form.upload .field-error').count() !== 1) failures.push(`${pass} ${name}: the reason of program.exe is shown more than once`);
            console.log(`${pass} ${name}: made-up states of the queue in the browser only (done, uploading 45 %, waiting), program.exe refused by the check before sending`);
            await m30Clean(page, pass, name);
        }, '#document-files-panel'],
        ['120-novy-doklad-prilohy', (page) => m22Open(page, '/documents/create', 32), true, async (page, pass) => {
            const name = '120-novy-doklad-prilohy';
            const lang = pass.split(' ').pop();
            await m32Box(page);
            const type = page.locator('#document-type');
            if (await type.locator('option').count() > 1) await type.selectOption({ index: 1 });
            const department = page.locator('#document-department');
            if (await department.locator('option').count() > 1) await department.selectOption({ index: 1 });
            await page.locator('#document-name').fill(lang === 'cs' ? 'Smlouva o dílo – ukázka' : 'Service agreement – sample');
            await page.waitForLoadState('networkidle');
            const names = lang === 'cs' ? ['smlouva-o-dilo.pdf', 'podpis.png'] : ['service-agreement.pdf', 'signature.png'];
            await m32Drag(page, '#upload-box .upload-box-text', ['dragenter', 'dragover', 'drop'], [m32File(names[0], 'application/pdf', 'sample.pdf'), m32File(names[1], 'image/png', 'sample.png'), m32File('program.exe', 'application/octet-stream', 'program.exe')]);
            const pasted = await page.evaluate((file) => {
                const data = new DataTransfer();
                data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
                return document.body.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: data }));
            }, m32File('image.png', 'image/png', 'sample.png'));
            await page.locator('#upload-list li').nth(3).waitFor({ timeout: 30_000 });
            const shown = await page.locator('#upload-list .upload-item-name').allTextContents();
            if (pasted || shown.length !== 4 || !/^pasted-\d{4}-\d{2}-\d{2}-\d{6}\.png$/.test(shown[3] ?? '')) failures.push(`${pass} ${name}: the pasted screenshot is listed as „${shown[3] ?? ''}“`);
            await m23Texts(page, pass, name, [
                ['#upload-box .upload-box-text', (t) => t('files.drop_here')],
                ['#upload-choose', (t) => t('files.choose')],
                ['#upload-list li:nth-of-type(1) .upload-item-state', (t) => t('files.states.ready')],
                ['#upload-list li:nth-of-type(2) .upload-item-state', (t) => t('files.states.ready')],
                ['#upload-list li:nth-of-type(3) .upload-item-state', (t) => t('files.states.error')],
                ['#upload-list li:nth-of-type(4) .upload-item-state', (t) => t('files.states.ready')],
                ['#upload-list li:nth-of-type(3) .field-error', (t) => `${m28Fill(t('files.upload_failed'), { name: 'program.exe' })} ${t('validation.file_type_not_allowed')}`],
                ['#upload-live', (t) => m28Fill(t('files.pasted'), { names: shown[3] ?? '' })],
                ['form:has(#document-name) > button[type="submit"]', (t) => t('common.save')],
            ]);
            if (await page.locator('form.upload').count() !== 0 || await page.locator('.upload button').filter({ hasText: /nahr[aá]t|upload/i }).count() !== 0) failures.push(`${pass} ${name}: the form has an own upload button`);
            if (!(await page.locator('form:has(#document-name) > button[type="submit"]').isVisible()) || await page.locator('.error:visible').count() !== 0) failures.push(`${pass} ${name}: Uložit is hidden or an error is shown before saving`);
            const accept = (await page.locator('#document-files').getAttribute('accept')) ?? '';
            if (!accept.startsWith('.')) failures.push(`${pass} ${name}: #document-files accepts „${accept}“`);
            await m30Clean(page, pass, name);
        }, ['.form-panel:has(#upload-box)', 'form:has(#document-name) > button[type="submit"]']],
    );
}

// With M33_SCREENS=1 the screens of the Microsoft 365 sign-in of a mailbox (milestone 33): Import with the form of a new
// mailbox of Microsoft 365 (the sign-in method, the IDs of the application and of the directory taken from the last
// mailbox, the redirect URI copied with Kopírovat, the three steps), the rows Nepřipojeno, Připojeno jako …, a shared
// mailbox read on behalf of an account and Je potřeba znovu připojit with its hint, the result of the return
// (connected, connected but switched off, an error with its AADSTS code and Připojit znovu), the warnings of another
// address than APP_URL and of an APP_URL without https, and the card of Přehled for one and for three mailboxes that do
// not fetch. None of it exists on the dev instance (-podvrzeno) and nothing signs in: page.route changes the answers of
// GET /api/admin/mail-accounts (made-up mailboxes of firma.example, the meta of the dev instance kept or changed for the
// warnings) and of GET /api/me before they leave the browser; the result of the return comes from the address
// (/inbox/import?ms_result=…), which the page only reads. Microsoft and the test server imapkit are never contacted.
// Anything else but GET is refused.
const m33 = process.env.M33_SCREENS === '1' ? {
    now: Date.now(), meta: null, ids: { invoices: 9_330_001, shared: 9_330_002, expired: 9_330_003, fresh: 9_330_004, password: 9_330_005 },
} : null;
if (m33) {
    const { ids } = m33;
    const other = { app_origin: 'https://contexico.firma.example', redirect_uri: 'https://contexico.firma.example/inbox/import/microsoft', redirect_allowed: true };
    const plain = { app_origin: 'http://contexico.firma.example', redirect_uri: 'http://contexico.firma.example/inbox/import/microsoft', redirect_allowed: false };
    const key = (path) => (t) => t(`inbox.import.mailboxes.${path}`);
    const row = (id) => `#mailboxes-table tr[data-mailbox="${id}"]`;
    const result = async (page, pass, name, kind) => {
        const box = page.locator('#mailbox-ms-result [data-result]');
        await box.waitFor({ timeout: 30_000 });
        if (await box.getAttribute('data-result') !== kind) failures.push(`${pass} ${name}: the result of the return is ${await box.getAttribute('data-result')}, not ${kind}`);
        const wanted = { connected: 'success', connected_off: 'soon', error: 'error' }[kind];
        if (await box.getAttribute('class') !== wanted) failures.push(`${pass} ${name}: the result of the return has the class „${await box.getAttribute('class')}“, not ${wanted}`);
        const live = page.locator('#mailbox-ms-result');
        if (await live.getAttribute('role') !== 'status' || await live.getAttribute('aria-live') !== 'polite') failures.push(`${pass} ${name}: the result of the return is not announced (role status, aria-live polite)`);
        const search = new URL(page.url()).search;
        if (search !== '') failures.push(`${pass} ${name}: the address still has the parameters of the return (${search})`);
    };
    const connectDisabled = async (page, pass, name, locale, wanted) => {
        for (const account of m33Accounts(locale).filter((item) => item.auth === 'microsoft')) {
            if (await page.locator(`${row(account.id)} [data-action="connect"]`).isDisabled() !== wanted) failures.push(`${pass} ${name}: the button Připojit of ${account.name} is ${wanted ? 'enabled' : 'disabled'}`);
        }
    };
    screens.push(
        ['121-import-microsoft-formular-podvrzeno', async (page, pass) => {
            await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: new URL(baseURL).origin });
            return m33Import(page, pass.split(' ').pop());
        }, true, async (page, pass) => {
            const name = '121-import-microsoft-formular-podvrzeno';
            const locale = pass.split(' ').pop();
            const last = m33Accounts(locale).filter((item) => item.auth === 'microsoft' && item.ms_client_id && item.ms_tenant).sort((a, b) => b.id - a.id)[0];
            await m33Rows(page, locale);
            await page.locator('#mailbox-new').click();
            await page.locator('#mailbox-editor').waitFor({ timeout: 30_000 });
            await page.locator('#mailbox-name').fill(locale === 'cs' ? 'Podatelna' : 'Front desk');
            await page.locator('#mailbox-auth').selectOption('microsoft');
            await page.locator('#mailbox-microsoft').waitFor({ state: 'visible', timeout: 30_000 });
            await page.locator('#mailbox-redirect-copy').click();
            await page.locator('#mailbox-redirect-copied').filter({ hasText: /\S/ }).waitFor({ timeout: 30_000 });
            const copied = await page.evaluate(() => navigator.clipboard.readText()).catch(() => null);
            await page.context().clearPermissions();
            const meta = m33.meta;
            if (meta === null) {
                failures.push(`${pass} ${name}: the dev instance answered no meta of the mailboxes`);
                return;
            }
            await m23Texts(page, pass, name, [
                ['#mailbox-editor h4', key('new')],
                ['label[for="mailbox-auth"]', key('fields.auth')],
                ['#mailbox-auth option:checked', key('fields.auths.microsoft')],
                ['label[for="mailbox-ms-client-id"]', key('microsoft.client_id')],
                ['#mailbox-ms-client-id-hint', key('microsoft.client_id_hint')],
                ['label[for="mailbox-ms-tenant"]', key('microsoft.tenant')],
                ['#mailbox-ms-tenant-hint', key('microsoft.tenant_hint')],
                ['label[for="mailbox-ms-mailbox"]', key('microsoft.mailbox')],
                ['#mailbox-ms-mailbox-hint', key('microsoft.mailbox_hint')],
                ['label[for="mailbox-redirect-uri"]', key('microsoft.redirect_uri')],
                ['#mailbox-redirect-copy', key('microsoft.copy')],
                ['#mailbox-redirect-copied', key('microsoft.copied')],
                ['#mailbox-redirect-uri-hint', key('microsoft.redirect_uri_hint')],
                ['#mailbox-ms-steps li:nth-child(1)', key('microsoft.steps.register')],
                ['#mailbox-ms-steps li:nth-child(2)', key('microsoft.steps.ids')],
                ['#mailbox-ms-steps li:nth-child(3)', key('microsoft.steps.connect')],
                ['#mailbox-ms-manual', key('microsoft.manual')],
                ['#mailbox-save-connect', key('microsoft.save_connect')],
            ]);
            await m30Values(page, pass, name, [
                ['#mailbox-ms-client-id', last.ms_client_id], ['#mailbox-ms-tenant', last.ms_tenant], ['#mailbox-ms-mailbox', ''], ['#mailbox-redirect-uri', meta.redirect_uri],
            ]);
            if (copied !== meta.redirect_uri) failures.push(`${pass} ${name}: Kopírovat put „${copied}“ into the clipboard, not the redirect URI`);
            if (await page.locator('#mailbox-redirect-uri').getAttribute('readonly') === null) failures.push(`${pass} ${name}: the redirect URI can be edited`);
            const announced = page.locator('#mailbox-redirect-copied');
            if (await announced.getAttribute('role') !== 'status' || await announced.getAttribute('aria-live') !== 'polite') failures.push(`${pass} ${name}: Zkopírováno is not announced (role status, aria-live polite)`);
            for (const [selector, wanted] of [
                ['#mailbox-microsoft', true], ['#mailbox-ms-help', true], ['#mailbox-save-connect', true], ['#mailbox-server', false], ['#mailbox-password-login', false],
                ['#mailbox-help', false], ['#mailbox-save', false], ['#mailbox-test', false], ['#mailbox-ms-disconnect-hint', false], ['#mailbox-ms-origin', false], ['#mailbox-ms-https', false],
                ['#mailbox-form-error', false],
            ]) {
                if (await page.locator(selector).isVisible() !== wanted) failures.push(`${pass} ${name}: ${selector} is ${wanted ? 'not shown' : 'shown'}`);
            }
            if (await page.locator('#mailbox-save-connect').isDisabled()) failures.push(`${pass} ${name}: Uložit a připojit is disabled (the dev instance answers app_origin ${meta.app_origin}, redirect_allowed ${meta.redirect_allowed}, the page is at ${new URL(page.url()).origin})`);
            console.log(`${pass} ${name}: the redirect URI of the dev instance ${meta.redirect_uri} (allowed ${meta.redirect_allowed}), the IDs taken from ${last.name}`);
            await m30Clean(page, pass, name);
        }, '#mailbox-editor'],
        ['122-import-microsoft-stavy-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop()), true, async (page, pass) => {
            const name = '122-import-microsoft-stavy-podvrzeno';
            const locale = pass.split(' ').pop();
            const accounts = m33Accounts(locale);
            const [invoices, shared, expired, fresh, password] = accounts;
            await m33Rows(page, locale);
            const shown = await page.locator('#mailboxes-table tbody tr[data-mailbox]').count();
            if (shown !== accounts.length) failures.push(`${pass} ${name}: ${shown} mailboxes listed, not ${accounts.length}`);
            const microsoft = (t) => t('inbox.import.mailboxes.fields.auths.microsoft');
            await m23Texts(page, pass, name, [
                ['#mailboxes-table thead th:nth-child(2)', key('columns.state')],
                [`${row(invoices.id)} [data-mailbox-target]`, (t) => `${microsoft(t)} · ${invoices.username}`],
                [`${row(invoices.id)} [data-mailbox-account]`, (t) => m28Fill(t('inbox.import.mailboxes.microsoft.account'), { account: invoices.ms_account })],
                [`${row(invoices.id)} [data-mailbox-state]`, key('states.on')],
                [`${row(invoices.id)} [data-action="connect"]`, key('microsoft.reconnect')],
                [`${row(shared.id)} [data-mailbox-account]`, (t) => m28Fill(t('inbox.import.mailboxes.microsoft.shared'), { mailbox: shared.username, account: shared.ms_account })],
                [`${row(shared.id)} [data-mailbox-state]`, key('states.on')],
                [`${row(expired.id)} [data-mailbox-state]`, key('states.reconnect')],
                [`${row(expired.id)} [data-mailbox-connection]`, (t) => `${t('inbox.import.mailboxes.microsoft.reasons.expired')} ${m28Fill(t('inbox.import.mailboxes.microsoft.shared_anyone'), { account: expired.ms_account })}`],
                [`${row(expired.id)} [data-action="connect"]`, key('microsoft.reconnect')],
                [`${row(fresh.id)} [data-mailbox-target]`, microsoft],
                [`${row(fresh.id)} [data-mailbox-state]`, key('states.not_connected')],
                [`${row(fresh.id)} [data-mailbox-connection]`, key('microsoft.not_connected')],
                [`${row(fresh.id)} [data-mailbox-last-run]`, key('never_run')],
                [`${row(fresh.id)} [data-action="connect"]`, key('microsoft.connect')],
                [`${row(password.id)} [data-mailbox-target]`, () => `${password.username} · ${password.host}:${password.port}`],
                [`${row(password.id)} [data-mailbox-state]`, key('states.on')],
            ]);
            for (const [account, action] of [[invoices, 'reconnect'], [shared, 'reconnect'], [expired, 'reconnect'], [fresh, 'connect']]) {
                const wanted = m28Fill(m22Translation(locale, `inbox.import.mailboxes.row_labels.${action}`) ?? '', { name: account.name });
                const label = await page.locator(`${row(account.id)} [data-action="connect"]`).getAttribute('aria-label');
                if (label !== wanted) failures.push(`${pass} ${name}: the button Připojit of ${account.name} is labelled „${label}“, not „${wanted}“`);
            }
            for (const [account, state, icon] of [[invoices, 'on', 'check_circle'], [shared, 'on', 'check_circle'], [expired, 'reconnect', 'warning'], [fresh, 'not_connected', 'link_off'], [password, 'on', 'check_circle']]) {
                const chip = page.locator(`${row(account.id)} [data-mailbox-state]`);
                if (await chip.getAttribute('data-state') !== state) failures.push(`${pass} ${name}: the state of ${account.name} is ${await chip.getAttribute('data-state')}, not ${state}`);
                if (!((await chip.locator('use').getAttribute('href')) ?? '').endsWith(`#${icon}`)) failures.push(`${pass} ${name}: the state of ${account.name} has not the icon ${icon}`);
            }
            for (const [account, visible] of [
                [invoices, { connect: true, test: true, fetch: true, disable: true, enable: false }],
                [shared, { connect: true, test: true, fetch: true, disable: true, enable: false }],
                [expired, { connect: true, test: false, fetch: true, disable: true, enable: false }],
                [fresh, { connect: true, test: false, fetch: false, disable: false, enable: false }],
                [password, { connect: false, test: true, fetch: true, disable: true, enable: false }],
            ]) {
                for (const [action, wanted] of Object.entries(visible)) {
                    if (await page.locator(`${row(account.id)} [data-action="${action}"]`).isVisible() !== wanted) failures.push(`${pass} ${name}: the button ${action} of ${account.name} is ${wanted ? 'not shown' : 'shown'}`);
                }
            }
            for (const [selector, wanted] of [
                [`${row(expired.id)} [data-mailbox-account]`, false], [`${row(expired.id)} [data-mailbox-last-error]`, false], [`${row(fresh.id)} [data-mailbox-account]`, false],
                [`${row(invoices.id)} [data-mailbox-connection]`, false], ['#mailbox-ms-result [data-result]', false], ['#mailbox-ms-origin', false], ['#mailbox-ms-https', false], ['#mailbox-error', false],
            ]) {
                if (await page.locator(selector).isVisible() !== wanted) failures.push(`${pass} ${name}: ${selector} is ${wanted ? 'not shown' : 'shown'}`);
            }
            await connectDisabled(page, pass, name, locale, false);
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['123-import-microsoft-pripojeno-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop(), { query: `ms_result=connected&ms_mailbox=${ids.invoices}` }), true, async (page, pass) => {
            const name = '123-import-microsoft-pripojeno-podvrzeno';
            const invoices = m33Accounts(pass.split(' ').pop())[0];
            await m33Rows(page, pass.split(' ').pop());
            await result(page, pass, name, 'connected');
            await m23Texts(page, pass, name, [['#mailbox-ms-result-text', (t) => m28Fill(t('inbox.import.mailboxes.microsoft.connected'), { account: invoices.ms_account })]]);
            for (const selector of ['#mailbox-ms-result-code', '#mailbox-ms-result-actions', '#mailbox-error']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} ${name}: ${selector} is shown`);
            }
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['124-import-microsoft-pripojeno-vypnuto-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop(), {
            query: `ms_result=connected&ms_mailbox=${ids.shared}&ms_test=ms_access_denied`, changes: { [ids.shared]: { enabled: false, ms_connected_at: new Date(m33.now - 60_000).toISOString() } },
        }), true, async (page, pass) => {
            const name = '124-import-microsoft-pripojeno-vypnuto-podvrzeno';
            const locale = pass.split(' ').pop();
            const shared = m33Accounts(locale)[1];
            await m33Rows(page, locale);
            await result(page, pass, name, 'connected_off');
            await m23Texts(page, pass, name, [
                ['#mailbox-ms-result-text', (t) => m28Fill(t('inbox.import.mailboxes.microsoft.connected_off'), {
                    account: shared.ms_account, reason: m28Fill(t('inbox.import.mailboxes.microsoft.shared_denied'), { account: shared.ms_account, mailbox: shared.username }),
                })],
                [`${row(shared.id)} [data-mailbox-state]`, key('states.off')],
                [`${row(shared.id)} [data-mailbox-account]`, (t) => m28Fill(t('inbox.import.mailboxes.microsoft.shared'), { mailbox: shared.username, account: shared.ms_account })],
                [`${row(shared.id)} [data-action="enable"]`, key('enable')],
            ]);
            for (const selector of ['#mailbox-ms-result-code', '#mailbox-ms-result-actions']) {
                if (await page.locator(selector).isVisible()) failures.push(`${pass} ${name}: ${selector} is shown`);
            }
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['125-import-microsoft-chyba-aadsts-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop(), { query: `ms_result=ms_consent_required&ms_mailbox=${ids.fresh}&ms_aadsts=65001` }), true, async (page, pass) => {
            const name = '125-import-microsoft-chyba-aadsts-podvrzeno';
            await m33Rows(page, pass.split(' ').pop());
            await result(page, pass, name, 'error');
            await page.locator('#mailbox-ms-result-reconnect').waitFor({ timeout: 30_000 });
            await m23Texts(page, pass, name, [
                ['#mailbox-ms-result-text', key('errors.ms_consent_required')],
                ['#mailbox-ms-result-code', (t) => m28Fill(t('inbox.import.mailboxes.microsoft.support_code'), { code: '65001' })],
                ['#mailbox-ms-result-reconnect', key('microsoft.reconnect')],
                [`${row(ids.fresh)} [data-mailbox-state]`, key('states.not_connected')],
            ]);
            if (await page.locator('#mailbox-ms-result-reconnect').isDisabled()) failures.push(`${pass} ${name}: Připojit znovu of the result is disabled`);
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['126-import-microsoft-jina-adresa-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop(), { meta: other }), true, async (page, pass) => {
            const name = '126-import-microsoft-jina-adresa-podvrzeno';
            const locale = pass.split(' ').pop();
            await m33Rows(page, locale);
            await page.locator('#mailbox-ms-origin').waitFor({ timeout: 30_000 });
            await m23Texts(page, pass, name, [
                ['#mailbox-ms-origin-text', (t) => m28Fill(t('inbox.import.mailboxes.microsoft.wrong_origin'), { origin: other.app_origin })],
                ['#mailbox-ms-origin-link', key('microsoft.open_origin')],
            ]);
            const href = await page.locator('#mailbox-ms-origin-link').getAttribute('href');
            if (href !== `${other.app_origin}/inbox/import`) failures.push(`${pass} ${name}: the link leads to ${href}, not to ${other.app_origin}/inbox/import`);
            if (await page.locator('#mailbox-ms-https').isVisible()) failures.push(`${pass} ${name}: #mailbox-ms-https is shown`);
            await connectDisabled(page, pass, name, locale, true);
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['127-import-microsoft-https-podvrzeno', (page, pass) => m33Import(page, pass.split(' ').pop(), { meta: plain }), true, async (page, pass) => {
            const name = '127-import-microsoft-https-podvrzeno';
            const locale = pass.split(' ').pop();
            await m33Rows(page, locale);
            await page.locator('#mailbox-ms-https').waitFor({ timeout: 30_000 });
            await m23Texts(page, pass, name, [['#mailbox-ms-https', key('errors.ms_https_required')]]);
            if (await page.locator('#mailbox-ms-origin').isVisible()) failures.push(`${pass} ${name}: #mailbox-ms-origin is shown`);
            await connectDisabled(page, pass, name, locale, true);
            await m30Clean(page, pass, name);
        }, '#mailboxes'],
        ['128-prehled-schranka-nestahuje-podvrzeno', (page, pass) => m33Dashboard(page, 1, m33Accounts(pass.split(' ').pop())[2].name), true, async (page, pass) => {
            const failing = m33Accounts(pass.split(' ').pop())[2];
            await m33Card(page, pass, '128-prehled-schranka-nestahuje-podvrzeno', 1, (t) => m28Fill(t('dashboard.mailboxes_failing_one'), { name: failing.name }));
        }, '.cards'],
        ['129-prehled-schranky-nestahuji-podvrzeno', (page, pass) => m33Dashboard(page, 3, m33Accounts(pass.split(' ').pop())[2].name), true, async (page, pass) => {
            await m33Card(page, pass, '129-prehled-schranky-nestahuji-podvrzeno', 3, (t) => m28Choice(t('dashboard.mailboxes_failing'), 3));
        }, '.cards'],
    );
}

// The document type of the screens of milestone 31, read only and not of a scenario run: of the first 15 active types
// the one with most documents (at least 3), with its first document, the first active department and the signed-in
// account (the author of the made-up changes).
async function m31Pick(page) {
    if (m31.picked !== undefined) return m31.picked;
    const own = (name) => !/RUN\d{2}|\d{10,}/.test(name ?? '');
    m31.picked = null;
    const me = (await api(page, '/me'))?.data ?? null;
    const departments = ((await api(page, '/departments'))?.data ?? []).filter((item) => item.active !== false && own(item.name));
    let type = null;
    for (const item of ((await api(page, '/document-types'))?.data ?? []).filter((entry) => entry.active !== false && own(entry.name)).slice(0, 15)) {
        const total = (await api(page, `/documents?document_type_id=${item.id}&per_page=1`))?.meta?.total ?? 0;
        if (total >= 3 && (type === null || total > type.total)) type = { id: item.id, name: item.name, total };
    }
    if (type !== null && me !== null) {
        const first = ((await api(page, `/documents?document_type_id=${type.id}&per_page=10`))?.data ?? []).find((item) => own(item.name)) ?? null;
        m31.picked = { type, me: { id: me.id, name: me.name, admin: me.is_admin === true }, department: departments[0] ? { id: departments[0].id, name: departments[0].name } : null, document: first ? { id: first.id, name: first.name } : null };
    }
    const show = (item, label) => (item ? `#${item.id} ${label}` : 'none');
    console.log(`M31 data: type ${show(m31.picked?.type, `${m31.picked?.type?.name} (${m31.picked?.type?.total} documents)`)}, department ${show(m31.picked?.department, m31.picked?.department?.name)}, document ${show(m31.picked?.document, m31.picked?.document?.name)}`);
    return m31.picked;
}

function m31Ago(minutes) {
    return new Date(m31.now - minutes * 60_000).toISOString();
}

/** The department of the made-up changes: the picked one of the dev instance, otherwise a made-up name. */
function m31DepartmentName(locale) {
    return m31.picked?.department?.name ?? (locale === 'cs' ? 'Účtárna' : 'Accounting');
}

/**
 * The Dokumenty list of the picked type; the overview of the bulk changes keeps the limit of the dev instance (noted in
 * m31.meta) and shows no change, so the screen does not depend on the changes of the dev instance.
 */
async function m31List(page, pass, name) {
    const picked = await m31Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document type with at least 3 documents');
    const url = await m22Open(page, `/documents?document_type_id=${picked.type.id}`, 31);
    await m22Fake(page, /\/api\/document-batches(\?.*)?$/, (body) => {
        m31.meta = body.meta;
        return { ...body, data: [], active: null };
    });
    return url;
}

/**
 * Ticks the whole page of the list when it fits within the limit, otherwise the first documents up to it (at most 3);
 * returns the documents of the page and those ticked, {id, name} each.
 */
async function m31Tick(page) {
    await page.locator('table.documents-table tbody').first().waitFor({ timeout: 30_000 });
    await page.waitForLoadState('networkidle');
    const items = await page.locator('table.documents-table tbody tr:first-child').evaluateAll((rows) => rows.map((row) => ({
        id: Number(row.querySelector('input.batch-pick')?.getAttribute('data-document') ?? 0), name: (row.querySelector('td.doc-name a')?.textContent ?? '').trim(),
    })));
    const limit = m31.meta?.limit ?? null;
    const ticked = limit === null || limit >= items.length ? items : items.slice(0, Math.min(3, limit));
    if (ticked === items) await page.locator('#documents-select-page').click();
    else for (const item of ticked) await page.locator(`table.documents-table input.batch-pick[data-document="${item.id}"]`).click();
    await page.locator('#documents-batch-bar').waitFor({ timeout: 30_000 });
    return { items, ticked };
}

/**
 * The made-up dry run of a change of the department of the ticked documents: with four and more, the last three by id
 * are skipped (two in approval or approved, one of someone else), the others change; the samples as the server gives
 * them, ascending by id, at most 20 of each.
 */
function m31Preview(ticked) {
    const sorted = [...ticked].sort((a, b) => a.id - b.id);
    const others = sorted.length >= 4 ? 3 : 0;
    const change = sorted.slice(0, sorted.length - others);
    const skipped = sorted.slice(sorted.length - others).map((item, index) => ({ id: item.id, name: item.name, reason: index < 2 ? 'state' : 'forbidden' }));
    return {
        total: sorted.length, not_found: 0, change: change.length, unchanged: 0, skipped: others === 0 ? {} : { forbidden: 1, state: 2 },
        samples: { change: change.slice(0, 20).map((item) => ({ id: item.id, name: item.name })), skipped }, expected_count: sorted.length, fingerprint: 'f'.repeat(64),
    };
}

/** The made-up change of 113 in the language of the pass: a change of the department of 500 documents, 120 processed. */
function m31Running(locale) {
    const me = m31.picked.me;
    return {
        id: 9_310_101, action: 'department', summary: m28Fill(m22Translation(locale, 'document_batches.summary.department') ?? '', { department: m31DepartmentName(locale) }),
        status: 'running', total: 500, processed: 120, counts: { changed: 116, unchanged: 3, skipped: { forbidden: 1 } }, waiting: false, worker_ok: true,
        can_stop: true, can_undo: false, undo_of: null, undone_by: null, user: { id: me.id, name: me.name }, created_at: m31Ago(4), finished_at: null, skipped_samples: [],
    };
}

/**
 * The list with the made-up change of m31Running, followed by the strip after the page opens, and its detail answered
 * before the request leaves the browser (the page asks for it every 2 s while it runs).
 */
async function m31Progress(page, pass, name) {
    const picked = await m31Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document type with at least 3 documents');
    const change = m31Running(pass.split(' ').pop());
    const url = await m22Open(page, `/documents?document_type_id=${picked.type.id}`, 31);
    await m22Fake(page, /\/api\/document-batches(\?.*)?$/, (body) => {
        m31.meta = body.meta;
        const row = Object.fromEntries(Object.entries(change).filter(([key]) => !['worker_ok', 'skipped_samples'].includes(key)));
        return { ...body, data: [row], active: { status: change.status, processed: change.processed, total: change.total } };
    });
    await page.route(new RegExp(`/api/document-batches/${change.id}(\\?.*)?$`), (route) => (route.request().method() === 'GET' ? route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: change }) }) : route.fallback()));
    return url;
}

/**
 * The made-up last changes of 114 in the language of the pass, the newest first: the undo of a change of the department
 * (one document changed since), that change (undone), a change of a field stopped by a colleague, a business partner
 * set by the colleague with two documents of someone else skipped and a restore of the automatic partners that failed.
 */
function m31Changes(locale) {
    const cs = locale === 'cs';
    const me = m31.picked.me;
    const colleague = { id: 9_310_901, name: cs ? 'Jana Nováková' : 'Jane Smith' };
    const summary = (key, values = {}) => m28Fill(m22Translation(locale, `document_batches.summary.${key}`) ?? '', values);
    const moved = summary('department', { department: m31DepartmentName(locale) });
    const change = (id, values) => ({
        id, action: 'department', status: 'done', total: 3, processed: 3, counts: { changed: 3, unchanged: 0, skipped: {} }, waiting: false, can_stop: false, can_undo: false,
        undo_of: null, undone_by: null, user: { id: me.id, name: me.name }, ...values,
    });
    return [
        change(9_310_205, { summary: summary('undo', { summary: moved }), counts: { changed: 2, unchanged: 0, skipped: { changed_since: 1 } }, undo_of: 9_310_204, created_at: m31Ago(6), finished_at: m31Ago(6) }),
        change(9_310_204, { summary: moved, undone_by: 9_310_205, created_at: m31Ago(42), finished_at: m31Ago(42) }),
        change(9_310_203, {
            action: 'field', summary: summary('field', { field: cs ? 'Splatnost' : 'Due date', value: '2026-12-31' }), status: 'stopped', total: 500, processed: 500,
            counts: { changed: 120, unchanged: 4, skipped: { stopped: 376 } }, can_undo: true, user: colleague, created_at: m31Ago(95), finished_at: m31Ago(88),
        }),
        change(9_310_202, {
            action: 'counterparty_set', summary: summary('counterparty_set', { partner: cs ? 'Acme Example s.r.o.' : 'Acme Example Ltd.' }), total: 50, processed: 50,
            counts: { changed: 47, unchanged: 1, skipped: { forbidden: 2 } }, can_undo: true, user: colleague, created_at: m31Ago(1470), finished_at: m31Ago(1469),
        }),
        change(9_310_201, {
            action: 'counterparty_restore', summary: summary('counterparty_restore'), status: 'failed', total: 12, processed: 11, counts: { changed: 10, unchanged: 0, skipped: { error: 1 } },
            can_undo: true, created_at: m31Ago(4320), finished_at: m31Ago(4319),
        }),
    ];
}

/** The list of the picked type with the made-up last changes of m31Changes in the dialog Hromadné změny. */
async function m31History(page, pass, name) {
    const picked = await m31Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document type with at least 3 documents');
    const changes = m31Changes(pass.split(' ').pop());
    const url = await m22Open(page, `/documents?document_type_id=${picked.type.id}`, 31);
    await m22Fake(page, /\/api\/document-batches(\?.*)?$/, (body) => {
        m31.meta = body.meta;
        return { ...body, data: changes, active: null };
    });
    return url;
}

/** The two made-up events of the picked document in 115: the undo of the change of 114 and the change itself. */
function m31Events(locale) {
    const { me, document } = m31.picked;
    const sentence = m28Fill(m22Translation(locale, 'audit.events.document.updated') ?? '', { actor: me.name, document: document.name });
    const event = (id, batch, minutes) => ({ id, event: 'document.updated', sentence, actor: { id: me.id, name: me.name }, client: null, document: { id: document.id, name: document.name }, batch, created_at: m31Ago(minutes) });
    return [event(9_310_302, { id: 9_310_205, undo: true }, 6), event(9_310_301, { id: 9_310_204, undo: false }, 42)];
}

/** The detail of the picked document with the made-up events of m31Events before its own history. */
async function m31Timeline(page, pass, name) {
    const picked = await m31Pick(page);
    if (picked === null || picked.document === null) return m22Skip(pass, name, 'no document of a type with at least 3 documents');
    const events = m31Events(pass.split(' ').pop());
    const url = await m22Open(page, `/documents/${picked.document.id}`, 31);
    await m22Fake(page, new RegExp(`/api/documents/${picked.document.id}/history(\\?.*)?$`), (body) => ({ ...body, data: [...events, ...body.data.filter((row) => !events.some((event) => event.id === row.id))] }));
    return url;
}

/** Nastavení as the dev instance has it; its answer of the limit of the bulk changes is noted in m31.settings. */
async function m31Settings(page) {
    const url = await m22Open(page, '/settings', 31);
    await m22Fake(page, /\/api\/admin\/document-batches\/settings(\?.*)?$/, (body) => {
        m31.settings = body.data;
        return body;
    });
    return url;
}

async function m32Pick(page) {
    if (m32.picked !== undefined) return m32.picked;
    const own = (name) => !/RUN\d{2}|\d{10,}/.test(name ?? '');
    m32.picked = null;
    for (const status of ['draft', 'rejected']) {
        for (const item of ((await api(page, `/documents?status=${status}&per_page=20`))?.data ?? []).filter((entry) => own(entry.name))) {
            const approval = (await api(page, `/documents/${item.id}/approval`))?.data ?? null;
            if (approval?.permissions?.edit === true && (item.files?.length ?? 0) < 15) {
                m32.picked = { id: item.id, name: item.name };
                break;
            }
        }
        if (m32.picked !== null) break;
    }
    if (m32.picked === null) {
        const first = ((await api(page, '/documents?per_page=20'))?.data ?? []).find((entry) => own(entry.name)) ?? null;
        if (first !== null) {
            m32.picked = { id: first.id, name: first.name };
            m32.faked = true;
        }
    }
    console.log(`M32 data: document ${m32.picked ? `#${m32.picked.id} ${m32.picked.name}${m32.faked ? ' (made editable in the browser only)' : ''}` : 'none'}`);
    return m32.picked;
}

async function m32Detail(page, pass, name) {
    const picked = await m32Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document of the dev instance');
    const url = await m22Open(page, `/documents/${picked.id}`, 32);
    if (m32.faked) {
        await m22Fake(page, new RegExp(`/api/documents/${picked.id}(\\?.*)?$`), (body) => ({ ...body, data: { ...body.data, status: 'draft' } }));
        await m22Fake(page, new RegExp(`/api/documents/${picked.id}/approval(\\?.*)?$`), (body) => ({ ...body, data: { ...body.data, status: 'draft', permissions: { ...body.data.permissions, edit: true, submit: false } } }));
    }
    return url;
}

async function m32Box(page) {
    await page.locator('#upload-box').waitFor({ timeout: 30_000 });
    await page.waitForLoadState('networkidle');
    await page.locator('#upload-box').evaluate((box) => box.scrollIntoView({ block: 'center' }));
}

function m32File(name, type, source) {
    return { name, type, bytes: Array.from(fs.readFileSync(path.join('tests/Fixtures/files', source))) };
}

async function m32Drag(page, selector, kinds, files) {
    return page.evaluate(([selector, kinds, files]) => {
        const data = new DataTransfer();
        for (const file of files) data.items.add(new File([new Uint8Array(file.bytes)], file.name, { type: file.type }));
        const target = document.querySelector(selector);
        return kinds.map((kind) => target.dispatchEvent(new DragEvent(kind, { bubbles: true, cancelable: true, dataTransfer: data })));
    }, [selector, kinds, files]);
}

function m33Accounts(locale, changes = {}) {
    const cs = locale === 'cs';
    const { ids } = m33;
    const ago = (minutes) => new Date(m33.now - minutes * 60_000).toISOString();
    const account = (id, values) => ({
        id, enabled: true, auth: 'microsoft', host: 'outlook.office365.com', port: 993, encryption: 'ssl', private_network: false, username: '', secret_set: true, secret_state: 'set',
        ms_client_id: '6b7e2f1c-4a3d-4c8e-9f20-1d5a7c3e9b42', ms_tenant: 'firma.onmicrosoft.com', ms_account: null, ms_connected_at: ago(3 * 1440), connection: 'connected', reconnect_reason: null,
        folder: 'INBOX', after_action: 'move', processed_folder: null, fetch_from: m30Day(-30), fetch_requested_at: null, last_run_at: ago(3), last_success_at: ago(3), last_error_at: null,
        last_error: null, last_error_hint: null, last_summary: { messages: 0, items: 0, failed: 0 }, notice: null, importing: 0, created_at: ago(30 * 1440), updated_at: ago(3 * 1440), ...values,
    });
    const invoices = cs ? 'faktury@firma.example' : 'invoices@firma.example';
    const list = [
        account(ids.invoices, { name: cs ? 'Faktury od dodavatelů' : 'Supplier invoices', username: invoices, ms_account: invoices, last_summary: { messages: 2, items: 3, failed: 0 } }),
        account(ids.shared, {
            name: cs ? 'Účtárna (sdílená)' : 'Accounting (shared)', username: cs ? 'uctarna@firma.example' : 'accounting@firma.example', ms_account: cs ? 'jana.novakova@firma.example' : 'jane.smith@firma.example',
            last_run_at: ago(4), last_success_at: ago(4), last_summary: { messages: 1, items: 1, failed: 0 },
        }),
        account(ids.expired, {
            name: cs ? 'Nákup' : 'Purchasing', username: cs ? 'nakup@firma.example' : 'purchasing@firma.example', ms_account: cs ? 'petr.svoboda@firma.example' : 'peter.brown@firma.example', secret_set: false,
            secret_state: 'none', ms_connected_at: ago(95 * 1440), connection: 'reconnect_required', reconnect_reason: 'expired', last_run_at: ago(2), last_success_at: ago(26 * 60),
            last_error_at: ago(2), last_error: 'reconnect_required',
        }),
        account(ids.fresh, {
            name: cs ? 'Sklad' : 'Warehouse', enabled: false, secret_set: false, secret_state: 'none', ms_connected_at: null, connection: 'not_connected', last_run_at: null,
            last_success_at: null, last_summary: null, created_at: ago(10), updated_at: ago(10),
        }),
        account(ids.password, {
            name: cs ? 'Skener v kanceláři' : 'Office scanner', auth: 'password', host: 'mail.firma.example', username: cs ? 'skener@firma.example' : 'scanner@firma.example', ms_client_id: null, ms_tenant: null,
            ms_connected_at: null, connection: null, last_run_at: ago(1), last_success_at: ago(1), last_summary: { messages: 1, items: 2, failed: 0 },
        }),
    ];
    return list.map((item) => ({ ...item, ...(changes[item.id] ?? {}) }));
}

async function m33Import(page, locale, { query = '', changes = {}, meta = {} } = {}) {
    const url = await m22Open(page, `/inbox/import${query === '' ? '' : `?${query}`}`, 33);
    const accounts = m33Accounts(locale, changes);
    await m22Fake(page, /\/api\/admin\/mail-accounts(\?.*)?$/, (body) => {
        m33.meta = body.meta;
        return { ...body, data: accounts, meta: { ...body.meta, ...meta } };
    });
    return url;
}

async function m33Rows(page, locale) {
    await page.locator(`#mailboxes-table tr[data-mailbox="${m33Accounts(locale).at(-1).id}"]`).waitFor({ timeout: 30_000 });
    await page.waitForLoadState('networkidle');
}

async function m33Dashboard(page, count, first) {
    const url = await m22Open(page, '/dashboard', 33);
    await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, mailboxes_failing: { count, first } } }));
    return url;
}

async function m33Card(page, pass, name, count, text) {
    const card = page.locator('#dashboard-mailboxes-failing');
    await card.waitFor({ state: 'visible', timeout: 30_000 });
    await page.waitForLoadState('networkidle');
    await m23Texts(page, pass, name, [
        ['#dashboard-mailboxes-failing .label', (t) => t('dashboard.mailboxes_failing_label')],
        ['#dashboard-mailboxes-failing [data-card="mailboxes-failing"]', () => count.toLocaleString(pass.split(' ').pop())],
        ['#dashboard-mailboxes-failing-text', text],
    ]);
    const href = (await card.getAttribute('href')) ?? '';
    if (!href.endsWith('/inbox/import#mailboxes')) failures.push(`${pass} ${name}: the card leads to ${href}, not to Import`);
    if (!((await card.getAttribute('class')) ?? '').split(' ').includes('card-alert')) failures.push(`${pass} ${name}: the card is not an alert card`);
    if (!((await card.locator('.card-head use').getAttribute('href')) ?? '').endsWith('#error')) failures.push(`${pass} ${name}: the card has not the icon error`);
    const outside = await card.evaluate((element) => element.scrollWidth > element.clientWidth + 1);
    if (outside) failures.push(`${pass} ${name}: the text of the card reaches out of it`);
}

// A document of the dev instance for the screens of milestone 29, read only and not of a scenario run: the first one
// of the newest 50 whose first attachment is a PDF or an image (the detail previews it).
async function m29Pick(page) {
    if (m29.picked !== undefined) return m29.picked;
    const own = (item) => !/RUN\d{2}|\d{10,}/.test(item.name);
    m29.picked = null;
    for (const row of ((await api(page, '/documents?per_page=50'))?.data ?? []).filter(own).slice(0, 25)) {
        const detail = (await api(page, `/documents/${row.id}`))?.data;
        const first = detail?.files?.[0];
        if (first && ['application/pdf', 'image/png', 'image/jpeg'].includes(first.mime_type)) {
            m29.picked = { id: detail.id, name: detail.name, file: first.id };
            break;
        }
    }
    console.log(`M29 data: ${m29.picked ? `document #${m29.picked.id} ${m29.picked.name}, attachment #${m29.picked.file}` : 'no document with a PDF or an image'}`);
    return m29.picked;
}

// The made-up last check of 101 in the language of the pass: a full check by an administrator nine minutes ago with
// three errors, a lost thumbnail and an original missing from the incoming archive; the files link to the picked
// document, the original to a made-up incoming item.
function m29Report(locale, documentId, settings) {
    const cs = locale === 'cs';
    const finished = new Date(Date.now() - 9 * 60_000);
    const started = new Date(finished.getTime() - 42_000);
    const names = cs
        ? ['Smlouva o dílo 2026-014.pdf', 'Faktura 2026-117.pdf', 'Objednávka 77.pdf', 'Dodací list sken.png', 'faktura-dodavatel.pdf']
        : ['Service agreement 2026-014.pdf', 'Invoice 2026-117.pdf', 'Purchase order 77.pdf', 'Delivery note scan.png', 'supplier-invoice.pdf'];
    const finding = (id, kind, severity, name, expected, actual, item = false) => ({
        id, kind, severity, document_id: item ? null : documentId, file_id: item ? null : 9_290_100 + id, inbox_item_id: item ? 9_290_200 + id : null, name, expected_size: expected, actual_size: actual,
    });
    const data = [
        finding(1, 'file_missing', 'error', names[0], 184_320, null),
        finding(2, 'file_size', 'error', names[1], 96_512, 4_096),
        finding(3, 'file_hash', 'error', names[2], null, null),
        finding(4, 'thumbnail_lost', 'warning', names[3], null, null),
        finding(5, 'inbox_original', 'warning', names[4], 52_224, null, true),
    ];
    return {
        running: null,
        last: {
            id: 9_290_001, kind: 'full', source: 'admin', status: 'done', phase: 'done', error: null, files_done: 253, files_total: 253, bytes_done: 29_809_090, bytes_total: 29_809_090,
            hash_limit_bytes: null, started_at: started.toISOString(), finished_at: finished.toISOString(), updated_at: finished.toISOString(),
            kinds: { file_missing: { error: 1 }, file_size: { error: 1 }, file_hash: { error: 1 }, thumbnail_lost: { warning: 1 }, thumbnail_none: { info: 4 }, thumbnail_orphans: { info: 1 }, orphan_files: { warning: 12 }, inbox_original: { warning: 1, info: 2 } },
            orphan_bytes: 3_481_600, skipped: [], totals: { error: 3, warning: 14, info: 7 }, findings_stored: data.length, findings_total: data.length,
        },
        unfinished: false,
        findings: { data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length } },
        texts: { attachments: { stuck: 2, unprocessed: 1 }, inbox_items: { stuck: 0, unprocessed: 0 } },
        settings,
    };
}

/**
 * Stav systému: without a language the dev instance's own answers (the report noted in m29.report); with one the made-up
 * check of m29Report and the row Archiv an error worded in that language as Doctor words it.
 */
async function m29Status(page, locale) {
    const picked = locale === null ? null : await m29Pick(page);
    const url = await m22Open(page, '/system', 29);
    await m22Fake(page, /\/api\/admin\/archive-check(\?.*)?$/, (body) => {
        m29.report = locale === null ? body.data : m29Report(locale, picked?.id ?? 1, body.data.settings);
        return { ...body, data: m29.report };
    });
    if (locale === null) return url;
    await m22Fake(page, /\/api\/admin\/system-status(\?.*)?$/, (body) => {
        const text = (key) => m22Translation(locale, key) ?? '';
        const when = locale === 'cs' ? 'před 9 minutami' : '9 minutes ago';
        const totals = m29.report?.last?.totals ?? { error: 3, warning: 14 };
        const check = { area: 'archive', key: 'archive_check', status: 'error', message: m28Fill(text('system.archive.state_problems'), { when, errors: totals.error, warnings: totals.warning }), advice: text('system.checks.archive_check.advice') };
        const checks = body.data.checks.some((item) => item.key === 'archive_check') ? body.data.checks.map((item) => (item.key === 'archive_check' ? check : item)) : [...body.data.checks, check];
        return { ...body, data: { ...body.data, archive: { status: 'error', last_finished_at: m29.report?.last?.finished_at ?? null, errors: totals.error, warnings: totals.warning }, checks } };
    });
    return url;
}

/**
 * Indexace with made-up stuck and unprocessed texts (attachments 2 + 1, incoming items 1) and two failures of the picked
 * document, one whose file is missing (linked to the archive check) and one that can be retried.
 */
async function m29Indexing(page, locale) {
    const picked = await m29Pick(page);
    const url = await m22Open(page, '/indexing', 29);
    const names = locale === 'cs' ? ['Smlouva o dílo 2026-014.pdf', 'Sken faktury 2026-118.png'] : ['Service agreement 2026-014.pdf', 'Invoice scan 2026-118.png'];
    await m22Fake(page, /\/api\/admin\/indexing(\?.*)?$/, (body) => {
        const failed = names.map((name, index) => ({
            document_id: picked?.id ?? 1, document_name: picked?.name ?? name, file_id: 9_290_301 + index, file_name: name, error_code: index === 0 ? 'file_missing' : 'timeout', attempts: index === 0 ? 1 : 3, finished_at: new Date().toISOString(),
        }));
        return {
            ...body,
            data: {
                ...body.data, counts: { ...body.data.counts, failed: failed.length }, failed, retryable: 1,
                stuck: { attachments: { stuck: 2, unprocessed: 1 }, inbox_items: { stuck: 1, unprocessed: 0 } },
            },
        };
    });
    return url;
}

/**
 * Nastavení as the dev instance has it; its answer of the nightly check is noted in m29.settings.
 */
async function m29Settings(page) {
    const url = await m22Open(page, '/settings', 29);
    await m22Fake(page, /\/api\/admin\/archive-check\/settings(\?.*)?$/, (body) => {
        m29.settings = body.data;
        return body;
    });
    return url;
}

/**
 * The detail of the picked document whose attachment file is missing: HEAD of a file answers 410 without a body, GET
 * 410 {"message", "code": "file_missing"}, as the server does; nothing is read from the storage or downloaded.
 */
async function m29Detail(page, pass) {
    const picked = await m29Pick(page);
    if (picked === null) return m22Skip(pass, '104-detail-soubor-chybi-podvrzeno', 'no document with a PDF or an image');
    const url = await m22Open(page, `/documents/${picked.id}`, 29);
    await page.route(new RegExp(`/api/documents/${picked.id}/files/\\d+(\\?.*)?$`), (route) => {
        const method = route.request().method();
        if (method === 'HEAD') return route.fulfill({ status: 410, body: '' });
        if (method === 'GET') return route.fulfill({ status: 410, contentType: 'application/json', body: JSON.stringify({ message: 'The stored file is missing.', code: 'file_missing' }) });
        return route.fallback();
    });
    return url;
}

/** A day counted from today as YYYY-MM-DD in the local time of this machine. */
function m30Day(days) {
    const day = new Date(Date.now() + days * 86_400_000);
    return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

function m30Ago(minutes) {
    return new Date(m30.now - minutes * 60_000).toISOString();
}

/**
 * The made-up mailboxes of the screens 105 and 106 in the language of the pass: two that run, one on the local network
 * whose login fails (with the hint about accented characters) and a new one switched off that never ran.
 */
function m30Accounts(locale) {
    const cs = locale === 'cs';
    const account = (id, values) => ({
        id, enabled: true, auth: 'password', host: 'imap.example.test', port: 993, encryption: 'ssl', private_network: false,
        secret_set: true, secret_state: 'set', folder: 'INBOX', after_action: 'move', processed_folder: null,
        fetch_from: m30Day(-40), fetch_requested_at: null, last_run_at: m30Ago(4), last_success_at: m30Ago(4), last_error_at: null, last_error: null, last_error_hint: null,
        last_summary: { messages: 0, items: 0, failed: 0 }, notice: null, importing: 0, created_at: m30Ago(40 * 1440), updated_at: m30Ago(2 * 1440), ...values,
    });
    return [
        account(9_300_001, { name: cs ? 'Faktury' : 'Invoices', username: cs ? 'faktury@example.test' : 'invoices@example.test', last_summary: { messages: 3, items: 4, failed: 1 } }),
        account(9_300_002, {
            name: cs ? 'Účtárna' : 'Accounting', host: 'mail.example.test', username: cs ? 'uctarna@example.test' : 'accounting@example.test',
            processed_folder: 'Contexico/Processed', last_run_at: m30Ago(3), last_success_at: m30Ago(3), last_summary: { messages: 1, items: 1, failed: 0 },
        }),
        account(9_300_003, {
            name: cs ? 'Sklad' : 'Warehouse', host: '192.168.10.25', port: 143, encryption: 'starttls', private_network: true, username: cs ? 'sklad@example.test' : 'warehouse@example.test',
            after_action: 'seen', last_run_at: m30Ago(2), last_success_at: m30Ago(26 * 60), last_error_at: m30Ago(2), last_error: 'login_failed', last_error_hint: 'non_ascii_secret',
        }),
        account(9_300_004, {
            name: cs ? 'Skener v kanceláři' : 'Office scanner', enabled: false, host: 'mail.example.test', username: cs ? 'skener@example.test' : 'scanner@example.test',
            last_run_at: null, last_success_at: null, last_summary: null, created_at: m30Ago(20), updated_at: m30Ago(20),
        }),
    ];
}

/** The folders a made-up test of the mailbox Faktury lists (106). */
function m30Folders(locale) {
    return locale === 'cs' ? ['INBOX', 'INBOX/Faktury', 'Archiv', 'Odeslané', 'Contexico/Processed'] : ['INBOX', 'INBOX/Invoices', 'Archive', 'Sent', 'Contexico/Processed'];
}

/** The source of a made-up item from a mailbox of m30Accounts. */
function m30Source(account, from, subject, minutes, forwardedBy = null) {
    return { kind: 'mail', from, subject, date: m30Ago(minutes), forwarded_by: forwardedBy, mailbox: { id: account.id, name: account.name } };
}

/** The made-up failed item from email of 105: an attachment whose content is not allowed. */
function m30Failed(locale) {
    const cs = locale === 'cs';
    return [{
        id: 9_300_201, original_name: cs ? 'faktura-2026-118.pdf' : 'invoice-2026-118.pdf', error_code: 'unsupported_type', attempts: 1, archive: null, retryable: false, updated_at: m30Ago(4),
        source: m30Source(m30Accounts(locale)[0], { address: 'billing@supplier.example', name: null }, cs ? 'Faktura 2026-118' : 'Invoice 2026-118', 6),
    }];
}

/**
 * The made-up items of Příchozí (108) in the language of the pass: a scanned invoice forwarded by a colleague with a
 * suggestion by the rule of 110, a delivery note, an agreement from the mailbox Účtárna assigned to someone
 * and a scan from the watched folder. The first one is the detail of 109.
 */
function m30Items(locale, type) {
    const cs = locale === 'cs';
    const [invoices, accounting] = m30Accounts(locale);
    const item = (id, values) => ({
        id, status: 'new', mime_type: 'application/pdf', size: 84_213, error_code: null, attempts: 1, assigned_to: null, assigned_at: null, document_id: null, converted_at: null,
        duplicate_of_item_id: null, has_file: true, has_thumbnail: false, text_status: 'done', suggestion: null, imported_at: m30Ago(3), created_at: m30Ago(3),
        source: { kind: 'folder' }, permissions: { convert: true, assign: true, discard: true, retry: false }, ...values,
    });
    return [
        item(9_300_101, {
            original_name: cs ? 'sken-faktura-2026-117.png' : 'scan-invoice-2026-117.png', mime_type: 'image/png', size: 182_406,
            suggestion: type === null ? null : { status: 'suggested', rule_name: m30RuleName(locale), module_name: null, module_note: null, summary: null, document_type: type, department: null },
            source: m30Source(invoices, { address: 'invoices@acme.example', name: cs ? 'Acme Účtárna' : 'Acme Accounts' }, cs ? 'Faktura 2026-117 za listopad' : 'Invoice 2026-117 for November', 9,
                cs ? 'jana.novakova@example.test' : 'jane.smith@example.test'),
        }),
        item(9_300_102, {
            original_name: cs ? 'dodaci-list-4471.pdf' : 'delivery-note-4471.pdf', size: 51_230, imported_at: m30Ago(38), created_at: m30Ago(38),
            source: m30Source(invoices, { address: 'dispatch@supplier.example', name: null }, cs ? 'Dodací list 4471' : 'Delivery note 4471', 41),
        }),
        item(9_300_103, {
            original_name: cs ? 'ramcova-smlouva-2027.docx' : 'framework-agreement-2027.docx', mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', size: 64_870,
            imported_at: m30Ago(120), created_at: m30Ago(120), assigned_to: { id: 9_300_901, name: cs ? 'Petr Svoboda' : 'Peter Brown' }, assigned_at: m30Ago(90),
            source: m30Source(accounting, { address: 'legal@example.test', name: cs ? 'Právní oddělení' : 'Legal department' }, cs ? 'Rámcová smlouva 2027 k podpisu' : 'Framework agreement 2027 for signature', 125),
        }),
        item(9_300_104, { original_name: cs ? 'sken-0042.pdf' : 'scan-0042.pdf', size: 230_118, imported_at: m30Ago(300), created_at: m30Ago(300) }),
    ];
}

function m30RuleName(locale) {
    return locale === 'cs' ? 'Faktury od Acme' : 'Invoices from Acme';
}

/** The made-up rule of 110 on the sender, the subject and the mailbox, first in the list of the dev instance. */
function m30Rule(locale, type) {
    const cs = locale === 'cs';
    return {
        id: 9_300_301, name: m30RuleName(locale), priority: 1, enabled: true, document_type: { id: type.id, name: type.name, active: true }, department: null, assign_to: null,
        conditions: [
            { source: 'sender', operator: 'contains_any', value: '@acme.example', negate: false },
            { source: 'subject', operator: 'contains_any', value: cs ? 'faktura\nfaktury' : 'invoice\ninvoices', negate: false },
            { source: 'mail_account', operator: 'contains_any', value: cs ? 'Faktury' : 'Invoices', negate: false },
        ],
        skip_reason: null, last_error: null, last_error_at: null, matched_count: 12, last_matched_at: m30Ago(3), updated_at: m30Ago(7 * 1440),
    };
}

/** The message typed into Vyzkoušet of 110: the first item of m30Items. */
function m30Sample(locale) {
    const source = m30Items(locale, null)[0].source;
    return { sender: `${source.from.name} <${source.from.address}>`, subject: source.subject, mailbox: source.mailbox.name };
}

/** The document type of the suggestion (Faktura, otherwise the first active type of the dev instance), read once. */
async function m30Type(page) {
    if (m30.type !== undefined) return m30.type;
    const types = (await api(page, '/document-types?active=1'))?.data ?? [];
    const type = types.find((item) => item.name === 'Faktura') ?? types[0] ?? null;
    m30.type = type === null ? null : { id: type.id, name: type.name, color: type.color, icon: type.icon };
    console.log(`M30 data: the suggested type ${m30.type ? `#${m30.type.id} ${m30.type.name}` : 'none (no active type)'}`);
    return m30.type;
}

/**
 * Import with the made-up mailboxes (the limits and the scheduler of the dev instance's own answer, noted in m30.meta),
 * the made-up failed item from email before the dev instance's own, and Vyzkoušet připojení answering with the folders
 * of m30Folders before the request leaves the browser.
 */
async function m30Import(page, locale) {
    const url = await m22Open(page, '/inbox/import', 30);
    const accounts = m30Accounts(locale);
    const failed = m30Failed(locale);
    await m22Fake(page, /\/api\/admin\/mail-accounts(\?.*)?$/, (body) => {
        m30.meta = body.meta;
        return { ...body, data: accounts };
    });
    await m22Fake(page, /\/api\/admin\/inbox\/status(\?.*)?$/, (body) => ({
        ...body, data: { ...body.data, counts: { ...body.data.counts, failed: (body.data.counts.failed ?? 0) + failed.length }, failed: [...failed, ...body.data.failed] },
    }));
    await page.route(/\/api\/admin\/mail-accounts\/test(\?.*)?$/, (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { ok: true, folders: m30Folders(locale) } }) });
    });
    return url;
}

/** Opens the form of a made-up mailbox with its button Upravit. */
async function m30Edit(page, account) {
    const button = page.locator(`#mailboxes-table tr[data-mailbox="${account.id}"] [data-action="edit"]`);
    await button.waitFor({ timeout: 30_000 });
    await page.waitForLoadState('networkidle');
    await button.click();
    await page.locator('#mailbox-editor').waitFor({ timeout: 30_000 });
}

/** Příchozí with the made-up items of m30Items only. */
async function m30Inbox(page, locale) {
    const type = await m30Type(page);
    const url = await m22Open(page, '/inbox', 30);
    const items = m30Items(locale, type);
    await page.route(/\/api\/inbox(\?.*)?$/, (route) => {
        if (route.request().method() !== 'GET') return route.fallback();
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: items, meta: { current_page: 1, last_page: 1, per_page: 25, total: items.length } }) });
    });
    return url;
}

/**
 * The detail of the first made-up item; its file is a made-up scanned invoice drawn by m30Scan. The suggestions of
 * fields and related documents of the made-up item are left to the dev instance, which does not know it (404).
 */
async function m30Detail(page, locale) {
    const type = await m30Type(page);
    const item = m30Items(locale, type)[0];
    const scan = await m30Scan(page, locale);
    const url = await m22Open(page, `/inbox/${item.id}`, 30);
    await page.route(new RegExp(`/api/inbox/${item.id}(\\?.*)?$`), (route) => (route.request().method() === 'GET' ? route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: item }) }) : route.fallback()));
    await page.route(new RegExp(`/api/inbox/${item.id}/file(\\?.*)?$`), (route) => (route.request().method() === 'GET' ? route.fulfill({ status: 200, contentType: 'image/png', body: scan }) : route.fallback()));
    return url;
}

/** A made-up scanned invoice of Acme in the language of the pass, drawn once in a page of its own as a PNG. */
async function m30Scan(page, locale) {
    if (m30.scans[locale]) return m30.scans[locale];
    const cs = locale === 'cs';
    const words = cs
        ? {
            title: 'Faktura – daňový doklad', number: 'Číslo faktury 2026-117 · Variabilní symbol 2026117', supplier: 'Dodavatel', customer: 'Odběratel',
            from: ['Acme Example s.r.o.', 'Ukázková 12, Praha', 'invoices@acme.example'], to: ['Example Test a.s.', 'Zkušební 5, Brno', 'faktury@example.test'],
            dates: 'Vystaveno 20. 11. 2026 · Splatnost 4. 12. 2026', head: ['Položka', 'Množství', 'Cena bez DPH'],
            rows: [['Servis tiskáren – listopad 2026', '1', '12 000,00 Kč'], ['Toner černý', '4 ks', '8 000,00 Kč'], ['DPH 21 %', '', '4 200,00 Kč']],
            total: ['Celkem k úhradě', '24 200,00 Kč'], note: 'Smyšlený doklad pro ukázku Contexico.',
        }
        : {
            title: 'Invoice', number: 'Invoice number 2026-117 · Reference 2026117', supplier: 'Supplier', customer: 'Customer',
            from: ['Acme Example Ltd.', '12 Sample Street, Springfield', 'invoices@acme.example'], to: ['Example Test Inc.', '5 Trial Road, Riverside', 'invoices@example.test'],
            dates: 'Issued 20 Nov 2026 · Due 4 Dec 2026', head: ['Item', 'Quantity', 'Net price'],
            rows: [['Printer service – November 2026', '1', 'EUR 480.00'], ['Black toner', '4 pcs', 'EUR 320.00'], ['VAT 21 %', '', 'EUR 168.00']],
            total: ['Total due', 'EUR 968.00'], note: 'A made-up document for a Contexico example.',
        };
    const cells = (row, tag) => row.map((cell, index) => `<${tag}${index > 0 ? ' class="num"' : ''}>${cell}</${tag}>`).join('');
    const html = `<!doctype html><html lang="${locale}"><head><meta charset="utf-8"><style>
body{margin:0;background:#fbfbf8;color:#222;font:14px/1.45 "DejaVu Sans",Arial,sans-serif}
.sheet{padding:44px 48px;transform:rotate(-0.4deg)}
h1{font-size:22px;margin:0 0 4px;letter-spacing:.03em;text-transform:uppercase}
.number{color:#555;margin-bottom:28px}
.parties{display:flex;gap:32px;margin-bottom:22px}
.parties div{flex:1;border-top:2px solid #333;padding-top:8px}
.parties b{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:#666;margin-bottom:4px}
.dates{margin-bottom:22px}
table{width:100%;border-collapse:collapse;margin-bottom:22px}
th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:#666;border-bottom:1px solid #999;padding:6px 4px}
td{padding:8px 4px;border-bottom:1px solid #ddd}
.num{text-align:right;white-space:nowrap}
.total{display:flex;justify-content:space-between;font-size:18px;font-weight:bold;border-top:2px solid #333;padding-top:10px}
.note{margin-top:48px;color:#888;font-size:12px}
</style></head><body><div class="sheet">
<h1>${words.title}</h1><div class="number">${words.number}</div>
<div class="parties"><div><b>${words.supplier}</b>${words.from.join('<br>')}</div><div><b>${words.customer}</b>${words.to.join('<br>')}</div></div>
<div class="dates">${words.dates}</div>
<table><thead><tr>${cells(words.head, 'th')}</tr></thead><tbody>${words.rows.map((row) => `<tr>${cells(row, 'td')}</tr>`).join('')}</tbody></table>
<div class="total"><span>${words.total[0]}</span><span>${words.total[1]}</span></div>
<div class="note">${words.note}</div>
</div></body></html>`;
    const sheet = await page.context().newPage();
    try {
        await sheet.setViewportSize({ width: 620, height: 877 });
        await sheet.setContent(html);
        m30.scans[locale] = await sheet.screenshot({ type: 'png' });
    } finally {
        await sheet.close();
    }
    return m30.scans[locale];
}

/**
 * Pravidla zatřídění with the made-up rule of m30Rule before the dev instance's own rules (noted in m30.rules), and
 * Vyzkoušet answering before the request leaves the browser: the made-up rule wins, the enabled rules of the dev
 * instance do not match and the disabled ones are skipped.
 */
async function m30Rules(page, pass) {
    const type = await m30Type(page);
    if (type === null) return m22Skip(pass, '110-pravidla-odesilatel', 'no active document type');
    const rule = m30Rule(pass.split(' ').pop(), type);
    const url = await m22Open(page, '/classification-rules', 30);
    await m22Fake(page, /\/api\/classification-rules(\?.*)?$/, (body) => {
        m30.rules = body.data;
        return { ...body, data: [rule, ...body.data] };
    });
    await page.route(/\/api\/classification\/test(\?.*)?$/, (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        const rules = [rule, ...(m30.rules ?? [])].map((item) => ({
            id: item.id, name: item.name, result: item.id === rule.id ? 'matched' : (item.enabled ? 'not_matched' : 'skipped'), reason: item.enabled ? null : 'disabled', winner: item.id === rule.id,
        }));
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { winner: { id: rule.id, name: rule.name }, rules, fields: [], text_status: null, text_preview: null } }) });
    });
    return url;
}

/** The date of a made-up value as the page formats it in its language: a day (toLocaleDateString) or a time (toLocaleString). */
async function m30Format(page, kind, value) {
    return page.evaluate(([how, text]) => {
        const lang = document.documentElement.lang;
        if (how === 'day') {
            const [year, month, day] = text.split('-').map(Number);
            return new Date(year, month - 1, day).toLocaleDateString(lang);
        }
        return new Date(text).toLocaleString(lang);
    }, [kind, value]);
}

/** Compares the values of form fields with the made-up ones. */
async function m30Values(page, pass, name, pairs) {
    for (const [selector, wanted] of pairs) {
        const value = await page.locator(selector).inputValue();
        if (value !== wanted) failures.push(`${pass} ${name}: ${selector} has the value „${value}“, not „${wanted}“`);
    }
}

/** The visible text of the page has no key of the language files and no placeholder (:name) left unfilled. */
async function m30Clean(page, pass, name) {
    const text = await page.locator('.content').innerText();
    const keys = [...new Set(text.match(/\b(?:dms|validation)\.[a-z0-9_]+\.[a-z0-9_.]+/g) ?? [])];
    const holes = [...new Set((text.match(/(?:^|\s):[a-z][a-z_]+\b/gm) ?? []).map((hole) => hole.trim()))];
    if (keys.length > 0) failures.push(`${pass} ${name}: the page shows the keys ${keys.join(', ')}`);
    if (holes.length > 0) failures.push(`${pass} ${name}: the page shows the placeholders ${holes.join(', ')}`);
}

async function m22Pick(page) {
    if (m22.picked) return m22.picked;
    const list = [];
    for (let number = 1; number <= 40; number++) {
        const answer = await api(page, `/counterparties?per_page=50&page=${number}`);
        list.push(...answer.data);
        if (answer.meta.current_page >= answer.meta.last_page) break;
    }
    const named = list.filter((item) => item.name !== null);
    const twins = named.filter((item) => named.some((other) => other.id !== item.id && other.name === item.name));
    const twin = twins.find((item) => item.identifiers.some((identifier) => identifier.kind === 'vat')) ?? twins[0] ?? null;
    const proposed = list.filter((item) => item.name_proposed && item.documents_count > 0 && !twins.includes(item))
        .sort((a, b) => b.identifiers.length - a.identifiers.length || b.documents_count - a.documents_count)[0] ?? null;
    const wordOf = (item) => (item ? item.name.split(/[^\p{L}\p{N}]+/u).find((part) => part.length >= 4) ?? null : null);
    const word = wordOf(twin) ?? wordOf(proposed) ?? wordOf(named[0]) ?? '';
    const state = async (id) => (await api(page, `/documents/${id}/counterparty`)).data.state;
    let auto = null;
    if (proposed) {
        const documents = (await api(page, `/documents?counterparty_id=${proposed.id}&with=counterparty&per_page=100`)).data;
        for (const document of documents.filter((item) => (item.counterparties ?? []).length === 1).slice(0, 5)) {
            if (await state(document.id) === 'auto') { auto = document; break; }
        }
    }
    let none = null;
    let manual = null;
    for (let number = 1, checked = 0; number <= 20 && (none === null || manual === null); number++) {
        const answer = await api(page, `/documents?with=counterparty&per_page=100&page=${number}`);
        manual ??= answer.data.find((item) => (item.counterparties ?? []).some((party) => party.source === 'manual')) ?? null;
        for (const document of answer.data.filter((item) => (item.counterparties ?? []).length === 0)) {
            if (none !== null || checked >= 10) break;
            checked++;
            if (await state(document.id) === 'none') none = document;
        }
        if (answer.meta.current_page >= answer.meta.last_page) break;
    }
    const types = (await api(page, '/document-types')).data.filter((item) => item.counterparties);
    const type = types.find((item) => item.id === auto?.document_type?.id) ?? types[0] ?? null;
    m22.picked = { proposed, twin, word, unnamed: list.find((item) => item.name === null) ?? null, auto, none, manual, type };
    const show = (item, label) => (item ? `#${item.id} ${label(item)}` : 'none');
    console.log(`M22 data: proposed name ${show(proposed, (item) => item.name)}, twin ${show(twin, (item) => item.name)} (search „${word}“), unnamed ${show(m22.picked.unnamed, (item) => item.identifiers.map((identifier) => identifier.value).join(' '))}, document from the document ${show(auto, (item) => item.name)}, gives none ${show(none, (item) => item.name)}, chosen manually ${show(manual, (item) => item.name)}, type ${show(type, (item) => item.name)}`);
    return m22.picked;
}

function m22Skip(pass, name, reason) {
    console.log(`${pass} ${name}  skipped: ${reason}`);
    return null;
}

async function m22Open(page, url, milestone = 22) {
    await page.route(/\/api\//, (route) => {
        const sent = route.request();
        if (sent.method() === 'GET') return route.fallback();
        failures.push(`M${milestone} screen ${url}: ${sent.method()} ${new URL(sent.url()).pathname} was refused (the screens of milestone ${milestone} only read)`);
        return route.abort();
    });
    return url;
}

async function m22Fake(page, pattern, change) {
    await page.route(pattern, async (route) => {
        if (route.request().method() !== 'GET') return route.fallback();
        const response = await route.fetch();
        return route.fulfill({ response, json: change(await response.json()) });
    });
}

function m22Translation(locale, key) {
    if (!/^[a-z]{2}$/.test(locale)) return null;
    const lang = (m22 ?? m23 ?? translations).lang;
    lang[locale] ??= JSON.parse(execFileSync('php', ['-r', 'echo json_encode(require "lang/".$argv[1]."/dms.php");', locale], { encoding: 'utf8' }));
    return key.split('.').reduce((value, part) => (value === null || typeof value !== 'object' ? null : value[part] ?? null), lang[locale]);
}

async function m22Texts(page, pass, name, pairs) {
    const lang = (await page.locator('html').getAttribute('lang')) ?? '';
    for (const [selector, key] of pairs) {
        const shown = ((await page.locator(selector).first().textContent()) ?? '').replace(/\s+/g, ' ').trim();
        const expected = m22Translation(lang, key);
        if (shown !== expected) failures.push(`${pass} ${name}: ${selector} shows „${shown}“, not „${expected}“ (${key})`);
    }
}

async function m23Pick(page) {
    if (m23.picked) return m23.picked;
    const types = (await api(page, '/document-types')).data;
    const [invoice, contract, order] = ['Faktura', 'Smlouva', 'Objednávka'].map((name) => types.find((item) => item.name === name) ?? null);
    const fieldsOf = async (type) => (type === null ? [] : ((await api(page, `/document-types/${type.id}`)).data.fields ?? []).filter((field) => ['date', 'number', 'amount', 'select', 'text'].includes(field.data_type)));
    const field = (list, dataType, key) => list.find((item) => item.data_type === dataType && item.key === key) ?? list.find((item) => item.data_type === dataType) ?? null;
    const fields = await fieldsOf(invoice);
    const [date, amount, number, text] = [field(fields, 'date', 'due_date'), field(fields, 'amount', 'amount_net'), field(fields, 'number', 'amount_due'), field(fields, 'text', 'supplier')];
    const choice = field((await fieldsOf(contract)).filter((item) => item.data_type === 'select' && (item.options ?? []).length > 0), 'select', 'contract_kind');
    const currency = (await api(page, '/currencies')).data?.[0]?.code ?? null;
    const partners = (await api(page, '/me')).meta?.counterparties_available === true;
    const zone = await page.evaluate(() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { return ''; } });
    const total = async (pairs) => (await api(page, `/documents?${m23Query([...pairs, ['per_page', '1'], ...(zone ? [['tz', zone]] : [])])}`))?.meta?.total ?? null;

    let word = null;
    let candidates = [];
    if (partners) {
        const named = [];
        for (let index = 1; index <= 10; index++) {
            const answer = await api(page, `/counterparties?per_page=50&page=${index}`);
            named.push(...answer.data.filter((item) => item.name !== null));
            if (answer.meta.current_page >= answer.meta.last_page) break;
        }
        const words = new Map();
        for (const item of named) {
            for (const part of new Set(item.name.split(/[^\p{L}\p{N}]+/u).filter((piece) => /^\p{L}{4,}$/u.test(piece)))) {
                const folded = part.toLocaleLowerCase();
                if (['spol', 'společnost', 'company', 'limited', 'gmbh'].includes(folded)) continue;
                words.set(folded, { part: words.get(folded)?.part ?? part, count: (words.get(folded)?.count ?? 0) + 1 });
            }
        }
        for (const { part } of [...words.values()].sort((a, b) => b.count - a.count || b.part.length - a.part.length).slice(0, 3)) {
            const hits = (await api(page, `/counterparties?per_page=5&q=${encodeURIComponent(part)}`)).data ?? [];
            if (hits.length > candidates.length) {
                word = part;
                candidates = hits.map((item) => ({ id: item.id, name: item.name, identifier: item.identifiers?.[0] ? { kind: item.identifiers[0].kind, value: item.identifiers[0].value } : null }));
            }
            if (candidates.length >= 2) break;
        }
    }

    let chips = null;
    if (invoice) {
        const base = [['document_type_id', String(invoice.id)], ['created_period', 'this_year']];
        const due = (period) => [[`fields[${date.key}][period]`, period]];
        const sum = (min) => [[`fields[${amount.key}][currency]`, currency], [`fields[${amount.key}][min]`, min]];
        const options = [];
        if (date && amount && currency) options.push({ pairs: [...base, ...due('last_month'), ...sum('1000')], period: 'last_month' });
        if (date) options.push({ pairs: [...base, ...due('last_month')], period: 'last_month' }, { pairs: [...base, ...due('this_year')], period: 'this_year' });
        if (amount && currency) options.push({ pairs: [...base, ...sum('1')], period: null });
        for (const option of options) {
            if ((await total(option.pairs)) > 0) { chips = option; break; }
        }
        chips ??= options[0] ?? null;
    }

    let empty = null;
    const emptyTries = [
        ...[order, contract, invoice].filter((type) => type !== null).flatMap((type) => ['last_month', 'this_month', 'this_quarter'].map((period) => [['document_type_id', String(type.id)], ['created_period', period]])),
        ...(invoice && text ? ['Zeppelin', 'Xylofon'].map((part) => [['document_type_id', String(invoice.id)], [`fields[${text.key}][contains]`, part]]) : []),
    ];
    for (const pairs of emptyTries) {
        if ((await total(pairs)) === 0) { empty = pairs; break; }
    }

    let search = null;
    const tried = new Set();
    for (const document of ((await api(page, '/documents?linked=with&per_page=20')).data ?? []).slice(0, 8)) {
        for (const link of (await api(page, `/documents/${document.id}/related`)).data?.links ?? []) {
            const own = link.document?.own_number;
            if (!own || tried.has(own) || tried.size >= 5) continue;
            tried.add(own);
            const found = await api(page, `/search?q=${encodeURIComponent(own)}&type_words=1`);
            if ((found?.data ?? []).length > 0 && (found?.linked ?? []).some((block) => (block.related ?? []).length > 0)) { search = own; break; }
        }
        if (search !== null || tried.size >= 5) break;
    }

    m23.picked = { invoice, contract, fields, date, amount, number, text, choice, currency, partners, word, candidates, chips, empty, search };
    const show = (item) => (item ? `#${item.id} ${item.name}` : 'none');
    const key = (item) => (item ? item.key : 'none');
    console.log(`M23 data: Faktura ${show(invoice)} (date ${key(date)}, amount ${key(amount)}, number ${key(number)}, text ${key(text)}), Smlouva ${show(contract)} (choice ${key(choice)}), currency ${currency ?? 'none'}, business partners ${partners ? `on, „${word ?? ''}“ finds ${candidates.length}` : 'off'}, chips ${chips ? m23Query(chips.pairs) : 'none'}, empty result ${empty ? m23Query(empty) : 'none'}, search „${search ?? 'none'}“`);
    return m23.picked;
}

function m23Query(pairs) {
    return pairs.map(([key, value]) => `${encodeURIComponent(key).replace(/%5B/g, '[').replace(/%5D/g, ']')}=${encodeURIComponent(value)}`).join('&');
}

async function m23Assistant(page, answer, hold) {
    const release = m23.release;
    m23.release = () => {};
    release();
    const held = hold ? new Promise((resolve) => { m23.release = resolve; }) : null;
    await page.route(/\/api\/documents\/filter-assistant(\?.*)?$/, async (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        if (held) await held;
        return route.fulfill({ status: answer.status ?? 200, contentType: 'application/json', body: JSON.stringify(answer.body) }).catch(() => {});
    });
}

async function m23Texts(page, pass, name, pairs) {
    const lang = (await page.locator('html').getAttribute('lang')) ?? '';
    const text = (key) => m22Translation(lang, key) ?? '';
    for (const [selector, expected, own = false] of pairs) {
        const element = page.locator(selector).first();
        const raw = own ? await element.evaluate((node) => [...node.childNodes].filter((child) => child.nodeType === Node.TEXT_NODE).map((child) => child.textContent).join(' ')) : await element.textContent();
        const shown = (raw ?? '').replace(/\s+/g, ' ').trim();
        const wanted = expected(text);
        if (shown !== wanted) failures.push(`${pass} ${name}: ${selector} shows „${shown}“, not „${wanted}“`);
    }
}

// The detail of the picked document with the assistant switched on in the browser: /api/me and the detail changed,
// the answers of POST summary-proposal and questions given in order by page.route (one more is refused).
async function m25Open(page, pass, name, build) {
    const picked = await m25Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document with an attachment that has text');
    const stub = build(m25Texts(picked, pass.split(' ').pop()), picked);
    const url = await m22Open(page, `/documents/${picked.id}`, 25);
    await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, document_assistant: true } }));
    await m22Fake(page, new RegExp(`/api/documents/${picked.id}(\\?.*)?$`), (body) => ({ ...body, data: { ...body.data, summary: stub.summary, assistant: stub.assistant } }));
    for (const uri of ['summary-proposal', 'questions']) {
        const replies = [...(stub[uri] ?? [])];
        await page.route(new RegExp(`/api/documents/${picked.id}/${uri}(\\?.*)?$`), (route) => {
            if (route.request().method() !== 'POST') return route.fallback();
            const reply = replies.shift();
            if (reply === undefined) {
                failures.push(`${pass} ${name}: a POST ${uri} the screen does not answer was refused`);
                return route.abort();
            }
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(reply) }).catch(() => {});
        });
    }
    // The preview shows the first page of an attachment from its thumbnail (read only; a download would be audited).
    await page.route(new RegExp(`/api/documents/${picked.id}/files/\\d+(\\?.*)?$`), async (route) => {
        if (route.request().method() !== 'GET') return route.fallback();
        const thumbnail = new URL(route.request().url());
        thumbnail.pathname += '/thumbnail';
        thumbnail.search = '';
        const response = await route.fetch({ url: thumbnail.href }).catch(() => null);
        if (response === null || !response.ok()) {
            console.log(`${pass} ${name}: no thumbnail for the preview of ${thumbnail.pathname} (${response?.status() ?? 'no answer'})`);
            return route.abort();
        }
        return route.fulfill({ response }).catch(() => {});
    });
    return url;
}

// A document of the dev instance for the screens of milestone 25, read only: preferably a Czech contract with a notice
// period, two attachments with text and a sentence giving the notice found only in an attachment, not of a scenario
// run. The citation of an attachment is such a sentence (from the snippet of the search), else the name of the document.
async function m25Pick(page) {
    if (m25.picked !== undefined) return m25.picked;
    const present = (value) => value !== null && value !== undefined && value !== '';
    const typeFields = new Map();
    const contract = ((await api(page, '/document-types')).data ?? []).find((item) => item.name === 'Smlouva') ?? null;
    const quotes = new Map();
    for (const term of contract ? ['výpovědní', 'výpověď', 'vypovědět', 'nevypoví'] : []) {
        for (const hit of (await api(page, `/documents?q=${encodeURIComponent(term)}&document_type_id=${contract.id}&per_page=50`))?.data ?? []) {
            const places = hit.matched_in ?? [];
            if (places.length === 0 || places.some((place) => place.source !== 'file')) continue;
            const sentences = (hit.snippet ?? []).map((part) => part.text).join('').replace(/\s+/g, ' ').trim().split(/(?<=[.;!?])\s+/);
            const sentence = sentences.find((part) => /v[yý]pov/i.test(part) && !part.startsWith('…') && !part.endsWith('…')) ?? sentences.find((part) => /v[yý]pov/i.test(part)) ?? '';
            let cleaned = sentence.trim();
            if (cleaned.startsWith('…')) cleaned = cleaned.slice(1).replace(/^\S*\s+/, '');
            if (cleaned.endsWith('…')) {
                cleaned = cleaned.slice(0, -1);
                const clause = Math.max(cleaned.lastIndexOf(','), cleaned.lastIndexOf(';'));
                cleaned = clause >= 20 ? cleaned.slice(0, clause) : cleaned.replace(/\s+\S*$/, '');
            }
            cleaned = cleaned.trim();
            if (cleaned.length >= 20) quotes.set(hit.id, [...(quotes.get(hit.id) ?? []), { file_id: places[0].file_id, file_name: places[0].name, quote: cleaned.slice(0, 300) }]);
        }
    }
    const rows = [];
    for (const query of [...(contract ? [`/documents?document_type_id=${contract.id}&per_page=100`] : []), '/documents?per_page=100']) {
        for (const row of (await api(page, query)).data ?? []) {
            if (!rows.some((item) => item.id === row.id) && !/RUN\d{2}|\d{10,}/.test(row.name)) rows.push(row);
        }
    }
    rows.sort((a, b) => Number(quotes.has(b.id)) - Number(quotes.has(a.id)));
    let best = null;
    for (const row of rows.slice(0, 30)) {
        const detail = (await api(page, `/documents/${row.id}`)).data;
        const files = (detail?.files ?? []).filter((file) => file.has_text === true);
        if (files.length === 0) continue;
        if (!typeFields.has(detail.document_type.id)) typeFields.set(detail.document_type.id, (await api(page, `/document-types/${detail.document_type.id}`)).data?.fields ?? []);
        const metadata = detail.metadata ?? {};
        const find = (test) => typeFields.get(detail.document_type.id).find((field) => test(field) && present(metadata[field.key])) ?? null;
        const notice = find((field) => /notice/.test(field.key) && Number.isInteger(Number(metadata[field.key])) && Number(metadata[field.key]) > 0);
        const czech = /[áčďéěíňóřšťúůýž]/i.test(detail.name);
        const own = (quotes.get(detail.id) ?? []).filter((item) => files.some((file) => file.id === item.file_id));
        const telling = notice ? own.find((item) => new RegExp(`(^|[^\\d.,])${Number(metadata[notice.key])}\\s*(měsíc|month)`, 'i').test(item.quote)) ?? null : null;
        const quote = telling ?? own[0] ?? null;
        const score = (notice ? 8 : 0) + (files.length >= 2 ? 4 : 0) + (czech ? 2 : 0) + (telling ? 1 : 0);
        if (best === null || score > best.score) best = { score, detail, files, find, notice, czech, quote };
        if (score >= 15) break;
    }
    if (best === null) {
        m25.picked = null;
        console.log('M25 data: no document with an attachment that has text');
        return null;
    }

    const { detail, files, find, notice, czech } = best;
    const quote = notice ? best.quote : null;
    const metadata = detail.metadata ?? {};
    const text = (test) => {
        const field = find((item) => test(item) && typeof metadata[item.key] === 'string');
        return field ? { label: field.name, value: metadata[field.key].trim() } : null;
    };
    const partner = text((field) => /(counterparty|supplier|partner)$/.test(field.key) && field.data_type === 'text');
    const amount = find((field) => field.data_type === 'amount' && Number.isFinite(Number(metadata[field.key]?.value)) && present(metadata[field.key]?.currency));
    m25.picked = {
        id: detail.id, name: detail.name, type: detail.document_type.name, summary: detail.summary ?? null, czech,
        partner, subject: text((field) => field.key === 'subject')?.value ?? null, number: text((field) => /(^|_)number$/.test(field.key))?.value ?? null,
        amount: amount ? { value: Number(metadata[amount.key].value), currency: metadata[amount.key].currency } : null,
        period: text((field) => field.key === 'payment_period')?.value ?? null,
        from: text((field) => field.key === 'valid_from')?.value ?? null, to: text((field) => field.key === 'valid_to')?.value ?? null,
        notice: notice ? { label: notice.name, months: Number(metadata[notice.key]) } : null,
        quote: quote ?? { file_id: files[0].id, file_name: files[0].name, quote: detail.name },
    };
    console.log(`M25 data: document #${detail.id} ${detail.name} (${detail.document_type.name}, ${files.length} attachments with text${detail.summary ? ', a saved summary' : ''}), notice period ${notice ? `${metadata[notice.key]} (${notice.key})` : 'none'}, citation of an attachment ${quote ? `„${quote.quote}“ from ${quote.file_name}` : 'the name of the document (no snippet)'}`);
    return m25.picked;
}

// The made-up answers of the AI for the picked document in the language of the pass: the summaries in the language of
// the document, the answers in the language of the question, values only from the document's data.
function m25Texts(picked, locale) {
    const cs = locale === 'cs';
    const months = (count, czech) => (czech ? (count === 1 ? 'měsíc' : (count <= 4 ? 'měsíce' : 'měsíců')) : (count === 1 ? 'month' : 'months'));
    const date = (value) => {
        const [year, month, day] = value.split('-').map(Number);
        return picked.czech ? `${day}. ${month}. ${year}` : new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    };
    const amount = picked.amount ? `${new Intl.NumberFormat(picked.czech ? 'cs-CZ' : 'en-GB').format(picked.amount.value)} ${picked.amount.currency}` : null;
    const dated = picked.from && /^\d{4}-\d{2}-\d{2}$/.test(picked.from) ? [picked.from, picked.to && /^\d{4}-\d{2}-\d{2}$/.test(picked.to) ? picked.to : null] : null;
    const lower = (value) => value.charAt(0).toLocaleLowerCase('cs') + value.slice(1);
    const end = (sentence) => (/[.!?]$/.test(sentence) ? sentence : `${sentence}.`);
    const partner = picked.partner?.value ?? null;
    const proposal = (picked.czech ? [
        end(`${picked.subject ?? picked.name}${partner ? ` – ${picked.type.toLocaleLowerCase('cs')} se společností ${partner}` : ''}${picked.number ? ` (č. ${picked.number})` : ''}`),
        amount ? `Cena je ${amount}${picked.period ? ` ${picked.period}` : ''}.` : '',
        dated ? `Platí od ${date(dated[0])}${dated[1] ? ` do ${date(dated[1])}` : ''}.` : '',
        picked.notice ? `Výpovědní doba je ${picked.notice.months} ${months(picked.notice.months, true)}.` : '',
    ] : [
        end(`${picked.subject ?? picked.name}${partner ? ` – ${picked.type} with ${partner}` : ''}${picked.number ? ` (no. ${picked.number})` : ''}`),
        amount ? `The price is ${amount}.` : '',
        dated ? `Valid from ${date(dated[0])}${dated[1] ? ` to ${date(dated[1])}` : ''}.` : '',
        picked.notice ? `The notice period is ${picked.notice.months} ${months(picked.notice.months, false)}.` : '',
    ]).filter((sentence) => sentence !== '').join(' ').slice(0, 600);
    const saved = picked.czech
        ? end(picked.number || partner ? `${picked.type}${picked.number ? ` č. ${picked.number}` : ''}${partner ? ` se společností ${partner}` : ''}` : picked.name)
        : end(picked.number || partner ? `${picked.type}${picked.number ? ` no. ${picked.number}` : ''}${partner ? ` with ${partner}` : ''}` : picked.name);
    const nameLine = `${m22Translation(locale, 'documents.document_assistant.data.name') ?? 'Name'}: ${picked.name}`;
    const quoted = (value) => (cs ? `„${value}“` : `“${value}”`);
    const cited = picked.notice ? {
        question: cs ? 'Jaká je výpovědní doba?' : 'What is the notice period?',
        answer: cs ? `Výpovědní doba je ${picked.notice.months} ${months(picked.notice.months, true)}. Podrobnosti uvádí citované ustanovení smlouvy.` : `The notice period is ${picked.notice.months} ${months(picked.notice.months, false)}. The quoted clause of the contract gives the details.`,
        citations: [picked.quote, { file_id: null, file_name: null, quote: `${picked.notice.label}: ${picked.notice.months}` }],
    } : {
        question: cs ? 'O jaký doklad jde?' : 'What is this document?',
        answer: end(cs ? `Jde o doklad ${quoted(picked.name)} typu ${picked.type}${partner ? ` se společností ${partner}` : ''}` : `It is the document ${quoted(picked.name)} of the type ${picked.type}${partner ? ` with ${partner}` : ''}`),
        citations: [picked.quote, { file_id: null, file_name: null, quote: nameLine }],
    };
    const uncited = partner && picked.subject ? {
        question: cs ? 'Kdo je druhou stranou a co je předmětem?' : 'Who is the other party and what is the subject?',
        answer: cs ? end(`Druhou stranou je ${partner}, předmětem je ${lower(picked.subject)}`) : `The other party is ${partner}; the document gives the subject as ${quoted(picked.subject)}.`,
    } : {
        question: cs ? 'Jak se doklad jmenuje?' : 'What is the document called?',
        answer: cs ? `Doklad se jmenuje ${quoted(picked.name)} a je typu ${picked.type}.` : `The document is called ${quoted(picked.name)} and its type is ${picked.type}.`,
    };
    const dataOnly = partner ? {
        question: cs ? 'Kdo je druhou stranou?' : 'Who is the other party?',
        answer: end(cs ? `Podle údajů dokladu je druhou stranou ${partner}` : `According to the document data, the other party is ${partner}`),
        citations: [{ file_id: null, file_name: null, quote: `${picked.partner.label}: ${partner}` }],
    } : {
        question: cs ? 'Jak se doklad jmenuje?' : 'What is the document called?',
        answer: cs ? `Podle údajů dokladu se jmenuje ${quoted(picked.name)}.` : `According to the document data, it is called ${quoted(picked.name)}.`,
        citations: [{ file_id: null, file_name: null, quote: nameLine }],
    };
    return {
        saved, proposal, cited, uncited, dataOnly,
        missing: cs ? 'Sjednává doklad smluvní pokutu za pozdní platbu?' : 'Does the document set a contractual penalty for late payment?',
        missingPart: cs ? 'Uvádí doklad e-mail kontaktní osoby?' : 'Does the document give the e-mail of a contact person?',
    };
}

// The data of the dev instance for the screens of milestone 26, read only: a type and a status that list documents
// (preferably Faktura ve schvalování) for the opened filter, a second type (preferably Smlouva) for the struck-out one,
// and a list Související s a document (not of a scenario run) for the dialog Uložit tento filtr, which says what it does
// not save. Without such a document the dialog is opened on the type alone.
async function m26Pick(page) {
    if (m26.picked !== undefined) return m26.picked;
    const own = (item) => !/RUN\d{2}|\d{10,}/.test(item.name);
    const zone = await page.evaluate(() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { return ''; } });
    const total = async (pairs) => (await api(page, `/documents?${m23Query([...pairs, ['per_page', '1'], ...(zone ? [['tz', zone]] : [])])}`))?.meta?.total ?? 0;
    const types = ((await api(page, '/document-types')).data ?? []).filter((item) => item.active);
    if (types.length === 0) {
        m26.picked = null;
        console.log('M26 data: no active document type');
        return null;
    }
    const invoice = types.find((item) => item.name === 'Faktura') ?? null;
    let list = null;
    for (const type of [...(invoice ? [invoice] : []), ...types.filter((item) => item !== invoice)].slice(0, 4)) {
        for (const status of ['in_approval', 'approved', 'draft', 'rejected']) {
            const count = await total([['document_type_id', String(type.id)], ['status', status]]);
            if (count > 0) { list = { type, status, count }; break; }
        }
        if (list) break;
    }
    list ??= { type: invoice ?? types[0], status: 'in_approval', count: 0 };
    const contract = types.find((item) => item.name === 'Smlouva') ?? types.find((item) => item !== list.type) ?? list.type;
    const keys = new Set((((await api(page, `/document-types/${contract.id}`)).data ?? {}).fields ?? []).map((item) => item.key));
    const field = ['special_terms', 'special_terms_old', 'penalty_terms'].find((key) => !keys.has(key)) ?? 'special_terms_removed';
    let save = null;
    for (const anchor of ((await api(page, '/documents?linked=with&per_page=20')).data ?? []).filter(own).slice(0, 8)) {
        const related = ((await api(page, `/documents?related_to=${anchor.id}&per_page=10`)).data ?? []).filter(own);
        if (related.length === 0) continue;
        save = { anchor, type: related[0].document_type, url: `/documents?${m23Query([['related_to', String(anchor.id)], ['document_type_id', String(related[0].document_type.id)]])}` };
        break;
    }
    save ??= { anchor: null, type: list.type, url: `/documents?${m23Query([['document_type_id', String(list.type.id)]])}` };
    m26.picked = { list, contract, field, save };
    console.log(`M26 data: opened filter ${list.type.name} #${list.type.id} status ${list.status} (${list.count} documents), struck-out filter ${contract.name} #${contract.id} with the removed field ${field}, Uložit tento filtr on ${save.anchor ? `${save.type.name} #${save.type.id} related to document #${save.anchor.id} ${save.anchor.name}` : `${save.type.name} #${save.type.id} (no document with related documents)`}`);
    return m26.picked;
}

// The three made-up saved filters in the language of the pass, in the order of the menu: the opened one, one whose
// group, business partner and field condition no longer apply (as the server sends the problems), and a third one.
function m26Filters(picked, locale) {
    const cs = locale === 'cs';
    const { list, contract, field } = picked;
    const status = m22Translation(locale, `documents.statuses.${list.status}`) ?? list.status;
    const invoices = (cs
        ? { draft: 'Faktury v konceptu', in_approval: 'Faktury ve schvalování', approved: 'Schválené faktury', rejected: 'Zamítnuté faktury' }
        : { draft: 'Draft invoices', in_approval: 'Invoices in approval', approved: 'Approved invoices', rejected: 'Rejected invoices' })[list.status];
    const problem = (key, code) => ({ key, code, message: m22Translation(locale, `document_filters.problems.${code}`) ?? '' });
    const contracts = contract.name === 'Smlouva' ? (cs ? 'Smlouvy se smluvní pokutou' : 'Contracts with a penalty') : `${contract.name}${cs ? ' se smluvní pokutou' : ' with a penalty'}`;
    return [
        { id: 9_260_001, name: list.type.name === 'Faktura' ? invoices : `${list.type.name}: ${status}`, criteria: { document_type_id: String(list.type.id), status: list.status }, sort: null, problems: [] },
        {
            id: 9_260_002, name: contracts, sort: null,
            criteria: { group_id: '9260901', document_type_id: String(contract.id), status: 'approved', counterparty_id: '9260902', fields: { [field]: { contains: cs ? 'pokuta' : 'penalty' } } },
            problems: [problem('group_id', 'group'), problem('counterparty_id', 'counterparty'), problem(`fields.${field}`, 'field')],
        },
        { id: 9_260_003, name: cs ? 'Letošní doklady bez propojení' : 'This year’s documents without links', criteria: { created_period: 'this_year', linked: 'without' }, sort: null, problems: [] },
    ];
}

// The name typed into the dialog Uložit tento filtr (never saved).
function m26Named(type, locale) {
    if (type.name === 'Faktura') return locale === 'cs' ? 'Faktury ke kontrole' : 'Invoices to check';
    return `${type.name}${locale === 'cs' ? ' ke kontrole' : ' to check'}`;
}

// A page of the list with the made-up saved filters: /api/me lists them for the menu, GET /api/document-filters and
// /api/document-filters/{id} are answered here, the lists and the lookups of a group or a business partner are noted.
async function m26Open(page, pass, name, target) {
    const picked = await m26Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no active document type');
    const filters = m26Filters(picked, pass.split(' ').pop());
    const url = await m22Open(page, target(filters), 26);
    const where = (request) => new URL(request.url()).pathname.replace(/^.*?\/api(?=\/)/, '');
    m26.calls = [];
    await m22Fake(page, /\/api\/me(\?.*)?$/, (body) => ({ ...body, meta: { ...body.meta, document_filters: filters.map((filter) => ({ id: filter.id, name: filter.name })) } }));
    await page.route(/\/api\/(documents|document-groups\/\d+|counterparties\/\d+)(\?.*)?$/, (route) => {
        m26.calls.push(`${route.request().method()} ${where(route.request())}`);
        return route.fallback();
    });
    await page.route(/\/api\/document-filters(\/[^?]*)?(\?.*)?$/, (route) => {
        const sent = route.request();
        if (sent.method() !== 'GET') return route.fallback();
        const uri = where(sent);
        m26.calls.push(`GET ${uri}`);
        if (uri === '/document-filters') return route.fulfill({ json: { data: filters.map((filter) => ({ id: filter.id, name: filter.name })) } });
        const found = filters.find((filter) => uri === `/document-filters/${filter.id}`);
        if (found) return route.fulfill({ json: { data: found } });
        failures.push(`${pass} ${name}: GET ${uri} asks for a filter that is not made up`);
        return route.fulfill({ status: 404, json: { message: 'Not found.' } });
    });
    return url;
}

// A document of the dev instance for the screens of milestone 27, read only and not of a scenario run: preferably a
// contract the scenario account can edit (the upload form names the allowed types) whose attachments have text.
async function m27Pick(page) {
    if (m27.picked !== undefined) return m27.picked;
    const own = (item) => !/RUN\d{2}|\d{10,}/.test(item.name);
    const contract = ((await api(page, '/document-types')).data ?? []).find((item) => item.name === 'Smlouva') ?? null;
    const rows = [];
    for (const query of [...(contract ? [`/documents?document_type_id=${contract.id}&status=draft&per_page=50`] : []), '/documents?status=draft&per_page=50', ...(contract ? [`/documents?document_type_id=${contract.id}&per_page=50`] : []), '/documents?per_page=50']) {
        for (const row of (await api(page, query))?.data ?? []) {
            if (own(row) && !rows.some((item) => item.id === row.id)) rows.push(row);
        }
    }
    let best = null;
    for (const row of rows.slice(0, 20)) {
        const detail = (await api(page, `/documents/${row.id}`))?.data;
        if (!detail) continue;
        const editable = (await api(page, `/documents/${row.id}/approval`))?.data?.permissions?.edit === true;
        const files = detail.files ?? [];
        const texts = files.length > 0 && files.every((file) => file.text_status === 'done' && file.has_text === true);
        const score = (editable ? 4 : 0) + (texts ? 2 : 0) + (detail.document_type?.id === contract?.id ? 1 : 0);
        if (best === null || score > best.score) best = { score, detail, editable, files: files.length };
        if (score === 7) break;
    }
    if (best === null) {
        m27.picked = null;
        console.log('M27 data: no document to show');
        return null;
    }
    m27.picked = { id: best.detail.id, name: best.detail.name };
    console.log(`M27 data: document #${best.detail.id} ${best.detail.name} (${best.detail.document_type?.name ?? '?'}, ${best.editable ? 'can be edited' : 'cannot be edited'}, ${best.files} real attachments not shown)`);
    return m27.picked;
}

// The made-up attachments of the detail in the language of the pass, with the icon each must have.
function m27Files(locale) {
    const cs = locale === 'cs';
    const office = 'application/vnd.openxmlformats-officedocument';
    return [
        { id: 9_270_001, name: cs ? 'Smlouva o dílo.docx' : 'Service agreement.docx', size: 48_213, mime_type: `${office}.wordprocessingml.document`, icon: 'description' },
        { id: 9_270_002, name: cs ? 'Rozpočet projektu.xlsx' : 'Project budget.xlsx', size: 21_877, mime_type: `${office}.spreadsheetml.sheet`, icon: 'grid_on' },
        { id: 9_270_003, name: cs ? 'Prezentace pro klienta.pptx' : 'Client presentation.pptx', size: 1_254_330, mime_type: `${office}.presentationml.presentation`, icon: 'slideshow' },
    ];
}

// The detail of the picked document whose attachments are the made-up Office files, their text read (done, office).
async function m27Open(page, pass, name) {
    const picked = await m27Pick(page);
    if (picked === null) return m22Skip(pass, name, 'no document to show');
    const files = m27Files(pass.split(' ').pop());
    const url = await m22Open(page, `/documents/${picked.id}`, 27);
    await m22Fake(page, new RegExp(`/api/documents/${picked.id}(\\?.*)?$`), (body) => ({
        ...body,
        data: {
            ...body.data,
            files: files.map(({ icon, ...file }) => ({
                ...file, has_thumbnail: false, sha256: createHash('sha256').update(file.name).digest('hex'), text_status: 'done', text_method: 'office',
                error_code: null, has_text: true, content_truncated: false, created_at: body.data.created_at,
            })),
        },
    }));
    return url;
}

// Indexace with the given state of the Office reader; the rest of the answer is the dev instance's own.
async function m27Indexing(page, office) {
    const url = await m22Open(page, '/indexing', 27);
    await m22Fake(page, /\/api\/admin\/indexing(\?.*)?$/, (body) => {
        if (m27.office === null) {
            m27.office = body.data.office;
            console.log(`M27 data: the Office reader of the dev instance ${JSON.stringify(m27.office)}, shown ${JSON.stringify(office)}`);
        }
        return { ...body, data: { ...body.data, office } };
    });
    return url;
}

/** Puts the values into the placeholders (:name) of a text of the language files. */
function m28Fill(text, values) {
    return Object.entries(values).reduce((line, [key, value]) => line.replaceAll(`:${key}`, () => String(value)), text);
}

/** The form of a counted text of the language files ({1} …|[2,4] …|[5,*] …) for the count, as trans_choice picks it. */
function m28Choice(line, count) {
    for (const part of line.split('|')) {
        const exact = part.match(/^\s*\{(\d+)\}\s*(.*)$/s);
        if (exact && Number(exact[1]) === count) return m28Fill(exact[2], { count });
        const range = part.match(/^\s*\[(\d+|\*)\s*,\s*(\d+|\*)\]\s*(.*)$/s);
        if (range && (range[1] === '*' || count >= Number(range[1])) && (range[2] === '*' || count <= Number(range[2]))) return m28Fill(range[3], { count });
    }
    throw new Error(`The text „${line}“ has no form for ${count}.`);
}

/**
 * Nastavení with the row Fronta úloh under a running supervisor of this version: the light jobs and the made-up
 * attachment workers of m28.workers running; the rest of the answer is the dev instance's own (its workers noted once).
 */
async function m28Services(page) {
    const url = await m22Open(page, '/settings', 28);
    await m22Fake(page, /\/api\/admin\/services(\?.*)?$/, (body) => {
        const queue = body.data.services.find((service) => service.key === 'queue') ?? null;
        if (m28.services === undefined) {
            m28.services = queue?.extraction ?? null;
            console.log(`M28 data: the attachment workers of the dev instance ${JSON.stringify(m28.services)}, supervisor ${JSON.stringify(body.data.supervisor)}, shown ${JSON.stringify(m28.workers)}`);
        }
        if (queue === null) failures.push('M28 screen /settings: the dev instance has no service queue');
        return {
            ...body,
            data: {
                ...body.data,
                supervisor: { ...body.data.supervisor, running: true, heartbeat_at: new Date().toISOString(), outdated: false },
                services: body.data.services.map((service) => (service.key === 'queue'
                    ? { ...service, enabled: true, available: true, running: true, managed: true, restarts: 0, error: null, extraction: { ...service.extraction, ...m28.workers } }
                    : service)),
            },
        };
    });
    return url;
}

/**
 * Stav systému: without a language the dev instance's own answer (noted in m28.status); with one the attachment queue
 * is stuck (m28.stuck: jobs waiting 25 minutes, none started, the light jobs idle) and the check queue_extraction is the
 * warning in that language as Doctor words it.
 */
async function m28Status(page, locale) {
    const url = await m22Open(page, '/system', 28);
    await m22Fake(page, /\/api\/admin\/system-status(\?.*)?$/, (body) => {
        if (locale === null) {
            m28.status = body.data;
            return body;
        }
        const text = (key) => m22Translation(locale, `system.checks.queue_extraction.${key}`) ?? '';
        const jobs = m28Choice(text('jobs'), m28.stuck.waiting);
        const check = { area: 'runtime', key: 'queue_extraction', status: 'warning', message: m28Fill(text('problem'), { jobs, minutes: m28.stuck.minutes }), advice: text('advice') };
        const checks = body.data.checks.some((item) => item.key === 'queue_extraction')
            ? body.data.checks.map((item) => (item.key === 'queue_extraction' ? check : item))
            : [...body.data.checks, check];
        const queues = {
            default: { waiting: 0, running: 0, oldest_wait_seconds: null },
            extraction: { waiting: m28.stuck.waiting, running: 0, oldest_wait_seconds: m28.stuck.oldest_wait_seconds, last_started_at: null },
        };
        m28.status = { ...body.data, queues, counts: { ...body.data.counts, queued_jobs: m28.stuck.waiting }, checks };
        return { ...body, data: m28.status };
    });
    return url;
}

/** The section Fronty shows the two queues of the answer: their names, counts, the oldest wait and the last start. */
async function m28Queues(page, pass, name, queues) {
    const heading = await page.locator('#system-queues').evaluate((list) => (list.previousElementSibling?.textContent ?? '').trim());
    const lang = (await page.locator('html').getAttribute('lang')) ?? '';
    if (heading !== m22Translation(lang, 'system.queues.title')) failures.push(`${pass} ${name}: the section is headed „${heading}“`);
    const started = queues.extraction.last_started_at === null ? null : await page.evaluate((value) => {
        const at = new Date(value);
        return at.toDateString() === new Date().toDateString() ? at.toLocaleTimeString(document.documentElement.lang, { hour: '2-digit', minute: '2-digit' }) : at.toLocaleString(document.documentElement.lang);
    }, queues.extraction.last_started_at);
    await m23Texts(page, pass, name, [
        ['#system-queues [data-queue="default"] dt', (t) => t('system.queues.default')],
        ['#system-queues [data-queue="default"] dd', (t) => m28Fill(t('system.queues.counts'), queues.default)],
        ['#system-queues [data-queue="extraction"] dt', (t) => t('system.queues.extraction')],
        ['#system-queues [data-queue="extraction"] dd > span', (t) => [
            m28Fill(t('system.queues.counts'), queues.extraction),
            ...(queues.extraction.oldest_wait_seconds === null ? [] : [m28Fill(t('system.queues.oldest'), { minutes: Math.floor(queues.extraction.oldest_wait_seconds / 60) })]),
            started === null ? t('system.queues.never_started') : m28Fill(t('system.queues.last_started'), { time: started }),
        ].join(', ')],
    ]);
}

// The module copy of the scenario run for the Reports page (id reporty31-<run code>, its data folder in the scenario
// modules folder): activated or deactivated through the API like on the Modules page, serve and worker started here
// with the token and secret of that activation, the due date field cleared and restored through the module settings.
const reportsModule = { token: '', secret: '', serve: null, worker: null, unset: null, value: null };
async function reportsState(page, want) {
    if (!/^reporty31-\d+$/.test(m20.module)) throw new Error(`Not a scenario module: ${m20.module}`);
    const base = `/admin/modules/${encodeURIComponent(m20.module)}`;
    if (reportsModule.unset !== null && want.unset !== reportsModule.unset) {
        await reportsSetting(page, base, reportsModule.unset, reportsModule.value);
        reportsModule.unset = null;
    }
    const shown = await request(page, 'GET', base);
    if (!shown.ok) throw new Error(`The module ${m20.module} cannot be read (${shown.status}).`);
    const active = shown.data.data.status === 'active';
    if (!want.active) {
        await stopReports();
        if (active && !(await request(page, 'POST', `${base}/deactivate`)).ok) throw new Error(`The module ${m20.module} was not deactivated.`);
        reportsModule.token = '';
        return;
    }
    if (!active || reportsModule.token === '') {
        await stopReports();
        const answer = await request(page, 'POST', `${base}/${active ? 'rotate' : 'activate'}`);
        if (!answer.ok || !answer.data.meta?.token || !answer.data.meta?.webhook_secret) throw new Error(`The module ${m20.module} was not activated (${answer.status}).`);
        reportsModule.token = answer.data.meta.token;
        reportsModule.secret = answer.data.meta.webhook_secret;
    }
    if (want.unset && reportsModule.unset === null) {
        reportsModule.value = (await request(page, 'GET', `${base}/settings`)).data.data.values[want.unset];
        await reportsSetting(page, base, want.unset, null);
        reportsModule.unset = want.unset;
    }
    await reportsProcess('serve', want.serve);
    await reportsProcess('worker', want.worker);
}
async function reportsSetting(page, base, key, value) {
    const answer = await request(page, 'PUT', `${base}/settings`, { values: { [key]: value }, only: [key] });
    if (!answer.ok) throw new Error(`The setting ${key} of ${m20.module} was not saved (${answer.status}).`);
}
async function reportsProcess(kind, on) {
    const child = reportsModule[kind];
    const alive = child !== null && child.exitCode === null && child.signalCode === null;
    if (alive === on) return;
    if (!on) {
        await stopChild(child);
        reportsModule[kind] = null;
        return;
    }
    const manifest = JSON.parse(fs.readFileSync(path.join(env.SCENARIO_MODULES_PATH, m20.module, 'manifest.json'), 'utf8'));
    const port = Number(new URL(manifest.webhook_url).port);
    const data = path.join(env.SCENARIO_MODULES_PATH, m20.module, 'data');
    reportsModule[kind] = spawn('php', ['bin/reports', ...(kind === 'serve' ? ['serve', '--port', String(port)] : ['worker', '--sleep', '1'])], {
        cwd: 'modules/reports', stdio: 'ignore',
        env: { PATH: String(process.env.PATH), CONTEXICO_URL: baseURL, CONTEXICO_TOKEN: reportsModule.token, CONTEXICO_WEBHOOK_SECRET: reportsModule.secret, REPORTS_DATA_DIR: data },
    });
    if (kind === 'serve') await waitForPort(port);
}
async function stopReports() {
    for (const kind of ['worker', 'serve']) await reportsProcess(kind, false);
}
async function stopChild(child) {
    if (child === null || child.exitCode !== null || child.signalCode !== null) return;
    await new Promise((resolve) => {
        child.once('exit', resolve);
        child.kill('SIGTERM');
        setTimeout(resolve, 10_000);
    });
}
async function waitForPort(port) {
    for (let i = 0; i < 50; i++) {
        const open = await new Promise((resolve) => {
            const socket = net.connect(port, '127.0.0.1', () => { socket.end(); resolve(true); });
            socket.on('error', () => resolve(false));
        });
        if (open) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(`Nothing listens on port ${port}.`);
}

// The scenario's module for the proposals of words: only a module of a scenario run (id ai31-<run code>), with the
// secret read from the dev instance, on the address the scenario registered; the fake provider answers from the data
// the scenario left. Nothing is saved — the screen only asks.
let moduleServe = null;
let moduleData = '';
async function startWordsModule(words) {
    if (!/^ai31-\d+$/.test(words.module)) throw new Error(`Not a scenario module: ${words.module}`);
    const secret = execFileSync('php', ['artisan', 'tinker', '--execute', `echo App\\Models\\Module::query()->where('slug', ${JSON.stringify(words.module)})->firstOrFail()->webhook_secret;`], { encoding: 'utf8' }).trim();
    const manifest = JSON.parse(fs.readFileSync(path.join(env.SCENARIO_MODULES_PATH, words.module, 'manifest.json'), 'utf8'));
    const port = Number(new URL(manifest.webhook_url).port);
    moduleData = fs.mkdtempSync(path.join(os.tmpdir(), 'contexico-screens-'));
    fs.writeFileSync(path.join(moduleData, 'fake.json'), JSON.stringify(words.fixture));
    moduleServe = spawn('php', ['bin/ai-suggest', 'serve', '--port', String(port)], {
        cwd: 'modules/ai-suggest', stdio: 'ignore',
        env: { PATH: String(process.env.PATH), AI_PROVIDER: 'fake', AI_ENV: 'testing', AI_FAKE_FIXTURE: path.join(moduleData, 'fake.json'), AI_DATA_DIR: moduleData, CONTEXICO_URL: baseURL, CONTEXICO_WEBHOOK_SECRET: secret },
    });
    for (let i = 0; i < 50; i++) {
        const open = await new Promise((resolve) => {
            const socket = net.connect(port, '127.0.0.1', () => { socket.end(); resolve(true); });
            socket.on('error', () => resolve(false));
        });
        if (open) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(`The module ${words.module} does not listen on port ${port}.`);
}
async function stopWordsModule() {
    if (moduleServe !== null && moduleServe.exitCode === null && moduleServe.signalCode === null) {
        await new Promise((resolve) => {
            moduleServe.once('exit', resolve);
            moduleServe.kill('SIGTERM');
            setTimeout(resolve, 10_000);
        });
    }
    if (moduleData !== '') fs.rmSync(moduleData, { recursive: true, force: true });
}
let detailUrl = '/documents';
const otherPages = ['/approvals', '/inbox/import', '/document-types/create', '/departments', '/indexing', '/classification-rules', '/audit', '/users', '/roles', '/modules', '/system'];
const failures = [];

function luminance(rgb) {
    const [r, g, b] = rgb.map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
function ratio(a, b) {
    const [x, y] = [luminance(a), luminance(b)];
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

async function settle(page, theme, settings) {
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => document.querySelectorAll('img[loading="lazy"]').forEach((img) => { img.loading = 'eager'; }));
    await page.waitForFunction(() => [...document.querySelectorAll('img')].every((img) => img.complete), null, { timeout: 20_000 }).catch(() => {});
    if (theme !== '' && settings) await page.locator(`#theme-${theme}`).click();
    else if (theme !== '') await page.evaluate((name) => { document.documentElement.dataset.theme = name; }, theme);
    await page.mouse.move(0, 0);
    await page.waitForTimeout(500);
}

// What scrolls horizontally: the page itself, or a visible element with its own horizontal scroll bar.
async function overflow(page) {
    return page.evaluate(() => {
        const found = [];
        const root = document.documentElement;
        if (root.scrollWidth > root.clientWidth) found.push(`page +${root.scrollWidth - root.clientWidth} px`);
        for (const el of document.querySelectorAll('body *')) {
            const style = getComputedStyle(el);
            if (['auto', 'scroll'].includes(style.overflowX) && el.scrollWidth > el.clientWidth + 1 && el.offsetParent !== null) {
                found.push(`${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}${[...el.classList].map((c) => '.' + c).join('')} +${el.scrollWidth - el.clientWidth} px`);
            }
        }
        return found;
    });
}

async function overflowAt(page, label) {
    for (const width of [1280, 1024]) {
        await page.setViewportSize({ width, height: 900 });
        await page.waitForTimeout(200);
        const found = await overflow(page);
        if (found.length > 0) failures.push(`${label} at ${width} px: horizontal scrolling (${found.join(', ')})`);
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

// Tabs through the page until a link or button in the given area has the keyboard focus, then compares its outline
// colour with the background behind it (WCAG 1.4.11: at least 3 : 1).
async function focusCheck(page, area, focusable) {
    await page.locator('body').click({ position: { x: 1, y: 1 } });
    for (let i = 0; i < 80; i++) {
        await page.keyboard.press('Tab');
        const found = await page.evaluate(([selector, targets]) => {
            const el = document.activeElement;
            if (!el || !el.closest(selector) || !el.matches(targets)) return null;
            const style = getComputedStyle(el);
            let node = el.parentElement;
            let background = 'rgba(0, 0, 0, 0)';
            while (node && /rgba\(.*, 0\)$|transparent/.test(background)) { background = getComputedStyle(node).backgroundColor; node = node.parentElement; }
            return { outline: style.outlineStyle, width: style.outlineWidth, colour: style.outlineColor, background, label: (el.textContent.trim() || el.getAttribute('aria-label') || '').slice(0, 30) };
        }, [area, focusable]);
        if (found) {
            const nums = (value) => value.match(/\d+(\.\d+)?/g).slice(0, 3).map(Number);
            return { ...found, ratio: ratio(nums(found.colour), nums(found.background)) };
        }
    }
    return null;
}

const site = new URL(baseURL);
function localeCookie(code) {
    return { name: 'contexico_locale', value: code, domain: site.hostname, path: '/', expires: Math.floor(Date.now() / 1000) + 31_536_000, httpOnly: false, secure: site.protocol === 'https:', sameSite: 'Lax' };
}

function localeScript(command) {
    const print = (text) => text.split('\n').filter((line) => line.trim() !== '').forEach((line) => console.log(`[scenario-locale] ${line}`));
    let output;
    try {
        output = execFileSync('php', ['scripts/scenario-locale.php', command], {
            encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, ...(env.SCENARIO_EMAIL ? { SCENARIO_EMAIL: env.SCENARIO_EMAIL } : {}) },
        });
    } catch (error) {
        print(`${error.stdout ?? ''}\n${error.stderr ?? ''}`);
        throw new Error(`php scripts/scenario-locale.php ${command} failed (exit ${error.status ?? error.signal ?? '?'}); see the [scenario-locale] lines above.`);
    }
    print(output);
}

async function switchLocale(page, locale) {
    const current = await page.locator('html').getAttribute('lang');
    await page.locator('#locale-button').click();
    const item = page.locator(`#locale-menu [role="menuitemradio"][data-locale="${locale}"]`);
    if (current === locale) {
        await item.click();
        await page.locator('#locale-menu').waitFor({ state: 'hidden' });
        return;
    }
    const saved = page.waitForResponse((response) => response.request().method() === 'PUT' && response.url().endsWith('/api/me/locale'));
    await item.click();
    const response = await saved;
    if (!response.ok()) throw new Error(`The language ${locale} was not saved with the switcher (${response.status()}).`);
    await page.locator(`html[lang="${locale}"]`).waitFor({ state: 'attached' });
    await page.waitForLoadState('load');
}

async function openLocaleMenu(page) {
    await page.locator('#locale-button').click();
    await page.locator('#locale-menu').waitFor({ state: 'visible' });
}

async function chooseOnLogin(page) {
    const locale = await page.locator('html').getAttribute('lang');
    const other = page.locator('nav.login-languages button[data-locale]').first();
    const code = await other.getAttribute('data-locale');
    for (const [link, now] of [[other, code], [page.locator(`nav.login-languages button[data-locale="${locale}"]`), locale]]) {
        await link.click();
        await page.locator(`html[lang="${now}"]`).waitFor({ state: 'attached' });
        await page.waitForLoadState('load');
    }
}

async function moduleTexts(page, pass) {
    await page.locator('#module-settings').waitFor({ timeout: 30_000 });
    await page.waitForLoadState('networkidle');
    await page.locator('#module-settings-check').click();
    await page.locator('#module-settings-checks li').first().waitFor({ timeout: 30_000 }).catch(() => {});
    await page.waitForLoadState('networkidle');
    const lang = await page.locator('html').getAttribute('lang');
    const manifest = JSON.parse(fs.readFileSync(path.join(env.SCENARIO_MODULES_PATH, m20.module, 'manifest.json'), 'utf8'));
    const text = (entry, key) => {
        const variant = entry[`${key}_${lang}`];
        return (typeof variant === 'string' && variant.trim() !== '' ? variant : String(entry[key] ?? '')).trim();
    };
    const found = [];
    const listed = (await page.locator(`tr[data-module="${m20.module}"] td`).first().innerText()).trim();
    if (listed !== text(manifest, 'name')) found.push(`the module is listed as „${listed}“, not „${text(manifest, 'name')}“`);
    let labels = 0;
    for (const field of manifest.settings ?? []) {
        const box = page.locator(`#module-settings [data-field="${field.key}"]`);
        if (!(await box.isVisible())) continue;
        labels++;
        const shown = ((await box.locator('label').first().textContent()) ?? '').replace(/\s+/g, ' ').trim().replace(/\s*\*$/, '');
        if (shown !== text(field, 'label')) found.push(`the setting ${field.key} is labelled „${shown}“, not „${text(field, 'label')}“`);
    }
    if (labels === 0) found.push('no setting of its manifest is shown');
    console.log(`${pass} module texts of ${m20.module}: name „${listed}“, ${labels} labels checked${found.length > 0 ? '  FAIL' : ''}`);
    for (const problem of found) failures.push(`${pass} 50-moduly-nazev-a-nastaveni: ${problem}`);
}

let localeSaved = false;
process.on('exit', (code) => {
    if (moduleServe !== null && moduleServe.exitCode === null && moduleServe.signalCode === null) moduleServe.kill('SIGTERM');
    for (const child of [reportsModule.serve, reportsModule.worker]) {
        if (child !== null && child.exitCode === null && child.signalCode === null) child.kill('SIGTERM');
    }
    if (moduleData !== '') fs.rmSync(moduleData, { recursive: true, force: true });
    if (!localeSaved) return;
    try {
        localeScript('restore');
    } catch (error) {
        console.log(`[scenario-locale] FAILED: ${error.message} Run php scripts/scenario-locale.php restore by hand.`);
        if (code === 0) process.exitCode = 1;
    }
});
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => process.exit(130));
console.log(`Languages ${locales.join(', ')}: the account ${env.SCENARIO_EMAIL} is switched with the language switcher in every pass and put back at the end; do not sign in to the dev instance until this script ends.`);
localeScript('save');
localeSaved = true;
localeScript('force');
if (m19?.words_module) await startWordsModule(m19.words_module);
const browser = await chromium.launch();
const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 900 }, locale: 'cs-CZ' });
await context.route(/\/api\/documents\/\d+\/files\/\d+(\?.*)?$/, (route) => (route.request().method() === 'GET' ? route.abort() : route.continue()));
const page = await context.newPage();
if (m32) page.on('dialog', (dialog) => (dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss()).catch(() => {}));
try {
    for (const [theme, locale] of themes.flatMap((theme) => locales.map((locale) => [theme, locale]))) {
        const pass = `${theme || 'current'} ${locale}`;
        const dir = path.join(outDir, theme === '' ? '.' : theme, locale);
        fs.mkdirSync(dir, { recursive: true });
        await context.clearCookies();
        await context.addCookies([localeCookie(locale)]);
        for (const [name, url, signedIn, action, element, only] of screens) {
            if (only !== undefined && only !== locale) continue;
            if (signedIn && page.url().includes('/login')) {
                await page.locator('#email').fill(env.SCENARIO_EMAIL);
                await page.locator('#password').fill(env.SCENARIO_PASSWORD);
                await page.locator('#login-submit').click();
                await page.waitForURL('**/dashboard');
                await switchLocale(page, locale);
            }
            let target = typeof url === 'function' ? await url(page, pass) : url;
            if (target === null) continue;
            if (target.endsWith('/first')) {
                await page.goto('/documents?group=2');
                await page.waitForLoadState('networkidle');
                const href = await page.locator('table.documents-table tbody a[href*="/documents/"]').first().getAttribute('href');
                target = href ?? '/documents';
            }
            if (name === '04-detail') detailUrl = target;
            await page.setViewportSize({ width: 1280, height: 900 });
            await page.goto(target);
            await settle(page, theme, url === '/settings');
            if (action) {
                await action(page, pass);
                await settle(page, theme, false);
            }
            const cards = name.endsWith('-karty');
            if (cards) {
                await page.locator('#documents-view-cards').click();
                await page.locator('#documents-cards').waitFor();
                await page.evaluate(() => document.querySelectorAll('#documents-cards img').forEach((img) => { img.loading = 'eager'; }));
                await page.waitForFunction(() => [...document.querySelectorAll('#documents-cards img')].every((img) => img.complete), null, { timeout: 20_000 }).catch(() => {});
                await page.waitForLoadState('networkidle');
            }
            if (Array.isArray(element)) {
                const clip = await page.evaluate((selectors) => {
                    const boxes = selectors.map((selector) => document.querySelector(selector).getBoundingClientRect());
                    const [left, top] = [Math.min(...boxes.map((box) => box.left)), Math.min(...boxes.map((box) => box.top))];
                    const [right, bottom] = [Math.max(...boxes.map((box) => box.right)), Math.max(...boxes.map((box) => box.bottom))];
                    return { x: left + window.scrollX, y: top + window.scrollY, width: right - left, height: bottom - top };
                }, element);
                await page.screenshot({ path: path.join(dir, `${name}.png`), fullPage: true, clip });
            } else if (element === 'viewport') await page.screenshot({ path: path.join(dir, `${name}.png`) });
            else if (element) await page.locator(element).screenshot({ path: path.join(dir, `${name}.png`) });
            else await page.screenshot({ path: path.join(dir, `${name}.png`), fullPage: true });
            const lang = await page.locator('html').getAttribute('lang');
            if (lang !== locale) failures.push(`${pass} ${name}: the page is in ${lang}, not in ${locale}`);
            const before = failures.length;
            await overflowAt(page, `${pass} ${name}`);
            console.log(`${pass} ${name}${lang !== locale ? `  (language ${lang}!)` : ''}${failures.length > before ? '  (horizontal scrolling!)' : ''}`);
            if (cards) await page.locator('#documents-view-table').click();
            if (action) await page.keyboard.press('Escape');
            await page.unrouteAll({ behavior: 'ignoreErrors' });
        }
        if (theme === '') continue;
        if (theme === themes[0]) {
            for (const url of otherPages) {
                await page.goto(url);
                await settle(page, theme, false);
                const lang = await page.locator('html').getAttribute('lang');
                if (lang !== locale) failures.push(`${pass} ${url}: the page is in ${lang}, not in ${locale}`);
                await overflowAt(page, `${pass} ${url}`);
            }
        }

        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto('/document-types');
        await settle(page, theme, false);
        for (const [area, label, focusable] of [['.content', 'content', 'a,button'], ['.sidebar', 'side panel', 'a,button'], ['.topbar', 'header', 'a,button'], ['.topsearch', 'search field', 'input']]) {
            const focus = await focusCheck(page, area, focusable);
            if (focus === null) { failures.push(`${pass}: no focusable link or button in the ${label}`); continue; }
            if (area === '.content') await page.screenshot({ path: path.join(dir, '09-fokus.png') });
            const ok = focus.outline !== 'none' && parseFloat(focus.width) >= 2 && focus.ratio >= 3;
            console.log(`${pass} focus in ${label} („${focus.label}“): ${focus.outline} ${focus.width} ${focus.colour} on ${focus.background} = ${focus.ratio.toFixed(2)} : 1${ok ? '' : '  FAIL'}`);
            if (!ok) failures.push(`${pass}: focus in the ${label} is not visible enough (${focus.ratio.toFixed(2)} : 1)`);
        }

        await page.emulateMedia({ media: 'print' });
        for (const [url, shot] of [['/dashboard', '10-tisk-prehled'], [detailUrl, '11-tisk-detail']]) {
            await page.goto(url);
            await settle(page, theme, false);
            const printed = await page.evaluate(() => [getComputedStyle(document.body).backgroundColor, getComputedStyle(document.querySelector('.topbar')).backgroundColor, getComputedStyle(document.querySelector('.form-panel, .panel') ?? document.body).backgroundColor]);
            await page.screenshot({ path: path.join(dir, `${shot}.png`) });
            const light = printed[0] === 'rgb(244, 246, 248)' && printed[1] === 'rgb(255, 255, 255)' && printed[2] === 'rgb(255, 255, 255)';
            console.log(`${pass} print ${url}: page ${printed[0]}, header ${printed[1]}, panel ${printed[2]}${light ? ' (light theme)' : '  FAIL'}`);
            if (!light) failures.push(`${pass}: print of ${url} does not use the light theme`);
        }
        await page.emulateMedia({ media: 'screen' });
    }
} finally {
    // The copy of the scenario module stays deactivated with its due date field restored, also after a failure.
    if (m20) {
        await page.emulateMedia({ media: 'screen' });
        await page.goto('/dashboard');
        await reportsState(page, { active: false });
    }
}
await context.close();
await browser.close();
await stopWordsModule();
if (failures.length > 0) {
    console.log(`\nFAILED:\n${failures.join('\n')}`);
    process.exit(1);
}
console.log('\nAll checks passed.');
