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

/**
 * BT-163 (buyer address line 2) in the CII XML.
 *
 * The second address line of the client, e.g. a department such as
 * "Accounts Payable", is printed on the PDF and must also reach the
 * e-invoice, like the seller (BT-36) and ship-to (BT-76) address lines.
 */
class ZugferdBuyerAddressTest extends TestCase
{
    use MockAccountData;
    use DatabaseTransactions;

    private const RAM_NAMESPACE = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const BUYER_ADDRESS = '//ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->prepareInvoice();
    }

    public function testBuyerAddressLineTwoIsWritten(): void
    {
        $xpath = $this->xpath($this->buildXml('Accounts Payable'));

        $this->assertSame(['Client Street 1'], $this->values($xpath, self::BUYER_ADDRESS . '/ram:LineOne'));
        $this->assertSame(['Accounts Payable'], $this->values($xpath, self::BUYER_ADDRESS . '/ram:LineTwo'));
    }

    #[DataProvider('emptyAddressLineTwoProvider')]
    public function testBuyerAddressLineTwoIsOmittedWhenEmpty(?string $address2): void
    {
        $xpath = $this->xpath($this->buildXml($address2));

        $this->assertSame(['Client Street 1'], $this->values($xpath, self::BUYER_ADDRESS . '/ram:LineOne'));
        $this->assertSame([], $this->values($xpath, self::BUYER_ADDRESS . '/ram:LineTwo'));
    }

    public static function emptyAddressLineTwoProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    private function prepareInvoice(): void
    {
        $de_country_id = Country::where('iso_3166_2', 'DE')->first()->id;

        $settings = $this->company->settings;
        $settings->name = 'Test Company';
        $settings->address1 = 'Line 1 of address of the seller';
        $settings->city = 'Hamburg';
        $settings->postal_code = 'X123433';
        $settings->country_id = $de_country_id;
        $settings->vat_number = 'DE923356489';
        $settings->e_invoice_type = 'EN16931';

        $tax_data = new TaxModel();
        $tax_data->regions->EU->has_sales_above_threshold = true;
        $tax_data->regions->EU->tax_all_subregions = true;
        $tax_data->seller_subregion = 'DE';

        $this->company->settings = $settings;
        $this->company->tax_data = $tax_data;
        $this->company->calculate_taxes = true;
        $this->company->save();

        $this->client->country_id = $de_country_id;
        $this->client->vat_number = 'DE923356488';
        $this->client->classification = 'business';
        $this->client->has_valid_vat_number = true;
        $this->client->name = 'Test Client';
        $this->client->address1 = 'Client Street 1';
        $this->client->city = 'Berlin';
        $this->client->postal_code = '10115';
        // Quietly, so the ClientObserver does not dispatch CheckVat (live VIES lookup).
        $this->client->saveQuietly();

        $item = new InvoiceItem();
        $item->product_key = 'Product 1';
        $item->notes = 'Description for product 1';
        $item->quantity = 1;
        $item->cost = 100;
        $item->tax_name1 = 'MwSt';
        $item->tax_rate1 = 19;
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
        $this->invoice = $this->invoice->calc()->getInvoice();
        $this->invoice->setRelation('company', $this->company);
    }

    private function buildXml(?string $address2): string
    {
        $this->client->address2 = $address2;
        $this->invoice->setRelation('client', $this->client);

        return (new ZugferdEDocument($this->invoice))->run()->getXml();
    }

    private function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ram', self::RAM_NAMESPACE);

        return $xpath;
    }

    /**
     * @return array<int, string>
     */
    private function values(DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes);

        $values = [];
        foreach ($nodes as $node) {
            $values[] = trim($node->textContent);
        }

        return $values;
    }
}
