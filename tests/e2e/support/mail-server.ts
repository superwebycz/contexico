import { readFileSync } from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import imapkit from 'imapkit';
import { ROOT } from './env';

/**
 * The test mail server of the e2e tests and the scenarios (milestone 30, T16, P0-T18): imapkit in the process of
 * Playwright, plain TCP on 127.0.0.1 only, so a mailbox of Contexico reaches it with "No encryption" and the option
 * "The server is in the local network or on this computer". Nothing here ever talks to a real mail server; the
 * credentials are test values of this server only.
 */

export const MAIL_HOST = '127.0.0.1';
export const MAIL_USER = 'faktury@example.test';
export const MAIL_PASSWORD = 'Tajne-heslo-123';

/** The test messages of milestone 30 (RFC 5322 sources with fictitious domains only). */
export const MAIL_FIXTURES = path.join(ROOT, 'tests/Fixtures/mail');

/**
 * A test message of tests/Fixtures/mail with every RUNID replaced by $token (subject, Message-ID and names of the
 * attachments), with CRLF line ends as a mail server stores it.
 */
export function mailFixture(name: string, token: string): string {
    return readFileSync(path.join(MAIL_FIXTURES, name), 'utf8').replaceAll('RUNID', token).replace(/\r?\n/g, '\r\n');
}

export type MailServerOptions = {
    /** the capability MOVE (default on); without it Contexico only marks messages as read */
    move?: boolean;
    /** the capability UIDPLUS (default on) */
    uidplus?: boolean;
    /** SASL-IR (default on) */
    saslIr?: boolean;
    /** personal folders only under "INBOX." with the delimiter "." (Courier, older Cyrus) */
    inboxNamespace?: boolean;
    /** folders besides INBOX (default: Archiv) */
    folders?: string[];
    /** a fixed port, e.g. to start again on the port of a stopped server (default: a free one) */
    port?: number;
};

export type OAuthConsent = 'approve' | 'deny' | 'prompt';

export type OAuthDecision = OAuthConsent | 'wrong-state' | { error: string; description?: string };

export type MailServerOAuth = {
    port: number;
    redirectUri: string;
    clients: Record<string, OAuthConsent>;
    users: string[];
    rotateRefreshTokens?: boolean;
};

export type OAuthEvent = {
    type: string;
    client?: string | null;
    user?: string | null;
    grant?: string | null;
    result?: string | null;
    decision?: string;
    source?: string;
    reason?: string | null;
    tokens?: number;
    via?: string;
};

export type TestOAuthProvider = {
    issuer: string;
    events(): OAuthEvent[];
    count(match: Partial<OAuthEvent>): number;
    queueDecision(decision: OAuthDecision, client?: string): void;
    queueClaims(claims: Record<string, unknown>): void;
    revoke(filter: { client?: string; user?: string }): number;
};

export const MS_MAIL_SCOPE = 'https://outlook.office.com/IMAP.AccessAsUser.All';

const OAUTH_EVENT_KEYS = ['type', 'client', 'user', 'grant', 'result', 'decision', 'source', 'reason', 'tokens', 'via'] as const;

export type StoredMessage = { uid: number; flags: string[]; size: number };

export type TestMailServer = {
    host: string;
    port: number;
    user: string;
    password: string;
    /** delivers a message (RFC 5322 source) into a folder, INBOX by default */
    addMessage(raw: string, options?: { folder?: string; flags?: string[]; internaldate?: Date }): { uid: number; uidvalidity: number };
    /** the names of all folders as the server lists them */
    folders(): string[];
    /** the messages of a folder with their flags */
    messages(folder?: string): StoredMessage[];
    /** the flags of one message, e.g. to check that only \Seen was set and nothing is marked \Deleted */
    flags(uid: number, folder?: string): string[];
    /** how many connections the server has accepted so far */
    connections(): number;
    /** the capabilities the server announces before and after the login of the test user (one more connection) */
    capabilities(): Promise<string[]>;
    stop(): Promise<void>;
};

/**
 * Asks the server on the port for its capabilities over a plain socket: CAPABILITY before the login, LOGIN with the test
 * user, CAPABILITY again and LOGOUT. Returns every capability of both answers and of response codes, upper case.
 */
