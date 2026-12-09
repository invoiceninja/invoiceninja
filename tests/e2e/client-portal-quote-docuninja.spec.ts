import { bulkAction, getCompany, getEntity, updateCompany } from './api-helpers';
import { createAndLogInClient } from './client-portal-helpers';
import { uniqueName } from './fixtures';
import type { ApiFixture } from './fixtures';
import type { Page } from '@playwright/test';
import { documentDefaults, isoDate, type PortalEntity } from './portal-entity-helpers';
import { expect, test } from './portal-security-fixtures';
import { execFileSync } from 'node:child_process';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const docuninja_root = resolve(dirname(fileURLToPath(import.meta.url)), '../../../docuninja');
// Let the sibling application load its own database, storage and Redis settings.
const docuninja_env = { PATH: process.env.PATH, HOME: process.env.HOME, USER: process.env.USER,
    NO_COLOR: '1', MAGICK_THREAD_LIMIT: '1' };
const provider_documents = new Set<string>();
let original_modules: boolean | null = null;

test.skip(process.env.PLAYWRIGHT_LIVE_DOCUNINJA !== '1', 'Enable the connected DocuNinja integration explicitly.');

test.afterEach(({ security }) => {
    if (original_modules !== null) {
        security.control('quote_docuninja_modules', { enabled: original_modules });
        original_modules = null;
    }
    for (const document_id of provider_documents) {
        execFileSync('php', ['artisan', 'tinker', '--execute',
            `$document = \\App\\Models\\Document::where("uuid", ${JSON.stringify(document_id)})->first();`
            + 'if ($document && str_contains($document->description, "E2E-REV-")) $document->delete();'],
            { cwd: docuninja_root, timeout: 20_000, stdio: 'pipe', env: docuninja_env });
    }
    provider_documents.clear();
});

function prepareRealPreviews(document_id: string) {
    expect(document_id).toMatch(/^[A-Z0-9]{26}$/);
    execFileSync('php', ['artisan', 'tinker', '--execute',
        `$document = \\App\\Models\\Document::where("uuid", ${JSON.stringify(document_id)})->firstOrFail();`
        + 'if (!str_contains($document->description, "E2E-REV-")) throw new \\RuntimeException("Not an E2E document");'
        + 'foreach($document->files as $file) { if($file->page_count === 0) '
        + '\\App\\Services\\Document\\UploadDocumentFile::dispatch($file->id, null)->onQueue("quote-signing-e2e"); }'],
    { cwd: docuninja_root, timeout: 20_000, stdio: 'pipe', env: docuninja_env });
    execFileSync('php', ['artisan', 'queue:work', 'redis', '--queue=quote-signing-e2e', '--stop-when-empty', '--timeout=120', '--tries=1'],
        { cwd: docuninja_root, timeout: 150_000, stdio: 'pipe', env: docuninja_env });
    const pages = execFileSync('php', ['artisan', 'tinker', '--execute',
        `echo \\App\\Models\\Document::where("uuid", ${JSON.stringify(document_id)})->firstOrFail()->files()->sum("page_count");`],
        { cwd: docuninja_root, timeout: 20_000, encoding: 'utf8', env: docuninja_env });
    expect(Number(pages.trim()), 'The real Redis preview job must finish before signing').toBeGreaterThan(0);
}

interface SigningQuote extends PortalEntity {
    sync: { invitations?: Array<{ dn_id: string; dn_invitation_id: string }>; dn_completed?: boolean; dn_document_hashed_id?: string } | null;
}

test.beforeEach(async ({ api, security }) => {
    await security.settings({ enable_portal_key_login: true, portal_link_otp_after_days: 0,
        enable_client_portal_password: false });
    original_modules = security.control<boolean>('quote_docuninja_modules', { enabled: true });
    const company = await getCompany(api.context);
    await updateCompany(api.context, { ...company, update_products: false, calculate_taxes: false });
});

