import { bulkAction, getCompany, getEntity, updateCompany } from './api-helpers';
import { createAndLogInClient, drawSignature, selectEntityTableRow } from './client-portal-helpers';
import { uniqueName, type ApiFixture } from './fixtures';
import { documentDefaults, isoDate, type PortalEntity } from './portal-entity-helpers';
import { expect, test } from './portal-security-fixtures';
import type { Page } from '@playwright/test';

test.describe.configure({ timeout: 120_000 });
let original_modules: boolean | null = null;

test.beforeEach(async ({ api, security }) => {
    await security.settings({ enable_portal_key_login: true, portal_link_otp_after_days: 0,
        enable_client_portal_password: false });
    original_modules = security.control<boolean>('quote_docuninja_modules', { enabled: false });
    const company = await getCompany(api.context);
    await updateCompany(api.context, { ...company, update_products: false, calculate_taxes: false });
});

test.afterEach(({ security }) => {
    if (original_modules !== null) security.control('quote_docuninja_modules', { enabled: original_modules });
    original_modules = null;
});

async function createQuote(api: ApiFixture, page: Page, with_options: boolean, mode: string) {
    const client = await createAndLogInClient(api, page, { settings: {
        require_quote_signature: mode.includes('canvas'),
        show_accept_quote_terms: mode.includes('terms'),
        accept_client_input_quote_approval: mode.includes('po'),
    } });
    const quote = await api.createEntityFromBlank<PortalEntity>('quotes', {
        ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
        discount: 0, tax_rate1: 0, tax_rate2: 0, tax_rate3: 0, terms: 'Agreed test terms',
        line_items: [{ product_key: 'Required work', quantity: 1, cost: 100 },
            ...(with_options ? [{ product_key: 'Optional work', quantity: 1, cost: 40, is_optional: true }] : [])],
    });
    await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
    await page.goto(`/client/quotes/${quote.id}`);
    if (with_options) {
        await page.getByRole('checkbox', { name: 'Optional work', exact: true }).check();
        await page.getByRole('button', { name: 'Review quote' }).click();
    }
    await expect(page.locator('#approve-button')).toBeVisible();
    return quote;
}

for (const with_options of [false, true]) {
    for (const mode of ['ordinary', 'canvas', 'terms', 'po canvas terms', 'reject']) {
        test(`does not announce its own ${mode} submission ${with_options ? 'with' : 'without'} options`, async ({ api, page, security }) => {
            const quote = await createQuote(api, page, with_options, mode);
            const alerts: string[] = [];
            let observed_pending = 0;
            page.on('dialog', async dialog => { alerts.push(dialog.message()); await dialog.accept(); });
            page.on('console', message => {
                if (message.text().startsWith('quote-submit-pending:')) observed_pending = Number(message.text().split(':')[1]);
            });
            await page.evaluate(() => {
                const native_submit = HTMLFormElement.prototype.submit;
                HTMLFormElement.prototype.submit = function () {
                    console.log('quote-submit-pending:' + (window as any).Alpine.store('quote_polling').pending_transitions);
                    native_submit.call(this);
                };
            });

            let release_response!: () => void;
            let mark_saved!: () => void;
            const response_gate = new Promise<void>(resolve => { release_response = resolve; });
            const saved = new Promise<void>(resolve => { mark_saved = resolve; });
            await page.route('**/client/quotes/approve', async route => {
                if (route.request().method() !== 'POST') return route.fallback();
                const response = await route.fetch({ maxRedirects: 0 });
                mark_saved();
                await response_gate;
                await route.fulfill({ response });
            });

            let submit_button = page.locator('#approve-button');
            if (mode === 'reject') {
                await page.locator('#reject-button').click();
                await page.locator('#reject_reason').fill('Test rejection');
                submit_button = page.locator('#reject-confirm-button');
            } else if (mode !== 'ordinary') {
                await page.locator('#approve-button').click();
                if (mode.includes('po')) {
                    await page.locator('#user_input').fill('PO-LOCAL-TRANSITION');
                    await page.locator('#input-next-step').click();
                }
                if (mode.includes('canvas')) {
                    await expect(page.locator('#displaySignatureModal')).toBeVisible();
                    await drawSignature(page);
                    if (mode.includes('terms')) await page.locator('#signature-next-step').click();
                    else submit_button = page.locator('#signature-next-step');
                }
                if (mode.includes('terms')) {
                    await expect(page.locator('#displayTermsModal')).toBeVisible();
                    submit_button = page.locator('#accept-terms-button');
                }
            }
            const submission = submit_button.click();
            try {
                await saved;
                expect(observed_pending).toBe(1);
                expect(security.control<any>('quote_revision', { quote_id: quote.id }).status_id).toBe(mode === 'reject' ? 5 : 3);
                // Hold the old page past the real polling interval after the write.
                await page.waitForTimeout(3500);
                expect(alerts).toEqual([]);
            } finally {
                release_response();
            }
            await submission;
            if (mode === 'reject') await expect(page).toHaveURL(/\/client\/quotes$/);
            else await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            expect(alerts).toEqual([]);
            const current = await getEntity<PortalEntity & { po_number: string }>(api.context, 'quotes', quote.id);
            expect(Number(current.status_id)).toBe(mode === 'reject' ? 5 : 3);
            expect(Number(current.amount)).toBe(with_options && mode !== 'reject' ? 140 : 100);
            if (mode.includes('po')) expect(current.po_number).toBe('PO-LOCAL-TRANSITION');
        });
    }
}

