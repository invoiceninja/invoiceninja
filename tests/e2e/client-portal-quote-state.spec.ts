import { bulkAction, getCompany, getEntity, updateCompany } from './api-helpers';
import { createAndLogInClient } from './client-portal-helpers';
import { uniqueName, type ApiFixture } from './fixtures';
import { documentDefaults, isoDate, type PortalEntity } from './portal-entity-helpers';
import { expect, test, type PortalSecurity } from './portal-security-fixtures';
import type { Page } from '@playwright/test';

interface StateQuote extends PortalEntity {
    line_items: Array<{ product_key: string; cost: number; quantity: number; is_optional: boolean }>;
    backup: { option_selection?: { key: string; state: string; revision: string } } | null;
    sync: { dn_completed?: boolean } | null;
}

let original_modules: boolean | null = null;

test.describe.configure({ timeout: 120_000 });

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

async function createQuote(api: ApiFixture, page: Page, selected_options = ['Optional A'], auto_convert = false) {
    const client = await createAndLogInClient(api, page, { settings: { auto_convert_quote: auto_convert } });
    const quote = await api.createEntityFromBlank<StateQuote>('quotes', {
        ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
        discount: 0, tax_rate1: 0, tax_rate2: 0, tax_rate3: 0,
        line_items: [{ product_key: 'Required work', cost: 100, quantity: 1 },
            { product_key: 'Optional A', cost: 40, quantity: 1, is_optional: true },
            { product_key: 'Optional B', cost: 20, quantity: 1, is_optional: true }],
    });
    await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
    await page.goto(`/client/quotes/${quote.id}`);
    for (const name of selected_options) await page.getByRole('checkbox', { name, exact: true }).check();
    await page.getByRole('button', { name: 'Review quote' }).click();
    await expect(page.locator('#approve-button')).toBeVisible();
    return quote;
}

function storedState(security: PortalSecurity, quote: StateQuote) {
    return security.control('quote_stored_state', { quote_id: quote.id });
}

async function approvalData(page: Page, quote: StateQuote) {
    return {
        _token: await page.locator('#approve-form input[name="_token"]').inputValue(),
        quotes: [quote.id], action: 'approve', process: true,
        selection_key: await page.locator('input[name="selection_key"]').inputValue(),
    };
}

async function restartQuote(page: Page, quote: StateQuote, csrf: string, confirmed = 1) {
    return page.request.post(`/client/quotes/${quote.id}/options/restart`, {
        headers: { Accept: 'application/json' }, data: { _token: csrf, restart_confirmed: confirmed }, maxRedirects: 0,
    });
}

for (const initial_status of ['draft', 'sent']) {
    for (const selected_options of [[], ['Optional A'], ['Optional A', 'Optional B']]) {
        test(`approves a ${initial_status} quote with exactly ${selected_options.length} selected options`, async ({ api, page, security }) => {
            const quote = await createQuote(api, page, selected_options);
            if (initial_status === 'draft') {
                await page.goto('/client/quotes');
                security.control('quote_draft_state', { quote_id: quote.id });
                await page.goto(`/client/quotes/${quote.id}`);
                await expect(page.locator('#approve-button')).toBeVisible();
            }
            const pending = await getEntity<StateQuote>(api.context, 'quotes', quote.id);
            const expected_amount = 100 + (selected_options.includes('Optional A') ? 40 : 0)
                + (selected_options.includes('Optional B') ? 20 : 0);
            expect(Number(pending.status_id)).toBe(initial_status === 'draft' ? 1 : 2);
            const pending_selection = security.control<{ backup: StateQuote['backup'] }>('quote_revision', { quote_id: quote.id }).backup?.option_selection;
            expect(pending_selection?.key).toBeTruthy();
            expect(Number(pending.amount)).toBe(100);
            await expect(page.getByTestId('quote-options-total')).toContainText(expected_amount.toFixed(2));
            expect(pending.line_items.map(item => item.product_key)).toEqual(['Required work', 'Optional A', 'Optional B']);
            expect(pending.line_items.filter(item => item.is_optional)).toHaveLength(2);
            await page.locator('#approve-button').click();
            await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            const approved = await getEntity<StateQuote>(api.context, 'quotes', quote.id);
            expect(Number(approved.status_id)).toBe(3);
            expect(Number(approved.amount)).toBe(expected_amount);
            expect(security.control<{ backup: StateQuote['backup'] }>('quote_revision', { quote_id: quote.id }).backup?.option_selection?.key).toBe(pending_selection?.key);
            await expect(page.getByRole('button', { name: 'Restart selections' })).toHaveCount(0);
        });
    }
}

