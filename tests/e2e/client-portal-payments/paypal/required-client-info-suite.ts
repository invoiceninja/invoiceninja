import { expect } from '@playwright/test';
import { test } from '../../fixtures';
import { waitForAlpine } from '../../client-portal-helpers';
import {
    getCompany,
    getCompanyGateway,
    getEntity,
    isGatewayMethodEnabled,
    updateClient,
    type ClientEntity,
} from '../../api-helpers';
import {
    completeRequiredClientInfoAndUnblockCheckout,
} from '../../gateways/rff-payment-flow-helpers';
import {
    assertRequiredClientInfoBlocksCheckout,
    assertRequiredClientInfoUnblocksCheckout,
    completeRequiredClientInfoForm,
    navigateToPortalGatewayCheckoutWithoutRequiredClientInfo,
    openInvoicePaymentPage,
    prepareIncompleteClientPaymentContext,
    requiredClientInfoForm,
    type PortalPaymentFlow,
} from '../../gateways/payment-flow-helpers';
import { type GatewayAvailability } from '../../gateways/types';
import {
    assertPayPalAdvancedCardCheckoutReadyWhenUnblocked,
    assertPayPalMethodCheckoutReadyWhenUnblocked,
} from './flow-helpers';
import {
    payPalRestPaymentMethodByTypeId,
    type PayPalRestPaymentMethod,
} from './payment-methods';

