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

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Company;
use App\Models\RecurringExpense;
use App\Models\RecurringInvoice;
use App\Models\Timezone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The recurring_dates preview of a recurring expense must list the client's
 * send dates one frequency apart, whatever the client's timezone and send time.
 */
class RecurringExpenseDatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Zones without DST, so the offsets do not depend on the real date.
        app()->instance('timezones', collect([
            (new Timezone())->forceFill(['id' => 1, 'name' => 'UTC']),
            (new Timezone())->forceFill(['id' => 2, 'name' => 'America/Phoenix']),
            (new Timezone())->forceFill(['id' => 3, 'name' => 'Asia/Tokyo']),
        ]));
    }

    #[DataProvider('scheduleProvider')]
    public function test_recurring_dates_follow_the_frequency(string $timezone_id, int $send_time, int $frequency_id, array $expected): void
    {
        $client = new Client();
        $client->settings = (object) ['timezone_id' => $timezone_id, 'entity_send_time' => $send_time];
        $client->setRelation('group_settings', null);
        $client->setRelation('company', (new Company())->forceFill([
            'settings' => (object) ['timezone_id' => '1', 'entity_send_time' => 6],
        ]));

        $recurring_expense = new RecurringExpense();
        $recurring_expense->frequency_id = $frequency_id;
        $recurring_expense->remaining_cycles = 4;
        $recurring_expense->status_id = RecurringInvoice::STATUS_ACTIVE;
        $recurring_expense->next_send_date_client = '2026-01-05';
        $recurring_expense->next_send_date = $client->scheduledDateTimeUtc('2026-01-05');
        $recurring_expense->setRelation('client', $client);

        $this->assertSame($expected, array_column($recurring_expense->recurringDates(), 'send_date'));
    }

    public static function scheduleProvider(): array
    {
        $weekly = ['2026-01-05', '2026-01-12', '2026-01-19', '2026-01-26'];
        $six_months = ['2026-01-05', '2026-07-05', '2027-01-05', '2027-07-05'];

        return [
            'weekly, UTC, send time 0' => ['1', 0, RecurringInvoice::FREQUENCY_WEEKLY, $weekly],
            'weekly, Phoenix (UTC-7), send time 6' => ['2', 6, RecurringInvoice::FREQUENCY_WEEKLY, $weekly],
            'weekly, Tokyo (UTC+9), send time 6' => ['3', 6, RecurringInvoice::FREQUENCY_WEEKLY, $weekly],
            'weekly, Phoenix (UTC-7), send time 24' => ['2', 24, RecurringInvoice::FREQUENCY_WEEKLY, $weekly],
            'six months, UTC, send time 0' => ['1', 0, RecurringInvoice::FREQUENCY_SIX_MONTHS, $six_months],
            'six months, Phoenix (UTC-7), send time 6' => ['2', 6, RecurringInvoice::FREQUENCY_SIX_MONTHS, $six_months],
        ];
    }
}
