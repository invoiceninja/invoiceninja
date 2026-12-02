import { createPortalClient, portalContact } from './client-portal-helpers';
import { createSentInvoice, invitationKey } from './portal-entity-helpers';
import { test, expect } from './portal-security-fixtures';

for (const viewport of [
    { name: 'desktop', width: 1440, height: 1000 },
    { name: 'mobile', width: 390, height: 844 },
    { name: 'small-mobile', width: 320, height: 740 },
]) {
    test(`OTP presentation and recovery at ${viewport.name} size`, async ({ api, page, security }, test_info) => {
        await page.setViewportSize({ width: viewport.width, height: viewport.height });
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.clock.install();
        await security.settings({ portal_link_otp_after_days: 1 });
        const client = await createPortalClient(api, { settings: { company_gateway_ids: '0' } });
        const invoice = await createSentInvoice(api, client);
        const key = invitationKey(invoice);
        security.control('invitation_date', { key, age_seconds: 172800 });
        await page.goto(`/client/pay/${key}`);

        const card = page.locator('[data-otp-card]');
        await expect(page.getByRole('heading', { name: 'Verify your access' })).toBeVisible();
        await expect(card).toHaveCSS('border-radius', '28px');
        await expect(page.locator('#resend-code')).toHaveCSS('background-color', 'rgb(37, 99, 235)');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        expect(security.outbox()).toHaveLength(0);
        if (viewport.name === 'desktop') {
            await page.setViewportSize({ width: viewport.width, height: 1600 });
            const brand = await page.locator('main > div').first().boundingBox();
            const backdrop = await page.locator('body > div[aria-hidden]').boundingBox();
            expect(brand!.y + brand!.height).toBeLessThanOrEqual(backdrop!.y + backdrop!.height);
            await page.setViewportSize({ width: viewport.width, height: viewport.height });
        }
        await page.screenshot({ path: test_info.outputPath('otp-request-code.png'), fullPage: true });

        await page.locator('#resend-code').click();
        await page.waitForLoadState('load');
        await expect(page.getByRole('heading', { name: 'Check your inbox' })).toBeVisible();
        await expect(page.locator('#resend-code')).toBeDisabled();
        await expect(page.locator('#code')).toBeFocused();
        await expect(page.locator('#code')).toHaveAttribute('autocomplete', 'one-time-code');
        const code = security.latestCode(portalContact(client).email);
        await page.locator('#code').evaluate((input, value) => {
            const clipboard = new DataTransfer();
            clipboard.setData('text', `${value.slice(0, 3)} ${value.slice(3)}`);
            input.dispatchEvent(new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true }));
        }, code);
        await expect(page.locator('#code')).toHaveValue(code);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await page.screenshot({ path: test_info.outputPath('otp-enter-code.png'), fullPage: true });

        await page.locator('#code').fill('000000');
        await page.locator('#verify-code').click();
        await page.waitForLoadState('load');
        await expect(page.locator('#otp-error')).toBeVisible();
        await expect(page.locator('#code')).toHaveAttribute('aria-invalid', 'true');
        const main_height = await page.locator('main').evaluate((main) => main.scrollHeight);
        expect(await page.locator('body').evaluate((body) => body.scrollHeight)).toBeLessThanOrEqual(Math.max(viewport.height, main_height) + 1);
        await page.screenshot({ path: test_info.outputPath('otp-invalid-code.png'), fullPage: true });

        await page.clock.fastForward(1_800_000);
        await expect(page.getByRole('link', { name: 'Start again' })).toBeVisible();
        await expect(page.locator('#verify-form')).toBeHidden();
        await expect(page.getByRole('heading', { name: 'Verification expired' })).toBeVisible();
        await expect(page.locator('#otp-error')).toBeHidden();
        await page.screenshot({ path: test_info.outputPath('otp-expired.png'), fullPage: true });
        security.advance(1800);
        await page.getByRole('link', { name: 'Start again' }).click();
        await page.waitForLoadState('load');
        await expect(page.getByRole('heading', { name: 'Verify your access' })).toBeVisible();
        expect(security.outbox()).toHaveLength(1);
    });
}
