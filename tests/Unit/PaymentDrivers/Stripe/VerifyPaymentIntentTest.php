<?php

namespace Tests\Unit\PaymentDrivers\Stripe;

use App\Exceptions\PaymentFailed;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Models\Client;
use App\Models\PaymentHash;
use App\PaymentDrivers\Stripe\CreditCard;
use App\PaymentDrivers\Stripe\SEPA;
use App\PaymentDrivers\StripePaymentDriver;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\UnknownApiErrorException;
use Stripe\PaymentIntent;

class VerifyPaymentIntentTest extends TestCase
{
    private function makeDriver(string $currency_code = 'EUR', int $precision = 2): StripePaymentDriver
    {
        $client = $this->createStub(Client::class);
        $client->method('currency')->willReturn((object) ['code' => $currency_code, 'precision' => $precision]);

        $payment_hash = $this->createPartialMock(PaymentHash::class, ['withData', 'save']);
        $payment_hash->setRawAttributes([
            'hash' => 'checkout_hash',
            'data' => json_encode(['amount_with_fee' => 500, 'stripe_amount' => 1]),
        ]);

        $driver = $this->createPartialMock(StripePaymentDriver::class, [
            'getPaymentIntent', 'init', 'logSuccessfulGatewayResponse', 'createPayment', 'getStripePaymentMethod',
        ]);
        $driver->method('init')->willReturnSelf();
        $driver->client = $client;
        $driver->payment_hash = $payment_hash;

        return $driver;
    }

