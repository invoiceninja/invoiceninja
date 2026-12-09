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
use Tests\MockAccountData;
use App\Services\EDocument\Standards\ZugferdEDocument;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * SEPA direct debit (payment means 59) in CII / ZUGFeRD / XRechnung output.
 *
 * @see https://github.com/invoiceninja/invoiceninja/issues/13347
 */
class ZugferdDirectDebitTest extends TestCase
{
    use MockAccountData;
    use DatabaseTransactions;

    private const RAM_NAMESPACE = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const SETTLEMENT = '//ram:ApplicableHeaderTradeSettlement';

    private const PAYMENT_MEANS = self::SETTLEMENT . '/ram:SpecifiedTradeSettlementPaymentMeans';

    private const CREDITOR_ID = 'DE98ZZZ09999999999';

    private const PAYER_IBAN = 'DE02120300000000202051';

    private const MANDATE_ID = 'MANDATE-2026-001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testDirectDebitKeepsCode59AndEmitsMandateData(): void
    {
        $this->configureCompanyPaymentMeans('59', withCreditorId: true);
        $this->configureClientMandate(self::MANDATE_ID, self::PAYER_IBAN);

        $xpath = $this->exportXpath();

        $this->assertSame('59', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame(self::PAYER_IBAN, $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID'));
        $this->assertSame(self::CREDITOR_ID, $this->singleValue($xpath, self::SETTLEMENT . '/ram:CreditorReferenceID'));
        $this->assertSame(self::MANDATE_ID, $this->singleValue($xpath, self::SETTLEMENT . '/ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID'));
    }

    public function testDirectDebitWithoutMandateDoesNotFallBackTo68(): void
    {
        $this->configureCompanyPaymentMeans('59', withCreditorId: true);

        $xpath = $this->exportXpath();

        $this->assertSame('59', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame(self::CREDITOR_ID, $this->singleValue($xpath, self::SETTLEMENT . '/ram:CreditorReferenceID'));
        $this->assertSame(0, $this->nodeCount($xpath, self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount'));
        $this->assertSame(0, $this->nodeCount($xpath, self::SETTLEMENT . '/ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID'));
    }

    public function testInvoiceLevelMandateOverridesClientMandate(): void
    {
        $this->configureCompanyPaymentMeans('59', withCreditorId: false);
        $this->configureClientMandate(self::MANDATE_ID, self::PAYER_IBAN);

        $this->invoice->e_invoice = ['Invoice' => ['PaymentMeans' => [[
            'PaymentMeansCode' => ['value' => '59'],
            'PaymentMandate' => [
                'ID' => ['value' => 'MANDATE-INVOICE-7'],
                'PayerFinancialAccount' => ['ID' => ['value' => 'DE89370400440532013000']],
            ],
        ]]]];
        $this->invoice->save();

        $xpath = $this->exportXpath();

        $this->assertSame('DE89370400440532013000', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID'));
        $this->assertSame('MANDATE-INVOICE-7', $this->singleValue($xpath, self::SETTLEMENT . '/ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID'));
        $this->assertSame(0, $this->nodeCount($xpath, self::SETTLEMENT . '/ram:CreditorReferenceID'));
    }

    public function testCreditTransferIsUnchanged(): void
    {
        $this->company->e_invoice = ['Invoice' => ['PaymentMeans' => [[
            'PaymentMeansCode' => ['value' => '58'],
            'PayeeFinancialAccount' => [
                'ID' => ['value' => 'DE75512108001245126199'],
                'Name' => 'Test GmbH',
            ],
        ]]]];
        $this->company->save();

        $xpath = $this->exportXpath();

        $this->assertSame('58', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame('DE75512108001245126199', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID'));
        $this->assertSame(0, $this->nodeCount($xpath, self::SETTLEMENT . '/ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID'));
    }

    private function configureCompanyPaymentMeans(string $code, bool $withCreditorId): void
    {
        $invoice = ['PaymentMeans' => [['PaymentMeansCode' => ['value' => $code]]]];

        if ($withCreditorId) {
            $invoice['AccountingSupplierParty'] = ['Party' => ['PartyIdentification' => [
                ['ID' => ['value' => self::CREDITOR_ID, 'schemeID' => 'SEPA']],
            ]]];
        }

        $this->company->e_invoice = ['Invoice' => $invoice];
        $this->company->save();
    }

    private function configureClientMandate(string $mandateId, string $payerIban): void
    {
        $this->client->e_invoice = ['Invoice' => ['PaymentMeans' => [[
            'PaymentMeansCode' => ['value' => '59'],
            'PaymentMandate' => [
                'ID' => ['value' => $mandateId],
                'PayerFinancialAccount' => ['ID' => ['value' => $payerIban]],
            ],
        ]]]];
        $this->client->save();
    }

    private function exportXpath(): DOMXPath
    {
        $this->invoice->date = '2026-10-01';
        $this->invoice->due_date = '2026-10-15';
        $this->invoice->save();

        $xml = (new ZugferdEDocument($this->invoice->fresh()))->run()->getXml();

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
}
