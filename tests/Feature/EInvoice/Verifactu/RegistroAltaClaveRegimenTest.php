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

namespace Tests\Feature\EInvoice\Verifactu;

use App\DataMapper\InvoiceItem;
use App\Models\Invoice;
use App\Repositories\InvoiceRepository;
use App\Services\EDocument\Standards\Verifactu\Models\DetalleDesglose;
use App\Services\EDocument\Standards\Verifactu\RegistroAlta;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * ClaveRegimen must not reuse Impuesto codes (L1) — see AEAT list L8B for IGIC (#13543).
 */
class RegistroAltaClaveRegimenTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        $settings = $this->company->settings;
        $settings->country_id = 724;
        $settings->vat_number = 'B12345678';
        $this->company->settings = $settings;
        $this->company->save();

        $this->client->country_id = 724;
        $this->client->vat_number = 'B12345679';
        $this->client->classification = 'business';
        $this->client->save();
    }

    /**
     * @return array{Impuesto: string, ClaveRegimen: string}
     */
    private function taxBreakdownForInvoice(string $taxName, float $taxRate): array
    {
        $item = new InvoiceItem();
        $item->quantity = 1;
        $item->product_key = 'line-1';
        $item->notes = 'Test line';
        $item->cost = 100;
        $item->discount = 0;
        $item->tax_name1 = $taxName;
        $item->tax_rate1 = $taxRate;

        $invoice = Invoice::factory()->make([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'user_id' => $this->user->id,
            'number' => 'VF-'.Str::random(8),
            'date' => now()->format('Y-m-d'),
            'due_date' => now()->addDays(30)->format('Y-m-d'),
            'status_id' => Invoice::STATUS_DRAFT,
            'tax_rate1' => 0,
            'tax_name1' => '',
            'tax_rate2' => 0,
            'tax_name2' => '',
            'tax_rate3' => 0,
            'tax_name3' => '',
            'line_items' => [$item],
            'discount' => 0,
            'uses_inclusive_taxes' => false,
        ]);

        $invoice = (new InvoiceRepository())->save([], $invoice);
        $invoice = $invoice->calc()->getInvoice()->service()->markSent()->save();

        $document = (new RegistroAlta($invoice))->run()->getInvoice();
        $detalles = $document->getDesglose()->getDesgloseIVA();

        $this->assertNotEmpty($detalles);
        $this->assertInstanceOf(DetalleDesglose::class, $detalles[0]);

        return $detalles[0]->getDesgloseIVA();
    }

    public function test_igic_uses_impuesto_03_and_general_clave_regimen_01(): void
    {
        $breakdown = $this->taxBreakdownForInvoice('IGIC', 7.0);

        $this->assertSame('03', $breakdown['Impuesto']);
        $this->assertSame('01', $breakdown['ClaveRegimen']);
    }

    public function test_ipsi_uses_impuesto_02_and_general_clave_regimen_01(): void
    {
        $breakdown = $this->taxBreakdownForInvoice('IPSI', 4.0);

        $this->assertSame('02', $breakdown['Impuesto']);
        $this->assertSame('01', $breakdown['ClaveRegimen']);
    }
}