for (const action of ['review', 'restart'] as const) {
    test(`suppresses in-flight polling until the local ${action} redirect completes`, async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        const alerts: string[] = [];
        page.on('dialog', async dialog => {
            if (dialog.type() !== 'confirm') alerts.push(dialog.message());
            await dialog.accept();
        });
        if (action === 'review') {
            await page.getByRole('button', { name: 'Restart selections' }).click();
            await expect(page.getByRole('button', { name: 'Review quote' })).toBeVisible();
        }
        let release_response!: () => void;
        let mark_saved!: () => void;
        const response_gate = new Promise<void>(resolve => { release_response = resolve; });
        const saved = new Promise<void>(resolve => { mark_saved = resolve; });
        let observed_pending = 0;
        if (action === 'restart') {
            page.on('console', message => {
                if (message.text().startsWith('quote-e2e-pending:')) observed_pending = Number(message.text().split(':')[1]);
            });
            await page.evaluate(() => document.addEventListener('submit', () => {
                console.log('quote-e2e-pending:' + (window as any).Alpine.store('quote_polling').pending_transitions);
            }, { once: true }));
        }
        await page.route(action === 'review' ? '**/livewire/update' : `**/client/quotes/${quote.id}/options/restart`, async route => {
            if (action === 'review' && !route.request().postDataJSON().components?.some((component: any) =>
                component.calls.some((call: any) => call.method === 'continueApproval'))) return route.fallback();
            const response = await route.fetch({ maxRedirects: 0 });
            mark_saved();
            await response_gate;
            await route.fulfill({ response });
        });
        const click = page.getByRole('button', { name: action === 'review' ? 'Review quote' : 'Restart selections' }).click();
        try {
            await saved;
            expect(action === 'restart' ? observed_pending
                : await page.evaluate(() => (window as any).Alpine.store('quote_polling').pending_transitions)).toBe(1);
            const selection = security.control<{ backup: StateQuote['backup'] }>('quote_revision', { quote_id: quote.id }).backup?.option_selection;
            expect(Boolean(selection)).toBe(action === 'review');
            // Keep the old page alive beyond the real three-second polling interval.
            await page.waitForTimeout(3500);
            expect(alerts).toEqual([]);
        } finally {
            release_response();
        }
        await click;
        await expect(page.getByRole(action === 'review' ? 'button' : 'checkbox', { name: action === 'review' ? 'Restart selections' : 'Optional A', exact: true })).toBeVisible();
        expect(alerts).toEqual([]);
    });
}

for (const final_state of ['approved', 'signed', 'converted', 'rejected', 'cancelled', 'expired', 'deleted', 'already restarted'] as const) {
    test(`rejects restart for a quote that is ${final_state}`, async ({ api, page, security }) => {
        const quote = await createQuote(api, page, ['Optional A'], final_state === 'converted');
        const approval_data = await approvalData(page, quote);
        if (final_state === 'approved' || final_state === 'converted') {
            await page.locator('#approve-button').click();
            if (final_state === 'converted') {
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('View Invoice');
                const converted = await getEntity<StateQuote>(api.context, 'quotes', quote.id);
                api.trackEntity('invoices', String(converted.invoice_id));
            } else {
                await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
                expect((await getEntity<StateQuote>(api.context, 'quotes', quote.id)).sync?.dn_completed ?? false).toBe(false);
            }
        }
        if (final_state === 'rejected') {
            await page.locator('#reject-button').click();
            await page.locator('#reject-confirm-button').click();
            await expect(page).toHaveURL(/\/client\/quotes$/);
        }
        await page.goto('/client/quotes');
        if (final_state === 'signed') security.control('quote_signing_completed', { quote_id: quote.id, pending_approval: true });
        if (final_state === 'cancelled') await bulkAction(api.context, 'quotes', [quote.id], 'cancel');
        if (final_state === 'expired') {
            const expired = security.control<{ due_date: string; client_date: string; has_lapsed: boolean }>('quote_expired_state', { quote_id: quote.id });
            expect(expired.has_lapsed, JSON.stringify(expired)).toBe(true);
        }
        if (final_state === 'deleted') security.control('quote_deleted_state', { quote_id: quote.id });
        if (final_state === 'already restarted') expect((await restartQuote(page, quote, approval_data._token)).status()).toBe(302);
        try {
            const before = storedState(security, quote);
            expect((await restartQuote(page, quote, approval_data._token)).status()).toBe(409);
            expect(storedState(security, quote)).toEqual(before);
        } finally {
            if (final_state === 'deleted') security.control('quote_deleted_state', { quote_id: quote.id, is_deleted: false });
        }
    });
}

