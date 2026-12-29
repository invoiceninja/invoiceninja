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

namespace Tests\Feature\ClientPortal;

use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Services\ClientPortal\InstantPayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\MockAccountData;
use Tests\TestCase;

class InstantPaymentContactTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testMissingContactEmailDoesNotWipeStoredEmail(): void
    {
        $contact = $this->client->contacts()->where('is_primary', true)->first();
        $contact->email = 'keep-me@example.org';
        $contact->first_name = 'Original';
        $contact->last_name = 'Name';
        $contact->save();

        $this->actingAs($contact, 'contact');

        $request = Request::create('/client/payments/process', 'POST', [
            'company_gateway_id' => 1,
            'payment_method_id' => 1,
            'payable_invoices' => [],
            'contact_first_name' => '',
            'contact_last_name' => '',
            'contact_email' => '',
        ]);

        (new InstantPayment($request))->run();

        $contact->refresh();

        $this->assertSame('keep-me@example.org', $contact->email);
        $this->assertSame('Original', $contact->first_name);
        $this->assertSame('Name', $contact->last_name);
    }

    public function testInvalidContactEmailDoesNotOverwriteStoredEmail(): void
    {
        $contact = $this->client->contacts()->where('is_primary', true)->first();
        $contact->email = 'keep-me@example.org';
        $contact->save();

        $this->actingAs($contact, 'contact');

        $request = Request::create('/client/payments/process', 'POST', [
            'company_gateway_id' => 1,
            'payment_method_id' => 1,
            'payable_invoices' => [],
            'contact_email' => 'not-an-email',
        ]);

        (new InstantPayment($request))->run();

        $this->assertSame('keep-me@example.org', $contact->fresh()->email);
    }

    public function testCreditCheckoutDefaultsShippingFromSavedBillingWithoutChangingContactDetails(): void
    {
        $this->client->forceFill([
            'city' => 'Sydney',
            'postal_code' => '2000',
            'shipping_city' => '',
            'shipping_postal_code' => '',
        ])->saveQuietly();
        $this->actingAs($this->contact->fresh(), 'contact');
        $details = $this->contact->only('first_name', 'last_name', 'email');

        $request = Request::create('/client/payments/process', 'POST', [
            'company_gateway_id' => CompanyGateway::GATEWAY_CREDIT,
            'payment_method_id' => GatewayType::CREDIT,
            'payable_invoices' => [['invoice_id' => $this->invoice->hashed_id, 'amount' => $this->invoice->balance]],
            'contact_email' => 'new@merchant.invalid',
            'contact_first_name' => 'Updated',
            'contact_last_name' => 'Person',
        ]);

        $view = (new InstantPayment($request))->run();

        $this->assertSame('portal.ninja2020.gateways.credit.index', $view->name());
        $this->assertNotEmpty($view->getData()['payment_hash']);
        $this->assertSame($details, $this->contact->fresh()->only('first_name', 'last_name', 'email'));
        $this->assertSame('Sydney', $this->client->fresh()->shipping_city);
        $this->assertSame('2000', $this->client->fresh()->shipping_postal_code);
    }

    public function testShippingDefaultsApplyBeforeInvoiceValidationAndPreserveExistingValues(): void
    {
        $this->client->forceFill([
            'city' => 'Sydney',
            'postal_code' => '2000',
            'shipping_city' => 'Melbourne',
            'shipping_postal_code' => '1',
        ])->saveQuietly();
        $this->actingAs($this->contact->fresh(), 'contact');

        $request = Request::create('/client/payments/process', 'POST', ['payable_invoices' => []]);
        (new InstantPayment($request))->run();

        $this->assertSame('Melbourne', $this->client->fresh()->shipping_city);
        $this->assertSame('2000', $this->client->fresh()->shipping_postal_code);
    }

    public function testPaymentSubmissionDoesNotUpdateContactOrClientDetails(): void
    {
        $contact = $this->client->contacts()->where('is_primary', true)->first();
        $contact->email = 'old@example.org';
        $contact->first_name = 'Original';
        $contact->last_name = 'Name';
        $contact->save();
        $this->client->forceFill([
            'city' => '',
            'postal_code' => '',
            'shipping_city' => '',
            'shipping_postal_code' => '',
        ])->saveQuietly();

        $this->actingAs($contact, 'contact');

        $request = Request::create('/client/payments/process', 'POST', [
            'company_gateway_id' => 1,
            'payment_method_id' => 1,
            'payable_invoices' => [],
            'contact_email' => 'new@example.org',
            'contact_first_name' => 'Updated',
            'contact_last_name' => 'Person',
            'client_city' => 'Sydney',
            'client_postal_code' => '2000',
        ]);

        (new InstantPayment($request))->run();

        $contact->refresh();

        $this->assertSame('old@example.org', $contact->email);
        $this->assertSame('Original', $contact->first_name);
        $this->assertSame('Name', $contact->last_name);
        $this->assertSame('', $contact->client->city);
        $this->assertSame('', $contact->client->postal_code);
        $this->assertSame('', $contact->client->shipping_city);
        $this->assertSame('', $contact->client->shipping_postal_code);
    }
}
