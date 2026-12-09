import type { Dialog, Page } from '@playwright/test';
import { bulkAction, getCompany, getEntity, updateCompany } from './api-helpers';
import { createAndLogInClient, dismissCookieConsent, selectEntityTableRow } from './client-portal-helpers';
import { type ApiFixture, uniqueName } from './fixtures';
import { documentDefaults, invitationKey, isoDate, type PortalEntity } from './portal-entity-helpers';
import { expect, test, type PortalSecurity } from './portal-security-fixtures';

const changed_message = 'This quote has changed. Please review it again before continuing.';

interface QuoteLine extends Record<string, unknown> {
    product_key: string;
    notes: string;
    cost: number;
    quantity: number;
    is_optional: boolean;
}

interface RevisionQuote extends PortalEntity {
    line_items: QuoteLine[];
}

interface RevisionState {
    document_revision: string;
    poll_revision: string;
    backup: { guid?: string; option_selection?: { key?: string; selected_options?: number[]; confirmed_at?: string; line_items?: QuoteLine[] } } | null;
    sync: Record<string, unknown> | null;
    signatures: Array<{ signature_base64: string | null; signature_date: string | null; signature_ip: string | null }>;
    amount: number;
    balance: number;
    status_id: number;
}

async function createQuote(api: ApiFixture, page: Page, open_quote = true): Promise<RevisionQuote> {
    const client = await createAndLogInClient(api, page);
    const quote = await api.createEntityFromBlank<RevisionQuote>('quotes', {
        ...documentDefaults(client),
        number: uniqueName('E2E-REV'),
        due_date: isoDate(30),
        discount: 0,
        is_amount_discount: false,
        uses_inclusive_taxes: false,
        partial: 0,
        tax_name1: '', tax_rate1: 0,
        tax_name2: '', tax_rate2: 0,
        tax_name3: '', tax_rate3: 0,
        terms: '', public_notes: '', footer: '', po_number: '',
        line_items: [
            { product_key: 'Required work', notes: 'Included work', cost: 100, quantity: 1 },
            { product_key: 'Optional A', notes: 'First addition', cost: 40, quantity: 1, is_optional: true },
            { product_key: 'Optional B', notes: 'Second addition', cost: 20, quantity: 1, is_optional: true },
        ],
    });
    await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
    // Store applies company defaults; establish explicit modes before testing changes.
    await saveQuote(api, quote, { is_amount_discount: false, uses_inclusive_taxes: false });
    if (open_quote) {
        await page.goto(`/client/quotes/${quote.id}`);
        await dismissCookieConsent(page);
        await expect(page).toHaveURL(new RegExp(`/client/quotes/${quote.id}/options$`));
    }

    return quote;
}

function quoteState(security: PortalSecurity, quote: RevisionQuote): RevisionState {
    return security.control<RevisionState>('quote_revision', { quote_id: quote.id });
}

async function saveQuote(api: ApiFixture, quote: RevisionQuote, changes: Record<string, unknown>) {
    const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
    const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, {
        data: { ...current, ...changes },
    });
    expect(response.ok(), (await response.text()).slice(0, 500)).toBe(true);

    return getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
}

async function acknowledgeChange(page: Page, quote: RevisionQuote, dialog: Dialog) {
    expect(dialog.type()).toBe('alert');
    expect(dialog.message()).toBe(changed_message);
    const navigation = page.waitForResponse(response =>
        response.request().isNavigationRequest()
        && new URL(response.url()).pathname === `/client/quotes/${quote.id}`
    );
    const document_ready = page.waitForEvent('domcontentloaded');
    await dialog.accept();
    expect([200, 302]).toContain((await navigation).status());
    await document_ready;
    await page.waitForLoadState('load');
}

function nextRevisionResponse(page: Page, quote: RevisionQuote) {
    return page.waitForResponse(response => {
        const url = new URL(response.url());
        return url.pathname === `/client/quotes/${quote.id}` && url.searchParams.get('revision') === '1';
    });
}