for (const mode of ['canvas', 'terms', 'po']) {
    test(`keeps polling active when the ${mode} dialog is dismissed`, async ({ api, page }) => {
        const quote = await createQuote(api, page, true, mode);
        await page.locator('#approve-button').click();
        const modal = page.locator(mode === 'canvas' ? '#displaySignatureModal' : mode === 'terms' ? '#displayTermsModal' : '#displayInputModal');
        await expect(modal).toBeVisible();
        expect(await page.evaluate(() => (window as any).Alpine.store('quote_polling').pending_transitions)).toBe(0);
        await modal.locator('[data-dialog-close]').first().click();
        await expect(page.locator('#approve-button')).toBeEnabled();
        expect(await page.evaluate(() => (window as any).Alpine.store('quote_polling').pending_transitions)).toBe(0);
        const changed = page.waitForEvent('dialog');
        const updated = await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'External terms change' } });
        expect(updated.ok()).toBe(true);
        const dialog = await changed;
        expect(dialog.message()).toBe('This quote has changed. Please review it again before continuing.');
        await dialog.accept();
        expect(Number((await getEntity<PortalEntity>(api.context, 'quotes', quote.id)).status_id)).toBe(2);
    });
}

test('pauses every quote poller during a bulk approval submission', async ({ api, page, security }) => {
    const client = await createAndLogInClient(api, page);
    const quotes: PortalEntity[] = [];
    for (const cost of [100, 50]) {
        const quote = await api.createEntityFromBlank<PortalEntity>('quotes', {
            ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
            line_items: [{ product_key: 'Bulk work', quantity: 1, cost }],
        });
        await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
        quotes.push(quote);
    }
    await page.goto('/client/quotes');
    for (const quote of quotes) await selectEntityTableRow(page, '.quotes-table', quote.number!);
    await page.locator('form[action*="quotes"]').getByRole('button', { name: 'Approve', exact: true }).click();
    await expect(page.locator('#approve-button')).toBeVisible();
    await expect.poll(() => page.evaluate(() => (window as any).Alpine?.store('quote_polling')?.timers.length ?? 0),
        { timeout: 30_000 }).toBe(2);
    const alerts: string[] = [];
    page.on('dialog', async dialog => { alerts.push(dialog.message()); await dialog.accept(); });
    let release_response!: () => void;
    let mark_saved!: () => void;
    const response_gate = new Promise<void>(resolve => { release_response = resolve; });
    const saved = new Promise<void>(resolve => { mark_saved = resolve; });
    await page.route('**/client/quotes/approve', async route => {
        const response = await route.fetch({ maxRedirects: 0 });
        mark_saved();
        await response_gate;
        await route.fulfill({ response });
    });
    const submission = page.locator('#approve-button').click();
    try {
        await saved;
        for (const quote of quotes) expect(security.control<any>('quote_revision', { quote_id: quote.id }).status_id).toBe(3);
        await page.waitForTimeout(3500);
        expect(alerts).toEqual([]);
    } finally {
        release_response();
    }
    await submission;
    await expect(page).toHaveURL(/\/client\/quotes$/);
    expect(alerts).toEqual([]);
});