for (const first_action of ['restart', 'approve'] as const) {
    test(`preserves state when ${first_action} finishes before the competing action`, async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        const approval_data = await approvalData(page, quote);
        const approval_url = await page.locator('#approve-form').getAttribute('action');
        await page.goto('/client/quotes');
        if (first_action === 'restart') {
            expect((await restartQuote(page, quote, approval_data._token)).status()).toBe(302);
        } else {
            expect((await page.request.post(approval_url!, { data: approval_data })).status()).toBe(200);
        }
        const before = storedState(security, quote);
        const response = first_action === 'restart'
            ? await page.request.post(approval_url!, { headers: { Accept: 'application/json' }, data: approval_data })
            : await restartQuote(page, quote, approval_data._token);
        expect(response.status()).toBe(409);
        expect(storedState(security, quote)).toEqual(before);
        const current = await getEntity<StateQuote>(api.context, 'quotes', quote.id);
        expect(Number(current.status_id)).toBe(first_action === 'restart' ? 2 : 3);
        expect(Number(current.amount)).toBe(first_action === 'restart' ? 100 : 140);
    });
}

for (const failure of ['http', 'network', 'no redirect'] as const) {
    test(`resumes polling after a selection transition with ${failure}`, async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        page.on('dialog', dialog => dialog.accept());
        await page.getByRole('button', { name: 'Restart selections' }).click();
        await expect(page.getByRole('button', { name: 'Review quote' })).toBeVisible();
        const before = storedState(security, quote);
        await page.evaluate(() => {
            (window as any).Livewire.hook('request', ({ fail }: any) => fail(({ preventDefault }: any) => preventDefault()));
        });
        await page.route('**/livewire/update', async route => {
            const payload = route.request().postDataJSON();
            if (!payload.components?.some((component: any) => component.calls.some((call: any) => call.method === 'continueApproval'))) return route.fallback();
            if (failure === 'network') return route.abort();
            if (failure === 'http') return route.fulfill({ status: 503, body: 'Temporary test failure' });
            return route.fulfill({ json: { components: payload.components.map((component: any) => ({ snapshot: component.snapshot, effects: {} })), assets: [] } });
        });
        const failed_request = failure === 'network'
            ? page.waitForEvent('requestfailed', request => request.url().includes('/livewire/update'))
            : page.waitForResponse(response => response.url().includes('/livewire/update'));
        await page.getByRole('button', { name: 'Review quote' }).click();
        await failed_request;
        await expect.poll(() => page.evaluate(() => (window as any).Alpine.store('quote_polling').pending_transitions)).toBe(0);
        expect(storedState(security, quote)).toEqual(before);
        const changed = page.waitForEvent('dialog');
        const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'External update after failed transition' } });
        expect(response.ok()).toBe(true);
        expect((await changed).message()).toBe('This quote has changed. Please review it again before continuing.');
    });
}

for (const locked_state of ['approved', 'signed', 'converted'] as const) {
    for (const with_options of [false, true]) {
        test(`rejects meaningful edits to ${locked_state} quotes ${with_options ? 'with' : 'without'} selections`, async ({ api, page, security }) => {
            const quote = await createQuote(api, page, [], locked_state === 'converted');
            if (!with_options) {
                page.on('dialog', dialog => dialog.accept());
                await page.getByRole('button', { name: 'Restart selections' }).click();
                await page.goto('/client/quotes');
                expect((await api.context.request.put(`/api/v1/quotes/${quote.id}`, {
                    data: { line_items: [{ product_key: 'Plain work', cost: 100, quantity: 1 }] },
                })).ok()).toBe(true);
                await page.goto(`/client/quotes/${quote.id}`);
            }
            if (locked_state !== 'signed') {
                await page.locator('#approve-button').click();
                if (locked_state === 'converted') {
                    await expect(page.locator('[data-ref="meta-title"]')).toHaveText('View Invoice');
                    api.trackEntity('invoices', String((await getEntity<StateQuote>(api.context, 'quotes', quote.id)).invoice_id));
                } else await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            }
            await page.goto('/client/quotes');
            if (locked_state === 'signed') security.control('quote_signing_completed', { quote_id: quote.id, pending_approval: true });
            expect((await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { private_notes: 'Harmless internal edit' } })).ok()).toBe(true);
            const before = storedState(security, quote);
            const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'Changed agreement' } });
            expect(response.status()).toBe(422);
            expect(storedState(security, quote)).toEqual(before);
        });
    }
}

test('requires restart confirmation and owning-client authorization', async ({ api, page, security }) => {
    const quote = await createQuote(api, page);
    const approval_data = await approvalData(page, quote);
    await page.goto('/client/quotes');
    const before = storedState(security, quote);
    expect((await restartQuote(page, quote, approval_data._token, 0)).status()).toBe(422);
    expect(storedState(security, quote)).toEqual(before);
    await createAndLogInClient(api, page);
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    expect((await restartQuote(page, quote, csrf!)).status()).toBe(401);
    expect(storedState(security, quote)).toEqual(before);
});