export function definePayPalRequiredClientInfoSuite(options: {
    paymentFlow: PortalPaymentFlow;
    setupSuite: () => {
        availability: GatewayAvailability;
        setupSkipReason?: string;
    };
}): void {
    const { paymentFlow, setupSuite } = options;
    const payPalWallet = payPalRestPaymentMethodByTypeId(3)!;
    const payPalAdvancedCards = payPalRestPaymentMethodByTypeId(29)!;

    test.beforeEach(async ({ api, companyGuard }) => {
        if (setupSuite().setupSkipReason) return;
        const { settings } = await getCompany(api.context);
        await companyGuard.update({
            settings: {
                ...settings as Record<string, unknown>,
                enable_portal_key_login: true,
                enable_client_portal_password: false,
            },
        });
    });

    function skipUnlessAdvancedCardsEnabled(): void {
        const { setupSkipReason, availability } = setupSuite();

        if (setupSkipReason) {
            test.skip(true, setupSkipReason);
        }

        const gateway = availability.companyGateway;

        if (
            !gateway ||
            !isGatewayMethodEnabled(gateway, payPalAdvancedCards.gatewayTypeId)
        ) {
            test.skip(
                true,
                'PayPal Advanced Cards (type 29) is not enabled on the REST gateway — PPCP fees_and_limits must include type 29',
            );
        }
    }

    async function preparePayPalRffContext(
        api: import('../../fixtures').ApiFixture,
        page: import('@playwright/test').Page,
    ) {
        const { availability } = setupSuite();

        return {
            context: await prepareIncompleteClientPaymentContext(
                api,
                page,
                availability.companyGateway!,
                { paymentFlow, contact: { email: `portal-rff-${Date.now()}@invoiceninja.com` } },
            ),
        };
    }

    async function navigateToPayPalMethod(
        page: import('@playwright/test').Page,
        context: Awaited<
            ReturnType<typeof prepareIncompleteClientPaymentContext>
        >,
        method: PayPalRestPaymentMethod,
    ): Promise<void> {
        await navigateToPortalGatewayCheckoutWithoutRequiredClientInfo(
            page,
            context.companyGateway,
            method.gatewayTypeId,
            paymentFlow,
            context.invoice,
            method.label,
        );

        if (
            await page
                .getByText(/Unable to gain access token from PayPal/i)
                .isVisible()
                .catch(() => false)
        ) {
            throw new Error(
                'PayPal REST checkout failed to initialize — verify PAYPAL_REST_KEYS and company gateway config on the test app',
            );
        }
    }

    if (paymentFlow === 'default') {
        test('creates the PayPal order before collecting missing contact details', async ({ api, page }) => {
            const { setupSkipReason, availability } = setupSuite();
            if (setupSkipReason) test.skip(true, setupSkipReason);

            const placeholder = `missing-${Date.now()}@example.com`;
            const email = `payer-${Date.now()}@invoiceninja.com`;
            const context = await prepareIncompleteClientPaymentContext(api, page, availability.companyGateway!, {
                contact: { first_name: '', last_name: '', email: placeholder },
                paymentFlow,
            });

            try {
                await openInvoicePaymentPage(page, context.invoice);
                await expect(page.locator('#displayRequiredFieldsModal')).toHaveCount(0);
                await page.locator(
                    `[data-gateway-key="${context.companyGateway.gateway_key}"][data-gateway-type-id="${payPalWallet.gatewayTypeId}"]`,
                ).click();
                await expect(page).toHaveURL(/\/client\/payments\/process/);
                await page.waitForLoadState('domcontentloaded');
                await assertRequiredClientInfoBlocksCheckout(page);

                const order_id = await page.evaluate<string>('orderId');
                expect(order_id).toMatch(/^[A-Z0-9]+$/);
                const form = requiredClientInfoForm(page);
                const first_name = form.getByRole('textbox', { name: 'First Name', exact: true });
                await expect(first_name).toHaveValue('');
                await expect(first_name).toBeFocused();
                await expect(form.locator('[name="contact_last_name"]')).toHaveValue('');
                await expect(form.locator('[name="contact_email"]')).toHaveValue(placeholder);
                await form.getByRole('button', { name: 'Continue' }).click();
                await expect(form.getByRole('alert').filter({ hasText: /first name.*required/i })).toBeVisible();
                await expect(first_name).toHaveAccessibleDescription(/first name.*required/i);
                await expect(first_name).toBeFocused();
                await assertRequiredClientInfoBlocksCheckout(page);
                await expect(page.locator('[data-ref="gateway-container"]')).toHaveAttribute('inert', '');
                await form.locator('[name="contact_email"]').fill(email);
                await completeRequiredClientInfoForm(page);
                await assertPayPalMethodCheckoutReadyWhenUnblocked(page, payPalWallet);
                await expect(page.locator('[data-ref="gateway-container"]')).not.toHaveAttribute('inert', '');
                expect(await page.evaluate<string>('orderId')).toBe(order_id);
                const saved = await getEntity<ClientEntity>(api.context, 'clients', context.client.id);
                expect(saved.contacts?.[0]).toMatchObject({
                    first_name: 'Playwright',
                    last_name: 'Portal',
                    email,
                });
            } finally {
                await context.restoreGatewayRequirements();
            }
        });
    }

    if (paymentFlow === 'default') {
        test('defaults missing PayPal shipping city and postcode without replacing the shipping street', async ({ api, page }) => {
            const { setupSkipReason, availability } = setupSuite();
            if (setupSkipReason) test.skip(true, setupSkipReason);

            const context = await prepareIncompleteClientPaymentContext(api, page, availability.companyGateway!, {
                requirePostalCode: true,
                requireShippingAddress: true,
                paymentFlow,
            });

            try {
                await updateClient(api.context, context.client, {
                    address1: '1 Washington Street', state: 'OR', country_id: '840',
                    shipping_address1: '164 Sunset Dr', shipping_state: 'OR', shipping_country_id: '840',
                });
                await navigateToPayPalMethod(page, context, payPalWallet);
                await waitForAlpine(page);
                const form = requiredClientInfoForm(page);
                await form.locator('[name="client_city"]').fill('Portland');
                await form.locator('[name="client_postal_code"]').fill('97201');
                await expect(form.locator('[name="client_shipping_city"]')).toHaveValue('Portland');
                await expect(form.locator('[name="client_shipping_postal_code"]')).toHaveValue('97201');
                await form.getByRole('button', { name: 'Continue' }).click();
                await assertRequiredClientInfoUnblocksCheckout(page);
                const saved = await getEntity<ClientEntity>(api.context, 'clients', context.client.id);
                expect(saved).toMatchObject({
                    shipping_address1: '164 Sunset Dr', shipping_city: 'Portland', shipping_postal_code: '97201',
                });
            } finally {
                await context.restoreGatewayRequirements();
            }
        });
    }

    test(`copies billing into missing PayPal shipping details (${paymentFlow} flow)`, async ({ api, page }) => {
        const { setupSkipReason, availability } = setupSuite();
        if (setupSkipReason) test.skip(true, setupSkipReason);

        const context = await prepareIncompleteClientPaymentContext(api, page, availability.companyGateway!, {
            contact: { email: `shipping-${Date.now()}@invoiceninja.com` },
            requirePostalCode: true,
            requireShippingAddress: true,
            paymentFlow,
        });

        try {
            await navigateToPayPalMethod(page, context, payPalWallet);
            await waitForAlpine(page);
            if (paymentFlow === 'default') {
                expect(await page.evaluate<string>('orderId')).toMatch(/^[A-Z0-9]+$/);
            }

            const form = requiredClientInfoForm(page);
            await expect(form.locator('[name="client_shipping_city"]')).toHaveValue('');
            const { settings } = await getCompany(api.context);
            const company_country = Number((settings as Record<string, unknown>).country_id) || '';
            await expect(form.locator('[name="client_country_id"]')).toHaveValue(String(company_country));
            await expect(form.locator('[name="client_shipping_country_id"]')).toHaveValue(String(company_country));
            await form.locator('[name="client_shipping_postal_code"]').fill('10001');
            await form.locator('[name="client_postal_code"]').fill('90012');
            await form.locator('[name="client_city"]').fill('Los Angeles');
            await form.locator('[name="client_country_id"]').selectOption('840');
            await form.locator('[name="client_shipping_country_id"]').selectOption('124');
            await expect(form.locator('[name="client_city"]')).toHaveValue('Los Angeles');
            await expect(form.locator('[name="client_shipping_postal_code"]')).toHaveValue('10001');
            await expect(form.locator('[name="client_shipping_country_id"]')).toHaveValue('124');
            await form.locator('#copy-billing-button').click();
            await expect(form.locator('[name="client_shipping_city"]')).toHaveValue('Los Angeles');
            await expect(form.locator('[name="client_shipping_postal_code"]')).toHaveValue('90012');
            await expect(form.locator('[name="client_shipping_country_id"]')).toHaveValue('840');

            await completeRequiredClientInfoAndUnblockCheckout(page);
            await assertPayPalMethodCheckoutReadyWhenUnblocked(page, payPalWallet);
            const saved = await getEntity<ClientEntity>(api.context, 'clients', context.client.id);
            expect(saved.shipping_city).toBe('Los Angeles');
            expect(String(saved.shipping_country_id)).toBe('840');
            expect(saved.shipping_postal_code).toBe('90012');
        } finally {
            await context.restoreGatewayRequirements();
        }
    });

    test(`blocks PayPal wallet checkout until billing address is provided (${paymentFlow} flow)`, async ({
        api,
        page,
    }) => {
        const { setupSkipReason } = setupSuite();

        if (setupSkipReason) {
            test.skip(true, setupSkipReason);
        }

        const { context } = await preparePayPalRffContext(api, page);

        try {
            await page.setViewportSize({ width: 375, height: 667 });
            await navigateToPayPalMethod(page, context, payPalWallet);
            await assertRequiredClientInfoBlocksCheckout(page);
            const form = requiredClientInfoForm(page);
            await expect(form.locator('[name="client_address_line_1"]')).toBeFocused();
            const email = form.locator('[name="contact_email"]');
            await email.fill('broken@');
            await form.getByRole('button', { name: /Continue|Next/ }).click();
            await expect(email).toHaveAttribute('aria-invalid', 'true');
            await expect(email).toHaveAccessibleDescription(/email/i);
            await expect(email).toBeFocused();
            await expect(form.getByRole('alert').filter({ hasText: /email/i })).toBeInViewport();

            if (paymentFlow === 'default') {
                await page
                    .locator('#paypal-button-container')
                    .waitFor({ state: 'attached', timeout: 30_000 });
            }
        } finally {
            await context.restoreGatewayRequirements();
        }
    });

    test(`unblocks PayPal wallet checkout after Continue succeeds (${paymentFlow} flow)`, async ({
        api,
        page,
    }) => {
        const { setupSkipReason } = setupSuite();

        if (setupSkipReason) {
            test.skip(true, setupSkipReason);
        }

        const { context } = await preparePayPalRffContext(api, page);

        try {
            await navigateToPayPalMethod(page, context, payPalWallet);
            await completeRequiredClientInfoAndUnblockCheckout(page);
            await assertPayPalMethodCheckoutReadyWhenUnblocked(
                page,
                payPalWallet,
            );
        } finally {
            await context.restoreGatewayRequirements();
        }
    });

    for (const method of [payPalWallet, payPalAdvancedCards]) {
        test(`corrects rejected shipping and approves a fresh ${method.label} order`, async ({ api, page }) => {
            const { setupSkipReason, availability } = setupSuite();
            if (setupSkipReason) test.skip(true, setupSkipReason);
            const card = method.checkoutKind === 'advanced-cards';
            if (card) skipUnlessAdvancedCardsEnabled();

            const context = await prepareIncompleteClientPaymentContext(api, page, availability.companyGateway!, {
                paymentFlow, requireShippingAddress: true, requirePostalCode: true, alwaysShowRequiredFields: false,
                contact: paymentFlow === 'default' && card ? { first_name: '' } : undefined,
            });
            let saved_card_id: string | undefined;

            try {
                if (paymentFlow === 'default' && card) {
                    const saved_card = await api.createEntity('client_gateway_tokens', {
                        client_id: context.client.id,
                        company_gateway_id: context.companyGateway.id,
                        gateway_type_id: method.gatewayTypeId,
                        token: `test-card-${context.client.id}`,
                        meta: { brand: 'visa', last4: '4444' },
                    }, { cleanup: false });
                    saved_card_id = saved_card.id;
                    expect(saved_card_id).toBeTruthy();
                }
                await updateClient(api.context, context.client, {
                    settings: { enable_client_profile_update: false },
                    address1: '123 Wellington St', city: 'Ottawa', state: 'ON', country_id: '124', postal_code: 'K1A 0A9',
                    shipping_address1: '123 Wellington St', shipping_city: 'Ottawa', shipping_state: 'ON',
                    shipping_country_id: '124', shipping_postal_code: 'K1A 0B1',
                });
                await page.route(/paypal\.com\/sdk\/js/, route => route.fulfill({
                    contentType: 'application/javascript',
                    body: `
                        const field = () => ({
                            render: selector => document.querySelector(selector).append(document.createElement('input'))
                        });
                        const approve = options => options.onApprove({ orderID: options.createOrder() }, {});
                        window.paypal = {
                            Buttons: options => ({
                                render: async selector => {
                                    const button = document.createElement('button');
                                    button.dataset.fundingSource = 'paypal';
                                    button.textContent = 'Approve';
                                    button.onclick = () => approve(options);
                                    document.querySelector(selector).append(button);
                                }
                            }),
                            CardFields: options => ({
                                isEligible: () => true,
                                NumberField: field, ExpiryField: field, CVVField: field,
                                submit: async () => approve(options)
                            })
                        };
                    `,
                }));
                const orders: string[] = [];
                let refresh_attempts = 0;
                await page.route('**/payments/process/response', route => {
                    if (route.request().postData()?.includes('refresh_shipping_order')) {
                        if (card && ++refresh_attempts === 1) {
                            return route.fulfill({ status: 503, json: { message: 'Try again' } });
                        }
                        return route.fulfill({ json: { orderID: 'REPLACEMENT' } });
                    }

                    const approval = JSON.parse(route.request().postDataJSON().gateway_response);
                    orders.push(approval.orderID);
                    return route.fulfill({
                        status: 400,
                        json: orders.length === 1
                            ? { message: 'Invalid address', edit_shipping: true }
                            : { message: 'Payment declined' },
                    });
                });
                await navigateToPayPalMethod(page, context, method);
                const form = requiredClientInfoForm(page);
                const submit = form.getByRole('button', { name: /Continue|Next/ });
                if (saved_card_id) {
                    const gateway = page.locator('[data-ref="gateway-container"]');
                    await expect(page.locator('.toggle-payment-with-token')).toBeChecked();
                    await submit.focus();
                    await page.keyboard.press('Tab');
                    await expect(gateway.locator(':focus')).toHaveCount(0);
                    await expect(gateway).toHaveAttribute('inert', '');
                    await form.locator('[name="contact_first_name"]').fill('Playwright');
                    await submit.click();
                    await expect(gateway).not.toHaveAttribute('inert', '');
                    expect(refresh_attempts).toBe(0);
                    await page.locator('#toggle-payment-with-credit-card').check();
                }
                const pay = page.locator(card ? '#pay-now' : '[data-funding-source="paypal"]');
                await expect(page.locator('#edit-shipping')).toBeHidden();
                await pay.click();
                await expect(page.locator('#errors')).toContainText('Invalid address');
                if (card) {
                    await expect(pay).toBeEnabled();
                    await expect(pay.locator('svg')).toBeHidden();
                    await expect(pay.locator('span')).toBeVisible();
                }
                await page.getByRole('button', { name: 'Update Address' }).click();
                const postcode = form.locator('[name="client_shipping_postal_code"]');
                await expect(postcode).toHaveValue('K1A 0B1');
                await postcode.fill('');
                await submit.click();
                await expect(postcode).toHaveAttribute('aria-invalid', 'true');
                await expect(postcode).toBeFocused();
                await postcode.fill('K1A 0A9');
                await submit.click();
                if (paymentFlow === 'default' && card) {
                    const retry_error = page.getByRole('alert').filter({ hasText: 'Try again' });
                    await expect(retry_error).toBeFocused();
                    await expect(retry_error).toBeInViewport();
                    await expect(postcode).toHaveValue('K1A 0A9');
                    await expect(page.locator('[data-ref="gateway-container"]')).toHaveAttribute('inert', '');
                    await submit.click();
                }
                await expect(form).toBeHidden();
                await expect(page.locator('#errors')).toBeHidden();
                const saved = await getEntity<ClientEntity>(api.context, 'clients', context.client.id);
                expect(saved.shipping_postal_code).toBe('K1A 0A9');
                await pay.click();
                await expect(page.getByRole('alert').filter({ hasText: 'Payment declined' })).toBeVisible();
                await expect(page.locator('#edit-shipping')).toBeHidden();
                expect(orders).toHaveLength(2);
                expect(orders[1]).toBeTruthy();
                expect(orders[1]).not.toBe(orders[0]);
                if (saved_card_id) {
                    await page.locator('.toggle-payment-with-token').check();
                    await page.locator('#pay-now-token').click();
                    await expect.poll(() => orders[2]).toBe('REPLACEMENT');
                }
            } finally {
                await context.restoreGatewayRequirements();
                if (saved_card_id) await api.context.request.delete(`/api/v1/client_gateway_tokens/${saved_card_id}`);
            }
        });
    }

    test(`blocks PayPal Advanced Cards checkout until billing address is provided (${paymentFlow} flow)`, async ({
        api,
        page,
    }) => {
        skipUnlessAdvancedCardsEnabled();

        const { context } = await preparePayPalRffContext(api, page);

        try {
            await navigateToPayPalMethod(page, context, payPalAdvancedCards);
            await assertRequiredClientInfoBlocksCheckout(page);

            if (paymentFlow === 'default') {
                await page.locator('#checkout-form').waitFor({
                    state: 'attached',
                    timeout: 30_000,
                });
                await page
                    .locator('#card-number-field-container')
                    .waitFor({ state: 'attached', timeout: 30_000 });
            }
        } finally {
            await context.restoreGatewayRequirements();
        }
    });

    test(`unblocks PayPal Advanced Cards checkout after Continue succeeds (${paymentFlow} flow)`, async ({
        api,
        page,
    }) => {
        skipUnlessAdvancedCardsEnabled();

        const { context } = await preparePayPalRffContext(api, page);

        try {
            await navigateToPayPalMethod(page, context, payPalAdvancedCards);
            await completeRequiredClientInfoAndUnblockCheckout(page);
            await assertPayPalAdvancedCardCheckoutReadyWhenUnblocked(page);
        } finally {
            await context.restoreGatewayRequirements();
        }
    });
}
