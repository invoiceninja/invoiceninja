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

use App\Helpers\Bank\EnableBanking\Transformer\AccountTransformer;
use App\Helpers\Bank\EnableBanking\Transformer\TransactionTransformer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Offline unit/feature coverage for the EnableBanking transformers.
 *
 * These tests exercise the pure transformation logic only; they do not hit the
 * EnableBanking HTTP API, so no credentials are required.
 */
#[CoversClass(TransactionTransformer::class)]
#[CoversClass(AccountTransformer::class)]
class EnableBankingTransformerTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    private function sampleTransaction(array $overrides = []): array
    {
        return array_merge([
            'entry_reference' => '5561990681',
            'transaction_amount' => ['currency' => 'EUR', 'amount' => '1.23'],
            'credit_debit_indicator' => 'CRDT',
            'status' => 'BOOK',
            'booking_date' => '2020-01-03',
            'note' => 'Invoice 1234',
            'debtor' => ['name' => 'MyPreferredAisp'],
            'debtor_account' => ['iban' => 'FI0455231152453547'],
        ], $overrides);
    }

    public function testTransformOnlyKeepsBookedTransactions()
    {
        $transformer = new TransactionTransformer($this->company);

        $result = $transformer->transform([
            'transactions' => [
                $this->sampleTransaction(['entry_reference' => 'booked-1', 'status' => 'BOOK']),
                $this->sampleTransaction(['entry_reference' => 'pending-1', 'status' => 'PDNG']),
            ],
        ]);

        $this->assertCount(1, $result);
        $this->assertEquals('booked-1', $result[0]['nordigen_transaction_id']);
    }

    public function testTransformThrowsOnMissingTransactionsKey()
    {
        $this->expectException(\Exception::class);

        (new TransactionTransformer($this->company))->transform([]);
    }

    public function testTransformTransactionMapsCoreFields()
    {
        $transformer = new TransactionTransformer($this->company);

        $data = $transformer->transformTransaction($this->sampleTransaction());

        $this->assertEquals('5561990681', $data['nordigen_transaction_id']);
        $this->assertEquals(1.23, $data['amount']);
        $this->assertEquals('CREDIT', $data['base_type']);
        $this->assertEquals('2020-01-03', $data['date']);
        // on a credit the debtor (payer) is the counterparty
        $this->assertEquals('FI0455231152453547', $data['participant']);
        $this->assertEquals('MyPreferredAisp', $data['participant_name']);
        $this->assertEquals('Invoice 1234', $data['description']);
    }

    public function testTransformTransactionDebitIndicator()
    {
        $transformer = new TransactionTransformer($this->company);

        $data = $transformer->transformTransaction($this->sampleTransaction([
            'credit_debit_indicator' => 'DBIT',
            'transaction_amount' => ['currency' => 'EUR', 'amount' => '-50.00'],
        ]));

        $this->assertEquals('DEBIT', $data['base_type']);
        // amount is always stored as an absolute value
        $this->assertEquals(50.00, $data['amount']);
    }

    public function testTransactionIdTokenIsNeverUsedAsIdentifier()
    {
        $transaction = $this->sampleTransaction(['transaction_id' => 'tx-42']);
        unset($transaction['entry_reference']);

        $data = (new TransactionTransformer($this->company))->transformTransaction($transaction);

        $this->assertStringStartsWith('eb_', $data['nordigen_transaction_id']);
        $this->assertStringNotContainsString('tx-42', $data['nordigen_transaction_id']);
    }

    public function testChangingTransactionIdTokenYieldsSameIdentifier()
    {
        $transformer = new TransactionTransformer($this->company);
        $base = $this->sampleTransaction();
        unset($base['entry_reference']);

        $first = $transformer->transform(['transactions' => [array_merge($base, ['transaction_id' => 'token-A'])]]);
        $second = $transformer->transform(['transactions' => [array_merge($base, ['transaction_id' => 'token-B'])]]);

        $this->assertCount(1, $first);
        $this->assertEquals($first[0]['nordigen_transaction_id'], $second[0]['nordigen_transaction_id']);
    }

    public function testIdenticalLookingTransactionsStaySeparate()
    {
        $transformer = new TransactionTransformer($this->company);
        $base = $this->sampleTransaction();
        unset($base['entry_reference']);

        $batch = ['transactions' => [
            array_merge($base, ['transaction_id' => 'token-A']),
            array_merge($base, ['transaction_id' => 'token-B']),
        ]];

        $first = $transformer->transform($batch);
        $this->assertCount(2, $first);
        $this->assertNotEquals($first[0]['nordigen_transaction_id'], $first[1]['nordigen_transaction_id']);

        // a later sync with fresh tokens produces the very same two identifiers
        $batch['transactions'][0]['transaction_id'] = 'token-C';
        $batch['transactions'][1]['transaction_id'] = 'token-D';
        $second = $transformer->transform($batch);

        $this->assertEquals(
            array_column($first, 'nordigen_transaction_id'),
            array_column($second, 'nordigen_transaction_id')
        );
    }

    public function testEntryReferenceKeepsPrecedenceOverFingerprint()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction(
            $this->sampleTransaction(['transaction_id' => 'tx-42'])
        );

        $this->assertEquals('5561990681', $data['nordigen_transaction_id']);
    }

    public function testTransformTransactionHashesWhenNoIdentifierIsPresent()
    {
        $transaction = $this->sampleTransaction();
        unset($transaction['entry_reference']);

        $transformer = new TransactionTransformer($this->company);
        $first = $transformer->transformTransaction($transaction);
        $second = $transformer->transformTransaction($transaction);

        $this->assertStringStartsWith('eb_', $first['nordigen_transaction_id']);
        // deterministic, so the same transaction is de-duplicated on the next sync
        $this->assertEquals($first['nordigen_transaction_id'], $second['nordigen_transaction_id']);
    }

    public function testTransformTransactionOnlyRequiresMandatoryFields()
    {
        // Only transaction_amount, credit_debit_indicator and status are required by the API.
        $data = (new TransactionTransformer($this->company))->transformTransaction([
            'transaction_amount' => ['currency' => 'EUR', 'amount' => '12.50'],
            'credit_debit_indicator' => 'DBIT',
            'status' => 'BOOK',
            'value_date' => '2020-02-01',
        ]);

        $this->assertEquals(12.50, $data['amount']);
        $this->assertEquals('DEBIT', $data['base_type']);
        $this->assertEquals('2020-02-01', $data['date']);
        $this->assertNull($data['participant']);
        $this->assertNotEmpty($data['description']);
    }

    public function testTransformTransactionSkipsTransactionWithoutDate()
    {
        $transaction = $this->sampleTransaction();
        unset($transaction['booking_date']);

        $this->assertNull((new TransactionTransformer($this->company))->transformTransaction($transaction));
    }

    public function testTransformTransactionAddsExchangeRate()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'exchange_rate' => [
                'unit_currency' => 'USD',
                'exchange_rate' => '2',
                'instructed_amount' => ['currency' => 'EUR', 'amount' => '1.23'],
            ],
        ]));

        $this->assertStringContainsString('= 2.46 USD', $data['description']);
    }

    public function testDescriptionCombinesRemittanceReferenceAndNote()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'remittance_information' => ['Invoice 2026-001', 'Gift for Alex'],
            'reference_number' => '+++090/9337/55493+++',
            'note' => 'Invoice 1234',
        ]));

        $this->assertEquals("Invoice 2026-001\nGift for Alex\n+++090/9337/55493+++\nInvoice 1234", $data['description']);
    }

    public function testDescriptionSkipsDuplicatesAndRepeatedReference()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'remittance_information' => ['RF07850352502356628678117', 'Ref RF07850352502356628678117', 'Gift for Alex', 'Gift for Alex'],
            'reference_number' => 'RF07850352502356628678117',
            'note' => null,
        ]));

        $this->assertEquals("RF07850352502356628678117\nRef RF07850352502356628678117\nGift for Alex", $data['description']);
    }

    public function testDescriptionFallsBackToGeneratedText()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'note' => null,
        ]));

        $this->assertStringContainsString('MyPreferredAisp', $data['description']);
    }

    public function testParticipantIsTheDebtorOnCredit()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'credit_debit_indicator' => 'CRDT',
            'debtor' => ['name' => 'Customer BV'],
            'debtor_account' => ['iban' => 'BE71096123456769'],
            'creditor' => ['name' => 'My Company'],
            'creditor_account' => ['iban' => 'BE68539007547034'],
        ]));

        $this->assertEquals('Customer BV', $data['participant_name']);
        $this->assertEquals('BE71096123456769', $data['participant']);
    }

    public function testParticipantIsTheCreditorOnDebit()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'credit_debit_indicator' => 'DBIT',
            'debtor' => ['name' => 'My Company'],
            'debtor_account' => ['iban' => 'BE68539007547034'],
            'creditor' => ['name' => 'Supplier NV'],
            'creditor_account' => ['iban' => 'BE71096123456769'],
        ]));

        $this->assertEquals('Supplier NV', $data['participant_name']);
        $this->assertEquals('BE71096123456769', $data['participant']);
    }

    public function testParticipantFallsBackToTheOtherSide()
    {
        $data = (new TransactionTransformer($this->company))->transformTransaction($this->sampleTransaction([
            'credit_debit_indicator' => 'DBIT',
            'debtor' => ['name' => 'Only Debtor'],
            'debtor_account' => ['iban' => 'BE68539007547034'],
        ]));

        $this->assertEquals('Only Debtor', $data['participant_name']);
        $this->assertEquals('BE68539007547034', $data['participant']);
    }

    public function testSelectBalancePrefersClosingBooked()
    {
        $balance = $this->invokeSelectBalance([
            ['balance_type' => 'ITBD', 'balance_amount' => ['amount' => '10.00', 'currency' => 'EUR']],
            ['balance_type' => 'CLBD', 'balance_amount' => ['amount' => '99.00', 'currency' => 'EUR']],
        ]);

        $this->assertEquals('99.00', $balance['balance_amount']['amount']);
    }

    public function testSelectBalanceFallsBackToFirst()
    {
        $balance = $this->invokeSelectBalance([
            ['balance_type' => 'ITBD', 'balance_amount' => ['amount' => '10.00', 'currency' => 'EUR']],
            ['balance_type' => 'XPCD', 'balance_amount' => ['amount' => '20.00', 'currency' => 'EUR']],
        ]);

        $this->assertEquals('10.00', $balance['balance_amount']['amount']);
    }

    public function testSelectBalanceHandlesEmptyList()
    {
        $this->assertEquals([], $this->invokeSelectBalance([]));
    }

    public function testMaskAccountNumber()
    {
        $transformer = new AccountTransformer();
        $method = new \ReflectionMethod($transformer, 'maskAccountNumber');
        $method->setAccessible(true);

        $this->assertEquals('**** 2453547', $method->invoke($transformer, 'FI0455231152453547'));
        $this->assertEquals('', $method->invoke($transformer, ''));
    }

    private function invokeSelectBalance(array $balances): array
    {
        $transformer = new AccountTransformer();
        $method = new \ReflectionMethod($transformer, 'selectBalance');
        $method->setAccessible(true);

        return $method->invoke($transformer, $balances);
    }
}
