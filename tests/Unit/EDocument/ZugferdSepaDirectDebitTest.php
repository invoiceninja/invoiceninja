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

namespace Tests\Unit\EDocument;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\EDocument\Standards\ZugferdEDocument;
use DOMDocument;
use DOMXPath;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class ZugferdSepaDirectDebitTest extends TestCase
{
    private const SETTLEMENT = '//ram:ApplicableHeaderTradeSettlement';

    private const PAYMENT_MEANS = self::SETTLEMENT . '/ram:SpecifiedTradeSettlementPaymentMeans';

    private const PAYMENT_TERMS = self::SETTLEMENT . '/ram:SpecifiedTradePaymentTerms';

    public static function directDebitProfiles(): iterable
    {
        yield 'XRechnung 3.0' => [ZugferdProfiles::PROFILE_XRECHNUNG_3];
        yield 'EN 16931' => [ZugferdProfiles::PROFILE_EN16931];
        yield 'EXTENDED' => [ZugferdProfiles::PROFILE_EXTENDED];
        yield 'BASIC' => [ZugferdProfiles::PROFILE_BASIC];
    }

    #[DataProvider('directDebitProfiles')]
    public function testSepaDirectDebitPreservesCode59AndEmitsBt89Bt90Bt91(int $profile): void
    {
        $company = $this->makeCompany([
            'Invoice' => [
                'AccountingSupplierParty' => [
                    'Party' => [
                        'PartyIdentification' => [
                            ['ID' => ['value' => 'DE98ZZZ09999999999', 'schemeID' => 'SEPA']],
                        ],
                    ],
                ],
                'PaymentMeans' => [
                    ['PaymentMeansCode' => ['value' => '59']],
                ],
            ],
        ]);

        $client = $this->makeClient([
            'Invoice' => [
                'PaymentMeans' => [
                    [
                        'PaymentMandate' => [
                            'ID' => ['value' => 'MNDT-2026-001'],
                            'PayerFinancialAccount' => [
                                'ID' => ['value' => 'DE89370400440532013000'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $invoice = $this->makeInvoice(null);
        $xpath = $this->xpath($this->exportPaymentSection($invoice, $company, $client, $profile));

        $this->assertSame('59', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame('DE98ZZZ09999999999', $this->singleValue($xpath, self::SETTLEMENT . '/ram:CreditorReferenceID'));
        $this->assertSame(
            'DE89370400440532013000',
            $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID')
        );
        $this->assertSame('MNDT-2026-001', $this->singleValue($xpath, self::PAYMENT_TERMS . '/ram:DirectDebitMandateID'));
    }

    public function testClientAndInvoiceDirectDebitOverrideCompanyCreditTransfer(): void
    {
        $company = $this->makeCompany([
            'Invoice' => [
                'AccountingSupplierParty' => [
                    'Party' => [
                        'PartyIdentification' => [
                            ['ID' => ['value' => 'DE98ZZZ09999999999', 'schemeID' => 'SEPA']],
                        ],
                    ],
                ],
                'PaymentMeans' => [
                    [
                        'PaymentMeansCode' => ['value' => '58'],
                        'PayeeFinancialAccount' => [
                            'ID' => ['value' => 'DE02120300000000202051'],
                            'Name' => 'Seller GmbH',
                        ],
                    ],
                ],
            ],
        ]);

        $client = $this->makeClient([
            'Invoice' => [
                'PaymentMeans' => [
                    [
                        'PaymentMeansCode' => ['value' => '59'],
                        'PaymentMandate' => [
                            'ID' => ['value' => 'CLIENT-MANDATE-01'],
                            'PayerFinancialAccount' => [
                                'ID' => ['value' => 'DE89370400440532013000'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $invoice = $this->makeInvoice([
            'Invoice' => [
                'PaymentMeans' => [
                    [
                        'PaymentMandate' => [
                            'ID' => ['value' => 'INV-OVERRIDE-99'],
                        ],
                    ],
                ],
            ],
        ]);

        $xpath = $this->xpath($this->exportPaymentSection($invoice, $company, $client, ZugferdProfiles::PROFILE_XRECHNUNG_3));

        $this->assertSame('59', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame('DE98ZZZ09999999999', $this->singleValue($xpath, self::SETTLEMENT . '/ram:CreditorReferenceID'));
        $this->assertSame(
            'DE89370400440532013000',
            $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount/ram:IBANID')
        );
        $this->assertSame('INV-OVERRIDE-99', $this->singleValue($xpath, self::PAYMENT_TERMS . '/ram:DirectDebitMandateID'));
    }

    public function testSepaDirectDebitWithoutMandateStillKeepsCode59WithoutEmptyElements(): void
    {
        $company = $this->makeCompany([
            'Invoice' => [
                'PaymentMeans' => [
                    ['PaymentMeansCode' => ['value' => '59']],
                ],
            ],
        ]);

        $client = $this->makeClient(null);
        $invoice = $this->makeInvoice(null);
        $xpath = $this->xpath($this->exportPaymentSection($invoice, $company, $client, ZugferdProfiles::PROFILE_XRECHNUNG_3));

        $this->assertSame('59', $this->singleValue($xpath, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame(0, $xpath->query(self::SETTLEMENT . '/ram:CreditorReferenceID')->length);
        $this->assertSame(0, $xpath->query(self::PAYMENT_MEANS . '/ram:PayerPartyDebtorFinancialAccount')->length);
        $this->assertSame(0, $xpath->query(self::PAYMENT_TERMS . '/ram:DirectDebitMandateID')->length);
    }

    public function testCreditTransferCode58AndFallbackCode68RemainUnchanged(): void
    {
        $company58 = $this->makeCompany([
            'Invoice' => [
                'PaymentMeans' => [
                    [
                        'PaymentMeansCode' => ['value' => '58'],
                        'PayeeFinancialAccount' => [
                            'ID' => ['value' => 'DE02120300000000202051'],
                            'Name' => 'Seller GmbH',
                            'FinancialInstitutionBranch' => [
                                'FinancialInstitution' => ['ID' => ['value' => 'BYLADEM1001']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $xpath58 = $this->xpath(
            $this->exportPaymentSection($this->makeInvoice(null), $company58, $this->makeClient(null), ZugferdProfiles::PROFILE_XRECHNUNG_3)
        );
        $this->assertSame('58', $this->singleValue($xpath58, self::PAYMENT_MEANS . '/ram:TypeCode'));
        $this->assertSame(
            'DE02120300000000202051',
            $this->singleValue($xpath58, self::PAYMENT_MEANS . '/ram:PayeePartyCreditorFinancialAccount/ram:IBANID')
        );
        $this->assertSame(0, $xpath58->query(self::PAYMENT_TERMS . '/ram:DirectDebitMandateID')->length);

        $companyFallback = $this->makeCompany(null);
        $xpath68 = $this->xpath(
            $this->exportPaymentSection($this->makeInvoice(null), $companyFallback, $this->makeClient(null), ZugferdProfiles::PROFILE_XRECHNUNG_3)
        );
        $this->assertSame('68', $this->singleValue($xpath68, self::PAYMENT_MEANS . '/ram:TypeCode'));
    }

    private function makeCompany(?array $e_invoice): Company
    {
        $company = new Company();
        $company->setRawAttributes([
            'settings' => json_encode(['custom_value1' => ''], JSON_THROW_ON_ERROR),
            'e_invoice' => $e_invoice === null ? null : json_encode($e_invoice, JSON_THROW_ON_ERROR),
        ]);

        return $company;
    }

    private function makeClient(?array $e_invoice): Client
    {
        $client = new Client();
        $client->setRawAttributes([
            'e_invoice' => $e_invoice === null ? null : json_encode($e_invoice, JSON_THROW_ON_ERROR),
        ]);

        return $client;
    }

    private function makeInvoice(?array $e_invoice): Invoice
    {
        $invoice = new Invoice();
        $invoice->setRawAttributes([
            'date' => '2026-12-25',
            'due_date' => '2027-01-08',
            'e_invoice' => $e_invoice === null ? null : json_encode($e_invoice, JSON_THROW_ON_ERROR),
        ]);

        return $invoice;
    }

    private function exportPaymentSection(
        Invoice $invoice,
        Company $company,
        Client $client,
        int $profile,
    ): string {
        $exporter = new ZugferdEDocument($invoice);
        (new ReflectionProperty($exporter, 'company'))->setValue($exporter, $company);
        (new ReflectionProperty($exporter, 'client'))->setValue($exporter, $client);
        $exporter->xdocument = ZugferdDocumentBuilder::createNew($profile);

        (new ReflectionMethod($exporter, 'setPaymentMeans'))->invoke($exporter);
        (new ReflectionMethod($exporter, 'setPaymentTerms'))->invoke($exporter);

        return $exporter->xdocument->getContent();
    }

    private function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($xml));
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');

        return $xpath;
    }

    private function singleValue(DOMXPath $xpath, string $expression): string
    {
        $nodes = $xpath->query($expression);
        $this->assertCount(1, $nodes, $expression);

        return $nodes->item(0)->textContent;
    }
}
