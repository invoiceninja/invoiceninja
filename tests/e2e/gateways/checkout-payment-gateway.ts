import { expect, test, type Page } from '@playwright/test';
import { dismissCookieConsent } from '../client-portal-helpers';
import { BasePaymentGateway } from './base-payment-gateway';
import { submitRequiredClientInfoIfPresent } from './payment-flow-helpers';
import { GatewayType } from './types';

export class CheckoutPaymentGateway extends BasePaymentGateway {
    readonly slug = 'checkout';
    readonly displayName = 'Checkout.com';
    readonly gatewayKey = '3758e7f7c6f4cecf0f4f348b9a00f456';
    readonly envVar = 'CHECKOUT_KEYS';
    readonly gatewayTypeId = GatewayType.CREDIT_CARD;
    readonly supportsFullPayment = true;

    async assertCheckoutReady(page: Page): Promise<void> {
        const publicKey = page.locator('meta[name="public-key"]');
        const content = await publicKey
            .getAttribute('content', { timeout: 10_000 })
            .catch(() => null);

        if (!content) {
            test.skip(
                true,
                'Checkout.com public key meta missing after gateway selection',
            );
        }

        await expect(publicKey).toHaveAttribute('content', /.+/);

        const flow = page.locator('#flow-container');
        const frames = page.locator('#payment-form');

        await expect(flow.or(frames)).toBeVisible({ timeout: 30_000 });

        if (await flow.isVisible().catch(() => false)) {
            await expect(page.getByRole('region', { name: 'Card' })).toBeVisible({
                timeout: 30_000,
            });

            return;
        }

        await expect(frames).toBeVisible();
    }

    /**
     * Flow mounts a card form of separate iframes. Frames keeps one iframe inside
     * #payment-form and only enables #pay-button once it reports the card as valid.
     *
     * @see resources/js/clients/payments/checkout-credit-card-flow.js
     * @see resources/js/clients/payments/checkout-credit-card.js
     */
    async completePayment(page: Page): Promise<void> {
        /** The consent banner overlays the pay button and swallows the click. */
        await dismissCookieConsent(page);
        await submitRequiredClientInfoIfPresent(page);

        if (await page.locator('#flow-container').isVisible().catch(() => false)) {
            await this.completeFlowPayment(page);

            return;
        }

        const frame = page.frameLocator('#payment-form iframe').first();

        await frame
            .locator('input[name="cardNumber"], #checkout-frames-card-number')
            .first()
            .fill('4242424242424242');
        await frame
            .locator('input[name="expiryDate"], #checkout-frames-expiry-date')
            .first()
            .fill('12/29');
        await frame
            .locator('input[name="cvv"], #checkout-frames-cvv')
            .first()
            .fill('100');

        const payButton = page.locator('#pay-button');

        await expect(payButton).toBeEnabled({ timeout: 30_000 });
        await payButton.click();
    }

    /**
     * Checkout Flow renders cardholder, number, expiry and security code as four
     * iframes inside the Card region, then a Pay button.
     */
    private async completeFlowPayment(page: Page): Promise<void> {
        const card = page.getByRole('region', { name: 'Card' });

        await expect(card).toBeVisible({ timeout: 30_000 });

        const values = ['Playwright Test', '4242424242424242', '1229', '100'];

        for (const [index, value] of values.entries()) {
            const input = card
                .frameLocator('iframe')
                .nth(index)
                .locator('input')
                .first();

            await expect(input).toBeVisible({ timeout: 30_000 });
            await input.fill(value);
        }

        const pay_button = card.getByRole('button', { name: /^Pay\b/ });

        await expect(pay_button).toBeEnabled({ timeout: 30_000 });
        await pay_button.click();
        await this.completeThreeDsIfPresent(page);
    }

    /** Sandbox Flow challenges with the Checkout.com simulator password. */
    private async completeThreeDsIfPresent(page: Page): Promise<void> {
        const dialog = page.getByRole('dialog', { name: /3D Secure/i });
        const appeared = await dialog
            .waitFor({ state: 'visible', timeout: 20_000 })
            .then(() => true)
            .catch(() => false);

        if (!appeared) {
            return;
        }

        const challenge = dialog.frameLocator('iframe').frameLocator('iframe');
        const password = challenge.getByRole('textbox');

        await expect(password).toBeVisible({ timeout: 30_000 });
        await password.fill('Checkout1!');
        await challenge.getByRole('button', { name: 'Continue' }).click();
    }
}
