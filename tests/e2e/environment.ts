import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const projectRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

export interface PlaywrightUrls {
    apiUrl: string;
    baseUrl: string;
}

const LIVE_DOCUNINJA_SPEC = /client-portal-(mobile-)?quote-docuninja\.spec\.ts/;
/** Playwright account lane provisioned for DocuNinja (README lane 7). */
export const LIVE_DOCUNINJA_ACCOUNT_OFFSET = 6;

export function loadPlaywrightEnvironment(): void {
    for (const envFile of ['.env', '.env.testing', '.env.playwright']) {
        const path = resolve(projectRoot, envFile);

        if (existsSync(path)) {
            process.loadEnvFile(path);
        }
    }
}

/**
 * The Playwright Test Explorer (and `playwright test path/to/docuninja.spec.ts`)
 * does not run npm scripts, so it never sees PLAYWRIGHT_LIVE_DOCUNINJA from
 * `test:e2e:docuninja`. When the CLI targets only a connected DocuNinja spec,
 * apply those defaults; a full-suite run does not match and stays opt-out.
 */
export function applyLiveDocuNinjaEnvFromArgv(argv: string[] = process.argv): void {
    const command = argv.join(' ');

    if (!LIVE_DOCUNINJA_SPEC.test(command)) {
        return;
    }

    if (process.env.PLAYWRIGHT_LIVE_DOCUNINJA === undefined) {
        process.env.PLAYWRIGHT_LIVE_DOCUNINJA = '1';
    }

    if (process.env.PLAYWRIGHT_ACCOUNT_OFFSET === undefined) {
        process.env.PLAYWRIGHT_ACCOUNT_OFFSET = String(LIVE_DOCUNINJA_ACCOUNT_OFFSET);
    }

    if (command.includes('client-portal-mobile-docuninja') && process.env.PLAYWRIGHT_MOBILE === undefined) {
        process.env.PLAYWRIGHT_MOBILE = '1';
    }
}

export function resolvePlaywrightUrls(
    environment: NodeJS.ProcessEnv = process.env,
): PlaywrightUrls {
    const apiUrl =
        environment.APP_URL ??
        environment.VITE_API_URL ??
        'http://localhost:8000';

    return {
        apiUrl,
        baseUrl: environment.CLIENT_PORTAL_BASE_URL ?? apiUrl,
    };
}
