<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Payments;

use App\Models\Invoice;
use App\Models\Payment;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Tests\MockUnitData;
use Tests\TestCase;

/**
 *
 */
class UnappliedPaymentRefundTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockUnitData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        $this->withoutExceptionHandling();

        $this->withoutMiddleware(
            ThrottleRequests::class
        );
    }

    public function testUnappliedPaymentRefund()
    {
        $data = [
            'amount' => 1000,
            'client_id' => $this->client->hashed_id,
            'invoices' => [
            ],
            'date' => '2020/12/12',

        ];

        $response = null;

        try {
            $response = $this->withHeaders([
                'X-API-SECRET' => config('ninja.api_secret'),
                'X-API-TOKEN' => $this->token,
            ])->post('/api/v1/payments', $data);
        } catch (ValidationException $e) {
            $message = json_decode($e->validator->getMessageBag(), 1);
            $this->assertNotNull($message);
        }

        if ($response) {
            $arr = $response->json();
            $response->assertStatus(200);

            $this->assertEquals(1000, $this->client->fresh()->paid_to_date);

            $payment_id = $arr['data']['id'];

            $this->assertEquals(1000, $arr['data']['amount']);

            $payment = Payment::whereId($this->decodePrimaryKey($payment_id))->first();

            $data = [
                'id' => $this->encodePrimaryKey($payment->id),
                'amount' => 500,
                'date' => '2020/12/12',
            ];

            try {
                $response = $this->withHeaders([
                    'X-API-SECRET' => config('ninja.api_secret'),
                    'X-API-TOKEN' => $this->token,
                ])->post('/api/v1/payments/refund', $data);
            } catch (ValidationException $e) {
                $message = json_decode($e->validator->getMessageBag(), 1);
                $this->assertNotNull($message);
            }

            $response->assertStatus(200);

            $this->assertEquals(500, $this->client->fresh()->paid_to_date);
        }
    }

    public function testDeletedPaymentCannotBeRefunded()
    {
        $this->withExceptionHandling();
        $headers = $this->apiHeaders();

        $amount = 100;
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'amount' => $amount,
            'balance' => $amount,
            'status_id' => Invoice::STATUS_SENT,
            'paid_to_date' => 0,
        ]);
        $paid_to_date = $this->client->fresh()->paid_to_date;

        $payment_id = $this->withHeaders($headers)->postJson('/api/v1/payments', [
            'amount' => $amount,
            'client_id' => $this->client->hashed_id,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $amount]],
            'date' => '2020/12/12',
        ])->assertStatus(200)->json('data.id');

        $this->assertEquals($paid_to_date + $amount, $this->client->fresh()->paid_to_date);

        $this->withHeaders($headers)->deleteJson("/api/v1/payments/{$payment_id}")->assertStatus(200);

        $this->assertEquals($paid_to_date, $this->client->fresh()->paid_to_date);

        $this->withHeaders($headers)->postJson('/api/v1/payments/refund', [
            'id' => $payment_id,
            'amount' => $amount,
            'date' => '2020/12/12',
        ])->assertStatus(422)->assertJsonValidationErrors('id');

        $payment = Payment::withTrashed()->find($this->decodePrimaryKey($payment_id));

        $this->assertEquals($paid_to_date, $this->client->fresh()->paid_to_date);
        $this->assertEquals(0, $payment->refunded);
        $this->assertEquals(Payment::STATUS_CANCELLED, $payment->status_id);
    }

    public function testArchivedPaymentCanBeRefunded()
    {
        $this->withExceptionHandling();
        $headers = $this->apiHeaders();

        $payment_id = $this->withHeaders($headers)->postJson('/api/v1/payments', [
            'amount' => 1000,
            'client_id' => $this->client->hashed_id,
            'date' => '2020/12/12',
        ])->assertStatus(200)->json('data.id');

        $paid_to_date = $this->client->fresh()->paid_to_date;

        $this->withHeaders($headers)->postJson('/api/v1/payments/bulk', [
            'action' => 'archive',
            'ids' => [$payment_id],
        ])->assertStatus(200);

        $this->withHeaders($headers)->postJson('/api/v1/payments/refund', [
            'id' => $payment_id,
            'amount' => 400,
            'date' => '2020/12/12',
        ])->assertStatus(200);

        $this->assertEquals($paid_to_date - 400, $this->client->fresh()->paid_to_date);
    }

    private function apiHeaders(): array
    {
        return [
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ];
    }
}
