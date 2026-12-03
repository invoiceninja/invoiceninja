import type { Page } from '@playwright/test';
import { createPortalClient, portalContact, type PortalClient } from './client-portal-helpers';
import { createSentInvoice, createSentQuote, createSentCredit, createRecurringInvoice, createPortalPayment, invitationKey, type PortalEntity } from './portal-entity-helpers';
import { type ApiFixture, uniqueName } from './fixtures';
import { bulkAction, getEntity } from './api-helpers';
import { test, expect, csrfToken, submitCode, type PortalSecurity } from './portal-security-fixtures';

interface Scenario { client: PortalClient; invoice: PortalEntity; key: string; pay_url: string }
const password = 'PortalSecurity123!';
const otp_form = '[data-portal-otp]';
const checkout_marker = 'Portal security checkout instructions';
const document_types = [
    { entity: 'invoice', path: 'invoices', create: createSentInvoice },
    { entity: 'quote', path: 'quotes', create: createSentQuote },
    { entity: 'credit', path: 'credits', create: createSentCredit },
    { entity: 'recurring_invoice', path: 'recurring_invoices', create: createRecurringInvoice },
];

async function scenario(api: ApiFixture, security: PortalSecurity, options: {
    password_required?: boolean; no_password?: boolean; age_seconds?: number | null;
    email?: string; gateway_id?: string;
} = {}): Promise<Scenario> {
    const client = await createPortalClient(api, {
        settings: { enable_client_portal_password: options.password_required ?? false, company_gateway_ids: options.gateway_id ?? '0', require_invoice_signature: false },
        contact: { password: options.no_password ? null : password, ...(options.email ? { email: options.email } : {}) },
    });
    const invoice = await createSentInvoice(api, client);
    const key = invitationKey(invoice);
    security.control('invitation_date', { key, ...(options.age_seconds === null ? {} : { age_seconds: options.age_seconds ?? 172800 }) });
    return { client, invoice, key, pay_url: `/client/pay/${key}?source=security-e2e` };
}

async function openChallenge(page: Page, data: Scenario): Promise<string> {
    await page.goto(data.pay_url);
    await expect(page.locator(otp_form)).toBeVisible();
    return page.url();
}

async function sendCode(page: Page): Promise<void> {
    await page.locator('#resend-code').click();
    await expect(page.locator(otp_form)).toHaveAttribute('data-sent', '1');
}

async function logIn(page: Page, client: PortalClient): Promise<void> {
    await page.locator('#email').fill(portalContact(client).email);
    await page.locator('#password').fill(password);
    await page.locator('#loginBtn').click();
}

async function checkoutGateway(api: ApiFixture): Promise<string> {
    const gateway = await api.createEntity('company_gateways', {
        gateway_key: '54faab2ab6e3223dbe848b1686490baa',
        config: JSON.stringify({ name: 'Portal security checkout', text: checkout_marker }),
        fees_and_limits: { '1': { is_enabled: true, min_limit: -1, max_limit: -1, fee_amount: 0, fee_percent: 0 } },
    });
    return String(gateway.id);
}

async function signedUrl(api: ApiFixture, payload: Record<string, unknown>): Promise<string> {
    const response = await api.context.request.post('/api/v1/one_time_token/temporary_url', { data: { context: 'portal', ...payload } });
    expect(response.status()).toBe(200);
    return (await response.text()).replace(/^"|"$/g, '');
}

