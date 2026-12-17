import { expect } from '@playwright/test';
import { test } from '../../fixtures';
import { waitForAlpine } from '../../client-portal-helpers';
import {
    getCompany,
    getCompanyGateway,
    getEntity,
    isGatewayMethodEnabled,
    type ClientEntity,
} from '../../api-helpers';
import {
    completeRequiredClientInfoAndUnblockCheckout,
} from '../../gateways/rff-payment-flow-helpers';
import {
    assertRequiredClientInfoBlocksCheckout,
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
                await expect(form.locator('[name="contact_first_name"]')).toHaveValue('');
                await expect(form.locator('[name="contact_last_name"]')).toHaveValue('');
                await expect(form.locator('[name="contact_email"]')).toHaveValue(placeholder);
                await form.getByRole('button', { name: 'Continue' }).click();
                await expect(form.getByText(/first name.*required/i)).toBeVisible();
                await assertRequiredClientInfoBlocksCheckout(page);
                await form.locator('[name="contact_email"]').fill(email);
                await completeRequiredClientInfoForm(page);
                await assertPayPalMethodCheckoutReadyWhenUnblocked(page, payPalWallet);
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

    test(`copies billing into missing PayPal shipping details (${paymentFlow} flow)`, async ({ api, page }) => {
        const { setupSkipReason, availability } = setupSuite();
        if (setupSkipReason) test.skip(true, setupSkipReason);

        const context = await prepareIncompleteClientPaymentContext(api, page, availability.companyGateway!, {
            contact: { email: `shipping-${Date.now()}@invoiceninja.com` },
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
            await form.locator('[name="client_city"]').fill('Los Angeles');
            await form.locator('[name="client_country_id"]').selectOption('840');
            await form.locator('[name="client_shipping_country_id"]').selectOption('124');
            await expect(form.locator('[name="client_city"]')).toHaveValue('Los Angeles');
            await expect(form.locator('[name="client_shipping_country_id"]')).toHaveValue('124');
            await form.locator('#copy-billing-button').click();
            await expect(form.locator('[name="client_shipping_city"]')).toHaveValue('Los Angeles');
            await expect(form.locator('[name="client_shipping_country_id"]')).toHaveValue('840');

            await completeRequiredClientInfoAndUnblockCheckout(page);
            await assertPayPalMethodCheckoutReadyWhenUnblocked(page, payPalWallet);
            const saved = await getEntity<ClientEntity>(api.context, 'clients', context.client.id);
            expect(saved.shipping_city).toBe('Los Angeles');
            expect(String(saved.shipping_country_id)).toBe('840');
            expect(saved.shipping_postal_code).toBe('90210');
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
            await navigateToPayPalMethod(page, context, payPalWallet);
            await assertRequiredClientInfoBlocksCheckout(page);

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