function askCapabilities(port: number, user = MAIL_USER): Promise<string[]> {
    return new Promise((resolve, reject) => {
        const socket = net.connect(port, MAIL_HOST);
        const found = new Set<string>();
        const commands = ['A1 CAPABILITY', `A2 LOGIN "${user}" "${MAIL_PASSWORD}"`, 'A3 CAPABILITY', 'A4 LOGOUT'];
        let buffer = '';
        let sent = 0;
        const timer = setTimeout(() => {
            socket.destroy();
            reject(new Error('The test mail server did not answer CAPABILITY in time.'));
        }, 5000);
        const next = (): void => {
            socket.write(`${commands[sent]}\r\n`);
            sent += 1;
        };
        socket.on('error', () => undefined);
        socket.on('close', () => {
            clearTimeout(timer);
            resolve([...found].sort());
        });
        socket.on('data', (chunk) => {
            buffer += chunk.toString('utf8');
            for (let end = buffer.indexOf('\r\n'); end !== -1; end = buffer.indexOf('\r\n')) {
                const line = buffer.slice(0, end);
                buffer = buffer.slice(end + 2);
                const listed = /^\* CAPABILITY (.*)$/i.exec(line) ?? /\[CAPABILITY ([^\]]*)\]/i.exec(line);
                listed?.[1].split(' ').filter(Boolean).forEach((capability) => found.add(capability.toUpperCase()));
                if (sent === 0 && line.startsWith('* OK')) next();
                else if (sent > 0 && sent < commands.length && line.startsWith(`A${sent} `)) next();
                else if (sent === commands.length && line.startsWith(`A${sent} `)) socket.end();
            }
        });
    });
}

/**
 * Starts imapkit on 127.0.0.1 with the plugins SASL-IR, MOVE and UIDPLUS (each can be switched off) and one user with
 * the test password.
 */
export function startTestMailServer(options: MailServerOptions & { port: number; oauth: MailServerOAuth }): Promise<TestMailServer & { oauth: TestOAuthProvider }>;
export function startTestMailServer(options?: MailServerOptions): Promise<TestMailServer>;
export async function startTestMailServer(options: MailServerOptions & { oauth?: MailServerOAuth } = {}): Promise<TestMailServer & { oauth?: TestOAuthProvider }> {
    const oauth = options.oauth;
    if (oauth && (options.port === undefined || options.saslIr === false)) {
        throw new Error('The test server of Microsoft 365 needs a fixed port and SASL-IR.');
    }
    const plugins: string[] = [];
    if (options.saslIr !== false) plugins.push('SASL-IR');
    if (oauth) plugins.push('XOAUTH2');
    if (options.move !== false) plugins.push('MOVE');
    if (options.uidplus !== false) plugins.push('UIDPLUS');
    const folders = Object.fromEntries((options.folders ?? ['Archiv']).map((name) => [name, {}]));
    const storage = options.inboxNamespace
        ? { INBOX: {}, 'INBOX.': { separator: '.', folders } }
        : { INBOX: {}, '': { separator: '/', folders } };
    const names = oauth ? oauth.users : [MAIL_USER];
    const users = Object.fromEntries(names.map((name) => [name, { password: MAIL_PASSWORD }]));
    const provider = oauth
        ? {
            port: oauth.port,
            host: MAIL_HOST,
            mailScope: MS_MAIL_SCOPE,
            rotateRefreshTokens: oauth.rotateRefreshTokens ?? true,
            clients: Object.fromEntries(Object.entries(oauth.clients).map(([id, consent]) => [id, { name: `Contexico e2e (${consent})`, redirectUris: [oauth.redirectUri], consent }])),
        }
        : undefined;

    const server = imapkit({ plugins, storage, users, ...(provider ? { oauth: provider } : {}) });
    let accepted = 0;
    server.on('session', (event: { type: string }) => {
        if (event.type === 'open') accepted += 1;
    });
    const events: OAuthEvent[] = [];
    server.on('oauth', (event: Record<string, unknown>) => {
        events.push(Object.fromEntries(OAUTH_EVENT_KEYS.filter((key) => event[key] !== undefined).map((key) => [key, event[key]])) as OAuthEvent);
    });
    const port = await server.start(options.port ?? 0, MAIL_HOST);
    const control = server.control;

    return {
        host: MAIL_HOST,
        port,
        user: names[0],
        password: MAIL_PASSWORD,
        addMessage: (raw, message = {}) => control.addMessage(message.folder ?? 'INBOX', { raw, flags: message.flags, internaldate: message.internaldate }),
        folders: () => control.listMailboxes().map((mailbox) => mailbox.path),
        messages: (folder = 'INBOX') => control.listMessages(folder).map((message) => ({ uid: message.uid, flags: message.flags, size: message.size })),
        flags: (uid, folder = 'INBOX') => control.listMessages(folder, { uids: [uid] }).flatMap((message) => message.flags),
        connections: () => accepted,
        capabilities: () => askCapabilities(port, names[0]),
        stop: () => server.stop(),
        ...(oauth
            ? {
                oauth: {
                    issuer: String(control.getOAuthInfo().issuer),
                    events: () => events.map((event) => ({ ...event })),
                    count: (match: Partial<OAuthEvent>) => events.filter((event) => Object.entries(match).every(([key, value]) => event[key as keyof OAuthEvent] === value)).length,
                    queueDecision: (decision: OAuthDecision, client?: string) => {
                        control.queueOAuthDecision({ decision, client, count: 1 });
                    },
                    queueClaims: (claims: Record<string, unknown>) => {
                        control.queueOAuthTokenFault({ grant: 'authorization_code', claims, count: 1 });
                    },
                    revoke: (filter: { client?: string; user?: string }) => Number(control.revokeOAuthTokens(filter).revoked),
                },
            }
            : {}),
    };
}
