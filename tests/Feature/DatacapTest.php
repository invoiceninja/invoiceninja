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

namespace Tests\Feature;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\PaymentFailedMailer;
use App\Mail\Gateways\DatacapAchConfirmation;
use App\Models\ClientGatewayToken;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Datacap\ACH;
use App\PaymentDrivers\Datacap\CreditCard;
use App\PaymentDrivers\DatacapPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

class DatacapTest extends TestCase
{
    use MockAccountData;
    use DatabaseTransactions;

    private const GATEWAY_KEY = 'tq9wq0j7rqslkmivchq1tgsqnrebr3qm';

    private CompanyGateway $company_gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        Http::preventStrayRequests();

        $this->company_gateway = $this->createCompanyGateway();
    }

    private function createCompanyGateway(array $overrides = []): CompanyGateway
    {
        $config = array_merge([
            'ecommerceMid' => 'ECOM_MID',
            'achMid' => 'ACH_MID',
            'apiKey' => 'API_KEY',
            'achTokenKey' => 'ACH_TOKEN_KEY',
            'achApiKey' => 'ACH_API_KEY',
            'tokenKey' => 'TOKEN_KEY',
            'testMode' => true,
        ], $overrides);

        $company_gateway = new CompanyGateway();
        $company_gateway->company_id = $this->company->id;
        $company_gateway->user_id = $this->user->id;
        $company_gateway->gateway_key = self::GATEWAY_KEY;
        $company_gateway->config = encrypt(json_encode($config));
        $company_gateway->fees_and_limits = '';
        $company_gateway->save();

        return $company_gateway;
    }

    private function driver(): DatacapPaymentDriver
    {
        return $this->company_gateway->driver($this->client);
    }

    private function paymentHash(float $amount = 100.00): PaymentHash
    {
        return PaymentHash::create([
            'hash' => Str::random(32),
            'data' => (object) [
                'amount_with_fee' => $amount,
                'invoices' => [(object) ['invoice_id' => $this->invoice->hashed_id, 'amount' => $amount]],
            ],
            'fee_total' => 0,
            'fee_invoice_id' => $this->invoice->id,
        ]);
    }

    private function gatewayToken(int $gateway_type_id, string $token, array $meta = []): ClientGatewayToken
    {
        $cgt = new ClientGatewayToken();
        $cgt->company_id = $this->company->id;
        $cgt->client_id = $this->client->id;
        $cgt->company_gateway_id = $this->company_gateway->id;
        $cgt->gateway_type_id = $gateway_type_id;
        $cgt->token = $token;
        $cgt->meta = (object) $meta;
        $cgt->save();

        return $cgt;
    }

    private function payment(int $gateway_type_id, array $meta = []): Payment
    {
        $payment = Payment::factory()->create([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'user_id' => $this->user->id,
            'company_gateway_id' => $this->company_gateway->id,
            'gateway_type_id' => $gateway_type_id,
            'transaction_reference' => 'q-ORIGINAL',
            'amount' => 50,
            'status_id' => Payment::STATUS_COMPLETED,
        ]);

        $payment->meta = $meta ? (object) $meta : null;
        $payment->save();

        return $payment;
    }

    private function basicAuth(string $mid, string $key = 'API_KEY'): string
    {
        return 'Basic ' . base64_encode($mid . ':' . $key);
    }

    public function testGatewayIsRegistered(): void
    {
        $gateway = Gateway::find(70);

        $this->assertSame(self::GATEWAY_KEY, $gateway->key);
        $this->assertSame('Datacap', $gateway->provider);
        $this->assertObjectNotHasProperty('apiKey', json_decode($gateway->fields));
        $this->assertSame(332, (new CompanyGateway())->gateway_consts[self::GATEWAY_KEY]);
        $this->assertSame(332, DatacapPaymentDriver::SYSTEM_LOG_TYPE);
    }

    public function testGatewayTypesDependOnAchMid(): void
    {
        $this->assertSame([GatewayType::CREDIT_CARD, GatewayType::BANK_TRANSFER], $this->driver()->gatewayTypes());

        $this->company_gateway = $this->createCompanyGateway(['achMid' => '']);

        $this->assertSame([GatewayType::CREDIT_CARD], $this->driver()->gatewayTypes());
    }

    public function testSetPaymentMethod(): void
    {
        $this->assertInstanceOf(CreditCard::class, $this->driver()->setPaymentMethod(GatewayType::CREDIT_CARD)->payment_method);
        $this->assertInstanceOf(ACH::class, $this->driver()->setPaymentMethod(GatewayType::BANK_TRANSFER)->payment_method);
    }

    public function testTokenScriptUrlsFollowTestMode(): void
    {
        $this->assertSame('https://token-cert.dcap.com/v1/client', $this->driver()->cardTokenScriptUrl());
        $this->assertSame('https://token-cert.dcap.com/v1/client/clientACHToken', $this->driver()->achTokenScriptUrl());

        $this->company_gateway = $this->createCompanyGateway(['testMode' => false]);

        $this->assertSame('https://token.dcap.com/v1/client', $this->driver()->cardTokenScriptUrl());
        $this->assertSame('https://token.dcap.com/v1/client/clientACHToken', $this->driver()->achTokenScriptUrl());
    }

    public function testPaymentFormsRequireHttps(): void
    {
        $passes = function (string $url): bool {
            $this->app->instance('request', \Illuminate\Http\Request::create($url));

            try {
                $this->driver()->requireSecureContext();

                return true;
            } catch (PaymentFailed $e) {
                $this->assertSame(ctrans('texts.datacap_https_required'), $e->getMessage());

                return false;
            }
        };

        $this->assertFalse($passes('http://portal.example.com/client/invoices'));
        $this->assertTrue($passes('https://portal.example.com/client/invoices'));
        $this->assertTrue($passes('http://localhost/client/invoices'));
        $this->assertTrue($passes('http://127.0.0.1/client/invoices'));

        $this->app->instance('request', \Illuminate\Http\Request::create('http://portal.example.com/client/invoices'));

        foreach ([fn () => $this->driver()->authorizeView([]), fn () => $this->driver()->processPaymentView([]), fn () => $this->driver()->processPaymentViewData([])] as $view) {
            try {
                $view();
                $this->fail('An insecure page rendered a Datacap payment form.');
            } catch (PaymentFailed $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
    }

    public function testInvoiceNumberIsAtMostEightDigits(): void
    {
        $payment_hash = $this->paymentHash();
        $payment_hash->id = 123456789;

        $this->assertSame('23456789', $this->driver()->invoiceNumber($payment_hash));
        $this->assertMatchesRegularExpression('/^\d{8}$/', $this->driver()->invoiceNumber());
    }

    public function testBrandMapping(): void
    {
        $driver = $this->driver();

        $this->assertSame(PaymentType::VISA, $driver->paymentTypeFromBrand('VISA'));
        $this->assertSame(PaymentType::MASTERCARD, $driver->paymentTypeFromBrand('M/C'));
        $this->assertSame(PaymentType::AMERICAN_EXPRESS, $driver->paymentTypeFromBrand('AMEX'));
        $this->assertSame(PaymentType::DISCOVER, $driver->paymentTypeFromBrand('DCVR'));
        $this->assertSame(PaymentType::CREDIT_CARD_OTHER, $driver->paymentTypeFromBrand(null));
    }

    public function testSavedCardLabelShowsBrandAndLastFour(): void
    {
        $driver = $this->driver();

        $this->assertSame('Visa **** 0043', $driver->cardLabel((object) ['brand' => 'VISA', 'last4' => '0043', 'exp_month' => '12', 'exp_year' => '2026']));
        $this->assertSame('Mastercard **** 4444', $driver->cardLabel((object) ['brand' => 'M/C', 'last4' => '4444']));
        $this->assertSame('Credit Card **** 1111', $driver->cardLabel((object) ['brand' => 'OTHER', 'last4' => '1111']));
    }

    public function testCardTokenBillingSendsCardOnFileDataAndStoresTheNextValue(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/credit/sale' => Http::response([
            'Status' => 'Approved',
            'RefNo' => 'q-SALE',
            'Brand' => 'VISA',
            'Token' => 'DC4:NEXT_TOKEN',
            'RecurringData' => 'NEXT_RECURRING',
        ])]);

        $payment_hash = $this->paymentHash(100);
        $cgt = $this->gatewayToken(GatewayType::CREDIT_CARD, 'DC4:SAVED', ['brand' => 'VISA', 'last4' => '0043', 'recurring_data' => 'PREVIOUS']);

        $payment = $this->driver()->tokenBilling($cgt, $payment_hash);

        Http::assertSent(fn (Request $request) => $request['Token'] === 'DC4:SAVED'
            && $request['Amount'] === '100.00'
            && $request['PartialAuth'] === 'Disallow'
            && $request['RecurringData'] === 'PREVIOUS'
            && preg_match('/^\d{1,8}$/', $request['InvoiceNo'])
            && $request->header('Authorization')[0] === $this->basicAuth('ECOM_MID'));

        $this->assertSame(Payment::STATUS_COMPLETED, $payment->status_id);
        $this->assertSame(PaymentType::VISA, $payment->type_id);
        $this->assertSame('q-SALE', $payment->transaction_reference);
        $this->assertSame('DC4:NEXT_TOKEN', $payment->meta->token);
        $this->assertSame('NEXT_RECURRING', $cgt->fresh()->meta->recurring_data);
    }

    public function testAchTokenBillingUsesTheAchCredentialsAndSecCode(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/ach/authorize' => Http::response(['Status' => 'Approved', 'RefNo' => 'q-ACH', 'Token' => 'DC4:ACH'])]);

        $cgt = $this->gatewayToken(GatewayType::BANK_TRANSFER, 'DC4:ACH_SAVED', ['company_name' => 'Acme LLC', 'account_type' => 'Savings', 'last4' => '3412']);

        $payment = $this->driver()->tokenBilling($cgt, $this->paymentHash(25));

        Http::assertSent(fn (Request $request) => $request['FullName'] === 'Acme LLC'
            && ! isset($request['CustFirstName'])
            && $request['AcctType'] === 'Savings'
            && $request['StandardEntryClassCode'] === 'CCD'
            && $request['SingleOrRecurring'] === 'Recurring'
            && ! isset($request['EntryClass'])
            && $request->header('Authorization')[0] === $this->basicAuth('ACH_MID', 'ACH_API_KEY'));

        $this->assertSame(PaymentType::ACH, $payment->type_id);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->status_id);
    }

    public function testPersonalAccountsAreSentAsWebNeverPpd(): void
    {
        $this->assertSame(['StandardEntryClassCode' => 'WEB', 'SingleOrRecurring' => 'Single'], ACH::secCode((object) ['first_name' => 'Ada'], false));
        $this->assertSame(['StandardEntryClassCode' => 'WEB', 'SingleOrRecurring' => 'Recurring'], ACH::secCode((object) ['company_name' => null], true));
        $this->assertSame(['StandardEntryClassCode' => 'CCD', 'SingleOrRecurring' => 'Single'], ACH::secCode((object) ['company_name' => 'Acme LLC'], false));
    }

    public function testDeclinedTokenBillingThrowsAndCreatesNoPayment(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/credit/sale' => Http::response(['ResponseOrigin' => 'Processor', 'Status' => 'Declined', 'Message' => 'DECLINED'], 200)]);

        $payments_before = Payment::count();

        try {
            $this->driver()->tokenBilling($this->gatewayToken(GatewayType::CREDIT_CARD, 'DC4:SAVED'), $this->paymentHash());
            $this->fail('Expected PaymentFailed');
        } catch (PaymentFailed $e) {
            $this->assertSame('DECLINED', $e->getMessage());
        }

        $this->assertSame($payments_before, Payment::count());
    }

    public function testTechnicalErrorsAreNotShownToTheCustomer(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/credit/sale' => Http::response(['ResponseOrigin' => 'Server', 'Status' => 'Error', 'Message' => "Invalid Field - 'SingleOrRecurring'"], 400)]);

        try {
            $this->driver()->tokenBilling($this->gatewayToken(GatewayType::CREDIT_CARD, 'DC4:SAVED'), $this->paymentHash());
            $this->fail('Expected PaymentFailed');
        } catch (PaymentFailed $e) {
            $this->assertSame(ctrans('texts.payment_error'), $e->getMessage());
        }
    }

    public function testOutageMailGoesOutForChargesOnlyAndHidesTechnicalDetails(): void
    {
        Bus::fake([PaymentFailedMailer::class]);
        Http::fake(['pay-cert.dcap.com/*' => Http::failedConnection('cURL error 28')]);

        try {
            $this->driver()->tokenBilling($this->gatewayToken(GatewayType::CREDIT_CARD, 'DC4:SAVED'), $this->paymentHash());
            $this->fail('Expected PaymentFailed');
        } catch (PaymentFailed) {
            Bus::assertDispatched(PaymentFailedMailer::class, fn (PaymentFailedMailer $job) => $job->payment_hash !== null && $job->error === ctrans('texts.payment_error'));
        }

        Bus::fake([PaymentFailedMailer::class]);

        try {
            $this->driver()->refund($this->payment(GatewayType::CREDIT_CARD, ['token' => 'DC4:SALE']), 10);
            $this->fail('Expected PaymentFailed');
        } catch (PaymentFailed) {
            Bus::assertNotDispatched(PaymentFailedMailer::class);
        }
    }

    public function testCardRefundIsLinkedToTheOriginalSale(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/credit/return/q-ORIGINAL' => Http::response(['Status' => 'Approved', 'RefNo' => 'q-RETURN'])]);

        $result = $this->driver()->refund($this->payment(GatewayType::CREDIT_CARD, ['token' => 'DC4:SALE_TOKEN']), 12.5);

        Http::assertSent(fn (Request $request) => $request['Token'] === 'DC4:SALE_TOKEN' && $request['Amount'] === '12.50');

        $this->assertTrue($result['success']);
        $this->assertSame('q-RETURN', $result['transaction_reference']);
    }

    public function testAchRefundSendsTheAccountHolder(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/ach/return/q-ORIGINAL' => Http::response(['Status' => 'Approved', 'RefNo' => 'q-ACH_RETURN'])]);

        $result = $this->driver()->refund($this->payment(GatewayType::BANK_TRANSFER, ['token' => 'DC4:ACH', 'first_name' => 'Jane', 'last_name' => 'Doe']), 50);

        Http::assertSent(fn (Request $request) => $request['CustFirstName'] === 'Jane' && $request['CustLastName'] === 'Doe');

        $this->assertTrue($result['success']);
    }

    public function testFailedRefundReturnsTheGatewayMessage(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['Status' => 'Error', 'Message' => 'Return exceeds original'], 400)]);

        $result = $this->driver()->refund($this->payment(GatewayType::CREDIT_CARD, ['token' => 'DC4:SALE_TOKEN']), 500);

        $this->assertFalse($result['success']);
        $this->assertSame('Return exceeds original', $result['description']);
    }

    public function testRefundWithoutStoredTokenDoesNotCallDatacap(): void
    {
        Http::fake();

        $result = $this->driver()->refund($this->payment(GatewayType::CREDIT_CARD), 10);

        Http::assertNothingSent();
        $this->assertFalse($result['success']);
    }

    public function testHealthCheckIsOkWhenEveryConfiguredKeyIsAccepted(): void
    {
        Http::fake(['pay-cert.dcap.com/v2/Admin/BatchSummary' => Http::response(['Status' => 'Error', 'ReturnCode' => '004044', 'Message' => 'No Transactions Found.'], 400)]);

        $this->assertSame('ok', $this->driver()->auth());

        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === $this->basicAuth('ECOM_MID'));
        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === $this->basicAuth('ACH_MID', 'ACH_API_KEY'));
    }

    public function testAchKeyIsVerifiedByTheTStreamTypeAnswer(): void
    {
        $tstream = ['ResponseOrigin' => 'Server', 'Status' => 'Error', 'ReturnCode' => '100221', 'Message' => 'Invalid Field - TStream Type.'];

        Http::fake(['pay-cert.dcap.com/*' => Http::sequence()
            ->push($tstream, 400)
            ->push(['ResponseOrigin' => 'DSILogicEngine', 'Status' => 'Error', 'ReturnCode' => '002760', 'Message' => 'Invalid ApiKey presented'], 400)
            ->push($tstream, 400)]);

        $this->assertSame(DatacapPaymentDriver::KEY_VERIFIED, $this->driver()->verifyApiKey(DatacapPaymentDriver::ACH)['status']);
        $this->assertSame(DatacapPaymentDriver::KEY_REJECTED, $this->driver()->verifyApiKey(DatacapPaymentDriver::ACH)['status']);

        // Card MIDs do support batch summary, so the same answer there is a real failure.
        $this->assertSame(DatacapPaymentDriver::KEY_REJECTED, $this->driver()->verifyApiKey(DatacapPaymentDriver::CREDIT)['status']);
    }

    public function testHealthCheckNamesEachKeysResult(): void
    {
        Http::fake(fn (Request $request) => $request->header('Authorization')[0] === $this->basicAuth('ACH_MID', 'ACH_API_KEY')
            ? Http::response(['Status' => 'Error', 'ReturnCode' => '002500', 'Message' => 'Merchant Id Not Found.'], 400)
            : Http::response(['Status' => 'Success', 'ReturnCode' => '000000'], 200));

        $message = $this->driver()->auth();

        $this->assertSame('Credit Card API key verified, ACH API key rejected by Datacap (Merchant Id Not Found)', $message);
        $this->assertStringNotContainsString(':', $message);
        $this->assertStringNotContainsString('.', $message);
    }

    public function testHealthCheckSkipsAchWhenItIsNotConfigured(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['ReturnCode' => '004044'], 400)]);

        $this->company_gateway = $this->createCompanyGateway(['achMid' => '', 'apiKey' => '']);

        $this->assertSame('Credit Card API key not set', $this->driver()->auth());
        Http::assertNothingSent();
    }

    public function testKeyVerificationReflectsDatacapsAnswer(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::sequence()
            ->push(['Status' => 'Success', 'ReturnCode' => '000000'], 200)
            ->push(['Status' => 'Error', 'ReturnCode' => '004044', 'Message' => 'No Transactions Found.'], 400)
            ->push(['Status' => 'Error', 'ReturnCode' => '002500', 'Message' => 'Merchant Id Not Found'], 400)
            ->push(['Status' => 'Error', 'ReturnCode' => '002760', 'Message' => 'Invalid ApiKey presented'], 400)
            ->push(['Status' => 'Error', 'ReturnCode' => '100201', 'Message' => 'Invalid Field - Transaction Type'], 400)
            ->push('', 401)
            ->push('', 503)]);

        $status = fn (string $channel) => $this->driver()->verifyApiKey($channel)['status'];

        $this->assertSame(DatacapPaymentDriver::KEY_VERIFIED, $status(DatacapPaymentDriver::ACH));
        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === $this->basicAuth('ACH_MID', 'ACH_API_KEY'));

        $this->assertSame(DatacapPaymentDriver::KEY_VERIFIED, $status(DatacapPaymentDriver::CREDIT));
        $this->assertSame(['status' => DatacapPaymentDriver::KEY_REJECTED, 'reason' => 'Merchant Id Not Found'], $this->driver()->verifyApiKey(DatacapPaymentDriver::ACH));
        $this->assertSame(DatacapPaymentDriver::KEY_REJECTED, $status(DatacapPaymentDriver::CREDIT));
        $this->assertSame(DatacapPaymentDriver::KEY_REJECTED, $status(DatacapPaymentDriver::ACH));
        $this->assertSame(['status' => DatacapPaymentDriver::KEY_REJECTED, 'reason' => 'HTTP 401'], $this->driver()->verifyApiKey(DatacapPaymentDriver::CREDIT));
        $this->assertSame(DatacapPaymentDriver::KEY_UNKNOWN, $status(DatacapPaymentDriver::CREDIT));

        $this->company_gateway = $this->createCompanyGateway(['achApiKey' => '']);
        $this->assertSame(DatacapPaymentDriver::KEY_MISSING, $status(DatacapPaymentDriver::ACH));
    }

    public function testEachMidAcquiresItsOwnApiKey(): void
    {
        Http::fake(fn (Request $request) => Http::response(['Status' => 'Success', 'Message' => 'Success', 'ApiKey' => $request->header('Authorization')[0] === 'ACH_MID' ? 'NEW_ACH_KEY' : 'NEW_CARD_KEY']));

        $result = $this->driver()->acquireInitialApiKey(DatacapPaymentDriver::ACH);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === 'ACH_MID' && $request['PayAPIPublicKey'] === 'ACH_TOKEN_KEY');

        $this->assertTrue($result['success']);
        $this->assertStringNotContainsString('NEW_', json_encode($result));
        $this->assertSame('NEW_ACH_KEY', $this->company_gateway->fresh()->getConfigField('achApiKey'));
        $this->assertSame('API_KEY', $this->company_gateway->fresh()->getConfigField('apiKey'));

        $this->driver()->acquireInitialApiKey(DatacapPaymentDriver::CREDIT);

        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === 'ECOM_MID' && $request['PayAPIPublicKey'] === 'TOKEN_KEY');
        $this->assertSame('NEW_CARD_KEY', $this->company_gateway->fresh()->getConfigField('apiKey'));
        $this->assertSame('NEW_ACH_KEY', $this->company_gateway->fresh()->getConfigField('achApiKey'));
    }

    public function testRotationUsesTheCurrentKeyOfThatMid(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['Status' => 'Success', 'ApiKey' => 'ROTATED_ACH_KEY'])]);

        $this->driver()->rotateApiKey(DatacapPaymentDriver::ACH);

        Http::assertSent(fn (Request $request) => $request->header('Authorization')[0] === $this->basicAuth('ACH_MID', 'ACH_API_KEY') && $request['PayAPIPublicKey'] === 'ACH_TOKEN_KEY');
        $this->assertSame('ROTATED_ACH_KEY', $this->company_gateway->fresh()->getConfigField('achApiKey'));
        $this->assertSame('API_KEY', $this->company_gateway->fresh()->getConfigField('apiKey'));
    }

    public function testAchRequiresItsOwnMidAndTokenKey(): void
    {
        $this->company_gateway = $this->createCompanyGateway(['achTokenKey' => '']);

        $this->assertFalse($this->driver()->achEnabled());
        $this->assertSame([GatewayType::CREDIT_CARD], $this->driver()->gatewayTypes());

        $this->company_gateway = $this->createCompanyGateway();

        $this->assertTrue($this->driver()->achEnabled());
        $this->assertSame('ACH_TOKEN_KEY', $this->driver()->tokenKey(DatacapPaymentDriver::ACH));
    }

    public function testFailedKeyAcquisitionKeepsTheExistingKey(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['Status' => 'Error', 'Message' => 'Already acquired'], 400)]);

        $result = $this->driver()->rotateApiKey();

        $this->assertFalse($result['success']);
        $this->assertSame('Already acquired', $result['message']);
        $this->assertSame('API_KEY', $this->company_gateway->fresh()->getConfigField('apiKey'));
    }

    public function testAchAuthorizationTextNamesTheMerchantAndDate(): void
    {
        $driver = $this->driver()->setPaymentMethod(GatewayType::BANK_TRANSFER)->setPaymentHash($this->paymentHash());

        $text = $driver->payment_method->paymentData([])['ach_authorization'];

        $this->assertStringContainsString($this->company->present()->name(), $text);
        $this->assertStringNotContainsString(':date', $text);
        $this->assertStringNotContainsString(':company', $text);
        $this->assertStringNotContainsString(':contact', $text);
    }

    public function testAchRevocationUsesTheCompanyEmailAndPhone(): void
    {
        $settings = $this->company->settings;
        $settings->email = 'billing@example.com';
        $settings->phone = '555-0100';
        $this->company->settings = $settings;
        $this->company->save();

        $ach = $this->driver()->setPaymentMethod(GatewayType::BANK_TRANSFER)->payment_method;

        $this->assertStringContainsString('billing@example.com', $ach->authorizationText());
        $this->assertStringContainsString('555-0100', $ach->authorizationText());

        $settings->email = '';
        $settings->phone = '';
        $this->company->settings = $settings;
        $this->company->save();
        $this->client->refresh();

        $ach = $this->driver()->setPaymentMethod(GatewayType::BANK_TRANSFER)->payment_method;

        $this->assertSame(ctrans('texts.datacap_ach_revoke_writing'), $ach->revocationContact());
    }

    public function testAchPaymentKeepsProofOfAuthorizationAndSendsTheConfirmation(): void
    {
        Bus::fake([NinjaMailerJob::class]);
        Http::fake(['pay-cert.dcap.com/v2/ach/authorize' => Http::response(['Status' => 'Approved', 'RefNo' => 'q-ACH', 'Token' => 'DC4:ACH'])]);

        $cgt = $this->gatewayToken(GatewayType::BANK_TRANSFER, 'DC4:SAVED', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'account_type' => 'Checking', 'last4' => '1118']);

        $driver = $this->driver()->setPaymentMethod(GatewayType::BANK_TRANSFER)->setPaymentHash($this->paymentHash(25));

        $request = PaymentResponseRequest::create('/', 'POST', ['token' => $cgt->hashed_id]);

        $driver->payment_method->paymentResponse($request);

        $payment = Payment::where('transaction_reference', 'q-ACH')->firstOrFail();

        $this->assertSame('WEB', $payment->meta->authorization->sec_code);
        $this->assertNotEmpty($payment->meta->authorization->ip);
        $this->assertNotEmpty($payment->meta->authorization->timestamp);
        $this->assertSame($driver->payment_method->authorizationText(), $payment->meta->authorization->text);

        Bus::assertDispatched(NinjaMailerJob::class, fn (NinjaMailerJob $job) => $job->nmo->mailable instanceof DatacapAchConfirmation);
    }

    public function testSystemLogNeverContainsTokensOrKeys(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['Status' => 'Success', 'ApiKey' => 'SECRET_KEY', 'Token' => 'DC4:SECRET'])]);

        $this->driver()->acquireInitialApiKey();

        $log = SystemLog::where('company_id', $this->company->id)->where('type_id', SystemLog::TYPE_DATACAP)->latest('id')->first();

        $this->assertStringNotContainsString('SECRET_KEY', json_encode($log->log));
        $this->assertStringNotContainsString('DC4:SECRET', json_encode($log->log));
    }

    public function testApiKeyEndpointsRequireADatacapGateway(): void
    {
        Http::fake(['pay-cert.dcap.com/*' => Http::response(['Status' => 'Success', 'ApiKey' => 'NEW_API_KEY'])]);

        $headers = ['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token];

        $url = fn (string $action) => "/api/v1/company_gateways/{$this->company_gateway->hashed_id}/datacap/{$action}";

        $this->withHeaders($headers)->postJson($url('acquire_initial_key'), ['channel' => 'credit'])
            ->assertOk()
            ->assertJsonMissing(['ApiKey' => 'NEW_API_KEY']);

        $this->assertSame('ACH_API_KEY', $this->company_gateway->fresh()->getConfigField('achApiKey'));

        $this->withHeaders($headers)->postJson($url('set_key'), ['channel' => 'ach', 'api_key' => 'MANUAL_ACH_KEY'])->assertOk();

        $this->assertSame('NEW_API_KEY', $this->company_gateway->fresh()->getConfigField('apiKey'));
        $this->assertSame('MANUAL_ACH_KEY', $this->company_gateway->fresh()->getConfigField('achApiKey'));

        $this->withHeaders($headers)->postJson($url('set_key'), ['channel' => 'ach'])->assertStatus(422);
        $this->withHeaders($headers)->postJson($url('set_key'), ['channel' => 'bogus', 'api_key' => 'X'])->assertStatus(422);

        $this->company_gateway->setConfigField('achTokenKey', '');
        $this->company_gateway->save();

        $this->withHeaders($headers)->postJson($url('rotate_key'), ['channel' => 'ach'])->assertStatus(400);

        $other_gateway = $this->createCompanyGateway();
        $other_gateway->gateway_key = 'd14dd26a37cecc30fdd65700bfb55b23';
        $other_gateway->save();

        $this->withHeaders($headers)
            ->postJson("/api/v1/company_gateways/{$other_gateway->hashed_id}/datacap/set_key", ['api_key' => 'X'])
            ->assertStatus(400);
    }
}
