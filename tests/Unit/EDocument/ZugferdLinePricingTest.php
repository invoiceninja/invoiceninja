<?php

namespace Tests\Unit\EDocument;

use App\DataMapper\InvoiceItem;
use App\Models\Invoice;
use App\Services\EDocument\Standards\ZugferdEDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class ZugferdLinePricingTest extends TestCase
{
    #[DataProvider('linePricingScenarios')]
    public function testLinePricing(
        array $item_attributes,
        array $expected_pricing,
        bool $uses_inclusive_taxes = false,
    ): void {
        $invoice = (new ReflectionClass(Invoice::class))->newInstanceWithoutConstructor();
        $invoice->setRawAttributes(['uses_inclusive_taxes' => $uses_inclusive_taxes]);
        $item = new InvoiceItem();

        foreach (array_merge(['cost' => 100, 'quantity' => 0.333333, 'line_total' => 33.33], $item_attributes) as $key => $value) {
            $item->{$key} = $value;
        }

        $original_item = clone $item;
        $exporter = new ZugferdEDocument($invoice);
        $pricing = (new ReflectionMethod($exporter, 'resolveLinePricing'))->invoke($exporter, $item);

        $this->assertSame([
            'price_amount' => $expected_pricing[0],
            'price_base_quantity' => $expected_pricing[1],
            'allowance_amount' => $expected_pricing[2],
            'line_total' => $expected_pricing[3],
        ], $pricing);
        $this->assertEquals($original_item, $item);
    }

    public static function linePricingScenarios(): iterable
    {
        foreach ([
            [0.333333, 33.33],
            [0.166667, 16.67],
            [0.083333, 8.33],
            [0.666667, 66.67],
            [1.5, 150.0],
            [3.326389, 332.64],
        ] as [$quantity, $line_total]) {
            yield "quantity {$quantity}" => [
                ['quantity' => $quantity, 'line_total' => $line_total],
                [100.0, null, 0.0, $line_total],
            ];
            yield "negative quantity {$quantity}" => [
                ['quantity' => -$quantity, 'line_total' => -$line_total],
                [100.0, null, 0.0, -$line_total],
            ];
        }

        yield 'high precision cost requires a base quantity' => [
            ['cost' => 0.123456, 'quantity' => 1000, 'line_total' => 123.46],
            [123.46, 1000.0, 0.0, 123.46],
        ];
        yield 'negative quantity keeps the fallback price positive' => [
            ['cost' => 0.123456, 'quantity' => -1000, 'line_total' => -123.46],
            [123.46, 1000.0, 0.0, -123.46],
        ];
        yield 'fractional base quantity' => [
            ['cost' => 0.123456, 'quantity' => 3.326389, 'line_total' => 0.41],
            [0.41, 3.326389, 0.0, 0.41],
        ];
        yield 'negative fractional base quantity' => [
            ['cost' => 0.123456, 'quantity' => -3.326389, 'line_total' => -0.41],
            [0.41, 3.326389, 0.0, -0.41],
        ];
        yield 'rounded high precision cost reconciles' => [
            ['cost' => 100.004],
            [100.0, null, 0.0, 33.33],
        ];
        yield 'fixed discount' => [
            ['discount' => 3.33, 'is_amount_discount' => true, 'line_total' => 30.0],
            [100.0, null, 3.33, 30.0],
        ];
        yield 'percentage discount' => [
            ['discount' => 10, 'is_amount_discount' => false, 'line_total' => 30.0],
            [100.0, null, 3.33, 30.0],
        ];
        yield 'fully discounted' => [
            ['discount' => 100, 'is_amount_discount' => false, 'line_total' => 0.0],
            [100.0, null, 33.33, 0.0],
        ];
        yield 'zero quantity' => [
            ['quantity' => 0, 'line_total' => 0.0],
            [0.0, null, 0.0, 0.0],
        ];
        yield 'zero cost' => [
            ['cost' => 0, 'line_total' => 0.0],
            [0.0, null, 0.0, 0.0],
        ];
        yield 'nonzero cost with a zero rounded line total' => [
            ['cost' => 0.01, 'line_total' => 0.0],
            [0.01, null, 0.0, 0.0],
        ];
        yield 'inclusive VAT keeps the calculated net price' => [
            ['cost' => 119, 'line_total' => 39.67, 'tax_rate1' => 19],
            [100.02, null, 0.0, 33.34],
            true,
        ];
        yield 'negative quantity with inclusive VAT' => [
            ['cost' => 119, 'quantity' => -0.333333, 'line_total' => -39.67, 'tax_rate1' => 19],
            [100.02, null, 0.0, -33.34],
            true,
        ];
        yield 'inclusive VAT with a line discount' => [
            ['cost' => 119, 'line_total' => 35.70, 'tax_rate1' => 19, 'discount' => 10],
            [100.02, null, 3.34, 30.0],
            true,
        ];
        yield 'inclusive VAT requires a base quantity' => [
            ['cost' => 0.14691264, 'quantity' => 1000, 'line_total' => 146.91, 'tax_rate1' => 19],
            [123.45, 1000.0, 0.0, 123.45],
            true,
        ];
        yield 'negative inclusive VAT fallback keeps the price positive' => [
            ['cost' => 0.14691264, 'quantity' => -1000, 'line_total' => -146.91, 'tax_rate1' => 19],
            [123.45, 1000.0, 0.0, -123.45],
            true,
        ];
        yield 'inclusive zero tax retains existing price calculation' => [
            [],
            [99.99, null, 0.0, 33.33],
            true,
        ];
    }
}