// These cases exercise the real PHP routes. Only outgoing mail, time and test
// storage are controlled by the loopback harness; no authorization is stubbed.
test.describe('Portal security', () => {
    test.beforeEach(async ({ security }) => {
        await security.settings({ enable_portal_key_login: false, portal_link_otp_after_days: 0, enable_client_portal_password: false });
    });

    for (const multi_db of [false, true]) {
        test(`client key login requires the flag and respects passwords (multi_db=${multi_db})`, async ({ api, page, security }) => {
            security.multiDb(multi_db);
            const data = await scenario(api, security);
            const contact = portalContact(data.client);
            await page.goto(`/client/key_login/${contact.contact_key}`);
            await expect(page).toHaveURL(/\/client\/login/);
            await page.goto(`/client/invoices/${data.invoice.id}`);
            await expect(page).toHaveURL(/\/client\/login/);
            await security.settings({ enable_portal_key_login: true });
            await page.goto(`/client/key_login/${contact.contact_key}`);
            await expect(page.locator('main')).toBeVisible();
            await expect(page).toHaveURL(/\/client\/(dashboard|invoices)/);
            await page.goto('/client/logout');
            await security.settings({ enable_client_portal_password: true });
            await page.goto(`/client/key_login/${contact.contact_key}`);
            await expect(page).toHaveURL(/\/client\/login/);
        });

        test(`vendor key login uses the same flag (multi_db=${multi_db})`, async ({ api, page, security }) => {
            const vendor = await api.createEntity('vendors', { name: uniqueName('security-vendor'), contacts: [{ first_name: 'Vendor', email: `${uniqueName('vendor')}@example.test` }] });
            const contact_key = security.control<string>('vendor_contact', { vendor_id: vendor.id });
            security.multiDb(multi_db);
            await page.goto(`/vendor/key_login/${contact_key}`);
            await expect(page).toHaveURL(/\/vendors(?:\?|$)/);
            await security.settings({ enable_portal_key_login: true });
            await page.goto(`/vendor/key_login/${contact_key}`);
            await expect(page).toHaveURL(/\/vendor\/purchase_orders/);
            await expect(page.locator('main')).toBeVisible();
        });
    }

    test('client_hash cannot bypass a portal password', async ({ api, page, security }) => {
        const data = await scenario(api, security, { password_required: true });
        expect(data.client.client_hash).toBeTruthy();
        await page.goto(`/client/invoice/${data.key}?client_hash=${encodeURIComponent(String(data.client.client_hash))}`);
        await expect(page.locator('#loginBtn')).toBeVisible();
        await page.goto(`/client/invoices/${data.invoice.id}`);
        await expect(page.locator('#loginBtn')).toBeVisible();
        expect(security.outbox()).toHaveLength(0);
    });

    test('admin document URL is signed, temporary and silent, including when passwords and OTP are enabled', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security, { password_required: true });
        const url = await signedUrl(api, { entity: 'invoice', key: data.key });
        expect(new URL(url).pathname).toMatch(/^\/client\/invitation_login\//);
        const before = security.control<{ viewed_date: unknown }>('invitation_state', { key: data.key });
        expect(before.viewed_date).toBeFalsy();
        await page.goto(url);
        await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}.*silent=true`));
        expect(security.control('invitation_state', { key: data.key })).toEqual(before);
        expect(security.outbox()).toHaveLength(0);
        await page.goto('/client/logout');
        const tampered = new URL(url);
        tampered.searchParams.set('signature', '0'.repeat(64));
        expect((await page.goto(tampered.toString()))?.status()).toBe(403);
        security.advance(301);
        expect((await page.goto(url))?.status()).toBe(403);
        await page.goto(`/client/invoices/${data.invoice.id}`);
        await expect(page.locator('#loginBtn')).toBeVisible();
    });

    test('admin contact handoff selects the client and vendor portal', async ({ api, page, security }) => {
        const data = await scenario(api, security);
        await page.goto(await signedUrl(api, { contact_key: portalContact(data.client).contact_key }));
        await expect(page).toHaveURL(/\/client\/dashboard/);
        const vendor = await api.createEntity('vendors', { name: uniqueName('signed-vendor'), contacts: [{ first_name: 'Vendor', email: `${uniqueName('signed-vendor')}@example.test` }] });
        const contact_key = security.control<string>('vendor_contact', { vendor_id: vendor.id });
        const url = await signedUrl(api, { contact_key });
        expect(new URL(url).pathname).toMatch(/^\/vendor\/invitation_login\//);
        await page.goto(url);
        await expect(page).toHaveURL(/\/vendor\/(dashboard|purchase_orders)/);
    });

    test('admin cannot mint a URL for an unknown invitation or contact', async ({ api }) => {
        for (const payload of [{ entity: 'invoice', key: 'not-an-invitation' }, { contact_key: 'not-a-contact' }]) {
            const response = await api.context.request.post('/api/v1/one_time_token/temporary_url', { data: { context: 'portal', ...payload } });
            expect([403, 404, 422]).toContain(response.status());
        }
    });

    test('admin purchase-order handoff selects the signed vendor document route without marking it viewed', async ({ api, page, security }) => {
        const vendor = await api.createEntity('vendors', { name: uniqueName('signed-po-vendor'), contacts: [{ first_name: 'Vendor', email: `${uniqueName('signed-po')}@example.test` }] });
        const order = await api.createEntityFromBlank<PortalEntity>('purchase_orders', {
            vendor_id: vendor.id,
            date: new Date().toISOString().slice(0, 10),
            line_items: [{ product_key: uniqueName('signed-po-item'), cost: 10, quantity: 1 }],
        });
        await bulkAction(api.context, 'purchase_orders', [order.id], 'mark_sent');
        const sent_order = await getEntity<PortalEntity>(api.context, 'purchase_orders', order.id);
        const key = invitationKey(sent_order);
        const before = security.control<{ viewed_date: unknown }>('invitation_state', { entity: 'purchase_order', key });
        expect(before.viewed_date).toBeFalsy();
        const url = await signedUrl(api, { entity: 'purchase_order', key, route_context: 'client' });
        expect(new URL(url).pathname).toMatch(/^\/vendor\/invitation_login\//);
        await page.route('**/vendor/showBlob/**', (route) => route.abort());
        const response = await page.goto(url);
        expect(response?.url()).toMatch(new RegExp(`/vendor/purchase_orders/${order.id}.*silent=true`));
        await expect(page).toHaveURL(new RegExp(`/vendor/purchase_orders/${order.id}.*silent=true`));
        await expect(page.locator('[data-ref="meta-title"]')).toHaveText('View Purchase Order');
        expect(security.control('invitation_state', { entity: 'purchase_order', key })).toEqual(before);
        await page.reload();
        expect(security.control('invitation_state', { entity: 'purchase_order', key })).toEqual(before);
        await page.goto('/vendor/logout');
        await page.goto(`/vendor/purchase_order/${key}`);
        expect(security.control<{ viewed_date: unknown }>('invitation_state', { entity: 'purchase_order', key }).viewed_date).toBeTruthy();
    });

    test('portal security settings reject invalid integer and boolean input', async ({ api, security }) => {
        for (const portal_link_otp_after_days of [-1, 1.5, 'invalid']) {
            const response = await api.context.request.put(`/api/v1/companies/${security.company.id}`, {
                data: { settings: { ...security.company.settings as Record<string, unknown>, portal_link_otp_after_days } },
            });
            expect(response.status()).toBe(422);
        }
        const response = await api.context.request.put(`/api/v1/companies/${security.company.id}`, {
            data: { settings: { ...security.company.settings as Record<string, unknown>, enable_portal_key_login: 'invalid' } },
        });
        expect(response.status()).toBe(422);
    });

    test('magic links still work with key login disabled and expire after ten minutes', async ({ api, page, security }) => {
        const data = await scenario(api, security);
        const url = security.control<string>('magic_link', { contact_key: portalContact(data.client).contact_key });
        await page.goto(url);
        await expect(page).toHaveURL(/\/client\/(dashboard|invoices)/);
        await page.goto('/client/logout');
        security.advance(601);
        expect((await page.goto(url))?.status()).toBe(403);
    });

    test('unsubscribe remains public for old invitations and sends no OTP', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security, { password_required: true });
        expect((await page.goto(`/client/unsubscribe/invoice/${data.key}`))?.status()).toBe(200);
        expect(security.control<{ send_email: boolean | number }>('contact', { contact_key: portalContact(data.client).contact_key }).send_email).toBeFalsy();
        expect(security.outbox()).toHaveLength(0);
        await page.goto(`/client/invoices/${data.invoice.id}`);
        await expect(page.locator('#loginBtn')).toBeVisible();
    });

    test.describe('Payment receipts', () => {
        test.setTimeout(120_000);

        for (const multi_db of [false, true]) {
            test(`signed receipt renders the existing page without persistent login (multi_db=${multi_db})`, async ({ api, page, context, security }) => {
                await security.settings({ enable_client_portal_password: true, portal_link_otp_after_days: 1 });
                security.multiDb(multi_db);
                const client = await createPortalClient(api, { settings: { enable_client_portal_password: true } });
                const payment = await createPortalPayment(api, client);
                const url = security.control<string>('payment_link', { payment_id: payment.id });
                const mail_count = security.control<number>('mail_count');
                expect(new URL(url).pathname).toBe(`/client/payment/${portalContact(client).contact_key}/${payment.id}`);
                expect(new URL(url).searchParams.has('signature')).toBe(true);
                expect(new URL(url).searchParams.has('expires')).toBe(false);
                expect(new URL(url).searchParams.has('next')).toBe(false);

                expect((await page.goto(url))?.status()).toBe(200);
                await expect(page).toHaveURL(url);
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
                await page.reload();
                await expect(page).toHaveURL(url);
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
                expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
                expect(security.control('mail_count')).toBe(mail_count);

                await page.getByRole('link', { name: 'Payments', exact: true }).click();
                await expect(page.locator('#loginBtn')).toBeVisible();
                for (const target of ['/client/dashboard', `/client/payments/${payment.id}`, '/client/payment_methods']) {
                    await page.goto(target);
                    await expect(page.locator('#loginBtn')).toBeVisible();
                }
            });
        }

        test('a signed receipt uses database 2 selected by domain middleware without granting login', async ({ api, page, context, security }) => {
            const source = await scenario(api, security, { password_required: true });
            const tenant = security.control<{ key: string; company_key: string }>('tenant_document', { key: source.key });
            try {
                const url = security.control<string>('tenant_payment_link', { key: source.key, tenant_key: tenant.key });
                security.multiDb(true);
                const wrong_domain = new URL(url);
                wrong_domain.hostname = '127.0.0.1';
                expect((await page.goto(wrong_domain.toString()))?.status()).toBe(404);
                expect((await page.goto(url))?.status()).toBe(200);
                await expect(page).toHaveURL(url);
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
                await page.reload();
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
                expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
                const protected_response = await page.request.get(new URL('/client/payments', url).toString(), { maxRedirects: 0 });
                expect(protected_response.status()).toBe(302);
            } finally {
                security.multiDb(false);
                security.control('remove_tenant_document', { key: source.key, tenant_key: tenant.key });
            }
        });

        test('receipt access on another tenant domain preserves the original login despite a contact ID collision', async ({ api, page, context, security }) => {
            const source = await scenario(api, security, { password_required: true });
            const tenant = security.control<{ key: string; company_key: string }>('tenant_document', { key: source.key });
            try {
                const url = security.control<string>('tenant_payment_link', { key: source.key, tenant_key: tenant.key });
                await page.goto(`/client/invoices/${source.invoice.id}?mode=fullscreen`);
                await logIn(page, source.client);
                await expect(page).toHaveURL(new RegExp(`/client/invoices/${source.invoice.id}`));
                await context.clearCookies({ name: /^remember_contact_/ });
                security.multiDb(true);
                expect((await page.goto(url))?.status()).toBe(200);
                await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
                expect((await page.goto(`/client/invoices/${source.invoice.id}`))?.status()).toBe(200);
                const protected_response = await page.request.get(new URL('/client/payments', url).toString(), { maxRedirects: 0 });
                expect(protected_response.status()).toBe(302);
                expect((await page.goto(`/client/invoices/${source.invoice.id}`))?.status()).toBe(200);
            } finally {
                security.multiDb(false);
                security.control('remove_tenant_document', { key: source.key, tenant_key: tenant.key });
            }
        });

        for (const key_login_enabled of [false, true]) {
            test(`unsigned or modified receipts cannot authenticate (key login=${key_login_enabled})`, async ({ api, page, context, security }) => {
                await security.settings({ enable_portal_key_login: key_login_enabled });
                const client = await createPortalClient(api);
                const payment = await createPortalPayment(api, client);
                const other_payment = await createPortalPayment(api, client);
                const url = security.control<string>('payment_link', { payment_id: payment.id });
                const unsigned_url = new URL(url);
                unsigned_url.search = '';
                const changed_signature = new URL(url);
                changed_signature.searchParams.set('signature', 'invalid');
                const changed_payment = new URL(url);
                changed_payment.pathname = changed_payment.pathname.replace(payment.id, other_payment.id);
                const changed_contact = new URL(url);
                changed_contact.pathname = changed_contact.pathname.replace(portalContact(client).contact_key, 'invalid-contact');
                const extra_query = new URL(url);
                extra_query.searchParams.set('next', '/client/dashboard');

                for (const invalid_url of [unsigned_url, changed_signature, changed_payment, changed_contact, extra_query]) {
                    expect((await page.goto(invalid_url.toString()))?.status()).toBe(403);
                    expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
                }
                await page.goto('/client/dashboard');
                await expect(page.locator('#loginBtn')).toBeVisible();
            });
        }

        test('receipt access preserves a different existing login and normal payment authorization', async ({ api, page, context, security }) => {
            const original = await createPortalClient(api, {
                settings: { enable_client_portal_password: true }, contact: { password },
            });
            const target = await createPortalClient(api);
            const original_payment = await createPortalPayment(api, original);
            const target_payment = await createPortalPayment(api, target);
            const url = security.control<string>('payment_link', { payment_id: target_payment.id });
            await page.goto(`/client/payments/${original_payment.id}`);
            await logIn(page, original);
            await expect(page).toHaveURL(new RegExp(`/client/payments/${original_payment.id}$`));
            await context.clearCookies({ name: /^remember_contact_/ });

            expect((await page.goto(url))?.status()).toBe(200);
            await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Payment');
            expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
            expect((await page.goto(`/client/payments/${original_payment.id}`))?.status()).toBe(200);
            expect((await page.goto(`/client/payments/${target_payment.id}`))?.status()).toBe(403);
        });

        test('valid signatures cannot mix clients or display a deleted payment', async ({ api, page, context, security }) => {
            const client = await createPortalClient(api);
            const other_client = await createPortalClient(api);
            const payment = await createPortalPayment(api, client);
            const mismatched_url = security.control<string>('payment_link', {
                payment_id: payment.id, contact_key: portalContact(other_client).contact_key,
            });
            expect((await page.goto(mismatched_url))?.status()).toBe(404);
            const url = security.control<string>('payment_link', { payment_id: payment.id });
            await bulkAction(api.context, 'payments', [payment.id], 'delete');
            expect((await page.goto(url))?.status()).toBe(404);
            expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
            await page.goto('/client/dashboard');
            await expect(page.locator('#loginBtn')).toBeVisible();
        });
    });

    test.describe('Email preferences', () => {
        test.setTimeout(120_000);

        for (const document_type of document_types) {
            test(`${document_type.entity} preferences remain public without a portal session`, async ({ api, page, context, security }, test_info) => {
                await security.settings({ portal_link_otp_after_days: 1 });
                security.multiDb(true);
                const client = await createPortalClient(api, { settings: { enable_client_portal_password: true } });
                const document = await document_type.create(api, client);
                const entity = document_type.entity;
                const key = invitationKey(document);
                security.control('invitation_date', { entity, key, age_seconds: 172800 });
                const url = `/client/email_preferences/${entity}/${key}`;
                const mail_count = security.control<number>('mail_count');

                expect((await page.goto(url))?.status()).toBe(200);
                await expect(page.locator('#preferencesForm')).toBeVisible();
                await expect(page.locator(otp_form)).toHaveCount(0);
                const token = await csrfToken(page);
                await page.reload();
                expect(await csrfToken(page)).toBe(token);
                expect(security.control('mail_count')).toBe(mail_count);
                if (entity === 'invoice') {
                    await page.screenshot({ path: test_info.outputPath('preferences-desktop.png'), fullPage: true });
                    await page.setViewportSize({ width: 320, height: 720 });
                    await page.screenshot({ path: test_info.outputPath('preferences-mobile.png'), fullPage: true });
                    await page.setViewportSize({ width: 1280, height: 720 });
                }

                await page.getByRole('button', { name: 'Unsubscribe', exact: true }).first().click();
                await page.locator('button.button-danger').click();
                await expect(page.getByRole('status')).toBeVisible();
                await expect(page.getByRole('button', { name: 'Subscribe', exact: true }).first()).toBeVisible();
                expect(security.control('preference_state', { entity, key })).toEqual({ is_locked: true });
                expect(security.control('mail_count')).toBe(mail_count + 1);
                const repeated = await page.request.put(url, {
                    form: { _token: await csrfToken(page), action: 'unsubscribe' },
                    headers: { Referer: page.url() }, maxRedirects: 0,
                });
                expect(repeated.status()).toBe(302);
                expect(security.control('mail_count')).toBe(mail_count + 1);
                await page.reload();
                await page.getByRole('button', { name: 'Subscribe', exact: true }).first().click();
                await page.locator('button.button-danger').click();
                await expect(page.getByRole('status')).toBeVisible();
                expect(security.control('preference_state', { entity, key })).toEqual({ is_locked: false });
                expect(security.control('mail_count')).toBe(mail_count + 1);
                expect((await context.cookies()).filter((cookie) => /^remember_(contact|vendor)_/.test(cookie.name))).toHaveLength(0);
                expect(security.outbox()).toHaveLength(0);
                for (const target of ['/client/dashboard', `/client/${document_type.path}/${document.id}`, '/client/payments']) {
                    await page.goto(target);
                    await expect(page.locator('#loginBtn')).toBeVisible();
                }
            });
        }

        test('preferences reject invalid actions, missing CSRF and unavailable targets without changes', async ({ api, page, context, security }) => {
            const data = await scenario(api, security, { password_required: true });
            const url = `/client/email_preferences/invoice/${data.key}`;
            await page.goto(url);
            const mail_count = security.control<number>('mail_count');
            const token = await csrfToken(page);
            const invalid = await page.request.put(url, {
                form: { _token: token, action: 'invalid' }, headers: { Accept: 'application/json' },
            });
            expect(invalid.status()).toBe(422);
            const no_csrf = await page.request.put(url, {
                form: { action: 'unsubscribe' }, headers: { Referer: page.url() }, maxRedirects: 0,
            });
            expect(no_csrf.status()).toBe(302); // Token mismatch uses the application's existing feedback redirect.
            expect(no_csrf.headers().location).toBe(page.url());
            for (const target of [`/client/email_preferences/client/${data.key}`, '/client/email_preferences/invoice/not-an-invitation']) {
                expect((await page.request.get(target)).status()).toBe(404);
                expect((await page.request.put(target, { form: { _token: token, action: 'unsubscribe' } })).status()).toBe(404);
            }
            for (const field of ['invitation_deleted', 'contact_deleted', 'document_deleted', 'client_deleted', 'company_disabled']) {
                security.control('document_availability', { entity: 'invoice', key: data.key, [field]: true });
                try {
                    expect((await page.request.get(url)).status()).toBe(404);
                    expect((await page.request.put(url, { form: { _token: token, action: 'unsubscribe' } })).status()).toBe(404);
                } finally {
                    security.control('document_availability', { entity: 'invoice', key: data.key, [field]: false });
                }
            }
            expect(security.control('preference_state', { key: data.key })).toEqual({ is_locked: false });
            expect(security.control('mail_count')).toBe(mail_count);
            expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
            await page.goto('/client/dashboard');
            await expect(page.locator('#loginBtn')).toBeVisible();
        });

        test('another contact preferences page preserves the original authenticated identity', async ({ api, page, context, security }) => {
            const original = await scenario(api, security, { password_required: true });
            const target = await scenario(api, security, { password_required: true });
            await page.goto(`/client/invoices/${original.invoice.id}?mode=fullscreen`);
            await logIn(page, original.client);
            await expect(page).toHaveURL(new RegExp(`/client/invoices/${original.invoice.id}`));
            await context.clearCookies({ name: /^remember_contact_/ });
            const url = `/client/email_preferences/invoice/${target.key}`;
            await page.goto(url);
            const response = await page.request.put(url, {
                form: { _token: await csrfToken(page), action: 'subscribe' }, headers: { Referer: page.url() }, maxRedirects: 0,
            });
            expect(response.status()).toBe(302);
            expect((await page.goto(url))?.status()).toBe(200);
            expect((await page.goto(`/client/invoices/${original.invoice.id}`))?.status()).toBe(200);
            expect((await page.goto(`/client/invoices/${target.invoice.id}`))?.status()).toBe(403);
        });

        test('preferences in another database preserve the original login despite a contact ID collision', async ({ api, page, context, security }) => {
            const original = await scenario(api, security, { password_required: true });
            const tenant = security.control<{ key: string; company_key: string }>('tenant_document', { key: original.key });
            try {
                await page.goto(`/client/invoices/${original.invoice.id}?mode=fullscreen`);
                await logIn(page, original.client);
                await expect(page).toHaveURL(new RegExp(`/client/invoices/${original.invoice.id}`));
                await context.clearCookies({ name: /^remember_contact_/ });
                security.multiDb(true);
                const url = `/client/email_preferences/invoice/${tenant.key}`;
                expect((await page.goto(url))?.status()).toBe(200);
                const response = await page.request.put(url, {
                    form: { _token: await csrfToken(page), action: 'subscribe' }, headers: { Referer: page.url() }, maxRedirects: 0,
                });
                expect(response.status()).toBe(302);
                expect((await page.goto(url))?.status()).toBe(200);
                security.multiDb(false);
                expect((await page.goto(`/client/invoices/${original.invoice.id}`))?.status()).toBe(200);
                security.multiDb(true);
                await page.goto(`/client/invoice/${tenant.key}`);
                await expect(page.locator('#loginBtn')).toBeVisible();
                await expect(page).toHaveURL(new RegExp(`/client/login/${tenant.company_key}`));
            } finally {
                security.multiDb(false);
                security.control('remove_tenant_document', { key: original.key, tenant_key: tenant.key });
            }
        });

        test('purchase-order preferences do not create client or vendor portal authentication', async ({ api, page, context, security }) => {
            security.multiDb(true);
            const vendor = await api.createEntity('vendors', { name: uniqueName('preferences-vendor'), contacts: [{ first_name: 'Vendor', email: `${uniqueName('preferences')}@example.test` }] });
            const order = await api.createEntityFromBlank<PortalEntity>('purchase_orders', {
                vendor_id: vendor.id, date: new Date().toISOString().slice(0, 10),
                line_items: [{ product_key: uniqueName('preferences-item'), cost: 10, quantity: 1 }],
            });
            await bulkAction(api.context, 'purchase_orders', [order.id], 'mark_sent');
            const key = invitationKey(await getEntity<PortalEntity>(api.context, 'purchase_orders', order.id));
            const url = `/client/email_preferences/purchase_order/${key}`;
            const mail_count = security.control<number>('mail_count');
            expect((await page.goto(url))?.status()).toBe(200);
            const response = await page.request.put(url, {
                form: { _token: await csrfToken(page), action: 'unsubscribe' }, headers: { Referer: page.url() }, maxRedirects: 0,
            });
            expect(response.status()).toBe(302);
            expect((await page.goto(url))?.status()).toBe(200);
            expect(security.control('preference_state', { entity: 'purchase_order', key })).toEqual({ is_locked: true });
            expect(security.control('mail_count')).toBe(mail_count + 1);
            expect((await context.cookies()).filter((cookie) => /^remember_(contact|vendor)_/.test(cookie.name))).toHaveLength(0);
            await page.goto('/client/dashboard');
            await expect(page.locator('#loginBtn')).toBeVisible();
            await page.goto(`/vendor/purchase_orders/${order.id}`);
            await expect(page).not.toHaveURL(new RegExp(`/vendor/purchase_orders/${order.id}`));
        });
    });

    test.describe('Document invitations', () => {
        test.setTimeout(120_000);

        for (const document_type of document_types) {
            const { entity, path, create } = document_type;

            test(`${entity} applies every age policy before authentication or viewed state`, async ({ api, browser, baseURL: base_url, security }) => {
                const client = await createPortalClient(api, { settings: { company_gateway_ids: '0' } });
                const document = await create(api, client);
                const key = invitationKey(document);
                const document_url = `/client/${path}/${document.id}`;
                for (const policy of [
                    { days: 0, age: 172800, challenge: false },
                    { days: 1, age: 86399, challenge: false },
                    { days: 1, age: 86400, challenge: true },
                    { days: 1, age: 172800, challenge: true },
                    { days: 1, age: null, challenge: true },
                ]) {
                    await test.step(`days=${policy.days}, age=${policy.age}`, async () => {
                        await security.settings({ portal_link_otp_after_days: policy.days });
                        security.control('invitation_date', { entity, key, ...(policy.age === null ? {} : { age_seconds: policy.age }) });
                        const before = security.control('invitation_state', { entity, key });
                        const policy_context = await browser.newContext({ baseURL: base_url });
                        try {
                            const policy_page = await policy_context.newPage();
                            await policy_page.route('**/client/showBlob/**', (route) => route.abort());
                            const response = await policy_page.goto(`/client/${entity}/${key}?silent=true`);
                            if (policy.challenge) {
                                await expect(policy_page.locator(otp_form)).toBeVisible();
                                expect(security.control('invitation_state', { entity, key })).toEqual(before);
                                expect((await policy_context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
                                await policy_page.goto(document_url);
                                await expect(policy_page.locator('#loginBtn')).toBeVisible();
                            } else {
                                // Existing document views can rewrite browser history after the response.
                                expect(response?.status()).toBe(200);
                                expect(response?.url()).toMatch(new RegExp(`/client/${path}/${document.id}\\?silent=true$`));
                            }
                            expect(security.outbox()).toHaveLength(0);
                        } finally {
                            await policy_context.close();
                        }
                    });
                }
            });

            for (const mode of ['password_off', 'password_login', 'password_setup']) {
                test(`${entity} ${mode} preserves queries and proof without a remember cookie in multi-db mode`, async ({ api, page, context, security }) => {
                    await security.settings({ portal_link_otp_after_days: 1 });
                    security.multiDb(true);
                    const client = await createPortalClient(api, {
                        settings: { enable_client_portal_password: mode !== 'password_off', company_gateway_ids: '0' },
                        contact: { password: mode === 'password_setup' ? null : password },
                    });
                    const document = await create(api, client);
                    const key = invitationKey(document);
                    const invitation_url = `/client/${entity}/${key}?source=document-security&mode=fullscreen&${entity}=untrusted`;
                    security.control('invitation_date', { entity, key, age_seconds: 172800 });
                    await page.goto(invitation_url);
                    await expect(page.locator(otp_form)).toBeVisible();
                    expect(security.control<{ viewed_date: unknown }>('invitation_state', { entity, key }).viewed_date).toBeFalsy();
                    await sendCode(page);
                    await submitCode(page, security.latestCode(portalContact(client).email));

                    await page.route(`**/client/${entity}/${key}?*`, async (route) => {
                        const headers = await route.request().allHeaders();
                        headers.cookie = (headers.cookie ?? '').split(';').filter((cookie) => !cookie.trim().startsWith('remember_contact_')).join(';');
                        await context.clearCookies({ name: /^remember_contact_/ });
                        await route.continue({ headers });
                    });
                    if (mode !== 'password_off') {
                        await expect(page.locator('#password')).toBeVisible();
                        await page.reload();
                        if (mode === 'password_setup') {
                            await page.locator('#password').fill(password);
                            await page.getByRole('button', { name: /Continue/i }).click();
                        } else {
                            await logIn(page, client);
                        }
                    }
                    await expect(page).toHaveURL(new RegExp(`/client/${path}/${document.id}\\?`));
                    expect(new URL(page.url()).searchParams.get('source')).toBe('document-security');
                    expect(new URL(page.url()).searchParams.get('mode')).toBe('fullscreen');
                    expect(new URL(page.url()).searchParams.has(entity)).toBe(false);
                    expect(security.control<{ viewed_date: unknown }>('invitation_state', { entity, key }).viewed_date).toBeTruthy();
                    expect(security.outbox()).toHaveLength(1);
                    const reopened_response = await page.goto(invitation_url);
                    expect(reopened_response?.status()).toBe(200);
                    await expect(page).toHaveURL(new RegExp(`/client/${path}/${document.id}\\?`));
                    expect(security.outbox()).toHaveLength(1);
                    security.advance(600);
                    await page.goto(invitation_url);
                    await expect(page.locator(otp_form)).toBeVisible();
                    expect(security.outbox()).toHaveLength(1);
                });
            }

            test(`${entity} signed admin inspection stays silent while unsigned silent still requires a password`, async ({ api, page, context, security }) => {
                await security.settings({ portal_link_otp_after_days: 1 });
                const client = await createPortalClient(api, { settings: { enable_client_portal_password: true }, contact: { password } });
                const document = await create(api, client);
                const key = invitationKey(document);
                security.control('invitation_date', { entity, key, age_seconds: 172800 });
                const response = await page.goto(await signedUrl(api, { entity, key }));
                expect(response?.status()).toBe(200);
                expect(response?.url()).toMatch(new RegExp(`/client/${path}/${document.id}.*silent=true`));
                expect(security.control<{ viewed_date: unknown }>('invitation_state', { entity, key }).viewed_date).toBeFalsy();
                await context.clearCookies();
                await page.goto(`/client/${entity}/${key}?silent=true`);
                await expect(page.locator(otp_form)).toBeVisible();
                await sendCode(page);
                await submitCode(page, security.latestCode(portalContact(client).email));
                await expect(page.locator('#loginBtn')).toBeVisible();
                expect(security.control<{ viewed_date: unknown }>('invitation_state', { entity, key }).viewed_date).toBeFalsy();
            });

            test(`${entity} rejects deleted targets and disabled companies before sending OTP or logging in`, async ({ api, page, context, security }) => {
                await security.settings({ portal_link_otp_after_days: 1 });
                const client = await createPortalClient(api);
                const document = await create(api, client);
                const key = invitationKey(document);
                security.control('invitation_date', { entity, key, age_seconds: 172800 });
                for (const field of ['invitation_deleted', 'document_deleted', 'client_deleted', 'company_disabled']) {
                    security.control('document_availability', { entity, key, [field]: true });
                    try {
                        await page.goto(`/client/${entity}/${key}`);
                        await expect(page.locator(otp_form)).toHaveCount(0);
                        await expect(page.getByRole('heading', { name: 'Document no longer available' })).toBeVisible();
                        expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
                        expect(security.outbox()).toHaveLength(0);
                    } finally {
                        security.control('document_availability', { entity, key, [field]: false });
                    }
                }
            });
        }

        test('another invitation needs its own proof and another contact still needs its password', async ({ api, page, security }) => {
            await security.settings({ portal_link_otp_after_days: 1 });
            const data = await scenario(api, security);
            await page.goto(`/client/invoice/${data.key}`);
            await sendCode(page);
            await submitCode(page, security.latestCode(portalContact(data.client).email));
            await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
            const other_invoice = await createSentInvoice(api, data.client);
            const other_key = invitationKey(other_invoice);
            security.control('invitation_date', { key: other_key, age_seconds: 172800 });
            await page.goto(`/client/invoice/${other_key}`);
            await expect(page.locator(otp_form)).toBeVisible();
            const other_contact = await scenario(api, security, { password_required: true });
            await page.goto(`/client/invoice/${other_contact.key}`);
            await expect(page.locator(otp_form)).toBeVisible();
            expect(security.outbox()).toHaveLength(1);
            await sendCode(page);
            await submitCode(page, security.latestCode(portalContact(other_contact.client).email));
            await expect(page.locator('#loginBtn')).toBeVisible();
            await logIn(page, other_contact.client);
            await expect(page).toHaveURL(new RegExp(`/client/invoices/${other_contact.invoice.id}`));
            expect((await page.goto(`/client/invoices/${data.invoice.id}`))?.status()).toBe(403);
            expect(security.outbox()).toHaveLength(2);
        });

        test('expired proof on password setup POST cannot save a password or create a login', async ({ api, page, context, security }) => {
            await security.settings({ portal_link_otp_after_days: 1 });
            const data = await scenario(api, security, { password_required: true, no_password: true });
            await page.goto(`/client/invoice/${data.key}?source=expired-setup`);
            await sendCode(page);
            await submitCode(page, security.latestCode(portalContact(data.client).email));
            await expect(page.locator('#password')).toBeVisible();
            security.advance(600);
            await page.locator('#password').fill(password);
            await page.getByRole('button', { name: /Continue/i }).click();
            await expect(page.locator(otp_form)).toBeVisible();
            expect(security.control<{ password_set: boolean }>('contact', { contact_key: portalContact(data.client).contact_key }).password_set).toBe(false);
            expect((await context.cookies()).filter((cookie) => cookie.name.startsWith('remember_contact_'))).toHaveLength(0);
            await sendCode(page);
            await submitCode(page, security.latestCode(portalContact(data.client).email));
            await expect(page.locator('#password')).toBeVisible();
        });

        test('an authenticated contact ID cannot cross into another database', async ({ api, page, context, security }) => {
            security.multiDb(true);
            const data = await scenario(api, security, { password_required: true });
            await page.goto(`/client/invoice/${data.key}`);
            await logIn(page, data.client);
            await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
            const tenant = security.control<{ key: string; company_key: string }>('tenant_document', { key: data.key });
            try {
                await context.clearCookies({ name: /^remember_contact_/ });
                await page.goto(`/client/invoice/${tenant.key}`);
                await expect(page.locator('#loginBtn')).toBeVisible();
                expect(new URL(page.url()).pathname).toBe(`/client/login/${tenant.company_key}`);
                expect(security.outbox()).toHaveLength(0);
            } finally {
                security.control('remove_tenant_document', { key: data.key, tenant_key: tenant.key });
            }
        });
    });

    for (const policy of [
        { name: 'disabled', days: 0, age: 864000, challenge: false },
        { name: 'recent', days: 1, age: 86399, challenge: false },
        { name: 'boundary', days: 1, age: 86400, challenge: true },
        { name: 'unknown sent date', days: 1, age: null, challenge: true },
    ]) {
        test(`payment age gate: ${policy.name}`, async ({ api, page, security }) => {
            await security.settings({ portal_link_otp_after_days: policy.days });
            const data = await scenario(api, security, { age_seconds: policy.age });
            await page.goto(data.pay_url);
            if (policy.challenge) await expect(page.locator(otp_form)).toBeVisible();
            else await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
            expect(security.outbox()).toHaveLength(0);
        });
    }

    test('GET never emails; send requires CSRF; blocked resend preserves the current single-use code', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        const challenge_url = await openChallenge(page, data);
        await page.reload();
        expect(security.outbox()).toHaveLength(0);
        const rejected = await page.request.post(challenge_url + '/send', { form: {}, maxRedirects: 0 });
        expect(rejected.status()).toBe(302); // Application renders token mismatch as a redirect.
        expect(security.outbox()).toHaveLength(0);
        await sendCode(page);
        const code = security.latestCode(portalContact(data.client).email);
        const limited = await page.request.post(challenge_url + '/send', { form: { _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(limited.status()).toBe(429);
        expect(limited.headers()['retry-after']).toBe('60');
        expect(security.outbox()).toHaveLength(1);
        await submitCode(page, code);
        await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
        await page.goto(challenge_url);
        const replay = await page.request.post(challenge_url + '/verify', { form: { code, _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(replay.status()).toBe(302);
        expect(replay.headers().location).toBe(challenge_url);
    });

    test('resend countdown is shown and an accepted resend invalidates the former code', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        await page.clock.install();
        await openChallenge(page, data);
        await sendCode(page);
        const old_code = security.latestCode(portalContact(data.client).email);
        await expect(page.locator('#resend-code')).toBeDisabled();
        await expect(page.locator('#resend-code')).toContainText('Resend code in');
        await expect(page.locator('#code-status')).toContainText('Code expires in');
        await page.clock.fastForward(60_000);
        await expect(page.locator('#resend-code')).toBeEnabled();
        // Client-side time cannot bypass the server cooldown.
        const blocked = await page.request.post(page.url() + '/send', { form: { _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(blocked.status()).toBe(429);
        security.advance(60);
        await sendCode(page);
        const new_code = security.latestCode(portalContact(data.client).email);
        expect(new_code).not.toBe(old_code);
        await submitCode(page, old_code);
        await expect(page.locator('[role="alert"]')).toBeVisible();
        await submitCode(page, new_code);
        await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
    });

    test('a newer challenge replaces earlier codes for the same contact', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        const old_url = await openChallenge(page, data);
        await sendCode(page);
        const old_code = security.latestCode(portalContact(data.client).email);
        security.advance(60);
        const new_url = await openChallenge(page, data);
        expect(new_url).not.toBe(old_url);
        await sendCode(page);
        const new_code = security.latestCode(portalContact(data.client).email);
        for (const code of [old_code, new_code]) {
            const response = await page.request.post(old_url + '/verify', { form: { code, _token: await csrfToken(page) }, maxRedirects: 0 });
            expect(response.status()).toBe(302);
            expect(response.headers().location).toBe(old_url);
        }
        await submitCode(page, new_code);
        await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
    });

    test('mailbox cooldown spans contacts, sessions, email case and IP addresses', async ({ api, page, browser, baseURL: base_url, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const email = `${uniqueName('shared-mailbox')}@example.test`;
        const first = await scenario(api, security, { email });
        const second = await scenario(api, security, { email: email.toUpperCase() });
        await openChallenge(page, first);
        await sendCode(page);
        const context = await browser.newContext({ baseURL: base_url, extraHTTPHeaders: { 'X-Portal-Test-IP': '203.0.113.99' } });
        try {
            const other_page = await context.newPage();
            const url = await openChallenge(other_page, second);
            const response = await other_page.request.post(url + '/send', { form: { _token: await csrfToken(other_page) }, maxRedirects: 0 });
            expect(response.status()).toBe(429);
            expect(response.headers()['retry-after']).toBe('60');
            expect(security.outbox()).toHaveLength(1);
        } finally { await context.close(); }
    });

    test('hourly mailbox cap reports its actual wait and releases after one hour', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        for (let index = 0; index < 5; index++) {
            await openChallenge(page, data);
            await sendCode(page);
            security.advance(60);
        }
        const url = await openChallenge(page, data);
        const response = await page.request.post(url + '/send', { form: { _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(response.status()).toBe(429);
        expect(response.headers()['retry-after']).toBe('3300');
        expect(await response.text()).toContain('data-resend-after="3300"');
        expect(security.outbox()).toHaveLength(5);
        security.advance(3300);
        await openChallenge(page, data);
        await sendCode(page);
        expect(security.outbox()).toHaveLength(6);
    });

    test('five wrong attempts lock verification and resending across new challenges', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        const url = await openChallenge(page, data);
        await sendCode(page);
        const code = security.latestCode(portalContact(data.client).email);
        for (let index = 0; index < 5; index++) {
            const response = await page.request.post(url + '/verify', { form: { code: '000000', _token: await csrfToken(page) }, maxRedirects: 0 });
            expect(response.status()).toBe(302);
        }
        const blocked = await page.request.post(url + '/verify', { form: { code, _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(blocked.status()).toBe(429);
        expect(blocked.headers()['retry-after']).toBe('600');
        await page.reload();
        await expect(page.locator('#verify-code')).toBeDisabled();
        await expect(page.locator('#retry-status')).toContainText('Try again in');
        security.advance(60);
        const new_url = await openChallenge(page, data);
        const resend = await page.request.post(new_url + '/send', { form: { _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(resend.status()).toBe(429);
        expect(resend.headers()['retry-after']).toBe('540');
        expect(security.outbox()).toHaveLength(1);
        security.advance(540);
        await page.reload();
        await sendCode(page);
        await submitCode(page, security.latestCode(portalContact(data.client).email));
        await expect(page).toHaveURL(new RegExp(`/client/invoices/${data.invoice.id}`));
    });

    test('IP bucket counts invalid sends across challenges before mail or tenant work', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        const url = await openChallenge(page, data);
        const token = await csrfToken(page);
        for (let index = 0; index < 10; index++) {
            const invalid = await page.request.post(`/portal/invitation_otp/invalid-${index}/send`, { form: { _token: token }, maxRedirects: 0 });
            expect(invalid.status()).toBe(404);
        }
        const limited = await page.request.post(url + '/send', { form: { _token: token }, maxRedirects: 0 });
        expect(limited.status()).toBe(429);
        expect(limited.headers()['retry-after']).toBe('60');
        expect(security.outbox()).toHaveLength(0);
        const other_ip = await page.request.post(url + '/send', {
            headers: { 'X-Portal-Test-IP': '203.0.113.33' }, form: { _token: token }, maxRedirects: 0,
        });
        expect(other_ip.status()).toBe(302);
        expect(security.outbox()).toHaveLength(1);
        const same_mailbox = await page.request.post(url + '/send', {
            headers: { 'X-Portal-Test-IP': '203.0.113.34' }, form: { _token: token }, maxRedirects: 0,
        });
        expect(same_mailbox.status()).toBe(429);
        expect(same_mailbox.headers()['retry-after']).toBe('60');
        security.advance(60);
        await sendCode(page);
        expect(security.outbox()).toHaveLength(2);
    });

    test('codes expire at ten minutes; challenge context expires at thirty', async ({ api, page, security }) => {
        await security.settings({ portal_link_otp_after_days: 1 });
        const data = await scenario(api, security);
        const url = await openChallenge(page, data);
        await sendCode(page);
        const code = security.latestCode(portalContact(data.client).email);
        security.advance(600);
        const expired = await page.request.post(url + '/verify', { form: { code, _token: await csrfToken(page) }, maxRedirects: 0 });
        expect(expired.status()).toBe(302);
        expect(expired.headers().location).toBe(url);
        await page.reload();
        await sendCode(page);
        expect(security.outbox()).toHaveLength(2);
        security.advance(1200);
        expect((await page.goto(url))?.status()).toBe(403);
        expect((await page.goto(url.replace('/invitation_otp/', '/invitation_otp/a')))?.status()).toBe(404);
    });

    for (const otp_enabled of [false, true]) for (const first_password of [false, true]) {
        test(`${otp_enabled ? 'OTP then' : 'Without OTP,'} ${first_password ? 'password setup' : 'password login'} resumes instant payment and survives refresh`, async ({ api, page, context, security }) => {
            await security.settings({ portal_link_otp_after_days: otp_enabled ? 1 : 0 });
            const data = await scenario(api, security, { password_required: true, no_password: first_password, gateway_id: await checkoutGateway(api) });
            if (otp_enabled) {
                await openChallenge(page, data);
                await sendCode(page);
                await submitCode(page, security.latestCode(portalContact(data.client).email));
            } else await page.goto(data.pay_url);
            await expect(page.locator('#password')).toBeVisible();
            await page.reload();
            // Prove that returning through invite_db uses the authenticated session,
            // without depending on a remembered-login cookie.
            await page.route(`**/client/pay/${data.key}?*`, async (route) => {
                const headers = await route.request().allHeaders();
                headers.cookie = (headers.cookie ?? '').split(';').filter((cookie) => !cookie.trim().startsWith('remember_contact_')).join(';');
                await context.clearCookies({ name: /^remember_contact_/ });
                await route.continue({ headers });
            });
            if (first_password) {
                await page.locator('#password').fill(password);
                await page.getByRole('button', { name: /Continue/i }).click();
            } else await logIn(page, data.client);
            await expect(page).toHaveURL(new RegExp(`/client/pay/${data.key}\\?source=security-e2e`));
            await expect(page.getByText(checkout_marker, { exact: true })).toBeVisible();
            await expect(page.locator('input[name="payment_hash"]')).toHaveValue(/.+/);
            expect(security.outbox()).toHaveLength(otp_enabled ? 1 : 0);
            if (first_password) expect(security.control<{ password_set: boolean }>('contact', { contact_key: portalContact(data.client).contact_key }).password_set).toBe(true);
            if (otp_enabled) {
                await page.reload();
                await expect(page.getByText(checkout_marker, { exact: true })).toBeVisible();
                expect(security.outbox()).toHaveLength(1);
                const other_invoice = await createSentInvoice(api, data.client);
                const other_key = invitationKey(other_invoice);
                security.control('invitation_date', { key: other_key, age_seconds: 172800 });
                await page.goto(`/client/pay/${other_key}`);
                await expect(page.locator(otp_form)).toBeVisible();
                expect(security.outbox()).toHaveLength(1);
            }
        });
    }

    test('password login preserves an authenticated-route destination through a form refresh', async ({ api, page, security, baseURL: base_url }) => {
        const data = await scenario(api, security, { password_required: true });
        const target = `/client/invoices/${data.invoice.id}?source=protected-route`;
        await page.goto(target);
        await expect(page.locator('#loginBtn')).toBeVisible();
        await page.reload();
        await logIn(page, data.client);
        await expect(page).toHaveURL(new URL(target, base_url).toString());
    });

    test('login rejects an external intended URL', async ({ api, page, security, baseURL: base_url }) => {
        const data = await scenario(api, security, { password_required: true });
        await page.goto(`/client/login/${security.company.company_key}?intended=${encodeURIComponent('https://external.invalid/steal')}`);
        await logIn(page, data.client);
        await expect(page).toHaveURL(new RegExp(`^${base_url}/client/(dashboard|invoices)`));
    });
});
