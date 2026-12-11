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

namespace Tests\Unit\PaymentDrivers;

use App\Models\Client;
use App\Models\ClientGatewayToken;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\Timezone;
use App\PaymentDrivers\Rotessa\PaymentMethod;
use App\PaymentDrivers\RotessaPaymentDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * The Rotessa process_date must never be earlier than "today" for the gateway,
 * which validates that the date is not in the past (#13423).
 */
class RotessaProcessDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Zones without DST, so the result does not depend on the real date.
        app()->instance('timezones', collect([
            (new Timezone())->forceFill(['id' => 1, 'name' => 'UTC']),
            (new Timezone())->forceFill(['id' => 2, 'name' => 'America/Phoenix']),
            (new Timezone())->forceFill(['id' => 3, 'name' => 'Asia/Tokyo']),
        ]));

        Bus::fake();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function testNegativeOffsetJustAfterUtcMidnightDoesNotSendYesterday(): void
    {
        // 06:20 UTC on Jan 15 is still 23:20 on Jan 14 in Phoenix (UTC-7).
        $this->travelTo(Carbon::parse('2026-01-15 06:20:00', 'UTC'));

        $this->assertSame('2026-01-15', $this->processDateFor('2'));
    }

    public function testNegativeOffsetDuringTheDayUsesToday(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 20:00:00', 'UTC'));

        $this->assertSame('2026-01-15', $this->processDateFor('2'));
    }

    public function testPositiveOffsetJustBeforeUtcMidnightUsesClientDate(): void
    {
        // 23:30 UTC on Jan 15 is already 08:30 on Jan 16 in Tokyo (UTC+9).
        $this->travelTo(Carbon::parse('2026-01-15 23:30:00', 'UTC'));

        $this->assertSame('2026-01-16', $this->processDateFor('3'));
    }

    private function processDateFor(string $timezone_id): string
    {
        $client = new Client();
        $client->settings = (object) ['timezone_id' => $timezone_id];
        $client->setRelation('group_settings', null);
        $client->setRelation('company', (new Company())->forceFill([
            'settings' => (object) ['timezone_id' => '1'],
        ]));

        $company_gateway = new CompanyGateway();
        $company_gateway->setConfig(['apiKey' => 'test', 'testMode' => true]);

        $driver = Mockery::mock(RotessaPaymentDriver::class, [$company_gateway, $client])->makePartial();
        $driver->shouldReceive('getDescription')->andReturn('Invoice 0001');
        $driver->shouldReceive('createPayment')->andReturn(new Payment());

        $token = new ClientGatewayToken();
        $token->gateway_customer_reference = '123';
        $token->token = '123';
        $token->setRelation('client', $client);

        $payment_hash = new PaymentHash();
        $payment_hash->data = (object) ['amount_with_fee' => 10];

        Http::fake(['*' => Http::response(['id' => 1, 'amount' => 10], 200)]);

        (new PaymentMethod($driver))->tokenBilling($token, $payment_hash);

        $process_date = null;

        Http::assertSent(function (Request $request) use (&$process_date) {
            $process_date = $request->data()['process_date'] ?? null;

            return str_ends_with($request->url(), 'transaction_schedules');
        });

        return $process_date;
    }
}
