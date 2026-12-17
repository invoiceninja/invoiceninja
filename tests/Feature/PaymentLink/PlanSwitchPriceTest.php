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

namespace Tests\Feature\PaymentLink;

use App\Factory\InvoiceItemFactory;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\RecurringInvoice;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * A client on a 100.00 plan switches. What was paid is refunded for the days left
 * of the paid cycle, out of the days in that cycle. Unless a test sets other dates,
 * the cycle was paid on 1 October and the switch is on 16 October, so 16 of 31 days
 * are left. Every expected figure is worked out by hand from that.
 */
class PlanSwitchPriceTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private Subscription $plan;

    private RecurringInvoice $plan_recurring;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-16 12:00:00');

        $this->makeTestData();

        // No other credit may lower the price.
        Credit::withTrashed()->where('client_id', $this->client->id)->update(['is_deleted' => true]);

        $this->plan = $this->makePlan(100);

        $this->plan_recurring = RecurringInvoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'subscription_id' => $this->plan->id,
            'frequency_id' => RecurringInvoice::FREQUENCY_MONTHLY,
            'status_id' => RecurringInvoice::STATUS_ACTIVE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{array, array, float, float}> invoice, line item, paid, refund
     */
    public static function lastCycles(): array
    {
        return [
            'no discount' => [[], [], 100, 51.61],
            '20% off the invoice' => [['discount' => 20, 'is_amount_discount' => false], [], 80, 41.29],
            '80% off the invoice' => [['discount' => 80, 'is_amount_discount' => false], [], 20, 10.32],
            '100% off the invoice' => [['discount' => 100, 'is_amount_discount' => false], [], 0, 0],
            '20.00 off the invoice' => [['discount' => 20, 'is_amount_discount' => true], [], 80, 41.29],
            '20.00 off the invoice, plus 10% tax' => [['discount' => 20, 'is_amount_discount' => true], ['tax_name1' => 'GST', 'tax_rate1' => 10], 88, 45.42],
            '10% off two items of 50.00' => [['is_amount_discount' => false], ['quantity' => 2, 'cost' => 50, 'discount' => 10], 90, 46.45],
            '5.00 off two items of 50.00' => [['is_amount_discount' => true], ['quantity' => 2, 'cost' => 50, 'discount' => 5], 95, 49.03],
            '10% off the item and 20% off the invoice' => [['discount' => 20, 'is_amount_discount' => false], ['discount' => 10], 72, 37.16],
        ];
    }

    #[DataProvider('lastCycles')]
    public function testUpgradeRefundsTheUnusedShareOfWhatWasPaid(array $invoice, array $item, float $paid, float $refund): void
    {
        $this->payCycle('2026-08-01');
        $this->payCycle('2026-09-01');
        $this->assertEquals($paid, $this->payCycle('2026-10-01', $invoice, $item)->amount);

        $target = $this->makePlan(200);

        $this->assertEqualsWithDelta(200 - $refund, $this->quote($target), 0.001);
        $this->assertEqualsWithDelta(200 - $refund, $this->changeInvoice($target)->amount, 0.001);
    }

    #[DataProvider('lastCycles')]
    public function testDowngradeCreditsTheUnusedShareOfWhatWasPaid(array $invoice, array $item, float $paid, float $refund): void
    {
        $last_invoice = $this->payCycle('2026-10-01', $invoice, $item);

        $service = $this->makePlan(0)->service();
        $credit = (new \ReflectionMethod($service, 'createCredit'))->invoke($service, $last_invoice, $this->plan, false);

        $this->assertEqualsWithDelta($refund, $credit->amount, 0.001);
    }

    public function testNothingIsRefundedOrAddedWhenTheLastCycleIsOver(): void
    {
        $this->payCycle('2026-08-01');

        $target = $this->makePlan(200);

        $this->assertEqualsWithDelta(200, $this->quote($target), 0.001);
        $this->assertEqualsWithDelta(200, $this->changeInvoice($target)->amount, 0.001);
    }

    /**
     * @return array<string, array{int, string, string, float}> frequency, start of the cycle, now (UTC), refund
     */
    public static function switchDates(): array
    {
        return [
            'first day' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-02-01 12:00:00', 100],
            'last day, 1 of 28 left' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-02-28 12:00:00', 3.57],
            'the day the cycle ends' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-03-01 12:00:00', 0],
            '2 March, the cycle ended on 1 March' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-03-02 12:00:00', 0],
            '13 February, 2 of 31 left' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-01-15', '2026-02-13 12:00:00', 6.45],
            '31 January to 28 February, 14 of 28 left' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-01-31', '2026-02-14 12:00:00', 50],
            'leap year, 15 of 29 left' => [RecurringInvoice::FREQUENCY_MONTHLY, '2028-02-01', '2028-02-15 12:00:00', 51.72],
            'two weeks, 7 of 14 left' => [RecurringInvoice::FREQUENCY_TWO_WEEKS, '2026-03-01', '2026-03-08 12:00:00', 50],
            'three months, 45 of 90 left' => [RecurringInvoice::FREQUENCY_THREE_MONTHS, '2026-01-01', '2026-02-15 12:00:00', 50],
            'a year, 73 of 365 left' => [RecurringInvoice::FREQUENCY_ANNUALLY, '2026-01-01', '2026-10-20 12:00:00', 20],
            'still 28 February for the client, 1 of 28 left' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-03-01 05:00:00', 3.57],
            'still 31 January for the client' => [RecurringInvoice::FREQUENCY_MONTHLY, '2026-02-01', '2026-02-01 05:00:00', 100],
        ];
    }

    #[DataProvider('switchDates')]
    public function testUpgradeRefundsTheDaysLeftOfThePaidCycle(int $frequency, string $date, string $now, float $refund): void
    {
        $this->startCycle($frequency, $date, $now);

        $target = $this->makePlan(200);

        $this->assertEqualsWithDelta(200 - $refund, $this->quote($target), 0.001);
        $this->assertTrue($this->paymentRequired($target));
        $this->assertEqualsWithDelta(200 - $refund, $this->changeInvoice($target)->amount, 0.001);
    }

    #[DataProvider('switchDates')]
    public function testDowngradeCreditsTheDaysLeftOfThePaidCycle(int $frequency, string $date, string $now, float $refund): void
    {
        $this->startCycle($frequency, $date, $now);

        $target = $this->makePlan(0);

        $this->assertEqualsWithDelta(-$refund, $this->quote($target), 0.001);
        $this->assertFalse($this->paymentRequired($target));
        $this->assertEqualsWithDelta($refund, $this->downgrade($target), 0.001);
    }

    public function testCheaperPlanIsPaidByTheCreditOnlyWhileTheCycleRuns(): void
    {
        $target = $this->makePlan(5);

        $this->startCycle(RecurringInvoice::FREQUENCY_MONTHLY, '2026-01-15', '2026-02-13 12:00:00');
        $this->assertFalse($this->paymentRequired($target));

        Carbon::setTestNow('2026-02-15 12:00:00');
        $this->assertTrue($this->paymentRequired($target));
        $this->assertEqualsWithDelta(5, $this->changeInvoice($target)->amount, 0.001);
    }

    public function testDaysComeFromThePaidPlanWhenTheNewPlanHasAnotherFrequency(): void
    {
        $this->startCycle(RecurringInvoice::FREQUENCY_ANNUALLY, '2026-01-01', '2026-10-20 12:00:00');

        $this->assertEqualsWithDelta(20, $this->downgrade($this->makePlan(5)), 0.001);
    }

    public function testACancelledInvoiceIsNotRefunded(): void
    {
        $this->makeCycle('2026-10-01')->service()->markSent()->handleCancellation()->save();

        $target = $this->makePlan(200);

        $this->assertEqualsWithDelta(200, $this->quote($target), 0.001);
        $this->assertEqualsWithDelta(200, $this->changeInvoice($target)->amount, 0.001);
    }

    public function testSecondSwitchOnTheSameDayDoesNotInvoiceANegativeAmount(): void
    {
        $refund = InvoiceItemFactory::create();
        $refund->quantity = 1;
        $refund->cost = -51.61;
        $refund->type_id = '1';
        $refund->product_key = ctrans('texts.refund');

        $last_invoice = $this->makeCycle('2026-10-16', [], ['cost' => 200]);
        $last_invoice->line_items = [...$last_invoice->line_items, $refund];
        $last_invoice = $last_invoice->calc()->getInvoice()->service()->markSent()->markPaid()->save();
        $this->assertEqualsWithDelta(148.39, $last_invoice->amount, 0.001);

        $target = $this->makePlan(150);

        $this->assertEqualsWithDelta(-50, $this->quote($target), 0.001);
        $this->assertFalse($this->paymentRequired($target));
        $this->assertEqualsWithDelta(200, $this->downgrade($target), 0.001);
    }

    private function startCycle(int $frequency, string $date, string $now): void
    {
        Carbon::setTestNow($now);

        $this->plan->update(['frequency_id' => $frequency]);
        $this->plan_recurring->update(['frequency_id' => $frequency]);

        $this->payCycle($date);
    }

    private function quote(Subscription $target): float
    {
        return $this->plan->service()->calculateUpgradePriceV2($this->plan_recurring, $target);
    }

    private function changeInvoice(Subscription $target): Invoice
    {
        return $target->service()->createChangePlanInvoice([
            'recurring_invoice' => $this->plan_recurring,
            'subscription' => $this->plan,
            'target' => $target,
        ]);
    }

    private function paymentRequired(Subscription $target): bool
    {
        return $target->service()->changePlanPaymentCheck([
            'recurring_invoice' => $this->plan_recurring,
            'subscription' => $this->plan,
            'target' => $target,
        ]);
    }

    /**
     * @return float The credit for the old plan
     */
    private function downgrade(Subscription $target): float
    {
        auth()->guard('contact')->login($this->client->contacts()->first());

        $target->service()->createChangePlanCreditV2([
            'recurring_invoice' => $this->plan_recurring,
            'subscription' => $this->plan,
            'target' => $target,
        ]);

        return (float) Credit::query()->where('client_id', $this->client->id)->where('is_deleted', 0)->sum('amount');
    }

    private function makePlan(float $price): Subscription
    {
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'price' => $price,
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
        ]);

        return Subscription::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'price' => $price,
            'recurring_product_ids' => $product->hashed_id,
        ]);
    }

    private function makeCycle(string $date, array $invoice = [], array $item = []): Invoice
    {
        $line_item = InvoiceItemFactory::create();
        $line_item->quantity = 1;
        $line_item->cost = 100;
        $line_item->type_id = '1';

        foreach ($item as $key => $value) {
            $line_item->{$key} = $value;
        }

        $model = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'subscription_id' => $this->plan->id,
            'recurring_id' => $this->plan_recurring->id,
            'date' => $date,
            'line_items' => [$line_item],
            'discount' => 0,
            'is_amount_discount' => true,
            'uses_inclusive_taxes' => false,
            'tax_name1' => '',
            'tax_rate1' => 0,
            'tax_name2' => '',
            'tax_rate2' => 0,
            'tax_name3' => '',
            'tax_rate3' => 0,
            ...$invoice,
        ]);

        return $model->calc()->getInvoice();
    }

    private function payCycle(string $date, array $invoice = [], array $item = []): Invoice
    {
        return $this->makeCycle($date, $invoice, $item)->service()->markSent()->markPaid()->save()->fresh();
    }
}