async function createSigningQuote(api: ApiFixture, page: Page, settings: Record<string, unknown> = {}, with_options = true): Promise<SigningQuote> {
    const client = await createAndLogInClient(api, page, { settings: { require_quote_signature: true, ...settings } });
    const quote = await api.createEntityFromBlank<SigningQuote>('quotes', {
        ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
        discount: 0, tax_rate1: 0, tax_rate2: 0, tax_rate3: 0, terms: 'E2E agreed terms',
        line_items: [
            { product_key: 'Required work', quantity: 1, cost: 100 },
            ...(with_options ? [{ product_key: 'Optional work', quantity: 1, cost: 40, is_optional: true }] : []),
        ],
    });
    await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
    await page.goto(`/client/quotes/${quote.id}`);
    if (with_options) {
        await page.getByRole('checkbox', { name: 'Optional work', exact: true }).check();
        await page.getByRole('button', { name: 'Review quote' }).click();
        await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
    } else await expect(page.locator('#approve-button')).toBeVisible();

    return quote;
}

async function openSigner(api: ApiFixture, page: Page, quote: SigningQuote, po_number = '', accept_terms = false) {
    await page.locator('#approve-button').click();
    if (po_number) {
        await expect(page.locator('#displayInputModal')).toBeVisible();
        await page.locator('#user_input').fill(po_number);
        await page.locator('#input-next-step').click();
    }
    if (accept_terms) {
        await expect(page.locator('#displayTermsModal')).toBeVisible();
        await page.locator('#accept-terms-button').click();
    }
    await expect(page.locator('#sign')).toBeVisible({ timeout: 90_000 });
    await expect.poll(async () => (await getEntity<SigningQuote>(api.context, 'quotes', quote.id))
        .sync?.invitations?.[0]?.dn_id, { timeout: 30_000 }).toBeTruthy();
    const pending = await getEntity<SigningQuote>(api.context, 'quotes', quote.id);
    provider_documents.add(pending.sync!.invitations![0].dn_id);
    prepareRealPreviews(pending.sync!.invitations![0].dn_id);
    await expect(page.getByRole('button', { name: 'Start signing', exact: true })).toBeVisible({ timeout: 60_000 });
    return page.locator('[wire\\:snapshot]').evaluateAll(elements => elements
        .map(element => element.getAttribute('wire:snapshot')!)
        .find(value => JSON.parse(value).memo.name === 'sign')!);
}

async function completeSignature(api: ApiFixture, page: Page, quote: SigningQuote, converted = false) {
    await page.getByRole('button', { name: 'Start signing', exact: true }).click();
    const canvas = page.locator('#sign canvas').first();
    await expect(canvas).toBeVisible();
    const box = (await canvas.boundingBox())!;
    await page.mouse.move(box.x + 30, box.y + 40);
    await page.mouse.down();
    await page.mouse.move(box.x + 170, box.y + 100, { steps: 10 });
    await page.mouse.up();
    await page.getByRole('button', { name: 'Continue', exact: true }).click();
    await expect(canvas).not.toBeVisible();
    if (converted) await expect(page.locator('[data-ref="meta-title"]')).toHaveText('View Invoice', { timeout: 60_000 });
    else await expect(page.getByRole('heading', { name: 'Approved', exact: true })).toBeVisible({ timeout: 60_000 });
    const approved = await getEntity<SigningQuote>(api.context, 'quotes', quote.id);
    if (approved.invoice_id) api.trackEntity('invoices', String(approved.invoice_id));
    expect(Number(approved.status_id)).toBe(converted ? 4 : 3);
    expect(approved.sync?.dn_completed).toBe(true);
    await expect.poll(async () => (await getEntity<SigningQuote>(api.context, 'quotes', quote.id))
        .sync?.dn_document_hashed_id, { timeout: 90_000, message: 'The real provider must return its completed PDF' }).toBeTruthy();

}

async function signQuote(api: ApiFixture, page: Page): Promise<SigningQuote> {
    const quote = await createSigningQuote(api, page);
    await openSigner(api, page, quote);
    await completeSignature(api, page, quote);
    return quote;
}

