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

namespace Tests\Feature\EDocument;

use DOMDocument;
use DOMXPath;
use Mockery;
use Tests\TestCase;
use App\Models\User;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Account;
use App\Models\Company;
use App\Models\Country;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Currency;
use App\Models\ClientContact;
use App\DataMapper\InvoiceItem;
use App\DataMapper\Tax\TaxModel;
use App\DataMapper\CompanySettings;
use App\Exceptions\PeppolValidationException;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use PHPUnit\Framework\Attributes\DataProvider;
use horstoeko\zugferd\ZugferdSettings;
use App\Services\EDocument\Standards\ZugferdEDocument;
use App\Services\EDocument\Standards\Validation\XsltDocumentValidator;

/**
 * Exercise the public exporter and real invoice calculators with unsaved models.
 * Only the contact query and attachment entitlement are stubbed; tax resolution,
 * party identifiers, adjustments, totals, and XML serialization run unchanged.
 * Fixtures represent ordinary B2B services under the general place-of-supply rule.
 */
class ZugferdOutsideScopeServicesTest extends TestCase
{
    private const RAM_NAMESPACE = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const HEADER = '//ram:ApplicableHeaderTradeSettlement';

    private const LINE_TAX = '//ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax';

    #[DataProvider('linePricingDocuments')]
    public function testFractionalLinePricingReconcilesInPublicExport(
        bool $is_credit,
        int $quantity_sign,
        string $profile,
        bool $is_amount_discount,
        float $tax_rate = 19,
    ): void {
        // quantity, cost, expected price, base quantity, line total, discount, allowance
        $scenarios = [
            [0.333333, 100, 100, null, 33.33, 0, 0],
            [0.166667, 100, 100, null, 16.67, 0, 0],
            [0.083333, 100, 100, null, 8.33, 0, 0],
            [0.666667, 100, 100, null, 66.67, 0, 0],
            [1.5, 100, 100, null, 150.00, 0, 0],
            [3.326389, 100, 100, null, 332.64, 0, 0],
            [1000, 0.123456, 123.46, 1000, 123.46, 0, 0],
            [3.326389, 0.123456, 0.41, 3.326389, 0.41, 0, 0],
        ];

        if ($quantity_sign > 0) {
            $scenarios[] = [0.333333, 100, 100, null, 30.00, $is_amount_discount ? 3.33 : 10, 3.33];
            $scenarios[] = [0.333333, 100, 100, null, 0.00, $is_amount_discount ? 33.33 : 100, 33.33];
        }

        $line_items = [];

        foreach ($scenarios as [$quantity, $cost, , , , $discount]) {
            $item = $this->lineItem(tax_name: $tax_rate > 0 ? 'VAT' : '', tax_rate: $tax_rate);
            $item->type_id = 2;
            $item->quantity = $quantity * $quantity_sign;
            $item->cost = $cost;
            $item->discount = $discount;
            $item->is_amount_discount = $is_amount_discount;
            $line_items[] = $item;
        }

        $document = $this->makeDocument(
            $line_items,
            client_country: $tax_rate > 0 ? 'DE' : 'US',
            is_credit: $is_credit,
            document_attributes: ['is_amount_discount' => $is_amount_discount],
            company_settings: ['e_invoice_type' => $profile]
        );
        $quantity_decimals = ZugferdSettings::getQuantityDecimals();

        try {
            ZugferdSettings::setQuantityDecimals(2);
            $xml = $this->exportXml($document);
        } finally {
            ZugferdSettings::setQuantityDecimals($quantity_decimals);
        }

        $xpath = $this->xpath($xml);
        $this->assertSame([$is_credit ? '381' : '380'], $this->values($xpath, '//rsm:ExchangedDocument/ram:TypeCode'));
        $this->assertCount(count($scenarios), $xpath->query('//ram:IncludedSupplyChainTradeLineItem'));
        $expected_total = number_format(array_sum(array_column($scenarios, 4)) * $quantity_sign, 2, '.', '');
        $this->assertSame([$expected_total], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:BasisAmount'));
        $this->assertSame([$expected_total], $this->values($xpath, self::HEADER . '/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:LineTotalAmount'));
        $this->assertSame([$expected_total], $this->values($xpath, self::HEADER . '/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxBasisTotalAmount'));

        foreach ($scenarios as $index => [$quantity, , $price_amount, $price_base_quantity, $line_total, , $allowance_amount]) {
            $line = '(//ram:IncludedSupplyChainTradeLineItem)[' . ($index + 1) . ']';
            $price = $line . '/ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice';
            $quantity_path = $line . '/ram:SpecifiedLineTradeDelivery/ram:BilledQuantity';
            $settlement = $line . '/ram:SpecifiedLineTradeSettlement';
            $allowance_path = $settlement . '/ram:SpecifiedTradeAllowanceCharge/ram:ActualAmount';
            $line_total_path = $settlement . '/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount';

            $this->assertSame([number_format($quantity * $quantity_sign, 6, '.', '')], $this->values($xpath, $quantity_path));
            $this->assertSame(['HUR'], $this->values($xpath, $quantity_path . '/@unitCode'));
            $this->assertSame([number_format($price_amount, 2, '.', '')], $this->values($xpath, $price . '/ram:ChargeAmount'));
            $this->assertSame($price_base_quantity === null ? [] : [number_format($price_base_quantity, 6, '.', '')], $this->values($xpath, $price . '/ram:BasisQuantity'));
            $this->assertSame($price_base_quantity === null ? [] : ['HUR'], $this->values($xpath, $price . '/ram:BasisQuantity/@unitCode'));
            $this->assertSame([number_format($line_total * $quantity_sign, 2, '.', '')], $this->values($xpath, $line_total_path));

            $this->assertSame($allowance_amount > 0 ? [number_format($allowance_amount, 2, '.', '')] : [], $this->values($xpath, $allowance_path));
            $this->assertGreaterThanOrEqual(0, (float) $xpath->evaluate('string(' . $price . '/ram:ChargeAmount)'));
            $this->assertEqualsWithDelta(
                (float) $xpath->evaluate('string(' . $line_total_path . ')'),
                round(
                    (float) $xpath->evaluate('string(' . $quantity_path . ')')
                    * (float) $xpath->evaluate('string(' . $price . '/ram:ChargeAmount)')
                    / ((float) $xpath->evaluate('string(' . $price . '/ram:BasisQuantity)') ?: 1)
                    - (float) $xpath->evaluate('string(' . $allowance_path . ')'),
                    2
                ),
                0.001
            );
        }

        $this->requireSaxon();
        $this->assertXmlValid($xml, $profile);
    }

    public static function linePricingDocuments(): iterable
    {
        foreach (['EN16931', 'XInvoice_3_0'] as $profile) {
            yield "{$profile} fixed discount invoice" => [false, 1, $profile, true];
            yield "{$profile} percentage discount invoice" => [false, 1, $profile, false];
            yield "{$profile} negative invoice" => [false, -1, $profile, true];
            yield "{$profile} credit note" => [true, 1, $profile, true];
        }

        yield 'EN16931 negative outside-scope invoice' => [false, -1, 'EN16931', true, 0];
    }

    #[DataProvider('outsideScopeServices')]
    public function testNonEuBusinessServicesUseOutsideScopeCategory(
        array $tax_ids,
        string $tax_name,
        string $client_country,
        bool $is_credit,
        bool $uses_inclusive_taxes,
        string $profile
    ): void {
        $this->requireSaxon();

        $document = $this->makeDocument(
            array_map(fn (int $tax_id): InvoiceItem => $this->lineItem($tax_id, $tax_name), $tax_ids),
            $client_country,
            is_credit: $is_credit,
            uses_inclusive_taxes: $uses_inclusive_taxes,
            company_settings: ['e_invoice_type' => $profile]
        );
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);

        $this->assertSame(
            [],
            $this->values($xpath, self::LINE_TAX . '/ram:RateApplicablePercent'),
            'Outside-scope lines must omit the VAT rate.'
        );
        $this->assertSame(
            ['0.00'],
            $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:RateApplicablePercent'),
            'Retain the zero header rate required by the bundled XRechnung rules.'
        );
        $this->assertSame(
            [],
            $this->values($xpath, '//ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]'),
            'Outside-scope documents must omit structured VAT identifiers.'
        );
        $this->assertSame(
            ['HRB 12345'],
            $this->values($xpath, '//ram:SellerTradeParty/ram:ID'),
            'The configured seller identifier must remain available when VAT identifiers are omitted.'
        );
        $this->assertSame(array_fill(0, count($tax_ids), 'O'), $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame(['O'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame(['VATEX-EU-O'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:ExemptionReasonCode'));
        $this->assertSame(['0.00'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CalculatedAmount'));
        $this->assertSame([$is_credit ? '381' : '380'], $this->values($xpath, '//rsm:ExchangedDocument/ram:TypeCode'));
        $this->assertXmlValid($xml, $profile);
    }

    public static function outsideScopeServices(): iterable
    {
        yield 'US service without tax name' => [[2], '', 'US', false, false, 'EN16931'];
        yield 'US service with named zero tax' => [[2], 'VAT', 'US', false, false, 'EN16931'];
        yield 'GB digital product' => [[3], '', 'GB', false, false, 'EN16931'];
        yield 'CH digital product with named zero tax' => [[3], 'VAT', 'CH', false, false, 'EN16931'];
        yield 'NO service' => [[2], '', 'NO', false, false, 'EN16931'];
        yield 'services and digital products together' => [[2, 3], '', 'AU', false, false, 'EN16931'];
        yield 'service credit' => [[2], '', 'US', true, false, 'EN16931'];
        yield 'inclusive digital credit' => [[3], 'VAT', 'US', true, true, 'EN16931'];
        yield 'XRechnung service' => [[2], '', 'US', false, false, 'XInvoice_3_0'];
        yield 'XRechnung mixed services and digital products' => [[2, 3], 'VAT', 'US', false, false, 'XInvoice_3_0'];
        yield 'XRechnung inclusive digital credit' => [[3], 'VAT', 'US', true, true, 'XInvoice_3_0'];
    }

    #[DataProvider('euCrossBorderZeroTaxDocuments')]
    public function testEuCrossBorderZeroTaxLinesUseTransactionCategories(
        int $tax_id,
        string $tax_name,
        bool $is_credit,
        string $profile,
        string $expected_category,
        bool $uses_inclusive_taxes = false
    ): void {
        $this->requireSaxon();

        $document = $this->makeDocument(
            [$this->lineItem($tax_id, $tax_name)],
            'FR',
            is_credit: $is_credit,
            uses_inclusive_taxes: $uses_inclusive_taxes,
            company_settings: ['e_invoice_type' => $profile],
            client_attributes: [
                'has_valid_vat_number' => true,
                'shipping_country_id' => 2,
                'shipping_address1' => 'Buyer Street 1',
                'shipping_city' => 'Buyer City',
                'shipping_postal_code' => '10001',
            ]
        );
        $document->client->setRelation('shipping_country', $document->client->country);
        $original_amount = $document->amount;
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);

        $this->assertSame([$expected_category], $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame([$expected_category], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame([0.0], array_map('floatval', $this->values($xpath, self::LINE_TAX . '/ram:RateApplicablePercent')));
        $this->assertSame(
            [$expected_category === 'K' ? 'VATEX-EU-IC' : 'VATEX-EU-AE'],
            $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:ExemptionReasonCode')
        );
        $this->assertSame([100.0], array_map('floatval', $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:BasisAmount')));
        $this->assertSame([0.0], array_map('floatval', $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CalculatedAmount')));
        $this->assertSame((string) $tax_id, $document->line_items[0]->tax_id);
        $this->assertSame($original_amount, $document->amount);
        $this->assertXmlValid($xml, $profile);
    }

    public static function euCrossBorderZeroTaxDocuments(): iterable
    {
        foreach ([Product::PRODUCT_TYPE_PHYSICAL => 'K', Product::PRODUCT_TYPE_SERVICE => 'AE', Product::PRODUCT_TYPE_DIGITAL => 'AE'] as $tax_id => $category) {
            foreach (['', 'VAT'] as $tax_name) {
                foreach ([false, true] as $is_credit) {
                    foreach (['EN16931', 'XInvoice_3_0'] as $profile) {
                        yield "$tax_id $tax_name $is_credit $profile" => [$tax_id, $tax_name, $is_credit, $profile, $category];
                    }
                }
            }
        }

        yield 'inclusive goods invoice' => [Product::PRODUCT_TYPE_PHYSICAL, 'VAT', false, 'EN16931', 'K', true];
        yield 'inclusive service credit' => [Product::PRODUCT_TYPE_SERVICE, '', true, 'XInvoice_3_0', 'AE', true];
    }

    #[DataProvider('euCrossBorderMixedLineOrders')]
    public function testMixedEuGoodsAndServicesKeepSeparateCategoriesAndDiscounts(bool $services_first, string $tax_name): void
    {
        $this->requireSaxon();

        $items = [$this->lineItem(Product::PRODUCT_TYPE_PHYSICAL, $tax_name), $this->lineItem(Product::PRODUCT_TYPE_SERVICE, $tax_name)];
        $document = $this->makeDocument(
            $services_first ? array_reverse($items) : $items,
            'FR',
            document_attributes: ['discount' => 20, 'is_amount_discount' => true],
            client_attributes: [
                'has_valid_vat_number' => true,
                'shipping_country_id' => 2,
                'shipping_address1' => 'Buyer Street 1',
                'shipping_city' => 'Buyer City',
                'shipping_postal_code' => '10001',
            ]
        );
        $document->client->setRelation('shipping_country', $document->client->country);
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);
        $expected_categories = $services_first ? ['AE', 'K'] : ['K', 'AE'];

        $this->assertSame($expected_categories, $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame($expected_categories, $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame([90.0, 90.0], array_map('floatval', $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:BasisAmount')));
        $this->assertSame($expected_categories, $this->values($xpath, self::HEADER . '/ram:SpecifiedTradeAllowanceCharge/ram:CategoryTradeTax/ram:CategoryCode'));
        $this->assertSame(180.0, (float) $document->amount);
        $this->assertXmlValid($xml);
    }

    public static function euCrossBorderMixedLineOrders(): iterable
    {
        yield 'unnamed goods first' => [false, ''];
        yield 'named goods first' => [false, 'VAT'];
        yield 'unnamed services first' => [true, ''];
        yield 'named services first' => [true, 'VAT'];
    }

    #[DataProvider('automaticallyCalculatedTaxContexts')]
    public function testAutomaticallyCalculatedTaxFollowsInvoiceContext(
        int $tax_id,
        string $client_country,
        bool $has_valid_vat,
        string $expected_category,
        float $expected_rate
    ): void {
        $this->requireSaxon();

        $document = $this->makeDocument(
            [$this->lineItem($tax_id, 'VAT', 19)],
            $client_country,
            document_attributes: ['status_id' => Invoice::STATUS_DRAFT],
            client_attributes: [
                'has_valid_vat_number' => $has_valid_vat,
                'classification' => $has_valid_vat ? 'business' : 'individual',
                'shipping_country_id' => 2,
                'shipping_address1' => 'Buyer Street 1',
                'shipping_city' => 'Buyer City',
                'shipping_postal_code' => '10001',
            ]
        );
        $document->client->setRelation('shipping_country', $document->client->country);
        $document->company->account->shouldReceive('isFreeHostedClient')->andReturn(false);
        $tax_data = new TaxModel();
        $tax_data->seller_subregion = 'DE';
        $tax_data->regions->EU->tax_all_subregions = true;
        $document->company->tax_data = $tax_data;
        $document->company->calculate_taxes = true;
        $document = $document->calc()->getTempEntity();

        $this->assertSame($expected_rate, (float) $document->line_items[0]->tax_rate1);
        $this->assertSame((string) $tax_id, $document->line_items[0]->tax_id);

        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);
        $this->assertSame([$expected_category], $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame([$expected_category], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame(100 + $expected_rate, (float) $document->amount);
        $this->assertXmlValid($xml);
    }

    public static function automaticallyCalculatedTaxContexts(): iterable
    {
        foreach ([Product::PRODUCT_TYPE_PHYSICAL => 'K', Product::PRODUCT_TYPE_SERVICE => 'AE', Product::PRODUCT_TYPE_DIGITAL => 'AE'] as $tax_id => $category) {
            yield "$tax_id EU business" => [$tax_id, 'FR', true, $category, 0.0];
            yield "$tax_id domestic business" => [$tax_id, 'DE', true, 'S', 19.0];
            yield "$tax_id EU consumer" => [$tax_id, 'FR', false, 'S', 19.0];
        }
    }

    #[DataProvider('lineMetadataDocuments')]
    public function testLineMetadataSurvivesPublicExportAndProfileValidation(bool $is_credit, string $profile): void
    {
        $this->requireSaxon();

        $source_root = $is_credit ? 'CreditNote' : 'Invoice';
        $line_property = $is_credit ? 'CreditNoteLine' : 'InvoiceLine';
        $document = $this->makeDocument(
            [$this->lineItem()],
            is_credit: $is_credit,
            document_attributes: [
                'po_number' => 'PO-001',
                'e_invoice' => [$source_root => [$line_property => [[
                    'Item' => [
                        'SellersItemIdentification' => ['ID' => ['value' => '00042']],
                        'BuyersItemIdentification' => ['ID' => ['value' => '0']],
                    ],
                    'OrderLineReference' => [['LineID' => ['value' => '003']]],
                ]]]],
            ],
            company_settings: ['e_invoice_type' => $profile],
        );
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);
        $line_path = '//ram:IncludedSupplyChainTradeLineItem';

        $this->assertSame(['00042'], $this->values($xpath, $line_path . '/ram:SpecifiedTradeProduct/ram:SellerAssignedID'));
        $this->assertSame(['0'], $this->values($xpath, $line_path . '/ram:SpecifiedTradeProduct/ram:BuyerAssignedID'));
        $this->assertSame(['003'], $this->values($xpath, $line_path . '/ram:SpecifiedLineTradeAgreement/ram:BuyerOrderReferencedDocument/ram:LineID'));
        $this->assertSame([], $this->values($xpath, $line_path . '/ram:SpecifiedLineTradeAgreement/ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID'));
        $this->assertXmlValid($xml, $profile);
    }

    public static function lineMetadataDocuments(): iterable
    {
        yield 'invoice' => [false, 'EN16931'];
        yield 'credit' => [true, 'EN16931'];
        yield 'XRechnung invoice' => [false, 'XInvoice_3_0'];
    }

    public function testOutsideScopeLineOmitsVatRateInsteadOfSerializingZero(): void
    {
        $xpath = $this->xpath($this->exportXml($this->makeDocument([$this->lineItem()])));

        $this->assertSame([], $this->values($xpath, self::LINE_TAX . '/ram:RateApplicablePercent'), 'BR-O-05 prohibits even a zero VAT rate on an outside-scope line.');
    }

    public function testOutsideScopeDocumentOmitsSellerAndBuyerVatIdentifiers(): void
    {
        $xpath = $this->xpath($this->exportXml($this->makeDocument([$this->lineItem()])));

        $this->assertSame([], $this->values($xpath, '//ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]'), 'BR-O-02 prohibits seller, buyer, and tax representative VAT identifiers.');
    }

    public function testOutsideScopeSellerHasConfiguredIdentifierWithoutRequiringSlashes(): void
    {
        $xpath = $this->xpath($this->exportXml($this->makeDocument([$this->lineItem()])));
        $seller = '//ram:SellerTradeParty';

        $this->assertContains('HRB 12345', $this->values($xpath, $seller . '/ram:ID | ' . $seller . '/ram:SpecifiedLegalOrganization/ram:ID'), 'BR-CO-26 requires BT-29 or BT-30 when BT-31 is omitted; FC alone is insufficient.');
    }

    public function testOutsideScopeSellerRetainsFiscalRegistrationAlongsideSellerIdentifier(): void
    {
        $document = $this->makeDocument([$this->lineItem()], company_settings: ['vat_number' => '123/456/78901']);
        $xpath = $this->xpath($this->exportXml($document));

        $this->assertSame(['123/456/78901'], $this->values($xpath, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="FC"]'));
        $this->assertContains('HRB 12345', $this->values($xpath, '//ram:SellerTradeParty/ram:ID | //ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:ID'));
    }

    #[DataProvider('missingSellerIdentifiers')]
    public function testOutsideScopeSellerRequiresAnIdentifierOtherThanVatOrFiscalRegistration(string $vat_number): void
    {
        $document = $this->makeDocument([$this->lineItem()], company_settings: ['id_number' => '', 'vat_number' => $vat_number]);

        $this->assertExportRejected($document, 'settings.id_number');
    }

    public static function missingSellerIdentifiers(): iterable
    {
        yield 'VAT identifier cannot be retained for O' => ['DE123456789'];
        yield 'FC tax number alone cannot satisfy BR-CO-26' => ['123/456/78901'];
    }

    public function testFiscalNumberIsNotMisrepresentedAsAGlobalLocationNumber(): void
    {
        $document = $this->makeDocument([$this->lineItem()], company_settings: ['id_number' => '123/456/78901']);
        $xpath = $this->xpath($this->exportXml($document));

        $this->assertSame([], $this->values($xpath, '//ram:SellerTradeParty/ram:GlobalID[@schemeID="0088"]'), 'A fiscal number is not a GS1 GLN.');
        $this->assertSame(['123/456/78901'], $this->values($xpath, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="FC"]'));
    }

    #[DataProvider('documentAdjustments')]
    public function testOutsideScopeDiscountAndSurchargeUseOneConsistentBreakdown(bool $taxable_surcharge, bool $is_credit, bool $uses_inclusive_taxes): void
    {
        $this->requireSaxon();

        $document = $this->makeDocument(
            [$this->lineItem()],
            is_credit: $is_credit,
            uses_inclusive_taxes: $uses_inclusive_taxes,
            document_attributes: [
                'discount' => 10,
                'is_amount_discount' => true,
                'custom_surcharge1' => 5,
                'custom_surcharge_tax1' => $taxable_surcharge,
            ]
        );
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);
        $adjustments = self::HEADER . '/ram:SpecifiedTradeAllowanceCharge';
        $summation = self::HEADER . '/ram:SpecifiedTradeSettlementHeaderMonetarySummation';

        $this->assertSame(['O', 'O'], $this->values($xpath, $adjustments . '/ram:CategoryTradeTax/ram:CategoryCode'));
        $this->assertSame([], $this->values($xpath, $adjustments . '/ram:CategoryTradeTax/ram:RateApplicablePercent'), 'BR-O-06 and BR-O-07 prohibit VAT rates on O adjustments.');
        $this->assertSame(['O'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame(['95.00'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:BasisAmount'));
        $this->assertSame(['100.00'], $this->values($xpath, $summation . '/ram:LineTotalAmount'));
        $this->assertSame(['10.00'], $this->values($xpath, $summation . '/ram:AllowanceTotalAmount'));
        $this->assertSame(['5.00'], $this->values($xpath, $summation . '/ram:ChargeTotalAmount'));
        $this->assertSame(['95.00'], $this->values($xpath, $summation . '/ram:TaxBasisTotalAmount'));
        $this->assertSame(['0.00'], $this->values($xpath, $summation . '/ram:TaxTotalAmount'));
        $this->assertSame(['95.00'], $this->values($xpath, $summation . '/ram:GrandTotalAmount'));
        $this->assertXmlValid($xml);
    }

    public static function documentAdjustments(): iterable
    {
        yield 'untaxed surcharge' => [false, false, false];
        yield 'taxable surcharge on zero VAT services' => [true, false, false];
        yield 'inclusive invoice' => [false, false, true];
        yield 'credit' => [false, true, false];
    }

    public function testFullyDiscountedOutsideScopeServicesRetainTheirZeroAmountBreakdown(): void
    {
        $this->requireSaxon();

        $document = $this->makeDocument([$this->lineItem()], document_attributes: ['discount' => 100]);
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);

        $this->assertSame(['O'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'), 'BR-O-01 still requires one O breakdown when its basis is zero.');
        $this->assertSame(['0.00'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:BasisAmount'));
        $this->assertSame(['0.00'], $this->values($xpath, self::HEADER . '/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount'));
        $this->assertXmlValid($xml);
    }

    #[DataProvider('mixedCategories')]
    public function testOutsideScopeServicesCannotBeSilentlyExportedWithOtherVatCategories(array $tax_ids, string $tax_name): void
    {
        $document = $this->makeDocument(array_map(fn (int $tax_id): InvoiceItem => $this->lineItem($tax_id, $tax_name), $tax_ids));

        $this->assertExportRejected($document, 'line_items.tax_id');
    }

    public static function mixedCategories(): iterable
    {
        yield 'service then goods' => [[2, 1], ''];
        yield 'goods then service' => [[1, 2], ''];
        yield 'named zero tax service and goods' => [[2, 1], 'VAT'];
        yield 'service and explicit exemption' => [[2, 5], ''];
        yield 'service and explicit zero rating' => [[2, 8], ''];
        yield 'service and explicit reverse charge' => [[2, 9], ''];
    }

    #[DataProvider('ambiguousServices')]
    public function testAmbiguousZeroTaxLinesRequireExplicitTreatment(?string $tax_id, string $classification): void
    {
        $item = $this->lineItem();
        $item->tax_id = $tax_id;
        $document = $this->makeDocument([$item], client_attributes: ['classification' => $classification]);

        $this->assertExportRejected($document, 'line_items.tax_id');
    }

    public static function ambiguousServices(): iterable
    {
        yield 'ordinary B2C service needs its own tax treatment' => ['2', 'individual'];
        yield 'unknown customer classification is not assumed B2B' => ['2', ''];
    }

    #[DataProvider('unclassifiedLines')]
    public function testUnclassifiedInvoicesAreNotAssumedToBeOutsideScopeServices(?string $tax_id): void
    {
        $item = $this->lineItem();
        $item->tax_id = $tax_id;
        $xpath = $this->xpath($this->exportXml($this->makeDocument([$item])));

        $this->assertNotContains('O', $this->values($xpath, '//ram:CategoryCode'));
        $this->assertNotContains('VATEX-EU-O', $this->values($xpath, '//ram:ExemptionReasonCode'));
    }

    public static function unclassifiedLines(): iterable
    {
        yield 'blank tax ID' => [''];
        yield 'null tax ID' => [null];
        yield 'unknown tax ID' => ['999'];
    }

    public function testExemptLinesDoNotInheritExportOrOutsideScopeReasonCodes(): void
    {
        $this->requireSaxon();

        $xml = $this->exportXml($this->makeDocument([$this->lineItem(Product::PRODUCT_TYPE_EXEMPT)]));
        $xpath = $this->xpath($xml);

        $this->assertSame(['E'], $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame(['E'], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertNotContains('VATEX-EU-G', $this->values($xpath, '//ram:ExemptionReasonCode'));
        $this->assertNotContains('VATEX-EU-O', $this->values($xpath, '//ram:ExemptionReasonCode'));
        $this->assertXmlValid($xml);
    }

    #[DataProvider('chargedTaxSlots')]
    public function testChargedTaxOutsideTheFirstLineSlotCannotDisappearIntoOutsideScope(int $tax_slot): void
    {
        $this->requireSaxon();

        $item = $this->lineItem();
        $document_attributes = [];
        if ($tax_slot === 0) {
            $document_attributes = ['tax_name1' => 'VAT', 'tax_rate1' => 5];
        } else {
            $item->{"tax_name{$tax_slot}"} = 'VAT';
            $item->{"tax_rate{$tax_slot}"} = 5;
        }
        $document = $this->makeDocument([$item], document_attributes: $document_attributes);
        $expected_tax = (float) $document->total_taxes;
        $this->assertSame(5.0, $expected_tax);

        try {
            $xml = $this->exportXml($document);
        } catch (PeppolValidationException|ValidationException $exception) {
            // Rejecting an unsupported tax configuration is also safe.
            $this->assertNotSame('', $exception->getMessage());

            return;
        }

        $xpath = $this->xpath($xml);
        $this->assertNotContains('O', $this->values($xpath, '//ram:CategoryCode'));
        $this->assertEqualsWithDelta($expected_tax, array_sum($this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CalculatedAmount')), 0.001);
        $this->assertXmlValid($xml);
    }

    public static function chargedTaxSlots(): iterable
    {
        yield 'second line tax' => [2];
        yield 'third line tax' => [3];
        yield 'document tax' => [0];
    }

    public function testUnusedDocumentTaxRatesDoNotBlockOutsideScopeServices(): void
    {
        $this->requireSaxon();

        $document = $this->makeDocument([$this->lineItem()], document_attributes: ['tax_name1' => '', 'tax_rate1' => 19]);
        $this->assertSame(0.0, (float) $document->total_taxes);
        $xml = $this->exportXml($document);

        $this->assertSame(['O'], $this->values($this->xpath($xml), self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertXmlValid($xml);
    }

    public function testOutsideScopeAndTaxedServicesRequireSeparateInvoices(): void
    {
        $document = $this->makeDocument([$this->lineItem(), $this->lineItem(Product::PRODUCT_TYPE_SERVICE, 'VAT', 19)]);

        $this->assertExportRejected($document, 'line_items.tax_id');
    }

    public function testUnclassifiedLineCannotBeFoldedIntoOutsideScopeServices(): void
    {
        $item = $this->lineItem();
        $item->tax_id = '';
        $document = $this->makeDocument([$this->lineItem(), $item]);

        $this->assertExportRejected($document, 'line_items.tax_id');
    }

    #[DataProvider('preservedTaxTreatments')]
    public function testRemediationPreservesGoodsExportsChargedVatAndExplicitCategories(
        int $tax_id,
        string $tax_name,
        float $tax_rate,
        string $seller_country,
        string $client_country,
        string $classification,
        string $expected_category,
        ?string $expected_reason,
        array $client_attributes = []
    ): void {
        $this->requireSaxon();

        $document = $this->makeDocument(
            [$this->lineItem($tax_id, $tax_name, $tax_rate)],
            $client_country,
            $seller_country,
            client_attributes: array_merge(['classification' => $classification], $client_attributes)
        );
        $xml = $this->exportXml($document);
        $xpath = $this->xpath($xml);

        $this->assertSame([$expected_category], $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame([$expected_category], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame($expected_reason === null ? [] : [$expected_reason], $this->values($xpath, '//ram:ExemptionReasonCode'));
        $this->assertNotEmpty($this->values($xpath, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]'));
        $this->assertXmlValid($xml);
    }

    public static function preservedTaxTreatments(): iterable
    {
        yield 'physical export to US' => [1, '', 0, 'DE', 'US', 'business', 'G', 'VATEX-EU-G'];
        yield 'physical export to CH' => [1, '', 0, 'DE', 'CH', 'business', 'G', 'VATEX-EU-G'];
        yield 'domestic taxed service' => [2, 'VAT', 19, 'DE', 'DE', 'business', 'S', null];
        yield 'non-EU service with charged VAT' => [2, 'VAT', 19, 'DE', 'US', 'business', 'S', null];
        yield 'EU service with charged VAT' => [2, 'VAT', 19, 'DE', 'FR', 'individual', 'S', null];
        yield 'non-EU consumer with charged VAT' => [2, 'VAT', 19, 'DE', 'US', 'individual', 'S', null];
        yield 'non-EU seller with domestic tax' => [2, 'Tax', 10, 'US', 'US', 'business', 'S', null];
        yield 'explicit reverse charge' => [9, '', 0, 'DE', 'US', 'business', 'AE', 'VATEX-EU-AE'];
        yield 'explicit zero rating' => [8, '', 0, 'DE', 'US', 'business', 'Z', null];
        yield 'validated domestic service' => [2, 'VAT', 19, 'DE', 'DE', 'business', 'S', null, ['has_valid_vat_number' => true]];
        yield 'validated domestic zero tax' => [2, '', 0, 'DE', 'DE', 'business', 'E', 'VATEX-EU-O', ['has_valid_vat_number' => true]];
        yield 'validated EU service with charged VAT' => [2, 'VAT', 19, 'DE', 'FR', 'business', 'S', null, ['has_valid_vat_number' => true]];
        yield 'validated physical export' => [1, '', 0, 'DE', 'US', 'business', 'G', 'VATEX-EU-G', ['has_valid_vat_number' => true]];
        yield 'validated physical export outside EU VAT territory' => [1, '', 0, 'DE', 'CH', 'business', 'G', 'VATEX-EU-G', ['has_valid_vat_number' => true]];
        yield 'unvalidated EU service' => [2, '', 0, 'DE', 'FR', 'business', 'E', 'VATEX-EU-O', ['has_valid_vat_number' => false]];
        yield 'missing buyer VAT identifier' => [2, '', 0, 'DE', 'FR', 'business', 'E', 'VATEX-EU-O', ['has_valid_vat_number' => true, 'vat_number' => '']];
        yield 'validated exempt customer' => [2, '', 0, 'DE', 'FR', 'business', 'E', 'VATEX-EU-O', ['has_valid_vat_number' => true, 'is_tax_exempt' => true]];
        yield 'validated explicit exemption' => [5, '', 0, 'DE', 'FR', 'business', 'E', 'VATEX-EU-O', ['has_valid_vat_number' => true]];
        yield 'validated explicit zero rating' => [8, '', 0, 'DE', 'FR', 'business', 'Z', null, ['has_valid_vat_number' => true]];
        yield 'validated explicit reverse charge' => [9, '', 0, 'DE', 'FR', 'business', 'AE', 'VATEX-EU-AE', ['has_valid_vat_number' => true]];
    }

    #[DataProvider('nonEuVatTerritoryContexts')]
    public function testNonEuVatTerritoriesDoNotInferIntraCommunityTreatment(
        int $tax_id,
        string $seller_country,
        string $client_country,
        string $tax_name
    ): void {
        $document = $this->makeDocument(
            [$this->lineItem($tax_id, $tax_name)],
            $client_country,
            $seller_country,
            client_attributes: ['has_valid_vat_number' => true]
        );
        $xpath = $this->xpath($this->exportXml($document));

        // Preserve the existing territory mapping; only EU inference is excluded.
        $expected_category = $tax_name === '' ? 'E' : 'S';
        $this->assertSame([$expected_category], $this->values($xpath, self::LINE_TAX . '/ram:CategoryCode'));
        $this->assertSame([$expected_category], $this->values($xpath, self::HEADER . '/ram:ApplicableTradeTax/ram:CategoryCode'));
        $reason_codes = $this->values($xpath, '//ram:ExemptionReasonCode');
        $this->assertNotContains('VATEX-EU-IC', $reason_codes);
        $this->assertNotContains('VATEX-EU-AE', $reason_codes);
        $this->assertSame((string) $tax_id, $document->line_items[0]->tax_id);
    }

    public static function nonEuVatTerritoryContexts(): iterable
    {
        foreach (['ES-CN', 'ES-CE', 'ES-ML'] as $territory) {
            foreach ([['DE', $territory], [$territory, 'DE']] as [$seller_country, $client_country]) {
                foreach ([Product::PRODUCT_TYPE_PHYSICAL, Product::PRODUCT_TYPE_SERVICE, Product::PRODUCT_TYPE_DIGITAL] as $tax_id) {
                    foreach (['', 'VAT'] as $tax_name) {
                        yield "$seller_country to $client_country $tax_id $tax_name" => [$tax_id, $seller_country, $client_country, $tax_name];
                    }
                }
            }
        }
    }

    private function lineItem(int $tax_id = Product::PRODUCT_TYPE_SERVICE, string $tax_name = '', float $tax_rate = 0): InvoiceItem
    {
        $item = new InvoiceItem();
        $item->product_key = match ($tax_id) {
            Product::PRODUCT_TYPE_SERVICE => 'Professional services',
            Product::PRODUCT_TYPE_DIGITAL => 'Software subscription',
            Product::PRODUCT_TYPE_PHYSICAL => 'Exported goods',
            default => 'Invoice item',
        };
        $item->notes = 'Description for ' . $item->product_key;
        $item->quantity = 1;
        $item->cost = 100;
        $item->tax_id = (string) $tax_id;
        $item->tax_name1 = $tax_name;
        $item->tax_rate1 = $tax_rate;

        return $item;
    }

    private function makeDocument(
        array $line_items,
        string $client_country = 'US',
        string $seller_country = 'DE',
        bool $is_credit = false,
        bool $uses_inclusive_taxes = false,
        array $document_attributes = [],
        array $company_settings = [],
        array $client_attributes = []
    ): Invoice|Credit {
        $seller = new Country();
        $seller->forceFill(['id' => 1, 'iso_3166_2' => $seller_country]);
        $buyer = new Country();
        $buyer->forceFill(['id' => 2, 'iso_3166_2' => $client_country]);
        $currency = new Currency();
        $currency->forceFill(['id' => 3, 'code' => 'EUR', 'precision' => 2]);
        $this->app->instance('countries', collect([$seller, $buyer]));
        $this->app->instance('currencies', collect([$currency]));

        $settings = CompanySettings::defaults();
        foreach (array_merge([
            'name' => 'Consulting GmbH',
            'address1' => 'Seller Street 1',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'phone' => '+493012345678',
            'country_id' => 1,
            'currency_id' => 3,
            'vat_number' => $seller_country . '123456789',
            'id_number' => 'HRB 12345',
            'e_invoice_type' => 'EN16931',
        ], $company_settings) as $key => $value) {
            $settings->{$key} = $value;
        }

        $account = Mockery::mock(Account::class)->makePartial();
        $account->shouldReceive('hasFeature')->with(Account::FEATURE_DOCUMENTS)->andReturn(false);
        $company = new Company();
        $company->settings = $settings;
        $company->calculate_taxes = false;
        $company->setRelation('account', $account);

        $contact = new ClientContact();
        $contact->forceFill(['first_name' => 'Buyer', 'last_name' => 'Contact', 'email' => 'buyer@example.com']);
        $contact_query = Mockery::mock(HasMany::class);
        $contact_query->shouldReceive('first')->andReturn($contact);
        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldReceive('primary_contact')->andReturn($contact_query);
        $client->forceFill(array_merge([
            'name' => 'Overseas Customer',
            'number' => 'CLIENT-1',
            'address1' => 'Buyer Street 1',
            'city' => 'Buyer City',
            'postal_code' => '10001',
            'classification' => 'business',
            'vat_number' => $client_country . '987654321',
            'is_tax_exempt' => false,
        ], $client_attributes));
        $client->setRelation('country', $buyer);
        $client->setRelation('company', $company);
        $client->setRelation('group_settings', null);
        $client->setRelation('primary_contact', collect([$contact]));
        $client->setRelation('contacts', collect([$contact]));

        $user = new User();
        $user->forceFill(['first_name' => 'Seller', 'last_name' => 'Contact', 'email' => 'seller@example.com']);
        $document = $is_credit ? new Credit() : new Invoice();
        $document->forceFill(array_merge([
            'number' => 'OUTSIDE-SCOPE-1',
            'date' => '2026-11-23',
            'due_date' => '2026-12-23',
            'status_id' => Invoice::STATUS_SENT,
            'amount' => 0,
            'balance' => 0,
            'paid_to_date' => 0,
            'discount' => 0,
            'is_amount_discount' => true,
            'uses_inclusive_taxes' => $uses_inclusive_taxes,
            'line_items' => $line_items,
        ], $document_attributes));
        $document->setRelation('company', $company);
        $document->setRelation('client', $client);
        $document->setRelation('user', $user);

        return $document->calc()->getTempEntity();
    }

    private function exportXml(Invoice|Credit $document): string
    {
        return (new ZugferdEDocument($document))->run()->getXml();
    }

    private function assertExportRejected(Invoice|Credit $document, string $field): void
    {
        try {
            $this->exportXml($document);
        } catch (PeppolValidationException $exception) {
            $this->assertSame($field, $exception->getInvalidField());
            $this->assertNotSame('', $exception->getMessage());

            return;
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            return;
        }

        $this->fail('Expected actionable validation for ' . $field . ' instead of silently emitting a misleading e-invoice.');
    }

    private function assertXmlValid(string $xml, string $profile = 'EN16931'): void
    {
        $this->assertTrue(class_exists(\Saxon\SaxonProcessor::class), 'Saxon is required to run EN 16931 business-rule validation.');

        $stylesheets = ['Services/EDocument/Standards/Validation/Zugferd/zugferd_16931.xslt'];
        if ($profile === 'XInvoice_3_0') {
            $stylesheets[] = 'Services/EDocument/Standards/Validation/Zugferd/xrechnung_cii.xslt';
        }

        $validator = new XsltDocumentValidator($xml);
        $validator->setStyleSheets($stylesheets);
        $validator->setXsd('Services/EDocument/Standards/Validation/Zugferd/Schema/XSD/CrossIndustryInvoice_100pD22B.xsd');
        $validator->validate();
        $errors = collect($validator->getErrors())->flatten()->all();

        $this->assertSame([], $errors, implode("\n", $errors));
    }

    private function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml));
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ram', self::RAM_NAMESPACE);
        $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');

        return $xpath;
    }

    private function values(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);

        return array_map(static fn ($node): string => trim($node->textContent), iterator_to_array($nodes));
    }

    private function requireSaxon(): void
    {
        try {
            new \Saxon\SaxonProcessor();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Saxon processor not installed – skipping XSLT validation');
        }
    }

}
