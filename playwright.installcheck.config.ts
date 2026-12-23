import { defineConfig, devices } from '@playwright/test';

// Smoke test of a fresh installation, started by scripts/install-check.sh (composer install-check) against a
// temporary database; never part of composer user-tests.
export default defineConfig({
    testDir: './tests/install-check',
    outputDir: process.env.INSTALL_CHECK_OUTPUT_DIR ?? './storage/e2e/install-check-results',
    workers: 1,
    retries: 0,
    timeout: 240_000,
    expect: { timeout: 10_000 },
    reporter: [['list'], ['json', { outputFile: process.env.INSTALL_CHECK_JSON_REPORT ?? './storage/e2e/install-check-report.json' }]],
    use: {
        baseURL: process.env.INSTALL_CHECK_URL,
        locale: process.env.INSTALL_CHECK_LOCALE === 'cs' ? 'cs-CZ' : 'en-US',
        timezoneId: 'Europe/Prague',
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
