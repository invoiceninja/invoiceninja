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

namespace Tests\Feature\Bank;

use App\Helpers\Bank\Nordigen\Transformer\TransactionTransformer;
use App\Models\Currency;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

class NordigenTransactionTransformerTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private TransactionTransformer $transformer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        $this->transformer = new TransactionTransformer($this->company);
    }

    #[DataProvider('descriptionSources')]
    public function testCollectsRemittanceDescriptions(array $sources, string $expected_description): void
    {
        $result = $this->transformer->transformTransaction(array_merge([
            'transactionId' => 'description-1',
            'bookingDate' => '2026-12-02',
            'transactionAmount' => ['currency' => 'EUR', 'amount' => '-7.90'],
            'creditorName' => 'Spusu Osterreich',
            'additionalInformation' => 'CARD-4690848337.1796206874328',
        ], $sources));

        $this->assertSame($expected_description, $result['description']);
        $this->assertSame('CARD-4690848337.1796206874328', $result['category_type']);
        $this->assertSame('description-1', $result['nordigen_transaction_id']);
        $this->assertSame('DEBIT', $result['base_type']);
        $this->assertSame(7.90, $result['amount']);
        $this->assertEquals(Currency::where('code', 'EUR')->value('id'), $result['currency_id']);
        $this->assertSame('Spusu Osterreich', $result['participant_name']);
    }

    public static function descriptionSources(): array
    {
        return [
            'all four fields in existing order' => [[
                'remittanceInformationStructured' => 'INV-10482',
                'remittanceInformationStructuredArray' => ['Customer C-773', 'December services'],
                'remittanceInformationUnstructured' => 'Payment from ACME',
                'remittanceInformationUnstructuredArray' => ['First line', 'Second line'],
            ], "INV-10482\nCustomer C-773\nDecember services\nPayment from ACME\nFirst line\nSecond line"],
            'reported card narrative' => [[
                'remittanceInformationUnstructured' => 'Card transaction of 7.90 EUR issued by Spusu Osterreich Wien',
            ], 'Card transaction of 7.90 EUR issued by Spusu Osterreich Wien'],
            'reported multiline remittance' => [[
                'remittanceInformationUnstructuredArray' => ['WEBCOMM MAINTENANCE NAS GLOBAL', 'CU3V26339L142118'],
            ], "WEBCOMM MAINTENANCE NAS GLOBAL\nCU3V26339L142118"],
            'keyed string arrays' => [[
                'remittanceInformationStructuredArray' => ['line1' => 'INV-10482', 'line2' => 'ACME'],
                'remittanceInformationUnstructuredArray' => ['line1' => 'Payment', 'line2' => 'December'],
            ], "INV-10482\nACME\nPayment\nDecember"],
            'sparse string arrays' => [[
                'remittanceInformationUnstructuredArray' => [2 => 'Payment', 5 => 'INV-10482'],
            ], "Payment\nINV-10482"],
            'blank earlier fields allow later text' => [[
                'remittanceInformationStructured' => '   ',
                'remittanceInformationStructuredArray' => [],
                'remittanceInformationUnstructured' => null,
                'remittanceInformationUnstructuredArray' => ['Payment'],
            ], 'Payment'],
            'blank and unsupported entries are skipped but string zero survives' => [[
                'remittanceInformationStructured' => false,
                'remittanceInformationStructuredArray' => 123,
                'remittanceInformationUnstructuredArray' => ['', ' ', null, false, 0, ['nested'], '0', 'Payment'],
            ], "0\nPayment"],
            'raw description excludes sibling metadata' => [[
                'remittanceInformationStructuredArray' => ['declined' => 'False', 'rawTransactionDescription' => 'Payment'],
                'remittanceInformationUnstructured' => 'INV-10482',
            ], "Payment\nINV-10482"],
            'raw description can contain multiple lines' => [[
                'remittanceInformationStructuredArray' => ['rawTransactionDescription' => ['Payment', 'INV-10482'], 'declined' => 'False'],
            ], "Payment\nINV-10482"],
            'empty raw description excludes sibling metadata' => [[
                'remittanceInformationStructuredArray' => ['rawTransactionDescription' => '', 'declined' => 'False'],
                'remittanceInformationUnstructured' => 'Payment',
            ], 'Payment'],
            'invalid raw description excludes sibling metadata' => [[
                'remittanceInformationStructuredArray' => ['rawTransactionDescription' => null, 'declined' => 'False'],
                'remittanceInformationUnstructured' => 'Payment',
            ], 'Payment'],
            'duplicate blocks preserve first original whitespace' => [[
                'remittanceInformationStructured' => ' Payment ',
                'remittanceInformationStructuredArray' => ['Payment'],
                'remittanceInformationUnstructured' => 'Payment',
                'remittanceInformationUnstructuredArray' => ['Payment'],
            ], ' Payment '],
            'repeated entries inside an array are preserved' => [[
                'remittanceInformationUnstructuredArray' => ['Payment', 'Payment', 'INV-10482'],
            ], "Payment\nPayment\nINV-10482"],
            'overlapping blocks and different casing are preserved' => [[
                'remittanceInformationStructured' => 'Payment',
                'remittanceInformationUnstructured' => 'payment',
                'remittanceInformationUnstructuredArray' => ['Payment', 'INV-10482'],
            ], "Payment\npayment\nPayment\nINV-10482"],
            'no remittance fields' => [[], ''],
            'only blank remittance fields' => [[
                'remittanceInformationStructured' => '',
                'remittanceInformationStructuredArray' => [null, ' '],
                'remittanceInformationUnstructured' => null,
                'remittanceInformationUnstructuredArray' => [],
            ], ''],
        ];
    }

    public function testCreditPrefersDebtorWhenBothPartiesArePresent(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'credit-1',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'Incoming payment',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '18.23',
            ],
            'debtorName' => 'Payer GmbH',
            'debtorAccount' => [
                'iban' => 'DE02120300000000202051',
            ],
            'creditorName' => 'BUDI SVOJ D.O.O.',
            'creditorAccount' => [
                'iban' => 'HR2723600001102578029',
            ],
        ]);

        $this->assertEquals('CREDIT', $result['base_type']);
        $this->assertEquals('Payer GmbH', $result['participant_name']);
        $this->assertEquals('DE02120300000000202051', $result['participant']);
    }

    public function testDebitPrefersCreditorWhenBothPartiesArePresent(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'L180262410010527',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'HR01 2203071265-260804-0',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '-18.23',
            ],
            'debtorName' => 'BUDI SVOJ D.O.O.',
            'debtorAccount' => [
                'iban' => 'HR2723600001102578029',
            ],
            'creditorName' => 'Payee d.o.o.',
            'creditorAccount' => [
                'iban' => 'HR1210010051863000160',
            ],
        ]);

        $this->assertEquals('DEBIT', $result['base_type']);
        $this->assertEquals(18.23, $result['amount']);
        $this->assertEquals('Payee d.o.o.', $result['participant_name']);
        $this->assertEquals('HR1210010051863000160', $result['participant']);
    }

    public function testDebitFallsBackToDebtorWhenCreditorIsMissing(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'debit-fallback',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'Card payment',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '-10.00',
            ],
            'debtorName' => 'Only Debtor',
            'debtorAccount' => [
                'iban' => 'HR2723600001102578029',
            ],
        ]);

        $this->assertEquals('DEBIT', $result['base_type']);
        $this->assertEquals('Only Debtor', $result['participant_name']);
        $this->assertEquals('HR2723600001102578029', $result['participant']);
    }

    public function testCreditFallsBackToCreditorWhenDebtorIsMissing(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'credit-fallback',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'Incoming payment',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '25.00',
            ],
            'creditorName' => 'Only Creditor',
            'creditorAccount' => [
                'iban' => 'DE02120300000000202051',
            ],
        ]);

        $this->assertEquals('CREDIT', $result['base_type']);
        $this->assertEquals('Only Creditor', $result['participant_name']);
        $this->assertEquals('DE02120300000000202051', $result['participant']);
    }

    public function testMissingCounterpartyFieldsLeaveParticipantNull(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'no-party',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'PAYMENT Alderaan Coffe',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '-15.00',
            ],
        ]);

        $this->assertEquals('DEBIT', $result['base_type']);
        $this->assertNull($result['participant']);
        $this->assertNull($result['participant_name']);
    }

    public function testAccountWithoutIbanIsIgnored(): void
    {
        $result = $this->transformer->transformTransaction([
            'transactionId' => 'no-iban',
            'bookingDate' => '2026-08-31',
            'remittanceInformationUnstructured' => 'Outgoing payment',
            'transactionAmount' => [
                'currency' => 'EUR',
                'amount' => '-18.23',
            ],
            'debtorName' => 'BUDI SVOJ D.O.O.',
            'debtorAccount' => [
                'iban' => 'HR2723600001102578029',
            ],
            'creditorName' => 'Payee d.o.o.',
            'creditorAccount' => [
                'bban' => '12345678',
            ],
        ]);

        $this->assertEquals('DEBIT', $result['base_type']);
        $this->assertEquals('Payee d.o.o.', $result['participant_name']);
        $this->assertEquals('HR2723600001102578029', $result['participant']);
    }
}
