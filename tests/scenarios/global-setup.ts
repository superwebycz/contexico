import type { FullConfig } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

/**
 * The storage state every browser context of the scenarios starts with (use.storageState): the cookie
 * contexico_locale=cs for the host of SCENARIO_URL, so the scenarios stay Czech whatever the default language of the
 * instance (milestone 21, part D1).
 */
export const CZECH_STATE = path.join(ROOT, 'storage/e2e/scenario-state-cs.json');

const ONE_YEAR = 31_536_000;

function print(output: string): void {
    for (const line of output.split('\n').filter((text) => text.trim() !== '')) {
        console.log(`[scenario-locale] ${line}`);
    }
}

/**
 * Runs scripts/scenario-locale.php and prints its lines with the prefix [scenario-locale] (scripts/user-tests.sh copies
 * them into the protocol); a failure stops with the output of the script.
 */
export function localeScript(command: 'save' | 'force' | 'restore'): void {
    let output: string;
    try {
        output = execFileSync('php', ['scripts/scenario-locale.php', command], { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    } catch (error) {
        const failed = error as { stdout?: string; stderr?: string; status?: number | null };
        print(`${failed.stdout ?? ''}\n${failed.stderr ?? ''}`);
        throw new Error(`php scripts/scenario-locale.php ${command} failed (exit ${failed.status ?? '?'}); see the [scenario-locale] lines above.`);
    }
    print(output);
}

/**
 * Saves the language of the SCENARIO_EMAIL account and the default language of the instance (an older saved state from
 * an interrupted run is reported with its age and kept), sets the account to cs only when it has another own choice,
 * and writes the storage state with the cookie cs. globalTeardown puts the saved state back.
 */
export default async function globalSetup(config: FullConfig): Promise<void> {
    localeScript('save');
    localeScript('force');
    const baseURL = new URL(String(config.projects[0]?.use.baseURL ?? process.env.SCENARIO_URL ?? 'http://localhost:8000'));
    const cookie = {
        name: 'contexico_locale',
        value: 'cs',
        domain: baseURL.hostname,
        path: '/',
        expires: Math.floor(Date.now() / 1000) + ONE_YEAR,
        httpOnly: false,
        secure: baseURL.protocol === 'https:',
        sameSite: 'Lax',
    };
    fs.mkdirSync(path.dirname(CZECH_STATE), { recursive: true });
    fs.writeFileSync(CZECH_STATE, JSON.stringify({ cookies: [cookie], origins: [] }, null, 4) + '\n');
    print(`Every browser context starts with the cookie contexico_locale=cs for ${baseURL.hostname} (${path.relative(ROOT, CZECH_STATE)}).`);
}
