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

namespace Tests\Feature\EInvoice;

use DOMXPath;
use DOMDocument;
use Tests\TestCase;
use App\Models\Client;
use App\Models\Country;
use App\Models\Invoice;
use Tests\MockAccountData;
use App\Models\ClientContact;
use App\DataMapper\InvoiceItem;
use App\DataMapper\Tax\TaxModel;
use App\DataMapper\CompanySettings;
use App\Services\EDocument\Standards\Peppol;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Services\EDocument\Standards\Validation\XsltDocumentValidator;

/**
 * Peppol UBL for invoices with inclusive taxes (#13594).
 *
 * Each scenario saves a real invoice, generates its Peppol XML and checks the
 * EN16931 / Peppol arithmetic rules that tie the lines to the document totals:
 *
 * - PEPPOL-EN16931-R120  line net = quantity × price − line allowances + line charges (± 0.02)
 * - BR-CO-10             sum of line net amounts = LineExtensionAmount (BT-106)
 * - BR-CO-13             TaxExclusiveAmount = BT-106 − document allowances + document charges
 * - BR-CO-15             TaxInclusiveAmount = TaxExclusiveAmount + VAT total
 * - BR-S-08              per VAT rate: taxable amount = line nets − allowances + charges at that rate
 * - BR-S-09              per VAT rate: VAT = taxable amount × rate
 *
 * and that nothing is left to pay beyond the tax-inclusive total. When the Saxon extension
 * is installed, the XML is also run through the bundled CEN and Peppol schematron.
 *
 * Scenarios cover line discounts and invoice-level discounts, as percentages and as amounts,
 * over one and two VAT rates.
 */
class PeppolInclusiveTaxTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private const NS = [
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'inv' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: float, 3?: float, 4?: bool}> $lines
     *        quantity, tax-inclusive cost, VAT rate, line discount, line discount is an amount
     * @param float $discount invoice-level discount, a percentage or a tax-inclusive amount
     */
    private function inclusiveInvoice(array $lines, float $discount = 0, bool $isAmountDiscount = false): Invoice
    {
        $settings = CompanySettings::defaults();
        $settings->vat_number = 'DE923356489';
        $settings->address1 = 'Teststrasse 1';
        $settings->city = 'Berlin';
        $settings->postal_code = '10115';
        $settings->country_id = Country::where('iso_3166_2', 'DE')->first()->id;
        $settings->email = uniqid('peppol') . '@example.com';
        $settings->phone = '+49 30 12345678';
        $settings->currency_id = '3';
        $settings->e_invoice_type = 'PEPPOL';

        $taxData = new TaxModel();
        $taxData->seller_subregion = 'DE';

        $einvoice = new \InvoiceNinja\EInvoice\Models\Peppol\Invoice();
        $branch = new \InvoiceNinja\EInvoice\Models\Peppol\BranchType\FinancialInstitutionBranch();
        $branch->ID = 'DEUTDEMMXXX';
        $account = new \InvoiceNinja\EInvoice\Models\Peppol\FinancialAccountType\PayeeFinancialAccount();
        $accountId = new \InvoiceNinja\EInvoice\Models\Peppol\IdentifierType\ID();
        $accountId->value = 'DE89370400440532013000';
        $account->ID = $accountId;
        $account->Name = 'Account';
        $account->FinancialInstitutionBranch = $branch;
        $means = new \InvoiceNinja\EInvoice\Models\Peppol\PaymentMeans();
        $means->PayeeFinancialAccount = $account;
        $code = new \InvoiceNinja\EInvoice\Models\Peppol\CodeType\PaymentMeansCode();
        $code->value = '30';
        $means->PaymentMeansCode = $code;
        $einvoice->PaymentMeans[] = $means;
        $stub = new \stdClass();
        $stub->Invoice = $einvoice;

        $this->company->settings = $settings;
        $this->company->tax_data = $taxData;
        $this->company->calculate_taxes = false;
        $this->company->legal_entity_id = 290868;
        $this->company->e_invoice = $stub;
        $this->company->save();

        /** @var Client $client */
        $client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'country_id' => Country::where('iso_3166_2', 'DE')->first()->id,
            'vat_number' => 'DE923256489',
            'classification' => 'business',
            'has_valid_vat_number' => true,
            'name' => 'Peppol Client GmbH',
            'id_number' => '123456789',
            'routing_id' => '',
        ]);

        ClientContact::factory()->create([
            'client_id' => $client->id,
            'company_id' => $client->company_id,
            'user_id' => $client->user_id,
            'email' => uniqid('contact') . '@example.com',
            'is_primary' => true,
        ]);

        $items = [];
        foreach ($lines as $index => $line) {
            $item = new InvoiceItem();
            $item->quantity = $line[0];
            $item->cost = $line[1];
            $item->tax_name1 = 'MwSt';
            $item->tax_rate1 = $line[2];
            $item->discount = $line[3] ?? 0;
            $item->is_amount_discount = $line[4] ?? false;
            $item->product_key = 'item-' . ($index + 1);
            $item->notes = 'Item ' . ($index + 1);
            $items[] = $item;
        }

        /** @var Invoice $invoice */
        $invoice = Invoice::factory()->create([
            'client_id' => $client->id,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'date' => now()->format('Y-m-d'),
            'due_date' => now()->addDays(14)->format('Y-m-d'),
            'uses_inclusive_taxes' => true,
            'discount' => $discount,
            'is_amount_discount' => $isAmountDiscount,
            'tax_rate1' => 0,
            'tax_name1' => '',
            'tax_rate2' => 0,
            'tax_name2' => '',
            'tax_rate3' => 0,
            'tax_name3' => '',
            'custom_surcharge1' => 0,
            'custom_surcharge2' => 0,
            'custom_surcharge3' => 0,
            'custom_surcharge4' => 0,
            'line_items' => $items,
            'status_id' => Invoice::STATUS_DRAFT,
        ]);

        $invoice = $invoice->calc()->getInvoice();
        $invoice->save();
        $invoice->setRelation('client', $client->fresh());
        $invoice->setRelation('company', $this->company);

        return $invoice;
    }

    private function xpath(Invoice $invoice): DOMXPath
    {
        $xml = (new Peppol($invoice))->run()->toXml();

        $doc = new DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'Peppol XML did not parse');

        $xpath = new DOMXPath($doc);
        foreach (self::NS as $prefix => $uri) {
            $xpath->registerNamespace($prefix, $uri);
        }

        $this->validateSchematron($xml);

        return $xpath;
    }

    private function validateSchematron(string $xml): void
    {
        try {
            new \Saxon\SaxonProcessor();
        } catch (\Throwable) {
            return;
        }

        $validator = new XsltDocumentValidator($xml);
        $validator->validate();

        $this->assertSame([], $validator->getErrors(), 'Schematron or XSD errors in the generated Peppol XML');
    }

    private function amount(DOMXPath $xpath, string $query, ?\DOMNode $context = null): float
    {
        $nodes = $xpath->query($query, $context);

        return $nodes->length > 0 ? (float) $nodes->item(0)->nodeValue : 0.0;
    }

    private function sum(DOMXPath $xpath, string $query, ?\DOMNode $context = null): float
    {
        $total = 0.0;
        foreach ($xpath->query($query, $context) as $node) {
            $total += (float) $node->nodeValue;
        }

        return $total;
    }

    private function assertPeppolArithmetic(DOMXPath $xpath): void
    {
        $lineNetTotal = 0.0;

        foreach ($xpath->query('/inv:Invoice/cac:InvoiceLine') as $line) {
            $net = $this->amount($xpath, 'cbc:LineExtensionAmount', $line);
            $quantity = $this->amount($xpath, 'cbc:InvoicedQuantity', $line);
            $price = $this->amount($xpath, 'cac:Price/cbc:PriceAmount', $line);
            $baseQuantity = $this->amount($xpath, 'cac:Price/cbc:BaseQuantity', $line) ?: 1.0;
            $allowances = $this->sum($xpath, "cac:AllowanceCharge[cbc:ChargeIndicator='false']/cbc:Amount", $line);
            $charges = $this->sum($xpath, "cac:AllowanceCharge[cbc:ChargeIndicator='true']/cbc:Amount", $line);

            $this->assertEqualsWithDelta($net, $quantity * $price / $baseQuantity - $allowances + $charges, 0.02, 'PEPPOL-EN16931-R120');

            $lineNetTotal += $net;
        }

        $documentAllowances = $this->sum($xpath, "/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='false']/cbc:Amount");
        $documentCharges = $this->sum($xpath, "/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='true']/cbc:Amount");

        $lineExtension = $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:LineExtensionAmount');
        $taxExclusive = $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount');
        $taxInclusive = $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount');
        $payable = $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount');
        $taxTotal = $this->amount($xpath, '/inv:Invoice/cac:TaxTotal/cbc:TaxAmount');

        $this->assertEqualsWithDelta($lineExtension, $lineNetTotal, 0.001, 'BR-CO-10');
        $this->assertEqualsWithDelta($taxExclusive, $lineExtension - $documentAllowances + $documentCharges, 0.001, 'BR-CO-13');
        $this->assertEqualsWithDelta($taxInclusive, $taxExclusive + $taxTotal, 0.001, 'BR-CO-15');
        $this->assertEqualsWithDelta($taxInclusive, $payable, 0.001, 'BR-CO-16 (no prepaid or rounding amounts here)');

        foreach ($xpath->query('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal') as $subtotal) {
            $rate = $this->amount($xpath, 'cac:TaxCategory/cbc:Percent', $subtotal);
            $taxable = $this->amount($xpath, 'cbc:TaxableAmount', $subtotal);

            $lineNets = $this->sum($xpath, "/inv:Invoice/cac:InvoiceLine[number(cac:Item/cac:ClassifiedTaxCategory/cbc:Percent) = {$rate}]/cbc:LineExtensionAmount");
            $allowances = $this->sum($xpath, "/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='false'][number(cac:TaxCategory/cbc:Percent) = {$rate}]/cbc:Amount");
            $charges = $this->sum($xpath, "/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='true'][number(cac:TaxCategory/cbc:Percent) = {$rate}]/cbc:Amount");

            $this->assertEqualsWithDelta($taxable, $lineNets - $allowances + $charges, 0.001, "BR-S-08 at {$rate} %");
            $this->assertEqualsWithDelta($this->amount($xpath, 'cbc:TaxAmount', $subtotal), $taxable * $rate / 100, 0.01, "BR-S-09 at {$rate} %");
        }
    }

    /**
     * The document pays what the saved invoice charges.
     */
    private function assertPayableIsInvoiceAmount(DOMXPath $xpath, Invoice $invoice): void
    {
        $this->assertEqualsWithDelta(
            (float) $invoice->amount,
            $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount'),
            0.001,
            'PayableAmount must be the invoice amount'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> amount, base amount and percentage of each
     *                                                              document allowance, keyed by VAT rate
     */
    private function documentAllowances(DOMXPath $xpath): array
    {
        $allowances = [];
        foreach ($xpath->query("/inv:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator='false']") as $allowance) {
            $rate = (string) (float) $xpath->query('cac:TaxCategory/cbc:Percent', $allowance)->item(0)->nodeValue;
            $allowances[$rate] = [
                $xpath->query('cbc:Amount', $allowance)->item(0)?->nodeValue,
                $xpath->query('cbc:BaseAmount', $allowance)->item(0)?->nodeValue,
                $xpath->query('cbc:MultiplierFactorNumeric', $allowance)->item(0)?->nodeValue,
            ];
        }

        return $allowances;
    }

    public function testLinePercentageDiscount(): void
    {
        // 18 × 8.00 incl. 19 %, 10 % off
        $invoice = $this->inclusiveInvoice([[18, 8.00, 19, 10]]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testLineAmountDiscount(): void
    {
        // 10 × 10.00 incl. 19 %, 5.00 off the line
        $invoice = $this->inclusiveInvoice([[10, 10.00, 19, 5.00, true]]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testNoDiscountPriceIsNotRoundedToCents(): void
    {
        // 12 × 4.50 incl. 7 %: a two-decimal net price drifts past R120's tolerance
        $invoice = $this->inclusiveInvoice([[12, 4.50, 7]]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testLargeQuantity(): void
    {
        // 1,000 × 3.33 incl. 19 %
        $invoice = $this->inclusiveInvoice([[1000, 3.33, 19]]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testTwoRatesWithLineDiscounts(): void
    {
        $invoice = $this->inclusiveInvoice([
            [18, 8.00, 19, 10],
            [3, 24.99, 7, 2.50, true],
            [7, 1.19, 19],
        ]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testFractionalQuantityAndOddPercentage(): void
    {
        // 2.5 × 19.99 incl. 19 %, 12.5 % off
        $invoice = $this->inclusiveInvoice([[2.5, 19.99, 19, 12.5]]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testManyMixedLines(): void
    {
        $invoice = $this->inclusiveInvoice([
            [1, 0.99, 19],
            [250, 0.37, 7, 3],
            [4, 129.00, 19, 20.00, true],
            [13, 7.77, 7, 33.33],
            [3.75, 48.50, 19, 1.25, true],
        ]);

        $this->assertPeppolArithmetic($this->xpath($invoice));
    }

    public function testInvoicePercentageDiscount(): void
    {
        // 5 × 11.90 incl. 19 % (net 50.00), 10 % off the invoice: 53.55 to pay, of which 8.55 VAT
        $invoice = $this->inclusiveInvoice([[5, 11.90, 19]], 10);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
        $this->assertSame(['19' => ['5.00', '50.00', '10.00']], $this->documentAllowances($xpath));
        $this->assertSame('45.00', number_format($this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'), 2));
        $this->assertSame('53.55', number_format($this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount'), 2));
    }

    public function testInvoiceAmountDiscount(): void
    {
        // 5 × 11.90 incl. 19 %, 5.95 off the invoice: the allowance is the net 5.00
        $invoice = $this->inclusiveInvoice([[5, 11.90, 19]], 5.95, true);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
        $this->assertSame(['19' => ['5.00', null, null]], $this->documentAllowances($xpath));
    }

    public function testInvoicePercentageDiscountOverTwoRates(): void
    {
        // 3 × 11.90 incl. 19 % (net 30.00) and 7 × 3.21 incl. 7 % (net 21.00), 10 % off
        $invoice = $this->inclusiveInvoice([[3, 11.90, 19], [7, 3.21, 7]], 10);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
        $this->assertEquals([
            '19' => ['3.00', '30.00', '10.00'],
            '7' => ['2.10', '21.00', '10.00'],
        ], $this->documentAllowances($xpath));
    }

    public function testInvoiceAmountDiscountOverTwoRates(): void
    {
        // The gross discount is spread in proportion to each rate's gross total, as on the invoice
        $invoice = $this->inclusiveInvoice([[3, 11.90, 19], [7, 3.21, 7]], 4.99, true);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
    }

    public function testLineAndInvoicePercentageDiscounts(): void
    {
        $invoice = $this->inclusiveInvoice([[4, 23.80, 19, 15], [9, 1.07, 7]], 5);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
    }

    public function testLineAndInvoiceAmountDiscounts(): void
    {
        $invoice = $this->inclusiveInvoice([[6, 9.99, 19, 3.00, true], [2, 49.95, 7]], 7.50, true);
        $xpath = $this->xpath($invoice);

        $this->assertPeppolArithmetic($xpath);
        $this->assertPayableIsInvoiceAmount($xpath, $invoice);
    }

    public function testInvoiceDiscountOverManyMixedLines(): void
    {
        $lines = [
            [1, 0.99, 19],
            [250, 0.37, 7, 3],
            [4, 129.00, 19, 20.00, true],
            [13, 7.77, 7, 33.33],
            [3.75, 48.50, 19, 1.25, true],
        ];

        $this->assertPeppolArithmetic($this->xpath($this->inclusiveInvoice($lines, 7.5)));
        $this->assertPeppolArithmetic($this->xpath($this->inclusiveInvoice($lines, 25.00, true)));
    }

    public function testRandomInvoicesWithInvoiceDiscounts(): void
    {
        mt_srand(13594);

        for ($n = 0; $n < 20; $n++) {
            $lines = [];
            for ($l = 0, $count = mt_rand(1, 4); $l < $count; $l++) {
                $isAmount = (bool) mt_rand(0, 1);
                $lines[] = [
                    [1, 2, 3, 7, 12, 18, 100, 2.5, 0.75][mt_rand(0, 8)],
                    mt_rand(50, 20000) / 100,
                    [19, 7][mt_rand(0, 1)],
                    [0, $isAmount ? mt_rand(1, 500) / 100 : mt_rand(1, 30)][mt_rand(0, 1)],
                    $isAmount,
                ];
            }

            $isAmountDiscount = (bool) mt_rand(0, 1);
            $discount = $isAmountDiscount ? mt_rand(1, 1000) / 100 : mt_rand(1, 25);

            $invoice = $this->inclusiveInvoice($lines, $discount, $isAmountDiscount);
            $xpath = $this->xpath($invoice);

            $this->assertPeppolArithmetic($xpath);

            // The VAT breakdown is computed per rate (BR-S-09) while the invoice rounds VAT per
            // line, so over several lines the totals can differ by a cent or two. Invoices with
            // exclusive taxes have the same difference.
            $this->assertEqualsWithDelta(
                (float) $invoice->amount,
                $this->amount($xpath, '/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount'),
                0.03,
                "random invoice {$n}"
            );
        }
    }
}
