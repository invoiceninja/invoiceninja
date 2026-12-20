import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync, existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { Page } from '@playwright/test';
import { createApiContext, getCompany, type CompanyEntity } from './api-helpers';
import { test as base, expect } from './fixtures';

const project_root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
interface ServerState { origin: string; directory: string; now: number; multi_db: boolean }
interface SecurityServer { origin: string; root: string; state_path: string }
interface CapturedMail { email: string; code: string }
export interface PortalSecurity {
    company: CompanyEntity;
    settings: (changes: Record<string, unknown>) => Promise<void>;
    advance: (seconds: number) => void;
    multiDb: (enabled: boolean) => void;
    control: <T>(operation: string, data?: Record<string, unknown>) => T;
    outbox: () => CapturedMail[];
    latestCode: (email: string) => string;
}

function writeState(path: string, state: ServerState): void {
    writeFileSync(path + '.tmp', JSON.stringify(state));
    renameSync(path + '.tmp', path);
}

async function freePort(): Promise<number> {
    const server = createServer();
    await new Promise<void>((resolve_port) => server.listen(0, '127.0.0.1', resolve_port));
    const address = server.address();
    if (!address || typeof address === 'string') throw new Error('Cannot reserve portal test port.');
    await new Promise<void>((resolve_close) => server.close(() => resolve_close()));
    return address.port;
}

export const test = base.extend<{ security: PortalSecurity }, { security_server: SecurityServer }>({
    security_server: [async ({}, use) => {
        const port = await freePort();
        const origin = `http://127.0.0.1:${port}`;
        const root = mkdtempSync(resolve(tmpdir(), 'portal-security-'));
        mkdirSync(resolve(root, 'sessions'));
        const state_path = resolve(root, 'state.json');
        writeState(state_path, { origin, directory: root, now: Math.floor(Date.now() / 1000), multi_db: false });
        const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/Support/PortalSecurity/router.php'], {
            cwd: project_root,
            env: { ...process.env, PORTAL_SECURITY_STATE: state_path },
            stdio: ['ignore', 'ignore', 'pipe'],
        });
        let server_log = '';
        server.stderr.on('data', (chunk) => { server_log = (server_log + String(chunk)).slice(-6000); });
        try {
            await expect.poll(async () => {
                if (server.exitCode !== null) throw new Error(`Portal test server exited: ${server_log}`);
                try { return (await fetch(origin + '/portal/invitation_otp/startup-probe')).status; }
                catch { return 0; }
            }, { timeout: 15_000 }).toBe(404);
            await use({ origin, root, state_path });
        } finally {
            if (process.env.PORTAL_SECURITY_DEBUG === '1') {
                writeFileSync(resolve(root, 'server.log'), server_log);
                console.log('Portal security diagnostics:', root);
            }
            server.kill('SIGTERM');
            await new Promise<void>((resolve_exit) => {
                if (server.exitCode !== null) resolve_exit();
                else server.once('exit', () => resolve_exit());
            });
            if (process.env.PORTAL_SECURITY_DEBUG !== '1') rmSync(root, { recursive: true, force: true });
        }
    }, { scope: 'worker' }],

    workerApi: [async ({ account, security_server }, use) => {
        const api = await createApiContext(security_server.origin, account.ownerEmail, account.password);
        try { await use(api); }
        finally { await api.request.dispose(); }
    }, { scope: 'worker' }],

    baseURL: async ({ security_server }, use) => { await use(security_server.origin); },

    security: [async ({ security_server, api, companyGuard: company_guard, page }, use) => {
        const directory = mkdtempSync(resolve(security_server.root, 'case-'));
        mkdirSync(resolve(directory, 'sessions'));
        let state: ServerState = { origin: security_server.origin, directory, now: Math.floor(Date.now() / 1000), multi_db: false };
        writeState(security_server.state_path, state);
        const company = await getCompany(api.context);
        const requests: Array<Record<string, unknown>> = [];
        if (process.env.PORTAL_SECURITY_DEBUG === '1') {
            page.on('response', (response) => requests.push({ method: response.request().method(), path: new URL(response.url()).pathname.slice(0, 90), status: response.status(), location: response.headers().location?.slice(0, 90) }));
            page.on('console', (message) => { if (message.type() === 'error') requests.push({ browser_error: message.text().slice(0, 300) }); });
        }
        let settings = { ...(company.settings as Record<string, unknown>) };
        const outbox = (): CapturedMail[] => {
            const path = resolve(directory, 'outbox.jsonl');
            return existsSync(path) ? readFileSync(path, 'utf8').trim().split('\n').filter(Boolean).map((line) => JSON.parse(line)) : [];
        };
        // Keep real application/browser traffic local; document PDF generation is unrelated.
        await page.route('**/client/showBlob/**', (route) => route.abort());
        await use({
            company,
            async settings(changes) {
                settings = { ...settings, ...changes };
                const saved_company = await company_guard.update({ settings, portal_mode: 'domain', portal_domain: state.origin });
                expect(saved_company.settings).toMatchObject(changes);
                expect(saved_company.portal_domain).toBe(state.origin);
            },
            advance(seconds) { state = { ...state, now: state.now + seconds }; writeState(security_server.state_path, state); },
            multiDb(enabled) { state = { ...state, multi_db: enabled }; writeState(security_server.state_path, state); },
            control<T>(operation: string, data: Record<string, unknown> = {}): T {
                const raw = execFileSync('php', ['tests/Support/PortalSecurity/control.php', operation], {
                    cwd: project_root,
                    env: { ...process.env, PORTAL_SECURITY_STATE: security_server.state_path },
                    input: JSON.stringify({ ...data, company_key: company.company_key }),
                    encoding: 'utf8',
                });
                try {
                    return JSON.parse(raw.trim()) as T;
                } catch {
                    if (process.env.PORTAL_SECURITY_DEBUG === '1') {
                        writeFileSync(resolve(directory, 'control-error.txt'), raw);
                    }
                    throw new Error(`Portal security fixture ${operation} did not return JSON. Enable PORTAL_SECURITY_DEBUG for its PHP error output.`);
                }
            },
            outbox,
            latestCode(email) {
                const mail = outbox().filter((message) => message.email.toLowerCase() === email.toLowerCase()).at(-1);
                if (!mail) throw new Error('No OTP mail was captured for the test contact.');
                return mail.code;
            },
        });
        if (process.env.PORTAL_SECURITY_DEBUG === '1') writeFileSync(resolve(directory, 'requests.json'), JSON.stringify(requests, null, 2));
    }, { auto: true }],
});

export async function csrfToken(page: Page): Promise<string> {
    return page.locator('input[name="_token"]').first().inputValue();
}

export async function submitCode(page: Page, code: string): Promise<void> {
    await page.locator('#code').fill(code);
    await page.locator('#verify-code').click();
    await page.waitForLoadState('domcontentloaded');
}

export { expect };