test('rejects restart without a valid CSRF token or contact session', async ({ api, page, security }) => {
    const quote = await createQuote(api, page);
    await page.goto('/client/quotes');
    const before = storedState(security, quote);
    const token_mismatch = await page.request.post(`/client/quotes/${quote.id}/options/restart`, {
        headers: { Accept: 'application/json' }, data: { _token: 'invalid-token', restart_confirmed: 1 }, maxRedirects: 0,
    });
    // This application's exception handler renders a CSRF mismatch as a redirect.
    expect(token_mismatch.status()).toBe(302);
    expect(storedState(security, quote)).toEqual(before);
    await page.goto('/client/logout');
    const csrf = await page.locator('input[name="_token"]').first().inputValue();
    expect((await restartQuote(page, quote, csrf)).status()).toBe(401);
    expect(storedState(security, quote)).toEqual(before);
});

test('rejects forged approval keys and preserves state on duplicate approval', async ({ api, page, security }) => {
    const quote = await createQuote(api, page);
    const approval_data = await approvalData(page, quote);
    const approval_url = await page.locator('#approve-form').getAttribute('action');
    await page.goto('/client/quotes');
    const before = storedState(security, quote);
    for (const selection_key of ['invalid', '0'.repeat(64)]) {
        const response = await page.request.post(approval_url!, {
            headers: { Accept: 'application/json' }, data: { ...approval_data, selection_key },
        });
        expect(response.status()).toBe(selection_key === 'invalid' ? 422 : 409);
        expect(storedState(security, quote)).toEqual(before);
    }
    expect((await page.request.post(approval_url!, { data: approval_data })).status()).toBe(200);
    const approved = storedState(security, quote);
    const replay = await page.request.post(approval_url!, { headers: { Accept: 'application/json' }, data: approval_data });
    expect(replay.status()).toBe(409);
    expect(storedState(security, quote)).toEqual(approved);
});

for (const selected_options of [[0], [1, 1], [-1], [999]]) {
    test(`rejects invalid option indexes ${JSON.stringify(selected_options)} without changing the quote`, async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        page.on('dialog', dialog => dialog.accept());
        await page.getByRole('button', { name: 'Restart selections' }).click();
        await expect(page.getByRole('button', { name: 'Review quote' })).toBeVisible();
        const snapshot = await page.locator('[wire\\:snapshot]').evaluateAll(elements => elements
            .map(element => element.getAttribute('wire:snapshot')!)
            .find(value => JSON.parse(value).memo.name === 'quote-options')!);
        const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
        const before = storedState(security, quote);
        const response = await page.request.post('/livewire/update', { headers: { Accept: 'application/json', 'X-Livewire': '' }, data: { _token: csrf,
            components: [{ snapshot, updates: { selected_options }, calls: [{ path: '', method: 'continueApproval', params: [] }] }] } });
        expect([200, 422]).toContain(response.status());
        const body = await response.json();
        const errors = response.status() === 422 ? body.errors : JSON.parse(body.components[0].snapshot).memo.errors;
        expect(Object.keys(errors).some(field => field.startsWith('selected_options'))).toBe(true);
        expect(security.control<{ backup: StateQuote['backup'] }>('quote_revision', { quote_id: quote.id }).backup?.option_selection?.key ?? null,
            'An invalid selection must not confirm a scope').toBeNull();
        expect(storedState(security, quote)).toEqual(before);
    });
}

test('a header-only meaningful edit restores the full offer and clears the selection', async ({ api, page, security }) => {
    const quote = await createQuote(api, page);
    await page.goto('/client/quotes');
    const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'Updated agreement' } });
    expect(response.ok()).toBe(true);
    const current = await getEntity<StateQuote>(api.context, 'quotes', quote.id);
    expect(security.control<{ backup: StateQuote['backup'] }>('quote_revision', { quote_id: quote.id }).backup?.option_selection).toBeUndefined();
    expect(Number(current.status_id)).toBe(2);
    expect(current.line_items.map(item => item.product_key)).toEqual(['Required work', 'Optional A', 'Optional B']);
    expect(current.line_items.filter(item => item.is_optional)).toHaveLength(2);
    expect(Number(current.amount)).toBe(100);
    await page.goto(`/client/quotes/${quote.id}`);
    await expect(page.getByRole('checkbox')).toHaveCount(2);
    expect(security.control<any>('quote_revision', { quote_id: quote.id }).signatures.every((signature: any) => signature.signature_base64 === null)).toBe(true);
});
