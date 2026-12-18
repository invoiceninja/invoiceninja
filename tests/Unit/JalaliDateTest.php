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

use App\Utils\JalaliDate;
use App\Utils\Traits\MakesDates;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JalaliDateTest extends TestCase
{
    use MakesDates;

    public static function knownDates(): array
    {
        return [
            'nowruz 1403'              => ['2024-03-20', [1403, 1, 1]],
            'last day of 1402'         => ['2024-03-19', [1402, 12, 29]],
            'leap day 1403/12/30'      => ['2025-03-20', [1403, 12, 30]],
            'nowruz 1404'              => ['2025-03-21', [1404, 1, 1]],
            'last 31-day month end'    => ['2026-09-22', [1405, 6, 31]],
            'first 30-day month start' => ['2026-09-23', [1405, 7, 1]],
            'gregorian new year'       => ['2027-01-01', [1405, 10, 11]],
            'gregorian leap day'       => ['2028-02-29', [1406, 12, 10]],
            'year 2000'                => ['2000-01-01', [1378, 10, 11]],
        ];
    }

    #[DataProvider('knownDates')]
    public function testFromGregorian(string $gregorian, array $expected): void
    {
        [$y, $m, $d] = array_map('intval', explode('-', $gregorian));

        $this->assertSame($expected, JalaliDate::fromGregorian($y, $m, $d));
    }

    public function testMatchesIcuPersianCalendarForEveryDay(): void
    {
        if (! class_exists(\IntlDateFormatter::class)) {
            $this->markTestSkipped('intl extension not available');
        }

        $icu = new \IntlDateFormatter('en_US@calendar=persian', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', \IntlDateFormatter::TRADITIONAL, 'y-M-d');

        $date = Carbon::create(1950, 1, 1, 12, 0, 0, 'UTC');
        $end = Carbon::create(2100, 12, 31, 12, 0, 0, 'UTC');
        $checked = 0;

        while ($date->lte($end)) {
            $ours = implode('-', JalaliDate::fromGregorian($date->year, $date->month, $date->day));
            $this->assertSame($icu->format($date->getTimestamp()), $ours, "mismatch for {$date->toDateString()}");
            $date->addDay();
            $checked++;
        }

        $this->assertGreaterThan(55000, $checked);
    }

    public function testFormatTokens(): void
    {
        $date = Carbon::parse('2026-12-01 14:05:00', 'UTC');

        $this->assertSame('1405/09/10', JalaliDate::format($date, 'Y-m-d'));
        $this->assertSame('10/09/1405', JalaliDate::format($date, 'd/m/Y'));
        $this->assertSame('10 آذر 1405', JalaliDate::format($date, 'j F Y'));
        $this->assertSame('سه‌شنبه 10 آذر 05', JalaliDate::format($date, 'l j M y'));
        $this->assertSame('1405/9/10 14:05', JalaliDate::format($date, 'Y-n-j H:i'));
        $this->assertSame('Y=1405', JalaliDate::format($date, '\Y=Y'));
    }

    public function testAppliesOnlyToPersian(): void
    {
        $this->assertTrue(JalaliDate::appliesTo('fa'));
        $this->assertTrue(JalaliDate::appliesTo('fa_IR'));
        $this->assertFalse(JalaliDate::appliesTo('en'));
        $this->assertFalse(JalaliDate::appliesTo('fr_CA'));
        $this->assertFalse(JalaliDate::appliesTo(null));
    }

    public function testTranslateDateUsesJalaliForPersianOnly(): void
    {
        $this->assertSame('1405/09/10', $this->translateDate('2026-12-01', 'Y-m-d', 'fa'));
        $this->assertSame('2026-12-01', $this->translateDate('2026-12-01', 'Y-m-d', 'en'));
        $this->assertSame('01. Dezember 2026', $this->translateDate('2026-12-01', 'd. F Y', 'de'));
        $this->assertSame('', $this->translateDate(null, 'Y-m-d', 'fa'));
    }
}
