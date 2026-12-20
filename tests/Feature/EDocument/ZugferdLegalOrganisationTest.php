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
use Tests\TestCase;
use App\Models\Country;
use App\Models\Product;
use Tests\MockAccountData;
use App\DataMapper\InvoiceItem;
use App\DataMapper\Tax\TaxModel;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\EDocument\Standards\ZugferdEDocument;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Services\EDocument\Standards\Validation\XsltDocumentValidator;

/**
 * BT-30 (Seller legal registration identifier) and BT-47 (Buyer legal
 * registration identifier) for French parties: SIREN, scheme 0002.
 */
class ZugferdLegalOrganisationTest extends TestCase
{
    use MockAccountData;
    use DatabaseTransactions;

    private const RAM_NAMESPACE = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const SELLER_LEGAL_ID = '//ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:ID';

    private const BUYER_LEGAL_ID = '//ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:SpecifiedLegalOrganization/ram:ID';

    private const SELLER_SIREN = '853270577';

    private const BUYER_SIREN = '732829320';

    private string $zugferd_xsd = '/Services/EDocument/Standards/Validation/Zugferd/Schema/XSD/CrossIndustryInvoice_100pD22B.xsd';

    private string $zug_16931 = 'Services/EDocument/Standards/Validation/Zugferd/zugferd_16931.xslt';

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\Client\CheckVat::class]);

        $this->makeTestData();
    }

    #[DataProvider('sellerIdentifierProvider')]
    public function testFrenchSellerLegalOrganisationIsEmitted(string $id_number, string $vat_number, string $expected_siren): void
    {
        $this->prepareFrenchInvoice(seller_id_number: $id_number, seller_vat: $vat_number);

        $xpath = $this->xpath($this->buildXml());

        $this->assertSame($expected_siren, $this->singleValue($xpath, self::SELLER_LEGAL_ID));
        $this->assertSame('0002', $this->singleAttribute($xpath, self::SELLER_LEGAL_ID, 'schemeID'));
    }

    public static function sellerIdentifierProvider(): iterable
    {
        yield 'SIREN in id_number' => [self::SELLER_SIREN, 'FR76' . self::SELLER_SIREN, self::SELLER_SIREN];
        yield 'SIREN with spaces' => ['853 270 577', 'FR76' . self::SELLER_SIREN, self::SELLER_SIREN];
        yield 'SIRET truncated to SIREN' => [self::SELLER_SIREN . '00012', 'FR76' . self::SELLER_SIREN, self::SELLER_SIREN];
        yield 'inferred from VAT number' => ['', 'FR76' . self::SELLER_SIREN, self::SELLER_SIREN];
        yield 'inferred from VAT number with spaces' => ['', 'FR 76 ' . self::SELLER_SIREN, self::SELLER_SIREN];
    }

    public function testFrenchSellerLegalOrganisationIsOmittedWithoutUsableIdentifier(): void
    {
        $this->prepareFrenchInvoice(seller_id_number: 'not-a-siren', seller_vat: '');

        $this->assertSame(0, $this->nodeCount($this->xpath($this->buildXml()), self::SELLER_LEGAL_ID));
    }

    public function testFrenchBuyerLegalOrganisationIsEmitted(): void
    {
        $this->prepareFrenchInvoice(buyer_id_number: self::BUYER_SIREN . '00027');

        $xpath = $this->xpath($this->buildXml());

        $this->assertSame(self::BUYER_SIREN, $this->singleValue($xpath, self::BUYER_LEGAL_ID));
        $this->assertSame('0002', $this->singleAttribute($xpath, self::BUYER_LEGAL_ID, 'schemeID'));
    }

    public function testFrenchBuyerLegalOrganisationIsInferredFromVatNumber(): void
    {
        $this->prepareFrenchInvoice(buyer_id_number: '', buyer_vat: 'FR32' . self::BUYER_SIREN);

        $this->assertSame(self::BUYER_SIREN, $this->singleValue($this->xpath($this->buildXml()), self::BUYER_LEGAL_ID));
    }

    public function testNonFrenchSellerIsUnchanged(): void
    {
        $this->prepareFrenchInvoice();

        $de_country_id = Country::where('iso_3166_2', 'DE')->first()->id;

        $settings = $this->company->settings;
        $settings->country_id = (string) $de_country_id;
        $settings->vat_number = 'DE923356489';
        $settings->id_number = '123/456/78901';
        $tax_data = new TaxModel();
        $tax_data->regions->EU->has_sales_above_threshold = true;
        $tax_data->regions->EU->tax_all_subregions = true;
        $tax_data->seller_subregion = 'DE';

        $this->company->settings = $settings;
        $this->company->tax_data = $tax_data;
        $this->company->save();

        $this->client->country_id = $de_country_id;
        $this->client->vat_number = 'DE923356488';
        $this->client->id_number = 'HRB 12345';
        $this->client->save();

        $xpath = $this->xpath($this->buildXml());

        $this->assertSame(0, $this->nodeCount($xpath, self::SELLER_LEGAL_ID));
        $this->assertSame(0, $this->nodeCount($xpath, self::BUYER_LEGAL_ID));
    }

    public function testFrenchInvoiceWithLegalOrganisationsPassesXsdAndEn16931SchematronValidation(): void
    {
        $this->requireSaxon();
        $this->prepareFrenchInvoice(buyer_id_number: self::BUYER_SIREN);

        $xml = $this->buildXml();
        $xpath = $this->xpath($xml);

        $this->assertSame(self::SELLER_SIREN, $this->singleValue($xpath, self::SELLER_LEGAL_ID));
        $this->assertSame(self::BUYER_SIREN, $this->singleValue($xpath, self::BUYER_LEGAL_ID));

        $this->assertXmlValid($xml, $this->zug_16931, 'French seller and buyer with SIREN');
    }

    private function prepareFrenchInvoice(
        string $seller_id_number = self::SELLER_SIREN,
        string $seller_vat = 'FR76' . self::SELLER_SIREN,
        string $buyer_id_number = '',
        string $buyer_vat = 'FR32' . self::BUYER_SIREN,
    ): void {
        $fr_country_id = Country::where('iso_3166_2', 'FR')->first()->id;

        $settings = $this->company->settings;
        $settings->name = 'Vendeur Test EI';
        $settings->address1 = '1 rue du Vendeur';
        $settings->city = 'Toulouse';
        $settings->postal_code = '31000';
        $settings->country_id = (string) $fr_country_id;
        $settings->vat_number = $seller_vat;
        $settings->id_number = $seller_id_number;
        $settings->e_invoice_type = 'EN16931';

        $tax_data = new TaxModel();
        $tax_data->regions->EU->has_sales_above_threshold = true;
        $tax_data->regions->EU->tax_all_subregions = true;
        $tax_data->seller_subregion = 'FR';

        $this->company->settings = $settings;
        $this->company->tax_data = $tax_data;
        $this->company->calculate_taxes = true;
        $this->company->save();

        $this->client->country_id = $fr_country_id;
        $this->client->vat_number = $buyer_vat;
        $this->client->id_number = $buyer_id_number;
        $this->client->classification = 'business';
        $this->client->has_valid_vat_number = true;
        $this->client->name = 'Acheteur Test';
        $this->client->address1 = '2 avenue de l\'Acheteur';
        $this->client->city = 'Paris';
        $this->client->postal_code = '75011';
        $this->client->save();

        $item = new InvoiceItem();
        $item->product_key = 'Développement';
        $item->notes = 'Prestation de développement';
        $item->quantity = 1;
        $item->cost = 100;
        $item->tax_name1 = 'TVA';
        $item->tax_rate1 = 20;
        $item->tax_id = (string) Product::PRODUCT_TYPE_PHYSICAL;
        $item->type_id = '1';

        $this->invoice->line_items = [$item];
        $this->invoice->uses_inclusive_taxes = false;
        $this->invoice->tax_rate1 = 0;
        $this->invoice->tax_name1 = '';
        $this->invoice->tax_rate2 = 0;
        $this->invoice->tax_name2 = '';
        $this->invoice->tax_rate3 = 0;
        $this->invoice->tax_name3 = '';
    }

    private function buildXml(): string
    {
        $this->client->refresh();
        $this->client->load('contacts', 'primary_contact', 'country');
        $this->company->refresh();

        $this->invoice->setRelation('client', $this->client);
        $this->invoice->setRelation('company', $this->company);
        $this->invoice = $this->invoice->calc()->getInvoice();
        $this->invoice->setRelation('client', $this->client);
        $this->invoice->setRelation('company', $this->company);

        return (new ZugferdEDocument($this->invoice))->run()->getXml();
    }

    private function requireSaxon(): void
    {
        try {
            new \Saxon\SaxonProcessor();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Saxon processor not installed – skipping XSLT validation');
        }
    }

    private function assertXmlValid(string $xml, string $stylesheet, string $context = ''): void
    {
        $validator = new XsltDocumentValidator($xml);
        $validator->setStyleSheets([$stylesheet]);
        $validator->setXsd($this->zugferd_xsd);
        $validator->validate();

        $flat_errors = [];
        foreach ($validator->getErrors() as $errs) {
            foreach ((array) $errs as $e) {
                $flat_errors[] = $e;
            }
        }

        $this->assertCount(0, $flat_errors, "XML validation failed for: {$context}\n" . implode("\n", $flat_errors));
    }

    private function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ram', self::RAM_NAMESPACE);

        return $xpath;
    }

    private function nodeCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    private function singleValue(DOMXPath $xpath, string $expression): string
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, "Expected exactly one node for XPath: {$expression}");

        return trim($nodes->item(0)?->textContent ?? '');
    }

    private function singleAttribute(DOMXPath $xpath, string $expression, string $attribute): string
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, "Expected exactly one node for XPath: {$expression}");

        return $nodes->item(0)->attributes->getNamedItem($attribute)?->nodeValue ?? '';
    }
}
