<?php

namespace Tests\Unit;

use App\DataMapper\QuoteBackup;
use App\DataMapper\QuoteSync;
use App\Models\Quote;
use App\Services\Quote\QuoteOptions;
use App\Utils\Traits\CleanLineItems;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QuoteRevisionTest extends TestCase
{
    public function testEquivalentCleanedPayloadsHaveTheSameRevision(): void
    {
        $service = app(QuoteOptions::class);
        $item = ['product_key' => 'Work', 'notes' => 'Description', 'quantity' => 2, 'cost' => 10];
        $revision = $service->revision($this->makeQuote([$item]));

        foreach ([
            array_reverse($item, true),
            array_replace($item, ['quantity' => '2.00', 'cost' => '10.000']),
            $item + ['discount' => null, 'is_optional' => '0'],
            $item + ['ui_marker' => 'temporary', '_id' => 'temporary'],
            $item + ['net_cost' => 999, 'line_total' => 999, 'gross_line_total' => 999, 'tax_amount' => 999],
            $item + ['type_id' => '2', 'tax_id' => '2', 'unit_code' => 'DAY', 'date' => '2026-12-08'],
            (object) $item,
        ] as $equivalent_item) {
            $this->assertSame($revision, $service->revision($this->makeQuote([$equivalent_item])));
        }
    }

    #[DataProvider('meaningfulFields')]
    public function testWhitelistedChangesAlterTheRevision(string $field, mixed $value): void
    {
        $service = app(QuoteOptions::class);
        $item = ['product_key' => 'Work', 'notes' => 'Description', 'quantity' => 2, 'cost' => 10];

        $this->assertNotSame(
            $service->revision($this->makeQuote([$item])),
            $service->revision($this->makeQuote([array_replace($item, [$field => $value])]))
        );
    }

    public static function meaningfulFields(): array
    {
        return [
            ['product_key', 'Different work'], ['notes', 'Different description'],
            ['quantity', 3], ['cost', 10.125], ['discount', 5],
            ['is_amount_discount', true], ['is_optional', true],
            ['tax_name1', 'Tax A'], ['tax_rate1', 5],
            ['tax_name2', 'Tax B'], ['tax_rate2', 10],
            ['tax_name3', 'Tax C'], ['tax_rate3', 15],
            ['custom_value1', 'A'], ['custom_value2', 'B'],
            ['custom_value3', 'C'], ['custom_value4', 'D'],
        ];
    }

    public function testRowOrderCountAndOffsettingPricesRemainSignificant(): void
    {
        $service = app(QuoteOptions::class);
        $first = ['product_key' => 'A', 'quantity' => 1, 'cost' => 40];
        $second = ['product_key' => 'B', 'quantity' => 1, 'cost' => 60];
        $revision = $service->revision($this->makeQuote([$first, $second]));

        $this->assertNotSame($revision, $service->revision($this->makeQuote([$second, $first])));
        $this->assertNotSame($revision, $service->revision($this->makeQuote([$first])));
        $this->assertNotSame($revision, $service->revision($this->makeQuote([
            array_replace($first, ['cost' => 50]), array_replace($second, ['cost' => 50]),
        ])));
    }

    public function testHashingDoesNotRewriteStoredTextOrAttributes(): void
    {
        $service = app(QuoteOptions::class);
        $quote = $this->makeQuote([['notes' => "Intro\r# Heading", 'quantity' => 1, 'cost' => 10]]);
        $attributes = $quote->getAttributes();

        $service->revision($quote);

        $this->assertSame($attributes, $quote->getAttributes());
        $this->assertSame("Intro\r# Heading", $quote->line_items[0]->notes);
    }

    public function testEmptyHeaderTextSurvivesAnApiRoundTrip(): void
    {
        $service = app(QuoteOptions::class);
        $quote = $this->makeQuote([['quantity' => 1, 'cost' => 10]]);
        $fields = ['terms', 'public_notes', 'footer', 'number', 'po_number', 'tax_name1', 'tax_name2', 'tax_name3'];
        $quote->forceFill(array_fill_keys($fields, ''));
        $revision = $service->revision($quote);
        $quote->forceFill(array_fill_keys($fields, null));

        $this->assertSame($revision, $service->revision($quote));
        $this->assertNull($quote->terms);
    }

    public function testPollingDetectsSelectionAndLifecycleChangesSeparately(): void
    {
        $service = app(QuoteOptions::class);
        $quote = $this->makeQuote([['product_key' => 'Work', 'quantity' => 1, 'cost' => 10]]);
        $quote->status_id = Quote::STATUS_SENT;
        $quote->backup = new QuoteBackup(option_selection: [
            'confirmed_at' => '2026-12-07T00:00:00Z', 'key' => 'first',
            'state' => QuoteBackup::STATE_PENDING_ACCEPTANCE,
        ]);
        $revision = $service->revision($quote);
        $poll_revision = $service->revision($quote, for_polling: true);

        $this->assertNull($quote->sync);
        $quote->sync = new QuoteSync(invitations: [['invitation_key' => 'invitation', 'dn_id' => 'document']]);
        $this->assertSame($revision, $service->revision($quote));
        $this->assertSame($poll_revision, $service->revision($quote, for_polling: true));

        $quote->private_notes = 'Internal note';
        $this->assertSame($poll_revision, $service->revision($quote, for_polling: true));

        $quote->backup->option_selection['key'] = 'replacement';
        $this->assertSame($revision, $service->revision($quote));
        $this->assertNotSame($poll_revision, $service->revision($quote, for_polling: true));

        $poll_revision = $service->revision($quote, for_polling: true);
        $quote->backup->option_selection['state'] = QuoteBackup::STATE_ACCEPTED;
        $this->assertSame($revision, $service->revision($quote));
        $this->assertNotSame($poll_revision, $service->revision($quote, for_polling: true));

        $quote->backup->option_selection['state'] = QuoteBackup::STATE_PENDING_ACCEPTANCE;
        $poll_revision = $service->revision($quote, for_polling: true);
        $quote->status_id = Quote::STATUS_APPROVED;
        $this->assertSame($revision, $service->revision($quote));
        $this->assertNotSame($poll_revision, $service->revision($quote, for_polling: true));

        $poll_revision = $service->revision($quote, for_polling: true);
        $quote->sync->dn_completed = true;
        $this->assertSame($revision, $service->revision($quote));
        $this->assertNotSame($poll_revision, $service->revision($quote, for_polling: true));
    }

    public function testRevisionResponseUsesThePollingFingerprint(): void
    {
        $quote = $this->makeQuote([['product_key' => 'Work', 'quantity' => 1, 'cost' => 10]]);
        $request = \App\Http\Requests\ClientPortal\Quotes\ShowQuoteRequest::create(
            '/client/quotes/test', 'GET', ['revision' => 1]
        );
        $response = (new \App\Http\Controllers\ClientPortal\QuoteController())->show($request, $quote);

        $this->assertSame(app(QuoteOptions::class)->revision($quote, for_polling: true), $response->getData());
    }

    private function makeQuote(array $line_items): Quote
    {
        $cleaner = new class {
            use CleanLineItems;
        };
        $quote = new Quote();
        $quote->line_items = $cleaner->cleanItems($line_items);

        return $quote;
    }
}
