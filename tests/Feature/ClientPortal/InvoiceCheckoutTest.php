<?php

namespace Tests\Feature\ClientPortal;

use App\DataMapper\FeesAndLimits;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use App\Utils\Number;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

class InvoiceCheckoutTest extends TestCase
{
    use CreatesPayPalGateway;
    use DatabaseTransactions;
    use MockAccountData;

    private CompanyGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->makeTestData();

        $settings = $this->client->settings;
        $settings->payment_flow = 'default';
        $settings->use_credits_payment = 'off';
        $settings->enable_client_portal_password = false;
        $settings->require_invoice_signature = false;
        $settings->client_initiated_payments = true;
        $settings->show_accept_invoice_terms = true;
        $this->client->settings = $settings;
        $this->client->save();

        $this->gateway = $this->createPayPalGateway();

        $this->contact->update(['email' => 'payer@example.org']);
        $this->actingAs($this->contact->fresh(), 'contact');
    }

    public function testBulkPaymentKeepsPartialAndFullAmountsAndOffersAnEligibleGateway(): void
    {
        $invoice = $this->invoice->service()->markSent()->save();
        $invoice->forceFill(['partial' => 5.25])->saveQuietly();
        $second = $invoice->replicate();
        $second->number = 'SECOND';
        $second->partial = 0;
        $second->saveQuietly();

        $response = $this->post(route('client.invoices.bulk'), [
            'action' => 'payment',
            'invoices' => [$invoice->hashed_id, $second->hashed_id, $invoice->hashed_id],
        ]);
        $response->assertOk()
            ->assertViewHas('total', $second->balance + 5.25)
            ->assertSee('data-company-gateway-id="'.$this->gateway->id.'"', false)
            ->assertSee('data-gateway-type-id="'.GatewayType::PAYPAL.'"', false);
        $this->assertEqualsCanonicalizing([$invoice->id, $second->id], $response->viewData('invoices')->modelKeys());
        foreach ($response->viewData('invoices') as $index => $item) {
            $amount = $item->is($invoice) ? 5.25 : $second->balance;
            $response->assertSee('name="payable_invoices['.$index.'][invoice_id]" value="'.$item->hashed_id.'"', false);
            $this->assertMatchesRegularExpression(
                '/name="payable_invoices\['.$index.'\]\[amount\]"\s+value="'.preg_quote(Number::formatValue($amount, $this->client->currency()), '/').'"/',
                $response->getContent()
            );
        }
    }

    public static function prePayments(): array
    {
        return [
            'recurring with terms' => [true, true],
            'recurring without terms' => [true, false],
            'one time with terms' => [false, true],
            'one time without terms' => [false, false],
        ];
    }

    #[DataProvider('prePayments')]
    public function testPrepaymentKeepsAmountTermsAndRecurrenceThroughCheckout(bool $recurring, bool $terms): void
    {
        $settings = $this->client->settings;
        $settings->show_accept_invoice_terms = $terms;
        $this->client->settings = $settings;
        $this->client->save();
        $this->actingAs($this->contact->fresh(), 'contact');

        $response = $this->post(route('client.pre_payments.process'), [
            'notes' => 'Deposit', 'amount' => '123.45', 'minimum_amount' => 1,
            'is_recurring' => $recurring ? 'on' : 'off', 'frequency_id' => 5, 'remaining_cycles' => 8,
        ]);
        $response->assertOk()
            ->assertViewHas('total', 123.45)
            ->assertViewHas('pre_payment', true)
            ->assertViewHas('is_recurring', $recurring)
            ->assertSee('name="show-invoice-terms" content="'.(string) $terms.'"', false)
            ->assertSee('name="pre_payment" value="1"', false)
            ->assertSee('name="is_recurring" value="'.(string) $recurring.'"', false)
            ->assertSee('name="frequency_id" value="5"', false)
            ->assertSee('name="remaining_cycles" value="8"', false)
            ->assertSee('data-company-gateway-id="'.$this->gateway->id.'"', false);
        $invoice = $response->viewData('invoices')->sole();
        $this->assertTrue((bool) $invoice->is_proforma);
        $this->assertSame($terms, (bool) $response->viewData('variables'));
        $response->assertSee('name="payable_invoices[0][invoice_id]" value="'.$invoice->hashed_id.'"', false);
        $this->assertSame(Number::formatValue(123.45, $this->client->currency()), $invoice->balance);
    }

    private function fakeOrders(): void
    {
        Http::fake([
            '*/v1/oauth2/token*' => Http::response(['access_token' => 'test', 'expires_in' => 3600]),
            '*/v1/identity/generate-token' => Http::response(['client_token' => 'test']),
            '*/v2/checkout/orders' => Http::response(['id' => 'ORDER123', 'status' => 'CREATED'], 201),
        ]);
    }

    public function testPayLinkUsesTheInvitedContactAndCreatesOneOrderForThePartialAmount(): void
    {
        $this->fakeOrders();
        $invoice = $this->invoice->service()->markSent()->save();
        $invoice->forceFill(['partial' => 5.25])->saveQuietly();
        auth('contact')->logout();
        $invitation = $invoice->invitations()->where('client_contact_id', $this->contact->id)->firstOrFail();
        $invitation->forceFill(['viewed_date' => now(), 'sent_date' => now()])->saveQuietly();

        $response = $this->get(route('client.pay.invoice', $invitation->key));
        $response->assertOk()->assertViewHas('order_id', 'ORDER123');
        $hash = PaymentHash::where('hash', $response->viewData('payment_hash'))->firstOrFail();
        $this->assertSame($invoice->hashed_id, $hash->data->invoices[0]->invoice_id);
        $this->assertEquals(5.25, $hash->data->amount_with_fee);
        $orders = Http::recorded(fn ($request) => str_ends_with($request->url(), '/checkout/orders'));
        $this->assertCount(1, $orders);
        $this->assertSame('5.25', $orders->first()[0]['purchase_units'][0]['amount']['value']);
        $this->assertSame('payer@example.org', $orders->first()[0]['payment_source']['paypal']['email_address']);
        $this->assertSame($this->contact->id, auth('contact')->id());
    }

    public function testWalletCanStartWithIncompleteDetailsButCannotCaptureWithoutRequiredShipping(): void
    {
        $this->fakeOrders();
        $this->gateway->require_shipping_address = true;
        $this->gateway->save();
        $this->client->forceFill(['city' => '', 'shipping_city' => '', 'country_id' => 840])->saveQuietly();
        $this->client->contacts()->update(['first_name' => '', 'last_name' => '', 'email' => 'placeholder@example.com']);
        $this->actingAs($this->contact->fresh(), 'contact');
        $invoice = $this->invoice->service()->markSent()->save();

        $response = $this->post(route('client.payments.process'), [
            'company_gateway_id' => $this->gateway->id,
            'payment_method_id' => GatewayType::PAYPAL,
            'payable_invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $invoice->balance]],
        ]);
        $response->assertOk()->assertSee('name="client_shipping_city"', false)->assertSee('name="contact_email"', false);
        [$order] = Http::recorded(fn ($request) => str_ends_with($request->url(), '/checkout/orders'))->sole();
        $this->assertArrayNotHasKey('shipping', $order['purchase_units'][0]);
        $this->assertArrayNotHasKey('name', $order['payment_source']['paypal']);
        $this->assertArrayNotHasKey('email_address', $order['payment_source']['paypal']);

        $hash = PaymentHash::where('hash', $response->viewData('payment_hash'))->firstOrFail();
        $driver = $this->gateway->driver($this->client->fresh())->setPaymentHash($hash)->setPaymentMethod(GatewayType::PAYPAL);
        $result = $driver->processPaymentResponse(request()->merge([
            'gateway_response' => json_encode(['orderID' => 'ORDER123']),
            'payment_hash' => $hash->hash,
            'gateway_type_id' => GatewayType::PAYPAL,
        ]));

        $this->assertSame(400, $result->getStatusCode());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/checkout/orders/ORDER123'));
        $this->assertNull($hash->fresh()->payment_id);
    }

    public function testAdvancedCardOrderOnlyDeclaresAProvidedAddressWhenItSendsOne(): void
    {
        $this->fakeOrders();
        $this->gateway->require_shipping_address = true;
        $this->gateway->fees_and_limits = (object) [GatewayType::PAYPAL_ADVANCED_CARDS => new FeesAndLimits()];
        $this->gateway->save();
        $this->client->forceFill([
            'address1' => '10 Downing Street', 'city' => 'London', 'country_id' => 826,
            'postal_code' => 'SW1A 2AA', 'state' => '', 'shipping_state' => '',
        ])->saveQuietly();
        $invoice = $this->invoice->service()->markSent()->save();

        $response = $this->post(route('client.payments.process'), [
            'company_gateway_id' => $this->gateway->id,
            'payment_method_id' => GatewayType::PAYPAL_ADVANCED_CARDS,
            'payable_invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $invoice->balance]],
        ]);
        $response->assertOk()->assertSee('name="client_shipping_state"', false);
        [$order] = Http::recorded(fn ($request) => str_ends_with($request->url(), '/checkout/orders'))->sole();
        $this->assertArrayHasKey('card', $order['payment_source']);
        $preference = $order['payment_source']['card']['experience_context']['shipping_preference'] ?? null;
        $this->assertFalse(
            $preference === 'SET_PROVIDED_ADDRESS' && empty($order['purchase_units'][0]['shipping']['address']),
            'The card order tells PayPal that an address is provided before the buyer can enter it.'
        );
    }
}
