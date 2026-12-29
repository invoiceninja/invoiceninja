import {
    createAndLogInClient,
    dismissCookieConsent,
    drawSignature,
    expectPortalPage,
    selectEntityTableRow,
    waitForLivewire,
} from './client-portal-helpers';
import { docuNinjaActive, seedQuoteSigningDocument } from './artisan-helpers';
import { getCompany, getEntity } from './api-helpers';
import { uniqueName } from './fixtures';
import { expect, test } from './portal-security-fixtures';
import {
    createSentQuote,
    expectInvitationUrl,
    invitationKey,
    type PortalEntity,
} from './portal-entity-helpers';

const QUOTE_STATUS = {
    SENT: 2,
    APPROVED: 3,
    REJECTED: 5,
} as const;

test.describe('Client portal quotes', () => {
    test.beforeEach(async ({ security }) => {
        await security.settings({ enable_portal_key_login: true, portal_link_otp_after_days: 0,
            enable_client_portal_password: false });
    });

    test('lists a sent quote and opens it from the table', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-list'),
            cost: 55,
        });

        await expectPortalPage(page, '/client/quotes', 'Quotes');
        await expect(
            page.locator('.quotes-table').getByText(quote.number ?? ''),
        ).toBeVisible();
        await expect(page.locator('.quotes-table').getByText('Pending')).toBeVisible();

        await page
            .locator('.quotes-table tbody tr')
            .filter({ hasText: quote.number ?? '' })
            .getByRole('link', { name: 'View' })
            .click();

        await expect(page).toHaveURL(
            new RegExp(`/client/quotes/${quote.id}(?:\\?.*)?$`),
        );
        await expect(page.locator('[data-ref="meta-title"]')).toHaveText(/Quote/);
        await expect(page.getByRole('heading', { name: /Approve \/ Reject/i })).toBeVisible();
        await expect(page.locator('#approve-button')).toBeVisible();
        await expect(page.locator('#reject-button')).toBeVisible();
    });

    test('approves a quote from the detail page', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-approve'),
            cost: 88,
        });

        await page.goto(`/client/quotes/${quote.id}`);
        await page.locator('#approve-button').click();

        await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible();
        await expect(page.locator('#approve-button')).toHaveCount(0);
        await expect(page.locator('#reject-button')).toHaveCount(0);

        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(Number(updated.status_id)).toBe(QUOTE_STATUS.APPROVED);
    });

    test.describe('canvas quote signatures', () => {
        let original_modules: boolean | null = null;

        test.beforeEach(({ security }) => {
            original_modules = security.control<boolean>('quote_docuninja_modules', { enabled: false });
        });

        test.afterEach(({ security }) => {
            if (original_modules !== null) {
                security.control('quote_docuninja_modules', { enabled: original_modules });
                original_modules = null;
            }
        });

        test('approves a quote with a required canvas signature', async ({
            api,
            page,
        }) => {
            const client = await createAndLogInClient(api, page, {
                settings: { require_quote_signature: true },
            });
            const quote = await createSentQuote(api, client, {
                label: uniqueName('quote-signature'),
                cost: 64,
            });

            await page.goto(`/client/quotes/${quote.id}`);
            await dismissCookieConsent(page);
            await page.locator('#approve-button').click();

            const signatureModal = page.locator('#displaySignatureModal');
            await expect(signatureModal).toBeVisible();
            await drawSignature(page);
            await page.locator('#signature-next-step').click();

            await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible({
                timeout: 30_000,
            });

            const updated = await getEntity<PortalEntity>(
                api.context,
                'quotes',
                quote.id,
            );
            expect(Number(updated.status_id)).toBe(QUOTE_STATUS.APPROVED);
        });
    });

    test.describe('DocuNinja quote signatures', () => {
        let original_modules: boolean | null = null;

        test.beforeEach(async ({ api, security }) => {
            original_modules = security.control<boolean>('quote_docuninja_modules', { enabled: true });
            const company = await getCompany(api.context);
            test.skip(
                !docuNinjaActive(company.id),
                'DocuNinja is not active (needs APP_ENV=local or hosted, and an account with invoice settings)',
            );
        });

        test.afterEach(({ security }) => {
            if (original_modules !== null) {
                security.control('quote_docuninja_modules', { enabled: original_modules });
                original_modules = null;
            }
        });

        test('completes quote approval after a DocuNinja signature event when available', async ({
            api,
            page,
        }) => {
            const client = await createAndLogInClient(api, page, {
                settings: { require_quote_signature: true },
            });
            const quote = await createSentQuote(api, client, {
                label: uniqueName('quote-docuninja-signature'),
                cost: 71,
            });

            await page.goto(`/client/quotes/${quote.id}`);
            await dismissCookieConsent(page);
            await page.locator('#approve-button').click();

            // The loader renders #sign only after the remote signer connects.
            // An error alert is the same DocuNinja step when that service is down.
            await expect(page.locator('#sign, .alert-error').first()).toBeVisible({
                timeout: 20_000,
            });
            seedQuoteSigningDocument(quote.id);

            const approvalRequests: string[] = [];
            page.on('request', (request) => {
                if (new URL(request.url()).pathname === '/client/quotes/approve') {
                    approvalRequests.push(request.method());
                }
            });

            await waitForLivewire(page, async () => {
                await page.evaluate(() => {
                    const livewire = (
                        window as typeof window & {
                            Livewire?: { dispatch: (event: string) => void };
                        }
                    ).Livewire;

                    if (!livewire) {
                        throw new Error('Livewire is unavailable');
                    }

                    livewire.dispatch('docuninja-signature-captured');
                });
            });

            await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible({
                timeout: 30_000,
            });

            expect(approvalRequests).toContain('POST');
            expect(approvalRequests).not.toContain('GET');

            const updated = await getEntity<PortalEntity>(
                api.context,
                'quotes',
                quote.id,
            );
            expect(Number(updated.status_id)).toBe(QUOTE_STATUS.APPROVED);
        });
    });

    test('rejects a quote from the detail page', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-reject'),
            cost: 66,
        });
        const reason = 'Budget not approved for this quarter';

        await page.goto(`/client/quotes/${quote.id}`);
        await page.locator('#reject-button').click();
        await expect(page.locator('#displayRejectModal')).toBeVisible();
        await page.locator('#reject_reason').fill(reason);
        await page.locator('#reject-confirm-button').click();

        await expect(page).toHaveURL(/\/client\/quotes(?:\/|$)/);
        await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Quotes');

        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(Number(updated.status_id)).toBe(QUOTE_STATUS.REJECTED);

        await page.goto(`/client/quotes/${quote.id}`);
        await expect(page.getByRole('heading', { name: 'Rejected' })).toBeVisible();
        await expect(page.locator('#approve-button')).toHaveCount(0);
    });

    test('approves a quote from the list bulk action', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-bulk-approve'),
            cost: 99,
        });

        await page.goto('/client/quotes');
        await dismissCookieConsent(page);
        await selectEntityTableRow(page, '.quotes-table', quote.number ?? '');
        await page
            .locator('form[action*="quotes"]')
            .getByRole('button', { name: 'Approve', exact: true })
            .click();

        await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Approve');
        await dismissCookieConsent(page);
        await page.waitForLoadState('networkidle');
        await page.locator('#approve-form').evaluate((form: HTMLFormElement) => {
            form.submit();
        });

        await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible({
            timeout: 30_000,
        });

        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(Number(updated.status_id)).toBe(QUOTE_STATUS.APPROVED);
    });

    test('rejects a quote from the list bulk action', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-bulk-reject'),
            cost: 77,
        });

        await page.goto('/client/quotes');
        await dismissCookieConsent(page);
        await selectEntityTableRow(page, '.quotes-table', quote.number ?? '');
        await page
            .locator('form[action*="quotes"]')
            .getByRole('button', { name: 'Reject', exact: true })
            .click();

        await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Reject');
        await dismissCookieConsent(page);
        await page.waitForLoadState('networkidle');
        await page.locator('#reject-button').click();
        await expect(page.locator('#displayRejectModal')).toBeVisible();
        await page.locator('#reject_reason').fill('Declined via bulk action');
        await page.locator('#reject-confirm-button').click();

        await expect(page).toHaveURL(/\/client\/quotes(?:\/|$)/);

        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(Number(updated.status_id)).toBe(QUOTE_STATUS.REJECTED);
    });

    test('rejects a quote from bulk action without a reason', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-bulk-reject-empty'),
        });

        await page.goto('/client/quotes');
        await dismissCookieConsent(page);
        await selectEntityTableRow(page, '.quotes-table', quote.number ?? '');
        await page
            .locator('form[action*="quotes"]')
            .getByRole('button', { name: 'Reject', exact: true })
            .click();
        await dismissCookieConsent(page);
        await page.waitForLoadState('networkidle');
        await page.locator('#reject-button').click();
        await expect(page.locator('#displayRejectModal')).toBeVisible();
        await page.locator('#reject-confirm-button').click();

        await expect(page).toHaveURL(/\/client\/quotes(?:\/|$)/);
        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(Number(updated.status_id)).toBe(QUOTE_STATUS.REJECTED);
    });

    test('filters the quote list by rejected status', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const pending = await createSentQuote(api, client, {
            label: uniqueName('quote-filter-pending'),
        });
        const rejected = await createSentQuote(api, client, {
            label: uniqueName('quote-filter-rejected'),
        });

        await page.goto(`/client/quotes/${rejected.id}`);
        await dismissCookieConsent(page);
        await page.locator('#reject-button').click();
        await page.locator('#reject_reason').fill('Filtered out');
        await page.locator('#reject-confirm-button').click();
        await expect(page).toHaveURL(/\/client\/quotes(?:\/|$)/);

        await page.goto('/client/quotes');
        await dismissCookieConsent(page);
        await page.locator('#sent-checkbox').uncheck();
        await page.locator('#approved-checkbox').uncheck();
        await page.locator('#expired-checkbox').uncheck();
        await waitForLivewire(page, async () => {
            await page.locator('#rejected-checkbox').check();
        });

        await expect(
            page.locator('.quotes-table').getByText(rejected.number ?? '', {
                exact: true,
            }),
        ).toBeVisible({ timeout: 15_000 });
        await expect(
            page.locator('.quotes-table tbody tr').filter({
                hasText: pending.number ?? '',
            }),
        ).toHaveCount(0);
    });

    test('approves a quote with terms acceptance enabled', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page, {
            settings: { show_accept_quote_terms: true },
        });
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-terms'),
            terms: 'These are the Playwright quote terms.',
        });

        await page.goto(`/client/quotes/${quote.id}`);
        await page.locator('#approve-button').click();
        await expect(page.locator('#displayTermsModal')).toBeVisible();
        await expect(page.locator('[data-ref="entity-terms"]')).toContainText(
            'Playwright quote terms',
        );
        await page.locator('#accept-terms-button').click();

        await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible();
    });

    test('approves a quote after entering a purchase order number', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page, {
            settings: { accept_client_input_quote_approval: true },
        });
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-po'),
        });
        const poNumber = 'PO-PLAYWRIGHT-123';

        await page.goto(`/client/quotes/${quote.id}`);
        await page.locator('#approve-button').click();
        await expect(page.locator('#displayInputModal')).toBeVisible();
        await page.locator('#user_input').fill(poNumber);
        await page.locator('#input-next-step').click();

        await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible();

        const updated = await getEntity<PortalEntity>(
            api.context,
            'quotes',
            quote.id,
        );
        expect(updated.po_number).toBe(poNumber);
    });

    test('converts an approved quote into an invoice when auto-convert is enabled', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page, {
            settings: { auto_convert_quote: true },
        });
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-convert'),
            cost: 120,
        });

        await page.goto(`/client/quotes/${quote.id}`);
        await page.locator('#approve-button').click();

        await expect(page.locator('[data-ref="meta-title"]')).toHaveText(
            'View Invoice',
        );
        await expect(page.getByText('Amount due').locator('..')).toContainText(
            '$120.00',
        );
    });

    test('keeps a quote with a future valid-until date approvable', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-valid-until'),
            dueInDays: 30,
        });

        await page.goto(`/client/quotes/${quote.id}`);
        await expect(page.getByRole('heading', { name: /Approve \/ Reject/i })).toBeVisible();
        await expect(page.locator('#approve-button')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Expired' })).toHaveCount(0);
    });

    test('shows a custom message on pending quotes', async ({ api, page }) => {
        const message = 'Please review this quote carefully.';
        const client = await createAndLogInClient(api, page, {
            settings: { custom_message_unapproved_quote: message },
        });
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-custom-message'),
        });

        await page.goto(`/client/quotes/${quote.id}`);
        await expect(page.getByText(message)).toBeVisible();
    });

    test('filters the quote list to approved quotes', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const pending = await createSentQuote(api, client, {
            label: uniqueName('quote-approved-filter-pending'),
        });
        const approved = await createSentQuote(api, client, {
            label: uniqueName('quote-approved-filter-target'),
        });

        await page.goto(`/client/quotes/${approved.id}`);
        await page.locator('#approve-button').click();
        await expect(page.getByRole('heading', { name: 'Approved' })).toBeVisible();

        await page.goto('/client/quotes');
        await page.locator('#sent-checkbox').uncheck();
        await page.locator('#approved-checkbox').check();

        await expect(
            page.locator('.quotes-table').getByText(approved.number ?? ''),
        ).toBeVisible();
        await expect(
            page.locator('.quotes-table').getByText(pending.number ?? ''),
        ).toHaveCount(0);
    });

    test('opens a quote from its invitation link', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-invitation'),
        });

        await page.goto(`/client/quote/${invitationKey(quote)}`);
        await expect(page).toHaveURL(
            expectInvitationUrl(
                `/client/quotes/${quote.id}`,
                `/client/quote/${invitationKey(quote)}`,
            ),
        );
        await expect(page.getByRole('heading', { name: /Approve \/ Reject/i })).toBeVisible();
    });

    test('leaves future-dated quotes out of the expired filter', async ({ api, page }) => {
        const client = await createAndLogInClient(api, page);
        const sooner = await createSentQuote(api, client, {
            label: uniqueName('quote-filter-sooner'),
            dueInDays: 14,
        });
        const later = await createSentQuote(api, client, {
            label: uniqueName('quote-filter-later'),
            dueInDays: 30,
        });

        await page.goto('/client/quotes');
        await expect(
            page.locator('.quotes-table').getByText(sooner.number ?? ''),
        ).toBeVisible();
        await expect(
            page.locator('.quotes-table').getByText(later.number ?? ''),
        ).toBeVisible();

        await page.locator('#sent-checkbox').uncheck();
        await page.locator('#approved-checkbox').uncheck();
        await page.locator('#rejected-checkbox').uncheck();
        await page.locator('#expired-checkbox').check();

        await expect(
            page.locator('.quotes-table').getByText(sooner.number ?? ''),
        ).toHaveCount(0);
        await expect(
            page.locator('.quotes-table').getByText(later.number ?? ''),
        ).toHaveCount(0);
    });

    test('downloads selected quotes from the list bulk action', async ({
        api,
        page,
    }) => {
        const client = await createAndLogInClient(api, page);
        const quote = await createSentQuote(api, client, {
            label: uniqueName('quote-bulk-download'),
            cost: 61,
        });

        await page.goto('/client/quotes');
        await selectEntityTableRow(page, '.quotes-table', quote.number ?? '');
        await page
            .locator('form[action*="quotes"]')
            .getByRole('button', { name: 'Download', exact: true })
            .click();

        await expect(page.locator('[data-ref="meta-title"]')).toHaveText(/Quote/);
        await expect(page.getByText(quote.number ?? '')).toBeVisible();

        const downloadPromise = page.waitForEvent('download');
        await page
            .locator('#bulkActions')
            .getByRole('button', { name: 'Download', exact: true })
            .click();
        const download = await downloadPromise;
        expect(download.suggestedFilename()).toMatch(/\.pdf$/i);
    });
});
