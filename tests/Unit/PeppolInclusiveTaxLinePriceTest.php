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

use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;
use App\DataMapper\InvoiceItem;
use App\Services\EDocument\Standards\Peppol;
use App\Services\EDocument\Standards\Peppol\PeppolLineBuilder;
use InvoiceNinja\EInvoice\Models\Peppol\AmountType\LineExtensionAmount;
use InvoiceNinja\EInvoice\Models\Peppol\InvoiceLineType\InvoiceLine;

/**
 * Invoice lines built with inclusive taxes must satisfy PEPPOL-EN16931-R120:
 *
 *   LineExtensionAmount = quantity × PriceAmount − line allowances + line charges (± 0.02)
 *
 * LineExtensionAmount is the line total with the inclusive tax backed out, so the
 * price and the line allowance have to be net too. See issue #13594.
 *
 * No DB: the builder and the Peppol document are created without their constructors,
 * and LineExtensionAmount is computed the way buildLines() computes it.
 */
class PeppolInclusiveTaxLinePriceTest extends TestCase
{
    private Peppol $peppol;
    private PeppolLineBuilder $builder;
    private ReflectionMethod $buildPriceAndDiscounts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->peppol = (new ReflectionClass(Peppol::class))->newInstanceWithoutConstructor();
        $this->builder = new PeppolLineBuilder($this->peppol);

        $this->buildPriceAndDiscounts = new ReflectionMethod(PeppolLineBuilder::class, 'buildPriceAndDiscounts');
        $this->buildPriceAndDiscounts->setAccessible(true);
    }

    private function item(float $quantity, float $cost, float $taxRate, float $lineTotal, float $discount = 0, bool $isAmountDiscount = false): InvoiceItem
    {
        $item = new InvoiceItem();
        $item->quantity = $quantity;
        $item->cost = $cost;
        $item->tax_name1 = 'VAT';
        $item->tax_rate1 = $taxRate;
        $item->discount = $discount;
        $item->is_amount_discount = $isAmountDiscount;
        $item->line_total = $lineTotal;

        return $item;
    }

    private function buildLine(InvoiceItem $item, bool $inclusiveTaxes): InvoiceLine
    {
        // Same LineExtensionAmount as PeppolLineBuilder::buildLines()
        $lineExtension = $inclusiveTaxes
            ? round($item->line_total - $this->peppol->calcInclusiveLineTax($item->tax_rate1, $item->line_total), 2)
            : round($item->line_total, 2);

        $line = new InvoiceLine();
        $line->LineExtensionAmount = new LineExtensionAmount();
        $line->LineExtensionAmount->currencyID = 'EUR';
        $line->LineExtensionAmount->amount = (string) $lineExtension;

        $invoice = (object) ['uses_inclusive_taxes' => $inclusiveTaxes];

        $this->buildPriceAndDiscounts->invoke($this->builder, $line, $item, $invoice, 'EUR', false);

        return $line;
    }

    private function assertR120(InvoiceLine $line, float $quantity): void
    {
        $allowances = 0.0;
        $charges = 0.0;

        foreach ($line->AllowanceCharge ?? [] as $allowanceCharge) {
            if ($allowanceCharge->ChargeIndicator === 'true') {
                $charges += (float) $allowanceCharge->Amount->amount;
            } else {
                $allowances += (float) $allowanceCharge->Amount->amount;
            }
        }

        $expected = $quantity * (float) $line->Price->PriceAmount->amount - $allowances + $charges;

        $this->assertEqualsWithDelta(
            (float) $line->LineExtensionAmount->amount,
            $expected,
            0.02,
            'PEPPOL-EN16931-R120: LineExtensionAmount must equal quantity × price − allowances + charges'
        );
    }

    public function testInclusivePercentageDiscountUsesNetPriceAndAllowance(): void
    {
        // Issue case 1: 18 × 8.00 incl. 6 %, 10 % discount → line total 129.60, net 122.26
        $line = $this->buildLine($this->item(18, 8.00, 6, 129.60, 10), true);

        $this->assertSame('122.26', $line->LineExtensionAmount->amount);
        $this->assertSame('7.54716981', $line->Price->PriceAmount->amount);
        $this->assertSame('13.59', $line->AllowanceCharge[0]->Amount->amount);
        $this->assertSame('135.85', $line->AllowanceCharge[0]->BaseAmount->amount);
        $this->assertR120($line, 18);
    }

    public function testInclusiveWithoutDiscountKeepsUnroundedNetPrice(): void
    {
        // Issue case 2: 12 × 4.50 incl. 6 % → net 50.94; a 4.25 price would give 51.00
        $line = $this->buildLine($this->item(12, 4.50, 6, 54.00), true);

        $this->assertSame('50.94', $line->LineExtensionAmount->amount);
        $this->assertSame('4.24528302', $line->Price->PriceAmount->amount);
        $this->assertR120($line, 12);
    }

    public function testInclusiveLargeQuantityStaysWithinTolerance(): void
    {
        // 100 × 8.00 incl. 6 % → net 754.72; a 7.55 price would give 755.00
        $line = $this->buildLine($this->item(100, 8.00, 6, 800.00), true);

        $this->assertSame('754.72', $line->LineExtensionAmount->amount);
        $this->assertR120($line, 100);
    }

    public function testInclusiveSmallPriceVeryLargeQuantityStaysWithinTolerance(): void
    {
        // 75,000 × 0.10 incl. 6 % → net 7075.47. A six-decimal price (0.094340) gives
        // 7075.50, 0.03 off and outside R120's tolerance; eight decimals give 7075.4715.
        $line = $this->buildLine($this->item(75000, 0.10, 6, 7500.00), true);

        $this->assertSame('7075.47', $line->LineExtensionAmount->amount);
        $this->assertSame('0.09433962', $line->Price->PriceAmount->amount);
        $this->assertR120($line, 75000);
    }

    public function testInclusiveSmallPriceVeryLargeQuantityWithPercentageDiscount(): void
    {
        // Same line with a 10 % discount → line total 6750.00, net 6367.92
        $line = $this->buildLine($this->item(75000, 0.10, 6, 6750.00, 10), true);

        $this->assertSame('6367.92', $line->LineExtensionAmount->amount);
        $this->assertR120($line, 75000);
    }

    public function testInclusiveAmountDiscountIsNet(): void
    {
        // 10 × 10.60 incl. 6 %, 5.30 off → line total 100.70, net 95.00
        $line = $this->buildLine($this->item(10, 10.60, 6, 100.70, 5.30, true), true);

        $this->assertSame('95', $line->LineExtensionAmount->amount);
        $this->assertSame('10', $line->Price->PriceAmount->amount);
        $this->assertSame('5.00', $line->AllowanceCharge[0]->Amount->amount);
        $this->assertR120($line, 10);
    }

    public function testExclusiveTaxesAreUnchanged(): void
    {
        // Exclusive: the cost is already net
        $line = $this->buildLine($this->item(18, 8.00, 6, 129.60, 10), false);

        $this->assertSame('8', $line->Price->PriceAmount->amount);
        $this->assertSame('14.40', $line->AllowanceCharge[0]->Amount->amount);
        $this->assertSame('144', $line->AllowanceCharge[0]->BaseAmount->amount);
        $this->assertR120($line, 18);
    }
}
