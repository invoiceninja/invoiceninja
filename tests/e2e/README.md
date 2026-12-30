# Client portal Playwright tests

This suite uses the same seeded backend environment and account-lane convention
as `../ui`. `VITE_API_URL` is both the API endpoint and the default client portal
origin; set `CLIENT_PORTAL_BASE_URL` only when the portal is served elsewhere.

## Setup

Install Playwright’s Chromium browser (enough for the default project), then
copy the environment file:

```sh
npx playwright install --with-deps chromium
cp .env.playwright.example .env.playwright
```

Firefox is only needed for `--project=firefox` (`npx playwright install firefox`).
Browser binaries are cached under `~/.cache/ms-playwright` — they are **not**
downloaded per test. Per-test fixtures create a browser context and reuse a
worker-scoped API login.

The defaults expect the Laravel backend at `http://localhost:8000` and seeded
accounts named `user1@example.com`, `user2@example.com`, and so on, all with the
password `password`. On a dedicated test database, seed the same data used by
the UI suite when needed. The following command erases the configured database:

```sh
php artisan optimize
php artisan migrate:fresh --seed
php artisan db:seed --class=RandomDataSeeder
```

Run the suite with:

```sh
npm run test:e2e
```

Portal security and authentication regressions:

```sh
npm run test:e2e -- tests/e2e/client-portal-security.spec.ts
npm run test:e2e -- tests/e2e/client-portal-otp-presentation.spec.ts
```

Quote revision hashing and browser polling regressions use the same loopback harness:

```sh
npm run test:e2e -- tests/e2e/client-portal-quote-revisions.spec.ts --project=chromium
```

These cases cover persisted line/header changes, equivalent API payloads, unchanged
Markdown/HTML, full selection/signing-state invalidation after meaningful admin
changes to unsigned quotes, pre-save rejection of meaningful changes to approved
or signed quotes, replacement offers and fresh approval,
stale approval keys, cross-tab updates, polling errors and authorization.
Signing completion and approval are simulated
as persisted state in one fixture operation; this suite does not call DocuNinja.

The connected signing suite exercises the real widget, Redis preview jobs and
completed-PDF callback, plus rejection of edits to signed quotes and stale provider callbacks:

```sh
npm run test:e2e:docuninja
```

Mobile signing smoke (Pixel 5 + iPhone 13 emulation, touch interactions, viewport checks on `#sign` and primary controls):

```sh
npm run test:e2e:mobile:docuninja
```

It requires the admin-api package, configured DocuNinja endpoint/secret, a provisioned
test-company lane (the command uses lane 7) and a DocuNinja checkout for preview jobs
(`../docuninja` by default, or `PLAYWRIGHT_DOCUNINJA_ROOT`). Preview jobs
run on a dedicated Redis queue in a fresh worker with one ImageMagick thread.
It archives its generated provider documents after each case and uses the portal
fixtures to restore Invoice Ninja settings and clean up clients/quotes.

## Payment link checkout and fulfillment

`client-portal-payment-link-credits.spec.ts` drives the payment link in Chromium.
It compares the checkout, invoice, completed payment allocations, remaining credit,
recurring invoice and HTTP purchase callback. A loopback server receives the merchant
callbacks. No external gateway or merchant account is needed.

| Scenario | Expected result |
| --- | --- |
| Credit eligibility | The portal shows Apply Credit for an effective `use_credits_payment` of `option` or `always` and a positive, unexpired balance. The tests cover company, group and client settings. |
| Partial credit | Applying $30 to a $100 plan leaves $70 due with no active plan or purchase callback. |
| Abandoned checkout | The CLI advances its clock 90 minutes and runs `CleanStaleInvoiceOrder` for the test company. Only a new, paid order may generate a callback. |
| Repeat purchase | Reloading a receipt leaves the payment and callback counts unchanged. Buying the same link again needs a second paid invoice. Both single and recurring links are covered. |
| Two open orders | Paying for a $1 item leaves a $100 plan unpaid. The suite checks credit in separate tabs and a newly registered buyer using the local processor. |
| Two clients | Each browser context pays with its own credit. Only that client's invoice, balance, plan and callback change. |
| Gateway settlement | The local processor simulates success, a repeated notification, a decline and pending settlement. Each completed transaction produces one purchase callback. |

