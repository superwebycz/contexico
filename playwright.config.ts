import { defineConfig, devices } from '@playwright/test';
import { BASE_URL, PORT, serverEnv } from './tests/e2e/support/env';

export default defineConfig({
    testDir: './tests/e2e',
    outputDir: process.env.E2E_OUTPUT_DIR ?? './storage/e2e/results',
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: 0,
    timeout: 30_000,
    expect: { timeout: 7_000 },
    reporter: [
        ['list'],
        ['html', { outputFolder: process.env.E2E_REPORT_DIR ?? './storage/e2e/report', open: 'never' }],
        ...(process.env.E2E_JSON_REPORT ? [['json', { outputFile: process.env.E2E_JSON_REPORT }] as const] : []),
    ],
    globalSetup: './tests/e2e/global-setup.ts',
    use: {
        baseURL: BASE_URL,
        locale: 'cs-CZ',
        timezoneId: 'Europe/Prague',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    ],
    webServer: {
        command: `php artisan serve --host=127.0.0.1 --port=${PORT}`,
        url: `${BASE_URL}/api/health`,
        env: serverEnv(),
        reuseExistingServer: false,
        timeout: 60_000,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 10_000 },
        stdout: 'ignore',
        stderr: 'pipe',
    },
});
