<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\PayPal;

use stdClass;
use Tests\TestCase;
use Tests\MockAccountData;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\CompanyGateway;
use App\DataMapper\FeesAndLimits;
use Illuminate\Support\Facades\Http;
use App\PaymentDrivers\PayPal\PayPalBasePaymentDriver;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;

class PayPalRestDriverTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('ninja.testvars.travis') !== false) {
            $this->markTestSkipped('Skip test for GH Actions');
        }

        $this->makeTestData();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function buildGateway(): CompanyGateway
    {
        $config = new stdClass();
        $config->clientId = 'test-client-id';
        $config->secret = 'test-secret';
        $config->testMode = true;

        $cg = new CompanyGateway();
        $cg->company_id = $this->company->id;
        $cg->user_id = $this->user->id;
        $cg->gateway_key = '80af24a6a691230bbec33e930ab40665';
        $cg->require_shipping_address = false;
        $cg->config = encrypt(json_encode($config));
        $cg->save();

        $fees_and_limits = new stdClass();
        $fees_and_limits->{3} = new FeesAndLimits();
        $cg->fees_and_limits = $fees_and_limits;
        $cg->save();

        return $cg;
    }

    private function buildPaymentHash(): PaymentHash
    {
        $payment_hash = new PaymentHash();
        $payment_hash->hash = Str::random(32);
        $payment_hash->data = [
            'amount_with_fee' => 100,
            'invoices' => [
                ['invoice_id' => $this->invoice->hashed_id, 'amount' => 100, 'invoice_number' => $this->invoice->number],
            ],
        ];
        $payment_hash->fee_total = 0;
        $payment_hash->fee_invoice_id = $this->invoice->id;
        $payment_hash->save();

        return $payment_hash;
    }

    public static function incompleteContactProvider(): array
    {
        return [
            'missing contact details' => ['', '', ''],
            'portal placeholder' => ['Jane', '', 'missing@example.com'],
            'invalid address' => ['', 'Doe', 'invalid'],
        ];
    }

    #[DataProvider('incompleteContactProvider')]
    public function testWalletOmitsIncompleteContactDetails(string $first_name, string $last_name, string $email): void
    {
        $this->client->contacts()->update(compact('first_name', 'last_name', 'email'));
        $driver = $this->buildGateway()->driver($this->client->fresh())->setPaymentMethod(GatewayType::PAYPAL);

        $wallet = $driver->getPaymentSource()['paypal'];

        $this->assertArrayNotHasKey('name', $wallet);
        $this->assertArrayNotHasKey('email_address', $wallet);
        $this->assertSame('PAY_NOW', $wallet['experience_context']['user_action']);
    }

    public function testOptionalShippingNeverUsesAnEmailOrPlaceholderAsTheRecipient(): void
    {
        $gateway = $this->buildGateway();
        $this->client->update(['name' => '']);
        foreach (['', 'buyer@merchant.invalid'] as $email) {
            $this->client->contacts()->update(['first_name' => '', 'last_name' => '', 'email' => $email]);
            $this->assertNull($gateway->driver($this->client->fresh())->getShippingAddress());
        }

        $this->client->update(['name' => 'Alice Ltd']);
        $this->assertSame(['name' => ['full_name' => 'Alice Ltd']], $gateway->driver($this->client->fresh())->getShippingAddress());

        $this->client->update(['name' => 'A']);
        $this->client->contacts()->update(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $this->assertSame(['name' => ['full_name' => 'Ada Lovelace']], $gateway->driver($this->client->fresh())->getShippingAddress());
    }

    public function testWalletIncludesCompleteContactDetails(): void
    {
        $this->contact->first_name = 'Jane';
        $this->contact->last_name = 'Doe';
        $this->contact->email = 'jane@example.org';
        $this->contact->save();
        $driver = $this->buildGateway()->driver($this->client->fresh())->setPaymentMethod(GatewayType::PAYPAL);

        $wallet = $driver->getPaymentSource()['paypal'];

        $this->assertSame(['given_name' => 'Jane', 'surname' => 'Doe'], $wallet['name']);
        $this->assertSame('jane@example.org', $wallet['email_address']);
    }

    public function testCreateOrderFormatsAmountToCurrencyPrecision(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['amount_with_fee' => 10.000000]);
        $payment_hash->save();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders*' => function ($request) {
                $payload = json_decode($request->body(), true);
                $this->assertSame('10.00', $payload['purchase_units'][0]['amount']['value']);

                return Http::response(['id' => 'ORDER123', 'status' => 'CREATED'], 201);
            },
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $order_id = $driver->createOrder(['amount_with_fee' => 10.000000]);

        $this->assertSame('ORDER123', $order_id);
    }

    public function testCreateOrderUsesCleanInvoiceNumberAndPaymentHashCustomId(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v1/identity/generate-token*' => Http::response(['client_token' => 'client-token'], 200),
            '*/v2/checkout/orders*' => function ($request) use ($payment_hash) {
                $payload = json_decode($request->body(), true);
                $this->assertSame($this->invoice->number, $payload['purchase_units'][0]['invoice_id']);
                $this->assertSame($payment_hash->hash, $payload['purchase_units'][0]['custom_id']);

                return Http::response(['id' => 'ORDER123', 'status' => 'CREATED'], 201);
            },
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $order_id = $driver->createOrder(['amount_with_fee' => 100]);

        $this->assertSame('ORDER123', $order_id);
    }

    public function testCreateOrderRetriesOnDuplicateInvoiceId(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $attempt = 0;
        $invoice_ids = [];

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders*' => function ($request) use (&$attempt, &$invoice_ids) {
                $attempt++;
                $payload = json_decode($request->body(), true);
                $invoice_ids[] = $payload['purchase_units'][0]['invoice_id'];

                if ($attempt === 1) {
                    return Http::response([
                        'name' => 'UNPROCESSABLE_ENTITY',
                        'details' => [['issue' => 'DUPLICATE_INVOICE_ID', 'description' => 'Duplicate']],
                    ], 422);
                }

                return Http::response(['id' => 'ORDER456', 'status' => 'CREATED'], 201);
            },
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $order_id = $driver->createOrder(['amount_with_fee' => 100]);

        $this->assertSame(2, $attempt);
        $this->assertSame([$this->invoice->number, $this->invoice->number . '-2'], $invoice_ids);
        $this->assertSame('ORDER456', $order_id);
    }

    public static function advancedCardShippingProvider(): array
    {
        return [
            'optional, name only' => [false, 'London', false],
            'required, missing state' => [true, '', false],
            'required, blank state' => [true, '   ', false],
            'required, single-character province' => [true, 'M', true],
            'required, zero' => [true, '0', true],
            'required, complete' => [true, 'London', true],
        ];
    }

    #[DataProvider('advancedCardShippingProvider')]
    public function testAdvancedCardsOnlyDeclaresProvidedShippingWhenSendingAnAddress(bool $required, string $state, bool $has_address): void
    {
        $gateway = $this->buildGateway();
        $gateway->require_shipping_address = $required;
        $this->client->forceFill([
            'state' => '',
            'shipping_address1' => '10 Downing Street',
            'shipping_city' => 'London',
            'shipping_state' => $state,
            'shipping_postal_code' => 'SW1A 2AA',
            'shipping_country_id' => 826,
        ])->saveQuietly();

        Http::preventStrayRequests();
        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600]),
            '*/v2/checkout/orders' => function ($request) use ($has_address, $state) {
                $shipping = $request['purchase_units'][0]['shipping'] ?? [];
                $card = $request['payment_source']['card'];
                $this->assertSame($has_address, isset($shipping['address']));
                $this->assertSame($has_address ? $state : null, $shipping['address']['admin_area_1'] ?? null);
                $this->assertSame($has_address ? 'SET_PROVIDED_ADDRESS' : null, $card['experience_context']['shipping_preference'] ?? null);

                return Http::response(['id' => 'ORDER123', 'status' => 'CREATED'], 201);
            },
        ]);

        $driver = $gateway->driver($this->client->fresh())->setPaymentHash($this->buildPaymentHash())->setPaymentMethod(GatewayType::PAYPAL_ADVANCED_CARDS);
        $this->assertSame('ORDER123', $driver->createOrder(['amount_with_fee' => 100]));
    }

    public function testVaultOrdersKeepExistingShippingWhenTheCountyIsBlank(): void
    {
        $gateway = $this->buildGateway();
        $gateway->require_shipping_address = true;
        $this->client->forceFill([
            'state' => '',
            'shipping_address1' => '10 Downing Street',
            'shipping_city' => 'London',
            'shipping_state' => '',
            'shipping_postal_code' => 'SW1A 2AA',
            'shipping_country_id' => 826,
        ])->saveQuietly();

        Http::preventStrayRequests();
        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600]),
            '*/v2/checkout/orders' => Http::response(['id' => 'ORDER123'], 201),
        ]);

        $driver = $gateway->driver($this->client->fresh())->setPaymentHash($this->buildPaymentHash())->setPaymentMethod(GatewayType::PAYPAL_ADVANCED_CARDS);
        $driver->createOrder(['amount_with_fee' => 100, 'payment_source' => ['card' => ['vault_id' => 'stored-card']]]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/checkout/orders')
            && $request['purchase_units'][0]['shipping']['address']['postal_code'] === 'SW1A 2AA'
            && $request['purchase_units'][0]['shipping']['address']['country_code'] === 'GB');
    }

    public function testRequiredShippingStillBlocksCaptureWhenTheAddressIsIncomplete(): void
    {
        $gateway = $this->buildGateway();
        $gateway->require_shipping_address = true;
        $this->client->forceFill(['state' => '', 'shipping_state' => ''])->saveQuietly();
        $payment_hash = $this->buildPaymentHash();
        Http::preventStrayRequests();
        Http::fake(['*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600])]);

        $driver = $gateway->driver($this->client->fresh())->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL_ADVANCED_CARDS);
        $response = $driver->processPaymentResponse(request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER-SHIPPING']),
            'gateway_type_id' => GatewayType::PAYPAL_ADVANCED_CARDS,
            'payment_hash' => $payment_hash->hash,
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['edit_shipping']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/capture'));
    }

    public static function shippingResponseProvider(): array
    {
        return [
            'address accepted' => [204, null, null, 'capture'],
            'update failed' => [500, null, null, 'error'],
            'missing order status' => [422, null, null, 'unverified'],
            'order lookup timed out' => [422, 'timeout', null, 'unverified'],
            'order lookup unavailable' => [422, 'unavailable', null, 'unverified'],
            'order completed' => [422, 'COMPLETED', '78701', 'unverified', 'COMPLETED'],
            'order voided' => [422, 'VOIDED', '78701', 'unverified'],
            'awaiting approval' => [422, 'CREATED', '78701', 'unverified'],
            'capture pending' => [422, 'APPROVED', '78701', 'unverified', 'PENDING'],
            'address absent' => [422, 'APPROVED', null, 'edit'],
            'different address' => [422, 'APPROVED', '78702', 'edit'],
            'address already approved' => [422, 'APPROVED', '78701', 'capture'],
        ];
    }

    #[DataProvider('shippingResponseProvider')]
    public function testShippingCollectedAfterOrderCreationIsAddedBeforeCapture(int $status, ?string $order_status, ?string $postal_code, string $expected, ?string $capture_status = null): void
    {
        $cg = $this->buildGateway();
        $cg->require_shipping_address = true;
        $payment_hash = $this->buildPaymentHash();
        $this->client->forceFill(['shipping_country_id' => null, 'country_id' => null])->saveQuietly();
        $driver = $cg->driver($this->client->fresh())->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $this->assertNull($driver->getShippingAddress());

        $this->client->forceFill([
            'shipping_address1' => '100 Main Street',
            'shipping_address2' => '',
            'shipping_city' => 'Austin',
            'shipping_state' => 'TX',
            'shipping_postal_code' => '78701',
            'shipping_country_id' => 840,
        ])->saveQuietly();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600]),
            '*/v2/checkout/orders/ORDER-SHIPPING' => function ($request) use ($status, $order_status, $postal_code, $capture_status) {
                if ($request->method() === 'PATCH') {
                    return Http::response(['message' => 'Invalid address'], $status);
                }

                $this->assertSame('GET', $request->method());
                $this->assertSame(422, $status);
                if ($order_status === 'timeout') {
                    return Http::failedConnection()($request);
                }
                if ($order_status === 'unavailable') {
                    return Http::response([], 503);
                }

                return Http::response([
                    'status' => $order_status,
                    'purchase_units' => [[
                        'payments' => ['captures' => $capture_status ? [['status' => $capture_status]] : []],
                        'shipping' => ['address' => $postal_code ? [
                            'country_code' => 'US',
                            'postal_code' => $postal_code,
                            'admin_area_1' => 'TX',
                            'admin_area_2' => 'Austin',
                            'address_line_1' => '100 Main Street',
                        ] : null],
                    ]],
                ]);
            },
            '*/v2/checkout/orders/ORDER-SHIPPING/capture' => Http::response([
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'payments' => ['captures' => [[
                        'id' => 'CAPTURE-SHIPPING',
                        'status' => 'COMPLETED',
                        'amount' => ['value' => '100.00'],
                    ]]],
                ]],
            ]),
        ]);

        $driver = $cg->driver($this->client->fresh())->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $response = $driver->processPaymentResponse(request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER-SHIPPING']),
            'gateway_type_id' => GatewayType::PAYPAL,
            'payment_hash' => $payment_hash->hash,
        ]));

        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && $request[0]['op'] === 'add'
            && $request[0]['path'] === "/purchase_units/@reference_id=='default'/shipping/address"
            && $request[0]['value']['postal_code'] === '78701');

        $this->assertSame($expected === 'edit' ? 'ORDER-SHIPPING' : null, $payment_hash->fresh()->data->rejected_shipping_order ?? null);

        if ($expected !== 'capture') {
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame($expected === 'edit', $response->getData(true)['edit_shipping'] ?? false);
            if ($expected === 'unverified') {
                $this->assertSame(ctrans('texts.unable_to_retrieve_payment'), $response->getData(true)['message']);
            }
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/capture'));
        } else {
            $this->assertSame(200, $response->getStatusCode());
            Http::assertSent(fn ($request) => str_ends_with($request->url(), '/capture'));
        }
    }

    public function testCorrectingRejectedShippingRequiresFreshApprovalForTheSameAmount(): void
    {
        $gateway = $this->buildGateway();
        $gateway->require_shipping_address = true;
        $payment_hash = $this->buildPaymentHash()->withData('orderID', 'ORIGINAL');
        $this->client->forceFill([
            'shipping_address1' => '123 Wellington St', 'shipping_city' => 'Ottawa', 'shipping_state' => 'ON',
            'shipping_postal_code' => 'K1A 0AX', 'shipping_country_id' => 124,
        ])->saveQuietly();

        Http::preventStrayRequests();
        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600]),
            '*/v2/checkout/orders/ORIGINAL' => Http::sequence()
                ->push(['message' => 'Invalid address'], 422)
                ->push(['status' => 'APPROVED']),
            '*/v2/checkout/orders' => Http::response(['id' => 'CORRECTED'], 201),
        ]);

        $driver = $gateway->driver($this->client->fresh())->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);
        $refresh = Request::create('/', 'POST', ['refresh_shipping_order' => true, 'amount_with_fee' => 1]);
        $approval = Request::create('/', 'POST', ['gateway_response' => json_encode(['orderID' => 'ORIGINAL'])]);

        $this->assertSame(400, $driver->processPaymentResponse($refresh)->getStatusCode());
        $this->assertTrue($driver->processPaymentResponse($approval)->getData(true)['edit_shipping']);
        $this->client->update(['shipping_postal_code' => 'K1A 0A9']);

        $driver = $gateway->driver($this->client->fresh())->setPaymentHash($payment_hash->fresh())->setPaymentMethod(GatewayType::PAYPAL);
        $this->assertSame(['orderID' => 'CORRECTED'], $driver->processPaymentResponse($refresh)->getData(true));
        $this->assertSame('CORRECTED', $payment_hash->fresh()->data->orderID);
        $this->assertSame(400, $driver->processPaymentResponse($refresh)->getStatusCode());
        $this->assertSame(400, $driver->processPaymentResponse($approval)->getStatusCode());

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/checkout/orders')
            && $request['purchase_units'][0]['amount']['value'] === '100.00'
            && $request['purchase_units'][0]['shipping']['address']['postal_code'] === 'K1A 0A9');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/capture'));
    }

    public function testProcessPaymentResponseReturnsPayPalErrorForNonDuplicate422(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER789']);
        $payment_hash->save();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER789/capture*' => Http::response([
                'name' => 'UNPROCESSABLE_ENTITY',
                'details' => [['issue' => 'AMOUNT_MISMATCH', 'description' => 'Amount mismatch detected']],
            ], 422),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER789']),
            'gateway_type_id' => GatewayType::PAYPAL,
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Amount mismatch detected', $response->getData(true)['message']);
    }

    public function testProcessPaymentResponseRescuesDuplicateInvoiceIdOnCapture(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER999']);
        $payment_hash->save();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER999' => Http::response(['id' => 'ORDER999', 'status' => 'APPROVED'], 200),
            '*/v2/checkout/orders/ORDER999/capture*' => Http::sequence()
                ->push([
                    'name' => 'UNPROCESSABLE_ENTITY',
                    'details' => [['issue' => 'DUPLICATE_INVOICE_ID', 'description' => 'Duplicate invoice id']],
                ], 422)
                ->push([
                    'id' => 'ORDER999',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => [
                            'captures' => [[
                                'id' => 'CAPTURE123',
                                'status' => 'COMPLETED',
                                'amount' => ['value' => '100.00'],
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER999']),
            'gateway_type_id' => GatewayType::PAYPAL,
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayHasKey('redirect', $response->getData(true));
    }

    public function testProcessPaymentResponseRescuesDuplicateInvoiceIdWithNumericSuffixOnCapture(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER999']);
        $payment_hash->save();

        $patched_invoice_id = null;

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER999' => function ($request) use (&$patched_invoice_id) {
                if ($request->method() === 'PATCH') {
                    $payload = json_decode($request->body(), true);
                    $patched_invoice_id = $payload[0]['value'] ?? null;

                    return Http::response(['id' => 'ORDER999', 'status' => 'APPROVED'], 200);
                }

                return Http::response(['id' => 'ORDER999', 'status' => 'APPROVED'], 200);
            },
            '*/v2/checkout/orders/ORDER999/capture*' => Http::sequence()
                ->push([
                    'name' => 'UNPROCESSABLE_ENTITY',
                    'details' => [['issue' => 'DUPLICATE_INVOICE_ID', 'description' => 'Duplicate invoice id']],
                ], 422)
                ->push([
                    'id' => 'ORDER999',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => [
                            'captures' => [[
                                'id' => 'CAPTURE123',
                                'status' => 'COMPLETED',
                                'amount' => ['value' => '100.00'],
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash)->setPaymentMethod(GatewayType::PAYPAL);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER999']),
            'gateway_type_id' => GatewayType::PAYPAL,
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->invoice->number . '-2', $patched_invoice_id);
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function gatewayTypeProvider(): array
    {
        return [
            'paypal' => [GatewayType::PAYPAL, PaymentType::PAYPAL],
            'venmo' => [GatewayType::VENMO, PaymentType::VENMO],
            'pay_later' => [GatewayType::PAYLATER, PaymentType::PAY_LATER],
            'advanced_cards' => [GatewayType::PAYPAL_ADVANCED_CARDS, PaymentType::CREDIT_CARD_OTHER],
        ];
    }

    #[DataProvider('gatewayTypeProvider')]
    public function testProcessPaymentResponsePersistsGatewayTypeIdOnPayment(int $gateway_type_id, int $payment_type_id): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER-GT']);
        $payment_hash->save();

        $capture_id = 'CAPTURE-' . $gateway_type_id;

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER-GT/capture*' => Http::response([
                'id' => 'ORDER-GT',
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'payments' => [
                        'captures' => [[
                            'id' => $capture_id,
                            'status' => 'COMPLETED',
                            'amount' => ['value' => '100.00'],
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER-GT']),
            'gateway_type_id' => $gateway_type_id,
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(200, $response->getStatusCode());

        $payment = Payment::where('transaction_reference', $capture_id)->firstOrFail();

        $this->assertSame($gateway_type_id, $payment->gateway_type_id);
        $this->assertSame($payment_type_id, $payment->type_id);
    }

    public function testProcessPaymentResponseResolvesGatewayTypeIdFromRequestWithoutDriverHydration(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER-VENMO']);
        $payment_hash->save();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER-VENMO/capture*' => Http::response([
                'id' => 'ORDER-VENMO',
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE-VENMO',
                            'status' => 'COMPLETED',
                            'amount' => ['value' => '100.00'],
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER-VENMO']),
            'gateway_type_id' => GatewayType::VENMO,
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(200, $response->getStatusCode());

        $payment = Payment::where('transaction_reference', 'CAPTURE-VENMO')->firstOrFail();

        $this->assertSame(GatewayType::VENMO, $payment->gateway_type_id);
        $this->assertSame(PaymentType::VENMO, $payment->type_id);
    }

    public function testProcessPaymentResponseInfersAdvancedCardsGatewayTypeFromCaptureResponse(): void
    {
        $cg = $this->buildGateway();
        $payment_hash = $this->buildPaymentHash();
        $payment_hash->data = array_merge((array) $payment_hash->data, ['orderID' => 'ORDER-CARD']);
        $payment_hash->save();

        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'abc123', 'expires_in' => 3600], 200),
            '*/v2/checkout/orders/ORDER-CARD/capture*' => Http::response([
                'id' => 'ORDER-CARD',
                'status' => 'COMPLETED',
                'payment_source' => [
                    'card' => [
                        'last_digits' => '1111',
                        'brand' => 'VISA',
                    ],
                ],
                'purchase_units' => [[
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE-CARD',
                            'status' => 'COMPLETED',
                            'amount' => ['value' => '100.00'],
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $driver = $cg->driver($this->client)->setPaymentHash($payment_hash);

        $request = request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER-CARD']),
            'payment_hash' => $payment_hash->hash,
        ]);

        $response = $driver->processPaymentResponse($request);

        $this->assertSame(200, $response->getStatusCode());

        $payment = Payment::where('transaction_reference', 'CAPTURE-CARD')->firstOrFail();

        $this->assertSame(GatewayType::CREDIT_CARD, $payment->gateway_type_id);
        $this->assertSame(PaymentType::CREDIT_CARD_OTHER, $payment->type_id);
    }

    public function testGatewayTypesSuppressesLegacyCardWhenAdvancedCardsEnabled(): void
    {
        $cg = $this->buildGateway();

        $fees_and_limits = new stdClass();
        $fees_and_limits->{1} = new FeesAndLimits();
        $fees_and_limits->{3} = new FeesAndLimits();
        $fees_and_limits->{29} = new FeesAndLimits();
        $cg->fees_and_limits = $fees_and_limits;
        $cg->save();

        $driver = $cg->driver($this->client);
        $types = $driver->gatewayTypes();

        $this->assertContains(GatewayType::PAYPAL, $types);
        $this->assertContains(GatewayType::PAYPAL_ADVANCED_CARDS, $types);
        $this->assertNotContains(GatewayType::CREDIT_CARD, $types);
    }

}