The browser selects the Custom gateway. The PHP fixture supplies the outcome to
`BaseDriver::createPayment()` and uses the payment service for pending settlement.
These cases cover the shared driver and omit live card processing. Receipt reloads
are GETs. The suite uses the controls offered by the portal and does not submit
expired or repeated forms, substitute checkout data or use another buyer's checkout.
Passing these flows alone cannot establish server-side rejection of those requests.

Use a disposable local installation with a migrated and seeded database named
`invoiceninja_links_e2e`. These tests create a separate company for each case and
leave the test records in that database for inspection. Point the CLI and portal at
the same installation. Set `APP_ENV=local` or `testing`, `MULTI_DB_ENABLED=false`,
`MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, and a loopback `APP_URL`. Use a
persistent session driver and cache such as `file` so checkout spans requests.
Start the portal at that URL, set `CLIENT_PORTAL_BASE_URL` to the same URL
if overriding the Playwright defaults and run from the repository root.
Keep the default single worker to stay within the portal rate limit.

```sh
PLAYWRIGHT_LINK_CREDITS=1 npm run test:e2e -- tests/e2e/client-portal-payment-link-credits.spec.ts
```

## Quote state coverage

Run the local portal and state suites together:

```sh
npm run test:e2e -- tests/e2e/client-portal-quotes.spec.ts tests/e2e/client-portal-quote-options.spec.ts tests/e2e/client-portal-quote-revisions.spec.ts tests/e2e/client-portal-quote-state.spec.ts tests/e2e/client-portal-quote-transitions.spec.ts --project=chromium
```

These suites use the loopback portal harness, including isolated sessions/cache,
captured mail, explicit login settings, per-test company restoration and API cleanup.
The connected suite above separately drives the real DocuNinja widget and provider.

| State or transition | Assertions |
| --- | --- |
| Draft/Sent, no/some/all additions | Required lines retained; exact selected lines and amount; approval preserves selection key |
| Native, canvas and DocuNinja approval | Correct final status, terms/PO handling, selected scope and invoice conversion |
| Restart confirmation dismissed/accepted | Dismissal changes nothing; acceptance restores original offer and clears the snapshot |
| Signing cancelled, then reselected | Cancel dismissal preserves state; confirmed cancellation restores options; the replacement scope signs successfully |
| Slow local review/restart | Server save is held before redirect for longer than the polling interval; no false change alert |
| Slow native approval/rejection | Ordinary, canvas, terms and PO/signature/terms submissions, with/without options, and bulk approval produce no alert while the response is held after saving |
| Dismissed native dialogs | Signature, terms and PO dismissal leave polling active; subsequent external edits still trigger the change alert |
| Failed/network/non-redirecting Livewire transition | Polling resumes and subsequently detects an external edit |
| Approval before restart, restart before approval | The second incompatible action returns 409 and leaves persisted state untouched |
| Approved, signed-before-approval, converted, rejected, cancelled, expired, deleted or already restarted | Restart is rejected without changing quote/invitation attributes |
| Approved/signed/converted, with and without snapshots | Harmless saves work; meaningful saves return 422 without modifying persisted state |
| Line/header edits and equivalent payloads | Meaningful inputs change revision; UI/derived properties and unchanged Markdown/HTML do not |
| Other tab, overlapping polls and polling errors | Lifecycle/selection changes detected; one alert and reload; recovery after non-OK responses |
| Stale signing and approval requests | Old selection keys fail after restart, reselection or admin invalidation |
| Duplicate completion and late cancellation | A completed quote keeps its approval, selection, signature and signed-document state |
| Forged indexes/keys, missing confirmation/CSRF/session, wrong client | Invalid actions cannot confirm or change scope; authorization remains enforced |
| Header-only admin invalidation and obsolete provider callbacks | Full offer restoration and rejection of obsolete signing completion are required regression assertions |

State rejection tests compare raw quote and invitation attributes before and after
the rejected request. Internal snapshots come from the guarded fixture control,
because the public API intentionally omits them. Fixtures that set a draft,
expired, deleted or signing-completed state are distinguished from actual browser
approval and real provider signing. Queued provider PDF previews run asynchronously
through Redis; the local Ninja harness captures mail and runs its other jobs locally.

The ordering tests force each action to finish first, and the delayed-response
tests exercise the browser polling race deterministically. They do not exhaust
every possible simultaneous database interleaving. Chromium is the default browser;
the configured Firefox/WebKit projects can be enabled for additional browser runs.
The legacy optional DocuNinja smoke case may skip when its module flag is off;
the explicitly enabled connected suite must run to validate provider integration.

The native-transition suite uses actual approval/rejection buttons and holds the
server response after the state change for longer than the three-second polling
interval. A native `form.submit()` bypasses DOM submit listeners, so the quote
polling pause belongs immediately before that call. Merely opening a confirmation
dialog must not pause polling. DocuNinja completion, Livewire review/cancellation
and the native restart form have their own existing transition guards.

Regression failures must remain ordinary failing assertions, rather than being
skipped or marked as expected failures to make the suite green.

The expanded state tests currently expose these failing invariants:

- An obsolete SDK completion callback after restart or admin invalidation still
  returns 200 and restores `dn_completed`.
- A header-only meaningful admin edit clears the snapshot without restoring
  the original optional lines, leaving the previously selected subset.

These are application/SDK failures retained by the tests, rather than fixture
exceptions or expected failures. Passing the normal signing flow does not cover them.

Concurrent test processes must use different seeded account lanes. For example,
if another run uses the default lane, run this suite with:

```sh
PLAYWRIGHT_ACCOUNT_OFFSET=1 npm run test:e2e -- tests/e2e/client-portal-security.spec.ts tests/e2e/client-portal-otp-presentation.spec.ts
```

The offset is zero-based and requires enough seeded accounts. Per-case temporary
cache/session directories do not isolate shared company database settings. When
running two processes, also give them separate Playwright output/report locations.

This suite starts its own loopback PHP server against the local seeded
`db-ninja-01` database and uses the existing account-lane/API cleanup fixtures.
It exercises the real routes, middleware, sessions, password forms and OTP UI.
Mail jobs are captured before delivery, and checkout uses a custom offline
gateway without submitting a payment. Cache, limiter, session and generated
storage files live in a temporary directory. No `.env` files or cached routes
are changed. Company settings and the portal domain are restored after each
test. No existing server or external gateway credentials are needed.

Coverage includes client/vendor key-login flags in both database modes,
`client_hash` password bypass regression, signed admin contact/document URLs,
magic-link expiry, public unsubscribe, invitation age boundaries, CSRF,
resend/expiry/retry timers, single-use OTPs, replacement across challenges,
independent mailbox/IP quotas, and intended-URL recovery after password login
or first password setup. Server time advances through the fixture file and the
browser clock advances separately, so quota/expiry checks require no minute-long
sleeps. Security assertions are not skipped when fixtures are unavailable.

The document scenarios cover invoice, quote, credit and recurring-invoice entry
with disabled/fresh/threshold/old/undated policies, all three password modes,
query preservation, proof reuse/expiry, deleted targets, disabled companies,
unsigned `silent` and signed admin inspection. The tenant-isolation scenario
requires a distinct migrated `db-ninja-02`. It creates and removes an isolated
account, owner, company, membership, client, contact, invoice and invitation there,
deliberately reusing the first database's contact ID to detect accidental session
restoration across
databases. It never overwrites an existing contact to manufacture that collision.

The presentation suite checks desktop and mobile layouts, code paste/autofill,
validation errors and expired-link recovery, and saves screenshots in the test results.

Email preference cases exercise the four client document types and purchase orders
without creating portal authentication. They cover subscription updates, stable
CSRF tokens, feedback, notification suppression, invalid actions, unavailable targets
and an existing login belonging to another contact. The second-database case reuses
a contact ID and verifies that preference access neither replaces the original
session nor authorizes entry to the other database. Remember cookies are removed
when testing preservation of an existing session.

Payment receipt cases use the real `Payment::getLink()` producer and relative
signature validation. They verify the existing payment page renders and refreshes
without persistent contact authentication in both database modes. They also cover
protected navigation, preservation of a different existing login, unsigned/tampered
links with key login on/off, mismatched clients and deleted payments. The local
`payment_link` control uses the model's existing `MakesHash` helper.
Two additional receipt cases map a real database-2 tenant to a separate local
portal host and use the existing domain middleware to select its database.
They require rejection on the wrong tenant host and preserve an existing
database-1 login across tenant domains despite matching contact IDs. The isolated
tenant fixture removes its payment alongside its other records after the case.

Set `PORTAL_SECURITY_DEBUG=1` to retain the temporary request/error logs and
captured test OTPs for a failed run; the runner prints the directory. Remove that
directory when finished. The harness is under `tests/Support/PortalSecurity`,
outside the public web root, and adds no application routes.
Its `entries.jsonl` diagnostics record policy, dates and proof counts without
including invitation keys, signatures, addresses or OTPs. The separate outbox is
still sensitive test data and should remain local.
The harness also counts captured mail jobs through `mail.jsonl`, recording only
their mailable class, so preference notification suppression can be checked without
delivering mail.

Default payment method authorization regression tests:

```sh
npm run test:e2e -- tests/e2e/client-portal-default-payment-method.spec.ts
```

These tests create two isolated clients and synthetic stored payment methods,
exercise the real portal and Livewire endpoint, and remove their tokens and
gateway afterward. They need the local Artisan helper to access the same
`db-ninja-01` database as the browser backend. No payment gateway credentials
or external payment calls are required. Coverage includes UI switching and
repeat actions, signed-snapshot property tampering, changed/expired login,
company ownership, and archived/deleted/missing tokens. Rejected requests must
leave all fixture token state unchanged. The suite checks Livewire's empty 419
response for locked properties outside debug mode (or its explicit exception
in debug mode), and Invoice Ninja's existing 400 JSON model-not-found response.

PayPal REST tests live under `tests/e2e/client-portal-payments/paypal/`. They
scaffold their own company gateway from `PAYPAL_REST_KEYS` (create or update
gateway, verify auth, archive other active gateways for isolated specs, restore
in `afterEach`).

Run the full PayPal suite:

```sh
npm run test:e2e -- tests/e2e/client-portal-payments/paypal
```

Individual specs:

```sh
npm run test:e2e -- tests/e2e/client-portal-payments/paypal/invariants.spec.ts
npm run test:e2e -- tests/e2e/client-portal-payments/paypal/payments.spec.ts
npm run test:e2e -- tests/e2e/client-portal-payments/paypal/rff-payments.spec.ts
npm run test:e2e -- tests/e2e/client-portal-payments/rff-payments.spec.ts
```

Gateway checkout matrix (PayPal REST, Stripe, Authorize, etc.):

```sh
npm run test:e2e -- tests/e2e/client-portal-payments/gateways.spec.ts
npm run test:e2e -- tests/e2e/client-portal-payments/gateways.spec.ts -g "PayPal REST"
```

Braintree's real sandbox suite uses `BRAINTREE_KEYS`, with optional
`BRAINTREE_ACH_KEYS` for a separate ACH-enabled sandbox. Both are JSON with
`merchantId`, `publicKey`, `privateKey`, optional `merchantAccountId`, and
`testMode: true`. ACH cases prefer `BRAINTREE_ACH_KEYS` when configured.
They cover personal/business checking/savings, saved-account payments, and
network-check verification failures in both checkout flows:

```sh
PLAYWRIGHT_HEADLESS=1 npm run test:e2e -- tests/e2e/client-portal-payments/braintree.spec.ts --grep ACH
```

Recurring auto-billing preferences in both the default and smooth checkout:

```sh
npm run test:e2e -- tests/e2e/client-portal-payments/auto-billing.spec.ts
```

This suite uses `STRIPE_KEYS` and the existing account fixtures. It exercises
the real checkout and Livewire persistence without submitting a payment. It
checks all four recurring policies, saved selections on reopening checkout,
outstanding invoice propagation, future invoice inheritance, forced card saving
when auto-billing is Yes, optional saving when it is No, and ordinary invoices.
The choice is available only on the first invoice in the series, including when
an existing token is selected; only the save-card row hides for token payments.
Later invoices never show the choice, even if the first invoice is unpaid.
The Artisan helper must access the
same database as the browser's application. Gateway token-billing settings and
gateway isolation are restored after each test.
The submission check stubs the Stripe SDK result and intercepts the outgoing POST
to verify `store_card=true` without charging a card or recording a payment.

The timing tests cover both opt-in/out defaults against all four gateway token
policies, mouse and keyboard changes, immediate form values before Livewire,
manual save choices surviving a delayed response, and retry after a failed request.
The two failed-request recovery tests currently fail: the auto-billing fieldset
remains disabled after a network failure in both flows. They remain active as
regression tests for the required recovery behavior.
A failed request does not persist the preference; the optimistic form update is
not a substitute for successful server persistence.

To run the real Stripe sandbox payment regression in both flows:

```sh
PLAYWRIGHT_AUTOBILL_RACE=1 npm run test:e2e -- tests/e2e/client-portal-payments/auto-billing-input-order.spec.ts
```

This explicitly enabled suite requires direct Stripe test-mode keys (no Connect).
It makes four test payments, selecting Yes and No for auto-billing, and checks
submitted `store_card`, paid invoice balance and stored payment methods while
the Livewire response is withheld. It suppresses user email notifications during
each test and restores them afterwards. Use a dedicated test account/database.
Run these suites sequentially with one worker (the npm script defaults to this),
because the fixtures temporarily change shared gateway settings.

**VS Code / Cursor Playwright extension:** point at `playwright.config.ts`. `.env`
and `.env.playwright` load before tests run. Running a test from the explorer on
`client-portal-quote-docuninja.spec.ts` uses lane 7 automatically (`docuninja-portal-fixtures.ts`).
You still need `DOCUNINJA_API_URL`, `NINJA_HOSTED_SECRET`, the DocuNinja checkout,
portal + Redis preview workers, and lane 7 provisioned—or the file skips with the
reason shown in the test output. Escape double quotes inside JSON values (e.g.
`"buyerPassword":"Y\"!^0!aR"`) or use flat vars:
`PAYPAL_REST_CLIENT_ID`, `PAYPAL_REST_SECRET`, `PAYPAL_SANDBOX_BUYER_EMAIL`,
`PAYPAL_SANDBOX_BUYER_PASSWORD`.

Requires `PAYPAL_REST_KEYS` in `.env` — JSON with `clientId`, `secret`, and
`testMode`. Optional `buyerEmail` and `buyerPassword` enable sandbox payment
tests. The PayPal spec defaults to **headed** locally; set
`PLAYWRIGHT_HEADLESS=1` to force headless.

Defaults matter for the `about:blank` / `setting up "context"` failures:

- Workers default to **1** (`PLAYWRIGHT_WORKERS` to raise; capped by account lanes)
- Only the **chromium** project runs unless `PLAYWRIGHT_FIREFOX=1`
- Use `npm run test:e2e` / `:headed` / `:ui` — raw `npx playwright test` used to
  spawn 8 workers × Chromium+Firefox and wedge browser context creation
- Test timeout is 60s so worker-scoped API login does not steal the first
  test’s entire budget

### Zombie Chromium windows

Playwright reuses one browser per worker, but headed / UI mode can leave stuck
windows when a test times out mid-context or when `npm run test:e2e:ui` keeps a
`test-server` alive after you close the UI. Clear leftovers with:

```sh
npm run test:e2e:kill
```

Guest invitation tests must close their extra contexts in `finally` (use
`withGuestPortalPage`) so a failed assertion cannot leak a headed window.

## Spec files

| Spec | Coverage |
| --- | --- |
| `client-portal.spec.ts` | Login, sidebar links, invitations, logout |
| `client-portal-auth.spec.ts` | Password login, forgot/reset, magic link, self-registration |
| `client-portal-invoices.spec.ts` | List, filters, detail, downloads, bulk actions, Pay Now (default/smooth), bulk pay, terms/signature gates (default dropdown + bulk + smooth Flow2), password-protected invitations |
| `client-portal-pdf-previews.spec.ts` | Real PDF preview resolution for invoices, quotes, credits, and recurring invoices |
| `client-portal-payments/gateways.spec.ts` | Gateway checkout matrix (PayPal REST, Stripe, Authorize, etc.) |
| `client-portal-payments/paypal/payments.spec.ts` | PayPal REST per-method: Pay Now / smooth flow, checkout UI, sandbox payment, vault (default + smooth) |
| `client-portal-payments/paypal/invariants.spec.ts` | PayPal REST method registry and helper invariants |
| `client-portal-payments/paypal/required-client-info.spec.ts` | PayPal REST required client info gating — default + smooth flow |
| `client-portal-payments/paypal/rff-payments.spec.ts` | PayPal REST empty-client RFF then sandbox payment — default + smooth flow |
| `client-portal-payments/rff-payments.spec.ts` | Non-PayPal gateways: empty-client RFF then checkout (Stripe payment when configured) |
| `client-portal-entities.spec.ts` | Dashboard, payments, credits, projects, statement, pre-payments, payment methods |
| `client-portal-quotes.spec.ts` | Approve/reject, signature, filters, bulk actions |
| `client-portal-quote-options.spec.ts` | Optional quote items, both workflows. Without DocuNinja: selection/preview, no-addition review, resume, confirmed restart, stale-quote recovery, PO input, terms, canvas signature, reject, auto-convert of the selected scope. With DocuNinja: review → signing handoff, resume from the quote link, PO saved before signing, signed approval and auto-convert. The module flag is forced per group and restored afterwards |
| `client-portal-recurring.spec.ts` | Auto-bill, cancellation, attachments |
| `client-portal-subscriptions.spec.ts` | Purchase v1/v2 entry, plan-switch links |
| `client-portal-documents.spec.ts` | Upload/download, entity tabs, bulk zip (opt-in), cross-client block |
| `client-portal-tasks.spec.ts` | Task list / detail |
| `client-portal-profile.spec.ts` | Profile edit / disable |
| `client-portal-access.spec.ts` | Cross-client invoice/document isolation, portal disable |
| `client-portal-modules.spec.ts` | Module / sidebar gating |
| `client-portal-invitations.spec.ts` | Guest invitation links, prefs, set-password |
| `client-portal-settings.spec.ts` | `../ui` portal toggles: over/under payment, credit apply (`option`/`always`/`off`), uploads, branding, mobile HTML + product notes preference, unlock docs after payment, task visibility, registration fields |
| `account-management.spec.ts` | Account management API on `small@example.com`: plan catalog, upgrade/downgrade quotes, pro rata pricing, quote validation, trials, all downgrade paths, billing portal data (users/invoices/methods), Stripe checkout including annual and month→year upgrades (requires `invoiceninja/admin-api` and owner access to `/api/client/account_management/*`; Stripe checkout tests also need `STRIPE_KEYS`) |

## Skip conditions

| Condition | Specs affected |
| --- | --- |
| Missing `STRIPE_KEYS` / other gateway env + company gateway | Full gateway checkout, bulk Pay Now completion, Stripe payment-method add |
| Missing `PAYPAL_REST_KEYS` | PayPal REST Playwright tests skip |
| Missing `buyerEmail` / `buyerPassword` in `PAYPAL_REST_KEYS` | PayPal wallet sandbox payment tests skip; checkout UI tests still run |
| PayPal Venmo | `completes sandbox payment` skips — Venmo presents a PayPal bot challenge that cannot be automated; checkout UI / Pay Now tests still run |
| PayPal Pay Later unavailable for transaction amount | Pay Later completion test fails or skips when Pay in 4 is not offered |
| PayPal Pay Later Pay in 4 confirmation | After selecting Pay in 4, PayPal may show an optional **Agree and Apply** step (`#confirmInfoContinue`); e2e clicks it when present |
| PayPal Pay Later Pay in 4 autopay | Pay in 4 may show **Choose an autopay option** (`#autopay`); e2e keeps the default instrument or selects the first enabled `AutopaySelectionInput` radio, checks the autopay disclosure checkbox (`payLaterApplicationAutopayDisclosureContent`), then continues |
| Stale Authorize.Net Accept.js key | Authorize.Net e2e skips when the public client key meta is empty |
| PayPal Express-only company gateway | PayPal tests skip — Express driver was removed; seed PayPal REST (`80af24a6…065`) to cover PayPal |
| `PLAYWRIGHT_ALLOW_BULK_ZIP` unset | Document bulk zip download (single-worker PHP HTTP self-fetch deadlock) |
| Missing `DOCUNINJA_API_URL`, `NINJA_HOSTED_SECRET`, or DocuNinja checkout | Connected DocuNinja specs skip at runtime |
| Lane 7 not provisioned on DocuNinja | `docuNinjaActive()` skip (these specs pin account lane 7 via `docuninja-portal-fixtures.ts`) |
| DocuNinja inactive / signature pad replaced | Quote canvas signature may skip |
| `Company::docuninjaActive()` false for the e2e company (needs `APP_ENV=local` or hosted, and an account with invoice settings) | `client-portal-quote-options.spec.ts` DocuNinja group skips. It does not call the remote service: the signed state is simulated with the `docuninja-signature-captured` event after seeding the signing-document record the loader would have written |
| Cloudflare Turnstile on registration | Self-registration may skip |
| Local artisan tinker cannot see remote API contacts | Password reset token + magic link may skip |
| `APP_KEY` mismatch with remote | Invitation set-password hash may fail |
| admin-api missing or owner blocked from account management routes | `account-management.spec.ts` skips |
| Missing `STRIPE_KEYS` / gateway key | Account management upgrade checkout, trial conversion, annual/term upgrades, and PaymentIntent guardrails skip |
| Account outside 14-day new-account window | Account management `start_trial` API test skips (`small@example.com` is usually ineligible) |
| `QUEUE_CONNECTION=redis` without a worker | Account management invoice PDF download skips after export timeout |

Still thin / env-heavy relative to `../ui` Client Portal + Online Payments panels:

- `signature_on_pdf` (PDF binary assertion)
- `use_unapplied_payment` (server auto-apply; little portal UI)
- Hosted `portal_mode` / subdomain / custom domain login URLs
- Subscription trial / per-seat / `registration_required`
- Vendor portal upload toggle (`vendor_portal_enable_uploads`)

Not exposed in the portal UI (do not add tests until product changes):

- Invoice draft / cancelled list filters (query excludes them)
- Credit bulk actions (no portal checkboxes)
- Profile localization UI (route exists without controller/UI)

## Creating API resources

Import the custom fixture to create any API entity. Created resources with an
`id` are automatically archived and deleted after the test.

```ts
import { expect, test, uniqueName } from './fixtures';

test('creates a client', async ({ api }) => {
    const client = await api.createEntity('clients', {
        name: uniqueName('portal-client'),
        contacts: [{
            first_name: 'Portal',
            last_name: 'Client',
            email: `${uniqueName('portal-client')}@example.com`,
        }],
    });

    expect(client.id).toBeTruthy();
});
```

Use `api.context.request` for other authenticated API calls. Pass
`{ cleanup: false }` as the third `createEntity` argument only when a test must
preserve the resource, or call `api.trackEntity(type, id)` for resources created
outside the fixture.

For entities whose create endpoint supplies required defaults, use
`api.createEntityFromBlank(type, overrides)`. It fetches `/api/v1/{type}/create`,
merges the overrides, creates the entity, and tracks it for cleanup.

Auth helpers that need server state (`portal-auth-helpers.ts`) call
`php artisan tinker --execute` for password-reset tokens and magic links.

## Driving portal UI

The portal mixes server-rendered Blade with Livewire and Alpine, so a click can
land before the behaviour it triggers is bound. `client-portal-helpers.ts`
provides the waits that avoid this:

- `waitForAlpine` before dropdowns and modals (`@click` handlers only exist once
  the bundle has run; clicking earlier silently does nothing).
- `waitForLivewire`, `fillLivewireInput`, and `submitLivewireComponent` for
  Livewire forms, which set component state directly instead of relying on
  `fill` reaching the component.
- `clearPortalOverlays` when a fixed element (cookie consent banner, debug bar)
  can intercept a click.
