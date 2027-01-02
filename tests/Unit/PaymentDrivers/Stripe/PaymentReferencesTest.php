<?php

namespace Tests\Unit\PaymentDrivers\Stripe;

use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\StripePaymentDriver;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentReferencesTest extends TestCase
{
    private Container $previous_container;

    private ?ConnectionResolverInterface $previous_resolver;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous_container = Container::getInstance();
        $this->previous_resolver = Model::getConnectionResolver();
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['ninja' => ['hash_salt' => 'payment-reference-test']]));
        $container->instance(Dispatcher::class, $this->createStub(Dispatcher::class));
        $redirector = $this->createStub(Redirector::class);
        $redirector->method('route')->willReturnCallback(function ($route, $parameters) {
            $payment = new Payment();
            $payment->id = 33;
            $this->assertSame($payment->hashed_id, is_array($parameters) ? $parameters['payment'] : $parameters);

            return new RedirectResponse('/payment');
        });
        $container->instance('redirect', $redirector);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $resolver = new ConnectionResolver(['payment_references' => $this->connection]);
        $resolver->setDefaultConnection('payment_references');
        Model::setConnectionResolver($resolver);
        $this->connection->statement('CREATE TABLE payments (
            id INTEGER PRIMARY KEY, company_id INTEGER, client_id INTEGER,
            transaction_reference TEXT, status_id INTEGER, deleted_at TEXT
        )');
        $this->connection->statement('CREATE TABLE paymentables (
            id INTEGER PRIMARY KEY, payment_id INTEGER, deleted_at TEXT
        )');
    }

    protected function tearDown(): void
    {
        if ($this->previous_resolver) {
            Model::setConnectionResolver($this->previous_resolver);
        } else {
            Model::unsetConnectionResolver();
        }
        Container::setInstance($this->previous_container);

        parent::tearDown();
    }

    public static function paymentMethodsAndReferences(): iterable
    {
        foreach (['SEPA', 'ACSS', 'iDeal', 'Bancontact', 'EPS', 'FPX', 'GIROPAY', 'Klarna', 'PRZELEWY24', 'SOFORT'] as $method_name) {
            foreach (['pi_payment', 'py_payment', 'ch_legacy'] as $reference) {
                foreach ([Payment::STATUS_PENDING, Payment::STATUS_COMPLETED] as $status) {
                    yield "$method_name $reference $status" => ['App\\PaymentDrivers\\Stripe\\' . $method_name, $reference, $status];
                }
            }
        }
    }

    #[DataProvider('paymentMethodsAndReferences')]
    public function testLinkedReferenceReusesPaymentWithoutChangingItsReferenceOrStatus(
        string $method_class,
        string $stored_reference,
        int $status,
    ): void {
        $this->connection->table('payments')->insert([
            'id' => 33, 'company_id' => 11, 'client_id' => 22,
            'transaction_reference' => $stored_reference, 'status_id' => $status,
        ]);
        // The base lookup must retain its existing client boundary.
        $this->connection->table('payments')->insert([
            'id' => 32, 'company_id' => 11, 'client_id' => 23,
            'transaction_reference' => 'py_payment', 'status_id' => $status,
        ]);

        $company = new Company();
        $company->id = 11;
        $client = $this->createPartialMock(Client::class, ['currency']);
        $client->setRawAttributes(['id' => 22, 'company_id' => 11]);
        $client->setRelation('company', $company);
        $client->method('currency')->willReturn((object) ['code' => 'USD', 'precision' => 2]);
        $payment_hash = new PaymentHash();
        $payment_hash->data = ['stripe_amount' => 1000];

        // Exercise the real createPayment() lookup; gateway fees are a separate responsibility.
        $driver = $this->createPartialMock(StripePaymentDriver::class, ['init', 'confirmGatewayFee']);
        $driver->method('init')->willReturnSelf();
        $driver->client = $client;
        $driver->company_gateway = new CompanyGateway();
        $driver->payment_hash = $payment_hash;

        $response = (new $method_class($driver))->processSuccessfulPayment('pi_payment', ['py_payment', 'ch_legacy', null]);

        $this->assertSame('/payment', $response->getTargetUrl());
        $this->assertSame(2, $this->connection->table('payments')->count());
        $payment = Payment::findOrFail(33);
        $this->assertSame($stored_reference, $payment->transaction_reference);
        $this->assertSame($status, $payment->status_id);
    }
}
