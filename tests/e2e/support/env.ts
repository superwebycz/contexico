import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const PORT = Number(process.env.E2E_PORT ?? 8765);
export const BASE_URL = `http://127.0.0.1:${PORT}`;
export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const STATE_DIR = path.join(ROOT, 'storage/e2e/state');
export const DOCUMENTS_ROOT = path.join(ROOT, 'storage/e2e/documents');
export const THUMBNAILS_ROOT = path.join(ROOT, 'storage/e2e/thumbnails');
export const INBOX_ROOT = path.join(ROOT, 'storage/e2e/inbox');
export const MODULES_ROOT = path.join(ROOT, 'storage/e2e/modules');
export const FIXTURES = path.join(ROOT, 'tests/Fixtures/files');
export const PASSWORD = 'e2e-password';
export const MS_TEST_IMAP_PORT = 18591;
export const MS_TEST_OAUTH_PORT = 18592;
export const MS_TEST_AUTHORIZE_URL = `http://127.0.0.1:${MS_TEST_OAUTH_PORT}/authorize`;
export const MS_TEST_TOKEN_URL = `http://127.0.0.1:${MS_TEST_OAUTH_PORT}/token`;
export const MS_TEST_IMAP = `127.0.0.1:${MS_TEST_IMAP_PORT}`;
export const MS_REDIRECT_URI = `${BASE_URL}/inbox/import/microsoft`;
export const OTHER_ORIGIN = `http://localhost:${PORT}`;

export type Role = 'admin' | 'alice' | 'bob' | 'carol' | 'dave' | 'erin' | 'frank';

export const USERS: Record<Role, { email: string; name: string }> = {
    admin: { email: 'admin@e2e.test', name: 'Admin E2E' },
    alice: { email: 'alice@e2e.test', name: 'Alice Nováková' },
    bob: { email: 'bob@e2e.test', name: 'Bob Svoboda' },
    carol: { email: 'carol@e2e.test', name: 'Carol Dvořáková' },
    dave: { email: 'dave@e2e.test', name: 'Dave Procházka' },
    erin: { email: 'erin@e2e.test', name: 'Erin Horáková' },
    frank: { email: 'frank@e2e.test', name: 'Frank Novotný' },
};

export const DROP_USER = { account: 'drop-user', email: 'drop-user@e2e.test', name: 'Drop User E2E' } as const;

export type Account = Role | typeof DROP_USER.account;

export function serverEnv(): Record<string, string> {
    return {
        ...(process.env as Record<string, string>),
        APP_ENV: 'e2e',
        APP_DEBUG: 'false',
        APP_URL: BASE_URL,
        APP_LOCALE: 'cs',
        DB_DATABASE: process.env.E2E_DB_DATABASE ?? 'contexico_e2e',
        CACHE_STORE: 'array',
        SESSION_DRIVER: 'database',
        DOCUMENTS_STORAGE_ROOT: DOCUMENTS_ROOT,
        THUMBNAILS_STORAGE_ROOT: THUMBNAILS_ROOT,
        PHP_CLI_SERVER_WORKERS: '4',
        LOG_CHANNEL: 'single',
        QUEUE_CONNECTION: 'sync',
        INBOX_ENABLED: 'true',
        INBOX_PATH: INBOX_ROOT,
        INBOX_PROCESSED_PATH: '',
        INBOX_REJECTED_PATH: '',
        INBOX_SETTLE_SECONDS: '0',
        LOGIN_PER_MINUTE: '60',
        MODULES_ENABLED: 'true',
        MODULES_PATH: MODULES_ROOT,
        MAIL_MS_TEST_AUTHORIZE_URL: MS_TEST_AUTHORIZE_URL,
        MAIL_MS_TEST_TOKEN_URL: MS_TEST_TOKEN_URL,
        MAIL_MS_TEST_IMAP: MS_TEST_IMAP,
        SANCTUM_STATEFUL_DOMAINS: `localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1,127.0.0.1:${PORT},localhost:${PORT}`,
    };
}