test('completes real signing and preserves approval through duplicate completion and late cancellation', async ({ api, page, security }) => {
    test.setTimeout(240_000);
    const quote = await createSigningQuote(api, page);
    const snapshot = await openSigner(api, page, quote);
    const document = (await getEntity<SigningQuote>(api.context, 'quotes', quote.id)).sync!.invitations![0];
    await completeSignature(api, page, quote);
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const before = security.control('quote_stored_state', { quote_id: quote.id });
    for (const call of [
        { path: '', method: 'processPayment', params: [] },
        { path: '', method: '__dispatch', params: ['docuninja-signing-cancelled', {
            document_id: document.dn_id, document_invitation_id: document.dn_invitation_id,
        }] },
    ]) {
        const response = await page.request.post('/livewire/update', { headers: { Accept: 'application/json', 'X-Livewire': '' }, data: { _token: csrf,
            components: [{ snapshot, updates: {}, calls: [call] }] } });
        expect(response.status()).toBe(200);
        expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(before);
    }
});

test('cancels signing, reselects, and signs the replacement scope without a change alert', async ({ api, page, security }) => {
    test.setTimeout(240_000);
    const alerts: string[] = [];
    page.on('dialog', async dialog => { alerts.push(dialog.message()); await dialog.accept(); });
    const quote = await createSigningQuote(api, page);
    const before = security.control<any>('quote_revision', { quote_id: quote.id });
    await openSigner(api, page, quote);
    await page.getByRole('button', { name: 'Start signing', exact: true }).click();
    const stored_before = security.control('quote_stored_state', { quote_id: quote.id });
    await page.getByRole('button', { name: 'Cancel signing', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Continue signing', exact: true }).click();
    expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(stored_before);
    await page.getByRole('button', { name: 'Cancel signing', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel signing', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: 'Optional work', exact: true })).toBeVisible({ timeout: 30_000 });
    await expect(page.getByRole('checkbox', { name: 'Optional work', exact: true })).not.toBeChecked();
    const reset = security.control<any>('quote_revision', { quote_id: quote.id });
    expect(reset.backup?.option_selection).toBeUndefined();
    expect(reset.status_id).toBe(2);
    expect(reset.amount).toBe(100);
    expect(reset.sync.dn_completed).toBe(false);
    await page.getByRole('button', { name: 'Review quote' }).click();
    await expect(page.locator('#approve-button')).toBeVisible();
    expect(security.control<any>('quote_revision', { quote_id: quote.id }).backup.option_selection.key)
        .not.toBe(before.backup.option_selection.key);
    await openSigner(api, page, quote);
    await completeSignature(api, page, quote);
    expect(Number((await getEntity<SigningQuote>(api.context, 'quotes', quote.id)).amount)).toBe(100);
    expect(alerts).toEqual([]);
});

test('signs a quote without optional items through the embedded signer', async ({ api, page, security }) => {
    test.setTimeout(240_000);
    const quote = await createSigningQuote(api, page, {}, false);
    await openSigner(api, page, quote);
    await expect(page.getByRole('button', { name: 'Cancel signing', exact: true })).toHaveCount(0);
    await completeSignature(api, page, quote);
    expect(Number((await getEntity<SigningQuote>(api.context, 'quotes', quote.id)).amount)).toBe(100);
    expect(security.control<any>('quote_revision', { quote_id: quote.id }).backup?.option_selection).toBeUndefined();
});

test('accepts terms and a purchase order before real signing', async ({ api, page }) => {
    test.setTimeout(240_000);
    const quote = await createSigningQuote(api, page, { show_accept_quote_terms: true, accept_client_input_quote_approval: true });
    const original_po = (await getEntity<SigningQuote & { po_number: string }>(api.context, 'quotes', quote.id)).po_number;
    await openSigner(api, page, quote, 'E2E-SIGNED-PO', true);
    expect((await getEntity<SigningQuote & { po_number: string }>(api.context, 'quotes', quote.id)).po_number).toBe(original_po);
    await completeSignature(api, page, quote);
    expect((await getEntity<SigningQuote & { po_number: string }>(api.context, 'quotes', quote.id)).po_number).toBe('E2E-SIGNED-PO');
});

test('converts the selected scope after a real signature', async ({ api, page }) => {
    test.setTimeout(240_000);
    const quote = await createSigningQuote(api, page, { auto_convert_quote: true });
    await openSigner(api, page, quote);
    await completeSignature(api, page, quote, true);
    const converted = await getEntity<SigningQuote>(api.context, 'quotes', quote.id);
    expect(Number(converted.amount)).toBe(140);
    expect(Number((await getEntity<PortalEntity>(api.context, 'invoices', String(converted.invoice_id))).amount)).toBe(140);
});

for (const action of ['restart', 'reselection', 'admin edit'] as const) {
    test(`rejects the old Livewire signer after ${action}`, async ({ api, page, security }) => {
        test.setTimeout(180_000);
        page.on('dialog', dialog => dialog.accept());
        const quote = await createSigningQuote(api, page);
        await openSigner(api, page, quote);
        const snapshot = await page.locator('[wire\\:snapshot]').evaluateAll(elements => elements
            .map(element => element.getAttribute('wire:snapshot')!)
            .find(value => JSON.parse(value).memo.name === 'sign')!);
        const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
        if (action !== 'admin edit') {
            const response = await page.request.post(`/client/quotes/${quote.id}/options/restart`, {
                headers: { Accept: 'application/json' }, data: { _token: csrf, restart_confirmed: 1 },
            });
            expect(response.status()).toBe(200);
            if (action === 'reselection') {
                await page.goto(`/client/quotes/${quote.id}`);
                await page.getByRole('checkbox', { name: 'Optional work', exact: true }).check();
                await page.getByRole('button', { name: 'Review quote' }).click();
                await expect(page.locator('#approve-button')).toBeVisible();
            }
        } else {
            expect((await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'New agreement',
                line_items: [{ product_key: 'Replacement', cost: 250, quantity: 1 },
                    { product_key: 'New option', cost: 25, quantity: 1, is_optional: true }] } })).ok()).toBe(true);
        }
        const before = security.control('quote_stored_state', { quote_id: quote.id });
        const stale = await page.request.post('/livewire/update', { headers: { Accept: 'application/json', 'X-Livewire': '' }, data: { _token: csrf,
            components: [{ snapshot, updates: {}, calls: [{ path: '', method: 'processPayment', params: [] }] }] } });
        expect(stale.status()).toBe(409);
        expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(before);
        if (action === 'reselection') await expect(page.locator('#approve-button')).toBeVisible();
        else await expect(page.getByRole('checkbox', { name: action === 'restart' ? 'Optional work' : 'New option', exact: true })).toBeVisible({ timeout: 15_000 });
    });
}

test('rejects meaningful changes to a signed quote before saving', async ({ api, page, security }) => {
    test.setTimeout(240_000);
    const quote = await signQuote(api, page);
    const original = await getEntity<SigningQuote>(api.context, 'quotes', quote.id);
    const stored_before = security.control('quote_stored_state', { quote_id: quote.id });
    const response = await api.context.request.put(`/api/v1/quotes/${quote.id}`, {
        data: { terms: 'Replacement terms', line_items: [
            { product_key: 'Replacement work', cost: 250, quantity: 1 },
            { product_key: 'New option', cost: 50, quantity: 1, is_optional: true },
        ] },
    });
    expect(response.status()).toBe(422);
    expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(stored_before);
    const unchanged = await getEntity<SigningQuote>(api.context, 'quotes', quote.id);
    expect(unchanged.sync).toEqual(original.sync);
    expect(Number(unchanged.status_id)).toBe(3);
});

test('restarts DocuNinja selections and rejects restart after signing or approval', async ({ api, page, security }) => {
    test.setTimeout(120_000);
    const client = await createAndLogInClient(api, page, { settings: { require_quote_signature: true } });
    const quote = await api.createEntityFromBlank<SigningQuote>('quotes', {
        ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
        line_items: [{ product_key: 'Required work', cost: 100, quantity: 1 },
            { product_key: 'Optional work', cost: 40, quantity: 1, is_optional: true }],
    });
    await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
    await page.goto(`/client/quotes/${quote.id}`);
    await page.getByRole('checkbox', { name: 'Optional work', exact: true }).check();
    await page.getByRole('button', { name: 'Review quote' }).click();
    const restart_button = page.getByRole('button', { name: 'Restart selections' });
    await expect(restart_button).toBeVisible();
    await expect(page.locator('meta[name="require-quote-signature"]')).toHaveAttribute('content', '');

    let confirm_restart = false;
    const change_alerts: string[] = [];
    page.on('dialog', async dialog => {
        if (dialog.type() === 'confirm') {
            await (confirm_restart ? dialog.accept() : dialog.dismiss());
        } else {
            change_alerts.push(dialog.message());
            await dialog.accept();
        }
    });
    const before = security.control('quote_stored_state', { quote_id: quote.id });
    await restart_button.click();
    expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(before);
    expect(await page.evaluate(() => (window as any).Alpine.store('quote_polling').pending_transitions)).toBe(0);

    confirm_restart = true;
    await restart_button.click();
    await expect(page).toHaveURL(new RegExp(`/client/quotes/${quote.id}/options$`));
    await expect(page.getByRole('checkbox', { name: 'Optional work', exact: true })).not.toBeChecked();
    await page.getByRole('button', { name: 'Review quote' }).click();
    await expect(restart_button).toBeVisible();
    expect(change_alerts).toEqual([]);

    const csrf = await page.locator('#approve-form input[name="_token"]').inputValue();
    await page.goto('/client/quotes');
    for (const pending_approval of [true, false]) {
        security.control('quote_signing_completed', { quote_id: quote.id, pending_approval });
        const finalized = security.control('quote_stored_state', { quote_id: quote.id });
        const response = await page.request.post(`/client/quotes/${quote.id}/options/restart`, {
            headers: { Accept: 'application/json' },
            data: { _token: csrf, restart_confirmed: 1 },
        });
        expect(response.status()).toBe(409);
        expect(security.control('quote_stored_state', { quote_id: quote.id })).toEqual(finalized);
    }
});

for (const action of ['admin edit', 'restart'] as const) {
    test(`rejects a provider completion callback after ${action} resets the selection`, async ({ api, page, security }) => {
        test.setTimeout(120_000);
        const client = await createAndLogInClient(api, page);
        const quote = await api.createEntityFromBlank<SigningQuote>('quotes', {
            ...documentDefaults(client), number: uniqueName('E2E-REV'), due_date: isoDate(30),
            discount: 0, tax_rate1: 0, tax_rate2: 0, tax_rate3: 0,
            line_items: [{ product_key: 'Work', cost: 100, quantity: 1 },
                { product_key: 'Optional work', cost: 40, quantity: 1, is_optional: true }],
        });
        await bulkAction(api.context, 'quotes', [quote.id], 'mark_sent');
        await page.goto(`/client/quotes/${quote.id}`);
        await page.getByRole('checkbox', { name: 'Optional work', exact: true }).check();
        await page.getByRole('button', { name: 'Review quote' }).click();
        await expect(page.getByText('Your selections are confirmed. Continue below to complete approval.')).toBeVisible();
        await page.goto('/client/quotes');
        security.control('quote_selection_context', { quote_id: quote.id });
        if (action === 'admin edit') {
            const updated = await api.context.request.put(`/api/v1/quotes/${quote.id}`, { data: { terms: 'Meaningfully changed terms' } });
            expect(updated.ok()).toBe(true);
        } else {
            const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
            expect((await page.request.post(`/client/quotes/${quote.id}/options/restart`, {
                headers: { Accept: 'application/json' }, data: { _token: csrf, restart_confirmed: 1 },
            })).status()).toBe(200);
        }
        const callback = security.control<{ status: number; completed: boolean }>('quote_docuninja_callback', {
            quote_id: quote.id, document_id: 'old-document',
        });
        expect(callback, 'A stale provider callback must not restore signing completion').toEqual({ status: 409, completed: false });
    });
}
