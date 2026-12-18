import { defineConfig, devices } from '@playwright/test';
import fs from 'node:fs';
import { CZECH_STATE } from './tests/scenarios/global-setup';

const envFile = '.env.scenarios';
if (fs.existsSync(envFile)) {
    for (const line of fs.readFileSync(envFile, 'utf8').split('\n')) {
        const match = line.match(/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/);
        if (match && process.env[match[1]] === undefined) {
            process.env[match[1]] = match[2].replace(/^['"]|['"]$/g, '');
        }
    }
}

export default defineConfig({
    testDir: './tests/scenarios',
    outputDir: process.env.SCENARIO_OUTPUT_DIR ?? './storage/e2e/scenario-results',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 300_000,
    expect: { timeout: 10_000 },
    reporter: [['list'], ['json', { outputFile: process.env.SCENARIO_JSON_REPORT ?? './storage/e2e/scenario-report.json' }]],
    globalSetup: './tests/scenarios/global-setup.ts',
    globalTeardown: './tests/scenarios/global-teardown.ts',
    use: {
        baseURL: process.env.SCENARIO_URL ?? 'http://localhost:8000',
        storageState: CZECH_STATE,
        locale: 'cs-CZ',
        timezoneId: 'Europe/Prague',
        headless: process.env.SCENARIO_HEADLESS === '1',
        viewport: null,
        launchOptions: {
            slowMo: Number(process.env.SCENARIO_SLOWMO ?? 600),
            args: ['--start-maximized'],
        },
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        navigationTimeout: 30_000,
        actionTimeout: 30_000,
    },
    projects: [{ name: 'chromium', use: { userAgent: devices['Desktop Chrome'].userAgent } }],
});