    private function makeIntent(array $overrides = []): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_replace([
            'id' => 'pi_verified',
            'object' => 'payment_intent',
            'metadata' => ['payment_hash' => 'checkout_hash'],
            'amount' => 50000,
            'currency' => 'eur',
            'status' => 'succeeded',
        ], $overrides));
    }

    private function makeRequest(array $overrides = []): PaymentResponseRequest
    {
        $request = new class extends PaymentResponseRequest {
            public function validate(array $rules): array
            {
                $validator = new Factory(new Translator(new ArrayLoader(), 'en'));

                return $validator->make($this->all(), $rules)->validate();
            }
        };
        $request->initialize([], array_replace([
            'gateway_response' => json_encode(['id' => 'pi_verified', 'status' => 'succeeded', 'amount' => 1]),
            'stripe_amount' => 1,
            'invoices' => [],
            'store_card' => false,
        ], $overrides), [], [], [], ['REQUEST_METHOD' => 'POST']);

        return $request;
    }

    #[DataProvider('verifiedAmounts')]
    public function testAcceptsVerifiedIntentInProviderUnits(string $currency_code, int $precision, int $amount): void
    {
        $driver = $this->makeDriver($currency_code, $precision);
        $payment_intent = $this->makeIntent(['currency' => strtolower($currency_code), 'amount' => $amount]);
        $driver->expects($this->once())->method('getPaymentIntent')->with('pi_verified')->willReturn($payment_intent);
        $driver->payment_hash->expects($this->never())->method('withData');

        $this->assertSame($payment_intent, $driver->verifyPaymentIntent('pi_verified'));
    }

    public static function verifiedAmounts(): array
    {
        return [
            'EUR' => ['EUR', 2, 50000],
            'JPY' => ['JPY', 0, 500],
            'KWD' => ['KWD', 3, 500000],
            'HUF seeded precision' => ['HUF', 0, 50000],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testRejectsMalformedIdBeforeRetrieval(mixed $payment_intent_id): void
    {
        $driver = $this->makeDriver();
        $driver->expects($this->never())->method('getPaymentIntent');

        $this->expectException(PaymentFailed::class);
        $this->expectExceptionCode(400);

        $driver->verifyPaymentIntent($payment_intent_id);
    }

    public static function invalidIds(): array
    {
        return [[null], [''], [[]], [123], [false]];
    }

    #[DataProvider('unverifiedIntents')]
    public function testRejectsUnverifiedIntent(?array $overrides): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn(
            $overrides === null ? null : $this->makeIntent($overrides)
        );
        $driver->payment_hash->expects($this->never())->method('withData');

        $this->expectException(PaymentFailed::class);
        $this->expectExceptionCode(400);

        $driver->verifyPaymentIntent('pi_verified');
    }

    public static function unverifiedIntents(): array
    {
        return [
            'missing intent' => [null],
            'another checkout' => [['metadata' => ['payment_hash' => 'another_checkout']]],
            'missing payment hash' => [['metadata' => []]],
            'underpayment' => [['amount' => 49999]],
            'overpayment' => [['amount' => 50001]],
            'wrong currency' => [['currency' => 'usd']],
            'unconfirmed' => [['status' => 'requires_confirmation']],
            'requires action' => [['status' => 'requires_action']],
            'canceled' => [['status' => 'canceled']],
            'processing requires opt-in' => [['status' => 'processing']],
        ];
    }

    public function testProviderFailurePropagates(): void
    {
        $driver = $this->makeDriver();
        $exception = new ApiConnectionException('Provider unavailable');
        $driver->method('getPaymentIntent')->willThrowException($exception);
        $driver->payment_hash->expects($this->never())->method('withData');

        $this->expectExceptionObject($exception);

        $driver->verifyPaymentIntent('pi_verified');
    }

    public function testSepaUsesVerifiedProcessingIntentInsteadOfBrowserValues(): void
    {
        $driver = $this->makeDriver();
        $payment_intent = $this->makeIntent([
            'status' => 'processing',
            'latest_charge' => 'py_verified',
            'charges' => ['data' => [['id' => 'ch_legacy']]],
        ]);
        $driver->expects($this->once())->method('getPaymentIntent')->with('pi_verified')->willReturn($payment_intent);
        $driver->payment_hash->expects($this->once())->method('withData')->with('stripe_amount', 50000)->willReturnSelf();

        $sepa = $this->createPartialMock(SEPA::class, ['processSuccessfulPayment']);
        $sepa->stripe = $driver;
        $sepa->expects($this->once())->method('processSuccessfulPayment')->with('pi_verified', ['py_verified', 'ch_legacy'])->willReturn('processed');

        $this->assertSame('processed', $sepa->paymentResponse($this->makeRequest()));
        $this->assertSame(500, $driver->payment_hash->amount_with_fee());
    }

    #[DataProvider('unsuccessfulSepaIntents')]
    public function testSepaPreservesUnsuccessfulPaymentHandling(array $overrides): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn($this->makeIntent($overrides));
        $driver->payment_hash->expects($this->never())->method('withData');

        $sepa = $this->createPartialMock(SEPA::class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $sepa->stripe = $driver;
        $sepa->expects($this->never())->method('processSuccessfulPayment');
        $sepa->expects($this->once())->method('processUnsuccessfulPayment')->willReturn('unsuccessful');

        $this->assertSame('unsuccessful', $sepa->paymentResponse($this->makeRequest(['store_card' => true])));
    }

    public static function unsuccessfulSepaIntents(): array
    {
        return [
            'failed debit' => [['status' => 'requires_payment_method']],
            'canceled' => [['status' => 'canceled']],
            'wrong checkout' => [['metadata' => ['payment_hash' => 'another_checkout']]],
            'wrong amount' => [['amount' => 49999]],
            'wrong currency' => [['currency' => 'usd']],
        ];
    }

    private function makeBrowserIntent(array $overrides = []): object
    {
        return (object) array_replace([
            'id' => 'pi_verified',
            'status' => 'succeeded',
            'currency' => 'eur',
            'amount' => 50000,
            'payment_method' => 'pm_browser',
        ], $overrides);
    }

    #[DataProvider('transientFailures')]
    public function testTransientRetrievalFailurePropagates(\Stripe\Exception\ApiErrorException $exception): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $driver->verifyPaymentIntent('pi_verified');
    }

    public static function transientFailures(): array
    {
        return [
            'connection error' => [new ApiConnectionException('Connection unavailable')],
            'rate limit' => [RateLimitException::factory('Rate limited', 429)],
            'server error' => [UnknownApiErrorException::factory('Provider unavailable', 503)],
        ];
    }

    #[DataProvider('permanentFailures')]
    public function testProviderRejectionPropagates(\Stripe\Exception\ApiErrorException $exception): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $driver->verifyPaymentIntent('pi_verified');
    }

    public static function permanentFailures(): array
    {
        return [
            'unknown intent' => [InvalidRequestException::factory('Unknown intent', 404)],
            'invalid request' => [InvalidRequestException::factory('Invalid request', 400)],
            'authentication failure' => [AuthenticationException::factory('Invalid key', 401)],
        ];
    }

    public function testCreditCardUsesProviderValuesWithoutMergingBrowserCheckoutData(): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn($this->makeIntent([
            'payment_method' => 'pm_verified',
            'customer' => 'cus_verified',
            'latest_charge' => 'ch_verified',
        ]));
        $driver->payment_hash->expects($this->once())->method('save')->willReturn(true);

        $credit_card = $this->createPartialMock(CreditCard::class, ['processSuccessfulPayment']);
        $credit_card->stripe = $driver;
        $credit_card->expects($this->once())->method('processSuccessfulPayment')->willReturn('processed');

        $this->assertSame('processed', $credit_card->paymentResponse($this->makeRequest([
            'gateway_response' => json_encode($this->makeBrowserIntent(['amount' => 1, 'currency' => 'usd'])),
            'amount_with_fee' => 1,
            'payment_intent_fallback' => true,
            'store_card' => true,
        ])));
        $data = $driver->payment_hash->data;
        $this->assertSame(500, $data->amount_with_fee);
        $this->assertSame(50000, $data->server_response->amount);
        $this->assertSame('eur', $data->server_response->currency);
        $this->assertSame('pm_verified', $data->server_response->payment_method);
        $this->assertSame('ch_verified', $data->payment_intent->latest_charge);
        $this->assertTrue($data->store_card);
        $this->assertObjectNotHasProperty('payment_intent_fallback', $data);
    }

    public function testCreditCardVerificationFailureUsesUnsuccessfulPath(): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn($this->makeIntent(['currency' => 'usd']));
        $driver->payment_hash->expects($this->never())->method('save');

        $credit_card = $this->createPartialMock(CreditCard::class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $credit_card->stripe = $driver;
        $credit_card->expects($this->never())->method('processSuccessfulPayment');
        $credit_card->expects($this->once())->method('processUnsuccessfulPayment')->willReturn('unsuccessful');

        $this->assertSame('unsuccessful', $credit_card->paymentResponse($this->makeRequest([
            'gateway_response' => json_encode($this->makeBrowserIntent()),
        ])));
    }

    public static function redirectMethods(): array
    {
        $methods = [];

        foreach (['iDeal', 'Bancontact', 'EPS', 'FPX', 'GIROPAY', 'Klarna', 'PRZELEWY24', 'SOFORT'] as $method_name) {
            $methods[$method_name] = ['App\\PaymentDrivers\\Stripe\\' . $method_name];
        }

        return $methods;
    }

    #[DataProvider('redirectMethods')]
    public function testRedirectUsesVerifiedIntentAndIgnoresRequestPaymentData(string $method_class): void
    {
        $driver = $this->makeDriver();
        $driver->expects($this->once())->method('getPaymentIntent')->with('pi_verified')->willReturn($this->makeIntent([
            'latest_charge' => 'py_verified',
            'charges' => ['data' => [['id' => 'ch_legacy']]],
        ]));
        $driver->payment_hash->expects($this->once())->method('withData')->with('stripe_amount', 50000)->willReturnSelf();

        $method = $this->createPartialMock($method_class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $method->stripe = $driver;
        $method->expects($this->once())->method('processSuccessfulPayment')->with('pi_verified', ['py_verified', 'ch_legacy'])->willReturn('processed');
        $method->expects($this->never())->method('processUnsuccessfulPayment');

        $this->assertSame('processed', $method->paymentResponse($this->makeRequest([
            'payment_intent' => 'pi_verified',
            'redirect_status' => 'failed',
            'amount_with_fee' => 1,
            'currency' => 'usd',
        ])));
        $this->assertSame(500, $driver->payment_hash->amount_with_fee());
    }

    #[DataProvider('redirectMethods')]
    public function testRedirectRejectsAnotherCheckoutsIntentWithoutFallback(string $method_class): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn($this->makeIntent(['metadata' => ['payment_hash' => 'another_checkout']]));
        $driver->payment_hash->expects($this->never())->method('withData');

        $method = $this->createPartialMock($method_class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $method->stripe = $driver;
        $method->expects($this->never())->method('processSuccessfulPayment');
        $method->expects($this->once())->method('processUnsuccessfulPayment')->willReturn('unsuccessful');

        $this->assertSame('unsuccessful', $method->paymentResponse($this->makeRequest([
            'payment_intent' => 'pi_verified',
            'redirect_status' => 'succeeded',
        ])));
    }

    #[DataProvider('redirectMethods')]
    public function testRedirectProcessingCannotBecomeCompletedIdealPayment(string $method_class): void
    {
        $driver = $this->makeDriver();
        $driver->method('getPaymentIntent')->willReturn($this->makeIntent(['status' => 'processing']));
        $method = $this->createPartialMock($method_class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $method->stripe = $driver;

        $is_ideal = $method_class === \App\PaymentDrivers\Stripe\iDeal::class;
        $driver->payment_hash->expects($is_ideal ? $this->never() : $this->once())->method('withData')->willReturnSelf();
        $method->expects($is_ideal ? $this->never() : $this->once())->method('processSuccessfulPayment')->willReturn('processed');
        $method->expects($is_ideal ? $this->once() : $this->never())->method('processUnsuccessfulPayment')->willReturn('unsuccessful');

        $this->assertSame($is_ideal ? 'unsuccessful' : 'processed', $method->paymentResponse($this->makeRequest([
            'payment_intent' => 'pi_verified',
            'redirect_status' => 'succeeded',
        ])));
    }

    public static function paymentMethodsAndTransientFailures(): iterable
    {
        $methods = self::redirectMethods() + [
            'CreditCard' => [CreditCard::class],
            'SEPA' => [SEPA::class],
        ];

        foreach ($methods as $method_name => [$method_class]) {
            foreach (self::transientFailures() as $failure_name => [$exception]) {
                yield $method_name . ' ' . $failure_name => [$method_class, $exception];
            }
        }
    }

    #[DataProvider('paymentMethodsAndTransientFailures')]
    public function testRetrievalOutageNeverFinalizesUsingBrowserData(
        string $method_class,
        \Stripe\Exception\ApiErrorException $exception,
    ): void {
        $driver = $this->makeDriver();
        $driver->expects($this->once())->method('getPaymentIntent')->with('pi_verified')->willThrowException($exception);
        $driver->expects($this->never())->method('createPayment');
        $driver->expects($this->never())->method('getStripePaymentMethod');
        $driver->payment_hash->expects($this->never())->method('save');
        $driver->payment_hash->expects($this->never())->method('withData');

        $method = $this->createPartialMock($method_class, ['processSuccessfulPayment', 'processUnsuccessfulPayment']);
        $method->stripe = $driver;
        $method->expects($this->never())->method('processSuccessfulPayment');
        $method->expects($this->never())->method('processUnsuccessfulPayment');

        $this->expectExceptionObject($exception);

        $method->paymentResponse($this->makeRequest([
            'gateway_response' => json_encode($this->makeBrowserIntent()),
            'payment_intent' => 'pi_verified',
            'redirect_status' => 'succeeded',
            'store_card' => true,
        ]));
    }
}