async function reviewQuote(page: Page, quote: RevisionQuote) {
    await page.getByRole('checkbox', { name: 'Optional A', exact: true }).check();
    await page.getByRole('button', { name: 'Review quote' }).click();
    await expect(page).toHaveURL(new RegExp(`/client/quotes/${quote.id}$`));
    await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
}

test.describe('Quote revision hashing and polling', () => {
    test.describe.configure({ timeout: 120_000 });
    test.beforeEach(async ({ api, security }) => {
        await security.settings({
            enable_portal_key_login: true,
            portal_link_otp_after_days: 0,
            enable_client_portal_password: false,
        });
        const company = await getCompany(api.context);
        if (company.calculate_taxes || company.update_products) {
            // companyGuard already captured the original through security.settings().
            await updateCompany(api.context, { ...company, calculate_taxes: false, update_products: false });
        }
    });

    test('polls the real endpoint and prompts before reloading an optional price change', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        const before = quoteState(security, quote);
        const revision_response = await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        expect(revision_response.status()).toBe(200);
        expect(await revision_response.json()).toBe(before.poll_revision);

        const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
        const changed = page.waitForEvent('dialog');
        await saveQuote(api, quote, {
            line_items: current.line_items.map((item, index) => index === 1 ? { ...item, cost: 55 } : item),
        });
        const dialog = await changed;
        const after = quoteState(security, quote);
        expect(after.amount).toBe(before.amount);
        expect(after.document_revision).not.toBe(before.document_revision);
        expect(page.url()).toContain(`/client/quotes/${quote.id}/options`);
        await acknowledgeChange(page, quote, dialog);
        await expect(page.getByRole('checkbox', { name: 'Optional A', exact: true })).not.toBeChecked();
        expect(quoteState(security, quote).status_id).toBe(2);
    });

    test('detects every whitelisted line input through API persistence and the browser poll', async ({ api, page, security }) => {
        test.setTimeout(240_000);
        const quote = await createQuote(api, page);
        const changes: Array<[string, unknown]> = [
            ['product_key', 'Renamed optional work'], ['notes', 'Changed **optional** description'],
            ['quantity', 2], ['cost', 45], ['discount', 5],
            ['is_amount_discount', true], ['is_optional', false],
            ['tax_name1', 'Line tax A'], ['tax_rate1', 5],
            ['tax_name2', 'Line tax B'], ['tax_rate2', 7],
            ['tax_name3', 'Line tax C'], ['tax_rate3', 9],
            ['custom_value1', 'A'], ['custom_value2', 'B'],
            ['custom_value3', 'C'], ['custom_value4', 'D'],
        ];

        for (const [field, value] of changes) {
            await test.step(field, async () => {
                const before = quoteState(security, quote);
                const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
                const changed = page.waitForEvent('dialog');
                await saveQuote(api, quote, {
                    line_items: current.line_items.map((item, index) => index === 1 ? { ...item, [field]: value } : item),
                });
                const dialog = await changed;
                expect(quoteState(security, quote).document_revision).not.toBe(before.document_revision);
                await acknowledgeChange(page, quote, dialog);
                expect(quoteState(security, quote).status_id).toBe(2);
            });
        }
    });

    test('detects the existing header pricing and public text fields', async ({ api, page, security }) => {
        test.setTimeout(240_000);
        const quote = await createQuote(api, page);
        const changes: Array<[string, unknown]> = [
            ['terms', 'Updated terms'], ['public_notes', 'Updated public notes'],
            ['footer', 'Updated footer'], ['po_number', 'PO-UPDATED'],
            ['number', uniqueName('E2E-REV')], ['discount', 5],
            ['is_amount_discount', true], ['uses_inclusive_taxes', true],
            ['tax_name1', 'Header tax A'], ['tax_rate1', 5],
            ['tax_name2', 'Header tax B'], ['tax_rate2', 7],
            ['tax_name3', 'Header tax C'], ['tax_rate3', 9],
            ['custom_surcharge1', 3], ['custom_surcharge2', 4],
            ['custom_surcharge3', 5], ['custom_surcharge4', 6],
        ];

        for (const [field, value] of changes) {
            await test.step(field, async () => {
                const before = quoteState(security, quote);
                const changed = page.waitForEvent('dialog');
                await saveQuote(api, quote, { [field]: value });
                const dialog = await changed;
                expect(quoteState(security, quote).document_revision).not.toBe(before.document_revision);
                await acknowledgeChange(page, quote, dialog);
            });
        }
    });

    test('keeps a confirmed selection through equivalent UI payloads and private-note saves', async ({ api, page, security }) => {
        test.setTimeout(180_000);
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        const before = quoteState(security, quote);
        const dialogs: string[] = [];
        page.on('dialog', async dialog => {
            dialogs.push(dialog.message());
            await dialog.dismiss();
        });

        const equivalent_updates: Array<[string, (items: QuoteLine[]) => Record<string, unknown>]> = [
            ['unchanged full payload', items => ({ line_items: items })],
            ['property order', items => ({ line_items: items.map(item => Object.fromEntries(Object.entries(item).reverse())) })],
            ['numeric formatting', items => ({ line_items: items.map(item => ({ ...item, quantity: Number(item.quantity).toFixed(2), cost: Number(item.cost).toFixed(3) })) })],
            ['UI metadata', items => ({ line_items: items.map(item => ({ ...item, _id: 'temporary', ui_marker: 'temporary' })) })],
            ['calculated values', items => ({ line_items: items.map(item => ({ ...item, net_cost: 999, line_total: 999, gross_line_total: 999, tax_amount: 999 })) })],
            ['excluded properties', items => ({ line_items: items.map(item => ({ ...item, type_id: '2', tax_id: '2', unit_code: 'DAY', date: '2026-12-08' })) })],
            ['private notes', () => ({ private_notes: 'Internal follow-up' })],
        ];

        for (const [name, update] of equivalent_updates) {
            await test.step(name, async () => {
                const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
                await saveQuote(api, quote, update(current.line_items));
                const after = quoteState(security, quote);
                expect(after.document_revision).toBe(before.document_revision);
                expect(after.poll_revision).toBe(before.poll_revision);
                expect(after.backup).toEqual(before.backup);
                expect(after.sync).toEqual(before.sync);
                expect(after.amount).toBe(before.amount);
                expect(after.balance).toBe(before.balance);
                const response = await nextRevisionResponse(page, quote);
                expect(await response.json()).toBe(before.poll_revision);
            });
        }

        await nextRevisionResponse(page, quote);
        expect(dialogs).toEqual([]);
        await page.reload();
        await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
        expect(quoteState(security, quote).backup).toEqual(before.backup);
    });

    test('detects additions removals reordering and offsetting optional prices', async ({ api, page, security }) => {
        test.setTimeout(120_000);
        const quote = await createQuote(api, page);
        const changes: Array<[string, (items: QuoteLine[]) => QuoteLine[]]> = [
            ['offsetting prices', items => items.map((item, index) => ({ ...item, cost: index === 1 ? 35 : index === 2 ? 25 : item.cost }))],
            ['row order', items => [items[0], items[2], items[1]]],
            ['add optional row', items => [...items, { product_key: 'Optional C', notes: 'New addition', cost: 15, quantity: 1, is_optional: true }]],
            ['remove optional row', items => items.slice(0, -1)],
        ];

        for (const [name, update] of changes) {
            await test.step(name, async () => {
                const before = quoteState(security, quote);
                const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
                const changed = page.waitForEvent('dialog');
                await saveQuote(api, quote, { line_items: update(current.line_items) });
                const dialog = await changed;
                const after = quoteState(security, quote);
                expect(after.amount).toBe(before.amount);
                expect(after.document_revision).not.toBe(before.document_revision);
                await acknowledgeChange(page, quote, dialog);
            });
        }
    });

    test('invalidates a confirmed selection after an admin price edit and rejects its stale approval key', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        const before = quoteState(security, quote);
        const selection_key = await page.locator('input[name="selection_key"]').inputValue();
        const csrf = await page.locator('#approve-form input[name="_token"]').inputValue();
        const approval_url = await page.locator('#approve-form').getAttribute('action');
        const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
        const changed = page.waitForEvent('dialog');
        const saved = await saveQuote(api, quote, {
            line_items: current.line_items.map((item, index) => index === 0 ? { ...item, cost: 125 } : item),
        });
        const after = quoteState(security, quote);
        expect(after.document_revision).not.toBe(before.document_revision);
        expect(after.backup?.option_selection).toBeUndefined();
        expect(after.status_id).toBe(2);
        expect(after.amount).toBe(125);
        expect(Number(saved.line_items[0].cost)).toBe(125);

        const stale_response = await page.request.post(approval_url!, {
            headers: { Accept: 'application/json' },
            data: { _token: csrf, quotes: [quote.id], action: 'approve', process: true, selection_key },
        });
        expect(stale_response.status()).toBe(409);
        await acknowledgeChange(page, quote, await changed);
        await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toHaveCount(0);
        expect(quoteState(security, quote).status_id).toBe(2);
    });

    for (const initial_state of ['pending', 'approved', 'signed', 'signed_before_approval'] as const) {
        test(`${initial_state === 'pending' ? 'resets unsigned selection state' : 'rejects meaningful edits before saving'} for ${initial_state} quotes`, async ({ api, page, security }) => {
            const quote = await createQuote(api, page);
            await reviewQuote(page, quote);
            const selection_key = await page.locator('input[name="selection_key"]').inputValue();
            const csrf = await page.locator('#approve-form input[name="_token"]').inputValue();
            const approval_url = await page.locator('#approve-form').getAttribute('action');
            if (initial_state === 'approved') {
                await page.locator('#approve-button').click();
                await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            }
            await page.goto('/client/quotes');
            if (initial_state === 'signed' || initial_state === 'signed_before_approval') {
                security.control('quote_signing_completed', { quote_id: quote.id, pending_approval: initial_state === 'signed_before_approval' });
            }
            const request_hash = security.control<string>('quote_selection_context', { quote_id: quote.id });
            const continuation_url = `/client/quotes/approve/continue/${request_hash}`;
            expect((await page.request.get(continuation_url)).status()).toBe(200);
            const before = quoteState(security, quote);
            expect(before.backup?.option_selection?.key).toBe(selection_key);
            expect(before.signatures[0].signature_base64).toBe('old-signature');
            await saveQuote(api, quote, { private_notes: 'Internal note without a meaningful change' });
            expect(quoteState(security, quote)).toEqual(before);
            expect((await page.request.get(continuation_url)).status()).toBe(200);
            const replacement_lines = [
                { product_key: 'Replacement work', notes: 'New required work', cost: 200, quantity: 1 },
                { product_key: 'New option', notes: 'New optional work', cost: 75, quantity: 1, is_optional: true },
            ];
            if (initial_state !== 'pending') {
                const stored_before = security.control('quote_stored_state', { quote_id: quote.id });
                const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, {
                    data: { line_items: replacement_lines, terms: 'Replacement terms', po_number: 'NEW-PO', partial: 10 },
                });
                expect(response.status()).toBe(422);
                expect((await response.json()).errors).toBeTruthy();
                expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(stored_before);
                expect(quoteState(security, quote)).toEqual(before);
                expect((await page.request.get(continuation_url)).status()).toBe(200);
                return;
            }
            const saved = await saveQuote(api, quote, {
                line_items: replacement_lines, terms: 'Replacement terms', po_number: 'NEW-PO', partial: 10,
            });
            const after = quoteState(security, quote);
            expect(after.document_revision).not.toBe(before.document_revision);
            expect(after.backup?.option_selection).toBeUndefined();
            expect(after.backup?.guid).toBe(before.backup?.guid);
            expect(after.status_id).toBe(2);
            expect(after.sync).toMatchObject({ qb_id: 'e2e-quickbooks-id', invitations: [],
                dn_completed: false, dn_document_hashed_id: '', dn_dirty: false });
            expect(after.signatures).toEqual([{ signature_base64: null, signature_date: null, signature_ip: null }]);
            expect(saved.line_items.map(item => item.product_key)).toEqual(replacement_lines.map(item => item.product_key));
            expect(Number(saved.partial)).toBe(10);
            expect(saved.po_number).toBe('NEW-PO');
            expect(after.amount).toBe(200);

            const stale_response = await page.request.post(approval_url!, {
                headers: { Accept: 'application/json' },
                data: { _token: csrf, quotes: [quote.id], action: 'approve', process: true, selection_key },
            });
            expect(stale_response.status()).toBe(409);
            const old_continuation = await page.request.get(continuation_url, {
                headers: { Accept: 'application/json' },
            });
            expect(old_continuation.status()).toBe(404);
            await page.goto(`/client/quotes/${quote.id}`);
            await expect(page).toHaveURL(new RegExp(`/client/quotes/${quote.id}/options$`));
            await expect(page.getByRole('checkbox', { name: 'New option', exact: true })).not.toBeChecked();
            await expect(page.getByRole('checkbox', { name: 'Optional A', exact: true })).toHaveCount(0);
            await page.getByRole('checkbox', { name: 'New option', exact: true }).check();
            await page.getByRole('button', { name: 'Review quote' }).click();
            await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
            const fresh = quoteState(security, quote);
            expect(fresh.backup?.option_selection?.key).not.toBe(selection_key);
            expect(fresh.backup?.option_selection?.line_items?.map(item => item.product_key))
                .toEqual(replacement_lines.map(item => item.product_key));
            expect(fresh.amount).toBe(200);
            await page.locator('#approve-button').click();
            await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
        });
    }

    test('keeps confirmations stable across inclusive taxes and both discount modes', async ({ api, page, security }) => {
        test.setTimeout(240_000);

        for (const uses_inclusive_taxes of [false, true]) {
            for (const is_amount_discount of [false, true]) {
                await test.step(`inclusive=${uses_inclusive_taxes}, amount_discount=${is_amount_discount}`, async () => {
                    const quote = await createQuote(api, page, false);
                    await saveQuote(api, quote, {
                        uses_inclusive_taxes, is_amount_discount, discount: 10,
                        tax_name1: 'Sales tax', tax_rate1: 10,
                    });
                    await page.goto(`/client/quotes/${quote.id}`);
                    await reviewQuote(page, quote);
                    const before = quoteState(security, quote);
                    const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
                    await saveQuote(api, quote, {
                        private_notes: 'Internal note with pricing unchanged',
                        line_items: current.line_items.map(item => Object.fromEntries(Object.entries(item).reverse())),
                    });

                    const after = quoteState(security, quote);
                    expect(after.document_revision).toBe(before.document_revision);
                    expect(after.poll_revision).toBe(before.poll_revision);
                    expect(after.backup).toEqual(before.backup);
                    expect(after.amount).toBe(before.amount);
                    await page.reload();
                    await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
                });
            }
        }
    });

    for (const { acknowledgement, bulk } of [
        { acknowledgement: 'accept', bulk: false },
        { acknowledgement: 'dismiss', bulk: false },
        { acknowledgement: 'accept', bulk: true },
    ] as const) {
        test(`shows one alert for ${bulk ? 'multiple quotes' : 'overlapping polls'} and reloads after ${acknowledgement}`, async ({ api, page, security }) => {
            await page.clock.install();
            const quote = await createQuote(api, page, !bulk);
            const polled_quotes = [quote];
            if (bulk) {
                await saveQuote(api, quote, { line_items: [{ product_key: 'Bulk work', cost: 100, quantity: 1 }] });
                const second_quote = await api.createEntityFromBlank<RevisionQuote>('quotes', {
                    client_id: quote.client_id, number: uniqueName('E2E-REV'), date: isoDate(), due_date: isoDate(30),
                    line_items: [{ product_key: 'Other bulk work', cost: 50, quantity: 1 }],
                });
                await bulkAction(api.context, 'quotes', [second_quote.id], 'mark_sent');
                polled_quotes.push(second_quote);
                await page.goto('/client/quotes');
                for (const polled_quote of polled_quotes) {
                    await selectEntityTableRow(page, '.quotes-table', polled_quote.number ?? '');
                }
                await page.locator('form[action*="quotes"]').getByRole('button', { name: 'Approve', exact: true }).click();
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Approve');
            } else {
                await page.getByRole('checkbox', { name: 'Optional A', exact: true }).check();
            }
            await page.waitForLoadState('load');
            let poll_count = 0;
            let dialog_count = 0;
            let navigation_count = 0;
            let release_polls!: () => void;
            let release_navigation!: () => void;
            const poll_gate = new Promise<void>(resolve => { release_polls = resolve; });
            const navigation_gate = new Promise<void>(resolve => { release_navigation = resolve; });
            for (const polled_quote of polled_quotes) {
                await page.route(`**/client/quotes/${polled_quote.id}?revision=1`, async route => {
                    poll_count++;
                    await poll_gate;
                    await route.continue();
                });
                await page.route(`**/client/quotes/${polled_quote.id}`, async route => {
                    if (route.request().isNavigationRequest()) {
                        navigation_count++;
                        await navigation_gate;
                    }
                    await route.continue();
                });
            }
            page.on('dialog', async dialog => {
                dialog_count++;
                if (dialog_count > 1) await dialog.dismiss();
            });

            try {
                await page.clock.pauseAt(new Date(Date.now() + 1000));
                await page.clock.runFor(3000);
                await expect.poll(() => poll_count).toBeGreaterThanOrEqual(1);
                await page.clock.runFor(3000);
                await expect.poll(() => poll_count).toBeGreaterThanOrEqual(2);
                for (const polled_quote of polled_quotes) {
                    const current = await getEntity<RevisionQuote>(api.context, 'quotes', polled_quote.id);
                    await saveQuote(api, polled_quote, {
                        line_items: current.line_items.map((item, index) => index === (bulk ? 0 : 1) ? { ...item, cost: bulk ? 75 : 50 } : item),
                    });
                }
                const changed = page.waitForEvent('dialog');
                release_polls();
                const dialog = await changed;
                expect(dialog.type()).toBe('alert');
                expect(dialog.message()).toBe(changed_message);
                const polls_before_acknowledgement = poll_count;
                await dialog[acknowledgement]();
                await expect.poll(() => navigation_count).toBe(1);
                expect(dialog_count).toBe(1);
                expect(poll_count).toBe(polls_before_acknowledgement);
                const document_ready = page.waitForEvent('domcontentloaded');
                release_navigation();
                await document_ready;
                await page.clock.resume();
                if (bulk) {
                    const quote_paths = polled_quotes.flatMap(item => [
                        `/client/quotes/${item.id}`, `/client/quote/${invitationKey(item)}`,
                    ]);
                    await expect(page).toHaveURL(new RegExp(`(${quote_paths.join('|')})$`));
                    await expect(page.getByRole('heading', { name: 'Approve / Reject', exact: true })).toBeVisible();
                } else {
                    await expect(page).toHaveURL(new RegExp(`/client/quotes/${quote.id}/options$`));
                    await expect(page.getByRole('checkbox', { name: 'Optional A', exact: true })).not.toBeChecked();
                    await page.getByRole('checkbox', { name: 'Optional A', exact: true }).check();
                    await expect(page.getByTestId('quote-options-sticky-total')).toHaveText(/150\.00/);
                }
                expect(quoteState(security, quote).status_id).toBe(2);
            } finally {
                release_polls();
                release_navigation();
            }
        });
    }

    test('detects identical reselection in another tab and rejects the old approval key', async ({ api, page, security, context }) => {
        test.setTimeout(120_000);
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        const before = quoteState(security, quote);
        const old_key = await page.locator('input[name="selection_key"]').inputValue();
        const csrf = await page.locator('#approve-form input[name="_token"]').inputValue();
        const approval_url = await page.locator('#approve-form').getAttribute('action');
        let resume_poll!: () => void;
        const poll_gate = new Promise<void>(resolve => { resume_poll = resolve; });
        await page.route(`**/client/quotes/${quote.id}?revision=1`, async route => {
            await poll_gate;
            await route.continue();
        });
        const other_page = await context.newPage();
        await other_page.route('**/client/showBlob/**', route => route.abort());

        try {
            await other_page.goto(`/client/quotes/${quote.id}`);
            other_page.once('dialog', dialog => dialog.accept());
            await other_page.getByRole('button', { name: 'Restart selections' }).click();
            await expect(other_page).toHaveURL(new RegExp(`/client/quotes/${quote.id}/options$`));
            await reviewQuote(other_page, quote);
            const after = quoteState(security, quote);
            expect(after.document_revision).toBe(before.document_revision);
            expect(after.backup?.option_selection?.key).not.toBe(old_key);
            expect(after.poll_revision).not.toBe(before.poll_revision);

            const stale_response = await page.request.post(approval_url!, {
                headers: { Accept: 'application/json' },
                data: { _token: csrf, quotes: [quote.id], action: 'approve', process: true, selection_key: old_key },
            });
            expect(stale_response.status()).toBe(409);
            expect(quoteState(security, quote).status_id).toBe(2);
            const changed = page.waitForEvent('dialog');
            resume_poll();
            await acknowledgeChange(page, quote, await changed);
            await expect(page.locator('input[name="selection_key"]')).toHaveValue(after.backup!.option_selection!.key!);
        } finally {
            resume_poll();
            await other_page.close();
        }
    });

    test('detects approval in another tab through polling and reloads the stale review page', async ({ api, page, security, context }) => {
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        const before = quoteState(security, quote);
        const other_page = await context.newPage();
        await other_page.route('**/client/showBlob/**', route => route.abort());

        try {
            await other_page.goto(`/client/quotes/${quote.id}`);
            const changed = page.waitForEvent('dialog');
            await other_page.locator('#approve-button').click();
            await expect(other_page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            const after = quoteState(security, quote);
            expect(after.poll_revision).not.toBe(before.poll_revision);
            expect(after.status_id).toBe(3);
            expect(after.document_revision).not.toBe(before.document_revision);
            expect(after.amount).toBe(140);
            expect(after.backup?.option_selection?.key).toBe(before.backup?.option_selection?.key);
            await acknowledgeChange(page, quote, await changed);
            await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
            expect(quoteState(security, quote).backup?.option_selection?.key).toBe(before.backup?.option_selection?.key);
        } finally {
            await other_page.close();
        }
    });

    test('detects signing and approval together without changing selection or document content', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        const before = quoteState(security, quote);
        const changed = page.waitForEvent('dialog');
        // Simulate the provider's persisted completion, not a remote signing request.
        security.control('quote_signing_completed', { quote_id: quote.id });
        const after = quoteState(security, quote);
        expect(after.document_revision).toBe(before.document_revision);
        expect(after.backup).toEqual(before.backup);
        expect(after.status_id).toBe(3);
        expect(after.poll_revision).not.toBe(before.poll_revision);
        await acknowledgeChange(page, quote, await changed);
        await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
        expect(quoteState(security, quote).sync).toEqual(after.sync);
    });

    test('preserves an already approved quote through an equivalent admin save', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        await reviewQuote(page, quote);
        await page.locator('#approve-button').click();
        await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
        const before = quoteState(security, quote);
        const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
        const dialogs: string[] = [];
        page.on('dialog', async dialog => { dialogs.push(dialog.message()); await dialog.dismiss(); });
        await saveQuote(api, quote, {
            private_notes: 'Internal follow-up after approval',
            line_items: current.line_items.map(item => Object.fromEntries(Object.entries(item).reverse())),
        });

        expect(quoteState(security, quote)).toEqual(before);
        expect(before.status_id).toBe(3);
        // Approved pages stop polling; the revision endpoint remains read-only.
        const response = await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        expect(response.status()).toBe(200);
        expect(await response.json()).toBe(before.poll_revision);
        expect(dialogs).toEqual([]);
        await page.reload();
        await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible();
    });

    test('preserves stored Markdown HTML and carriage returns through unchanged saves', async ({ api, page, security }) => {
        test.setTimeout(120_000);
        const quote = await createQuote(api, page);

        for (const notes of ['Intro\r# Heading', '**Bold**\n\n- First\n- Second', '<pre><code>first\n  second</code></pre>']) {
            await test.step(notes, async () => {
                const current = await getEntity<RevisionQuote>(api.context, 'quotes', quote.id);
                const changed = page.waitForEvent('dialog');
                const saved = await saveQuote(api, quote, {
                    line_items: current.line_items.map((item, index) => index === 1 ? { ...item, notes } : item),
                });
                await acknowledgeChange(page, quote, await changed);
                const before = quoteState(security, quote);
                const stored_notes = saved.line_items[1].notes;
                const unchanged = await saveQuote(api, quote, { line_items: saved.line_items });
                expect(unchanged.line_items[1].notes).toBe(stored_notes);
                expect(quoteState(security, quote).document_revision).toBe(before.document_revision);
                expect(await (await nextRevisionResponse(page, quote)).json()).toBe(before.poll_revision);
            });
        }
    });

    test('authorizes the owning client and returns JSON errors for another client or expired session', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        const another_client = await api.createEntity('clients', {
            name: uniqueName('Other revision client'),
            contacts: [{ first_name: 'Other', email: `${uniqueName('other-revision')}@example.test` }],
        });
        const another_quote = await api.createEntityFromBlank<RevisionQuote>('quotes', {
            client_id: another_client.id, number: uniqueName('E2E-REV'), date: isoDate(),
            line_items: [{ product_key: 'Other work', quantity: 1, cost: 10 }],
        });
        const owner_response = await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        expect(owner_response.status()).toBe(200);
        expect(await owner_response.json()).toBe(quoteState(security, quote).poll_revision);
        const forbidden = await page.request.get(`/client/quotes/${another_quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        // Handler maps JSON authorization failures to 401 in this application.
        expect(forbidden.status()).toBe(401);
        expect((await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        })).status()).toBe(200);
        const missing_id = security.control<string>('missing_quote_id');
        const missing = await page.request.get(`/client/quotes/${missing_id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        expect(missing.status()).toBe(400);
        await page.goto('/client/logout');
        const expired = await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
            headers: { Accept: 'application/json' },
        });
        expect(expired.status()).toBe(401);
        expect(expired.headers()['content-type']).toContain('application/json');
    });

    test('ignores a non-OK polling response and recovers on the next successful poll', async ({ api, page, security }) => {
        const quote = await createQuote(api, page);
        let failed_polls = 0;
        const dialogs: string[] = [];
        const record_dialog = async (dialog: Dialog) => { dialogs.push(dialog.message()); await dialog.dismiss(); };
        page.on('dialog', record_dialog);
        await page.route(`**/client/quotes/${quote.id}?revision=1`, async route => {
            if (failed_polls++ === 0) {
                await route.fulfill({ status: 503, contentType: 'application/json', body: '{"message":"Unavailable"}' });
            } else {
                await route.continue();
            }
        });
        await expect.poll(() => failed_polls, { timeout: 10_000 }).toBeGreaterThanOrEqual(2);
        expect(dialogs).toEqual([]);
        page.off('dialog', record_dialog);
        const changed = page.waitForEvent('dialog');
        await saveQuote(api, quote, { terms: 'Updated after recovery' });
        await acknowledgeChange(page, quote, await changed);
        expect(quoteState(security, quote).status_id).toBe(2);
    });

    test('reads revisions without marking the invitation viewed or changing document state', async ({ api, page, security }) => {
        const quote = await createQuote(api, page, false);
        const key = invitationKey(quote);
        const before = quoteState(security, quote);
        const invitation_before = security.control('invitation_state', { key, entity: 'quote' });
        expect(invitation_before).toEqual({ viewed_date: null });

        for (let index = 0; index < 3; index++) {
            const response = await page.request.get(`/client/quotes/${quote.id}?revision=1`, {
                headers: { Accept: 'application/json' },
            });
            expect(response.status()).toBe(200);
            expect(await response.json()).toBe(before.poll_revision);
        }

        expect(security.control('invitation_state', { key, entity: 'quote' })).toEqual(invitation_before);
        expect(quoteState(security, quote)).toEqual(before);
    });
});
