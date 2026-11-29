<?php

namespace Tests\Unit\PaymentDrivers\Stripe;

use App\PaymentDrivers\Stripe\Utilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StripeAmountConversionTest extends TestCase
{
    public static function amounts(): array
    {
        $cases = [
            'HUF seeded precision' => ['HUF', 0, 50000, 5000000],
            'HUF fractional charge' => ['HUF', 0, 50000.25, 5000025],
            'HUF corrected display precision' => ['HUF', 2, 50000, 5000000],
            'HUF ignores another display precision' => ['HUF', 3, 50000, 5000000],
            'ISK large charge' => ['ISK', 0, 100000, 10000000],
            'ISK previously rejected charge' => ['ISK', 0, 1990, 199000],
            'PKR seeded precision' => ['PKR', 0, 100000, 10000000],
            'PKR decimal string' => ['PKR', 0, '100000.25', 10000025],
            'UGX seeded precision' => ['UGX', 2, 1000000, 100000000],
            'UGX zero display precision' => ['UGX', 0, 1990, 199000],
            'ISK computed whole amount' => ['ISK', 0, array_sum([10.1, 0.7, 0.2]), 1100],
            'UGX computed whole amount' => ['UGX', 2, array_sum([10.1, 0.7, 0.2]), 1100],
            'USD control' => ['USD', 2, 10.29, 1029],
            'EUR control' => ['EUR', 2, 500, 50000],
            'TWD fractional charge control' => ['TWD', 2, 10.45, 1045],
            'KWD existing scale control' => ['KWD', 3, 1.23, 1230],
        ];

        foreach (['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'] as $code) {
            $cases[$code . ' zero-decimal control'] = [$code, 2, 5000, 5000];
        }

        return $cases;
    }

    #[DataProvider('amounts')]
    public function testOutboundAmount(string $code, int $precision, mixed $major, int $minor): void
    {
        $helper = new class { use Utilities; };

        $this->assertEquals($minor, $helper->convertToStripeAmount($major, $precision, (object) ['code' => $code]));
    }

    #[DataProvider('amounts')]
    public function testInboundAmount(string $code, int $precision, mixed $major, int $minor): void
    {
        $helper = new class { use Utilities; };

        // Explicit provider units catch the shared error that round-trip tests miss.
        $this->assertEqualsWithDelta((float) $major, $helper->convertFromStripeAmount($minor, $precision, (object) ['code' => $code]), 0.0000001);
    }

    public static function fractionalAmounts(): array
    {
        return [
            ['ISK', 1990.5, 199050], ['UGX', 1990.5, 199050],
            ['ISK', '1990.50', 199050], ['UGX', '1990.50', 199050],
        ];
    }

    #[DataProvider('fractionalAmounts')]
    public function testFractionalAmountsAreNotSilentlyRoundedToWholeUnits(string $code, mixed $amount, int $minor): void
    {
        $helper = new class { use Utilities; };

        // Stripe rejects these wire amounts; conversion must not turn them into another payable total.
        $this->assertEquals($minor, $helper->convertToStripeAmount($amount, 2, (object) ['code' => $code]));
    }
}
