<?php

namespace Tests\Unit\PaymentDrivers\Stripe;

use App\Models\Client;
use App\Models\ClientGatewayToken;
use App\Models\Company;
use App\Models\Currency;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\PaymentDrivers\Stripe\Charge;
use App\PaymentDrivers\StripeConnectPaymentDriver;
use App\PaymentDrivers\StripePaymentDriver;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\PaymentIntent;

class ChargeTokenBillingTest extends TestCase
{
    private ClientInterface $previous_http_client;

    private Container $previous_container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous_http_client = ApiRequestor::httpClient();
        $this->previous_container = Container::getInstance();
        Container::setInstance(new Container());
        set_error_handler([new HandleExceptions(), 'handleError']);

        $guard = Mockery::mock(Guard::class);
        $guard->shouldReceive('check')->andReturnFalse();
        $auth = Mockery::mock(Factory::class);
        $auth->shouldReceive('guard')->with('contact')->andReturn($guard);
        app()->instance(Factory::class, $auth);

        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once();
        app()->instance(Dispatcher::class, $dispatcher);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        ApiRequestor::setHttpClient($this->previous_http_client);
        Container::setInstance($this->previous_container);
        Mockery::close();

        parent::tearDown();
    }

    #[DataProvider('successfulCharges')]
    public function testRecordsPaymentDespiteMissingCardDetailsOrLookupFailure(
        string $driver_class,
        ?array $details,
        int $payment_type,
        bool $legacy,
    ): void {
        $currency = new Currency();
        $currency->setRawAttributes(['precision' => 2]);
        $client = Mockery::mock(Client::class)->makePartial();
        $client->setRelation('company', new Company());
        $client->shouldReceive('currency')->andReturn($currency);
        $client->shouldReceive('getCurrencyCode')->andReturn('USD');

        $token = new ClientGatewayToken();
        $token->setRawAttributes([
            'gateway_type_id' => GatewayType::CREDIT_CARD,
            'token' => 'pm_saved',
            'gateway_customer_reference' => 'cus_saved',
            'meta' => '{}',
        ]);

        $payment_hash = Mockery::mock(PaymentHash::class)->makePartial();
        $payment_hash->setRawAttributes(['hash' => 'saved-payment-hash', 'fee_total' => 0, 'data' => '{"amount_with_fee":10}']);
        $payment_hash->shouldReceive('invoices')->andReturn([['amount' => 10]]);
        $payment_hash->shouldReceive('save')->once()->andReturnTrue();

        $charge = ['id' => 'ch_saved', 'object' => 'charge', 'payment_method_details' => $details];
        $intent = PaymentIntent::constructFrom(array_merge([
            'id' => 'pi_saved', 'object' => 'payment_intent', 'status' => 'succeeded',
        ], $legacy ? ['charges' => ['data' => [$charge]]] : ['latest_charge' => 'ch_saved']));

        $payment = Mockery::mock(Payment::class)->makePartial();
        $payment->setRawAttributes(['id' => 42]);
        $payment->shouldReceive('save')->once()->andReturnTrue();

        $driver = Mockery::mock($driver_class)->makePartial();
        $driver->client = $client;
        $driver->stripe_connect_auth = ['api_key' => 'sk_test_charge'];
        if ($driver_class === StripeConnectPaymentDriver::class) {
            $driver->stripe_connect_auth['stripe_account'] = 'acct_saved';
        }
        $driver->shouldReceive('init')->once()->andReturnSelf();
        $driver->shouldReceive('getDescription')->with(false)->andReturn('Saved payment');
        $driver->shouldReceive('convertToStripeAmount')->with(10, 2, $currency)->andReturn(1000);
        $driver->shouldReceive('createPaymentIntent')->once()->with(Mockery::on(
            fn (array $data): bool => $data['payment_method_types'] === ['card', 'link']
                && $data['payment_method'] === 'pm_saved'
                && $data['metadata']['payment_hash'] === 'saved-payment-hash'
                && $data['off_session'] === true
        ))->andReturn($intent);
        $driver->shouldReceive('createPayment')->once()->with([
            'gateway_type_id' => GatewayType::CREDIT_CARD,
            'payment_type' => $payment_type,
            'transaction_reference' => ['ch_saved', 'pi_saved'],
            'amount' => 10,
        ], Payment::STATUS_COMPLETED)->andReturn($payment);

        $http_client = Mockery::mock(ClientInterface::class);
        if (!$legacy) {
            $http_client->shouldReceive('request')->once()->withArgs(
                fn ($method, $url, $headers): bool => $method === 'get'
                    && str_ends_with($url, '/v1/charges/ch_saved')
                    && ($driver_class !== StripeConnectPaymentDriver::class
                        || in_array('Stripe-Account: acct_saved', $headers, true))
            )->andReturnUsing(function () use ($details, $charge): array {
                if ($details === null) {
                    throw new ApiConnectionException('Charge lookup unavailable');
                }

                return [json_encode($charge, JSON_THROW_ON_ERROR), 200, []];
            });
        }
        ApiRequestor::setHttpClient($http_client);

        if ($details === null) {
            $exception_handler = Mockery::mock(ExceptionHandler::class);
            $exception_handler->shouldReceive('report')->once()->with(ApiConnectionException::class);
            app()->instance(ExceptionHandler::class, $exception_handler);
        }

        $this->assertSame($payment, (new Charge($driver))->tokenBilling($token, $payment_hash));
        $this->assertSame(42, $payment_hash->payment_id);
        $this->assertSame($intent->id, $payment_hash->data->payment_intent->id);
    }

    public static function successfulCharges(): iterable
    {
        $link = ['type' => 'link', 'link' => ['country' => 'US', 'funding_source_group' => 'lfsg_000']];

        foreach ([StripePaymentDriver::class, StripeConnectPaymentDriver::class] as $driver_class) {
            foreach ([
                'Link' => [$link, PaymentType::CREDIT_CARD_OTHER, false],
                'Visa' => [['type' => 'card', 'card' => ['brand' => 'visa']], PaymentType::VISA, false],
                'Mastercard' => [['type' => 'card', 'card' => ['brand' => 'mastercard']], PaymentType::MASTERCARD, false],
                'lookup failure' => [null, PaymentType::CREDIT_CARD_OTHER, false],
                'legacy Link' => [$link, PaymentType::CREDIT_CARD_OTHER, true],
                'legacy Visa' => [['type' => 'card', 'card' => ['brand' => 'visa']], PaymentType::VISA, true],
            ] as $name => [$details, $payment_type, $legacy]) {
                yield $driver_class . ' ' . $name => [$driver_class, $details, $payment_type, $legacy];
            }
        }
    }
}
