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

namespace Tests\Feature\Assistant;

use App\Events\Payment\PaymentWasEmailed;
use App\Helpers\Cache\Atomic;
use App\Jobs\Cron\AutoBill;
use App\Jobs\Cron\RecurringInvoicesCron;
use App\Jobs\Entity\EmailEntity;
use App\Jobs\Payment\EmailPayment;
use App\Models\ClientContact;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Services\Email\Email;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Existing behaviour the app relies on. A failure here means the app must be
 * told, not that the assistant broke.
 */
class AssistantContractTest extends TestCase
{
    use AssistantTestData;
    use MakesHash;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAssistant();
    }

    protected function tearDown(): void
    {
        $this->tearDownAssistant();

        parent::tearDown();
    }

    public function testHostedLocksUseLocalCacheAndRespectExpiry(): void
    {
        $key = 'assistant:lock:'.$this->account->id;
        $this->assertTrue(Atomic::set($key, 'first', 5));
        $this->assertSame('first', Cache::store('array')->get($key));
        $this->assertFalse(Atomic::set($key, 'second', 5));
        $this->assertSame('first', Atomic::get($key));

        $this->travel(6)->seconds();
        $this->assertTrue(Atomic::set($key, 'second', 5));
        Atomic::del($key);
        $this->assertNull(Atomic::get($key));
    }

    public function testConvertingAQuoteSavesADraftInvoiceAndNeverASecond()
    {
        $balance = fn () => (float) $this->client->fresh()->balance;
        $before = $balance();

        // What convert_quotes says it leaves out is what the server refuses,
        // and one such quote refuses them all (so the app leaves them out).
        $refused = [
            $this->savedQuote(Quote::STATUS_CANCELLED),
            $this->savedQuote(Quote::STATUS_SENT, now()->subDays(9)->toDateString()),
        ];

        foreach ([Quote::STATUS_DRAFT, Quote::STATUS_SENT, Quote::STATUS_APPROVED, Quote::STATUS_REJECTED] as $status) {
            $quote = $this->savedQuote($status);

            foreach ($refused as $other) {
                $this->bulkQuotes('convert_to_invoice', [$quote, $other])->assertStatus(422);
            }
            $this->assertNull($quote->fresh()->invoice_id);

            $row = $this->bulkQuotes('convert_to_invoice', [$quote])->assertStatus(200)->json('data.0');
            $this->assertSame((string) Quote::STATUS_CONVERTED, $row['status_id']);

            // The quote's own row names the invoice: how the app settles it.
            $invoice = $this->withHeaders($this->headers())->getJson("/api/v1/invoices/{$row['invoice_id']}")
                ->assertStatus(200)
                ->assertJsonPath('data.status_id', (string) Invoice::STATUS_DRAFT)
                ->assertJsonPath('data.client_id', $this->client->hashed_id)
                ->json('data');
            $this->assertEquals($row['amount'], $invoice['amount']);
            $this->assertSame(now()->toDateString(), $invoice['date']);

            $this->bulkQuotes('convert_to_invoice', [$quote])->assertStatus(422);
            $this->assertSame($row['invoice_id'], $this->encodePrimaryKey($quote->fresh()->invoice_id));
        }

        // A draft is owed by nobody yet.
        $this->assertEquals($before, $balance());
    }

    public function testDeletingItsInvoiceTakesAConversionBack()
    {
        // How the app says a conversion is undone: the quote goes back to
        // sent, and is restored first where the settings archived it.
        $delete = fn (Quote $quote) => $this->withHeaders($this->headers())
            ->postJson('/api/v1/invoices/bulk', ['action' => 'delete', 'ids' => [$this->encodePrimaryKey($quote->invoice_id)]])
            ->assertStatus(200);

        $quote = $this->savedQuote(Quote::STATUS_APPROVED);
        $this->bulkQuotes('convert_to_invoice', [$quote])->assertStatus(200);
        $delete($quote->refresh());

        $quote->refresh();
        $this->assertNull($quote->invoice_id);
        $this->assertEquals(Quote::STATUS_SENT, $quote->status_id);

        $settings = $this->company->settings;
        $settings->auto_archive_quote = true;
        $this->company->settings = $settings;
        $this->company->save();
        // Its group's own setting would win.
        $this->client->group_settings_id = null;
        $this->client->save();

        $archived = $this->savedQuote(Quote::STATUS_APPROVED);
        $this->bulkQuotes('convert_to_invoice', [$archived])->assertStatus(200);
        $archived = Quote::withTrashed()->find($archived->id);
        $this->assertTrue($archived->trashed());
        $this->assertFalse((bool) $archived->is_deleted);

        $this->bulkQuotes('restore', [$archived])->assertStatus(200);
        $delete(Quote::withTrashed()->find($archived->id));
        $this->assertNull(Quote::withTrashed()->find($archived->id)->invoice_id);
    }

    public function testMarkingAQuoteSentChangesOnlyADraftAndNoBalance()
    {
        $before = (float) $this->client->fresh()->balance;
        $draft = $this->savedQuote(Quote::STATUS_DRAFT);
        DB::table('quotes')->where('id', $draft->id)->update(['number' => null]);
        $approved = $this->savedQuote(Quote::STATUS_APPROVED);

        $rows = array_column($this->bulkQuotes('mark_sent', [$draft, $approved])->assertStatus(200)->json('data'), null, 'id');
        $this->assertSame((string) Quote::STATUS_SENT, $rows[$draft->hashed_id]['status_id']);
        $this->assertNotSame('', $rows[$draft->hashed_id]['number']);
        $this->assertSame((string) Quote::STATUS_APPROVED, $rows[$approved->hashed_id]['status_id']);
        $this->assertEquals($before, (float) $this->client->fresh()->balance);

        // One past its valid-until date refuses them all, marked sent or
        // emailed, whatever its status.
        foreach ([Quote::STATUS_DRAFT, Quote::STATUS_SENT, Quote::STATUS_APPROVED] as $status) {
            $lapsed = $this->savedQuote($status, now()->subDays(9)->toDateString());
            $this->bulkQuotes('mark_sent', [$approved, $lapsed])->assertStatus(422);
            $this->bulkQuotes('email', [$approved, $lapsed], ['email_type' => 'quote'])->assertStatus(422);
        }
    }

    public function testEmailingADraftQuoteMarksItSentAndSendsTheQuoteTemplate()
    {
        Bus::fake([Email::class]);
        $draft = $this->savedQuote(Quote::STATUS_DRAFT);

        $this->bulkQuotes('email', [$draft], ['email_type' => 'quote'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.status_id', (string) Quote::STATUS_SENT);

        Bus::assertDispatched(Email::class, fn (Email $job) => $job->email_object->entity_id === $draft->id && $job->email_object->template === 'email_template_quote');

        // Verified accounts only, on the hosted service.
        $this->account->account_sms_verified = false;
        $this->account->save();
        $this->bulkQuotes('email', [$draft], ['email_type' => 'quote'])->assertStatus(400);
    }

    private function bulkQuotes(string $action, array $quotes, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->headers())->postJson('/api/v1/quotes/bulk', [
            'action' => $action,
            'ids' => array_map(fn (Quote $quote) => $quote->hashed_id, $quotes),
        ] + $extra);
    }

    private function savedQuote(int $status, ?string $due_date = null): Quote
    {
        $id = $this->withHeaders($this->headers())->postJson('/api/v1/quotes', [
            'client_id' => $this->client->hashed_id,
            'date' => now()->toDateString(),
            'line_items' => [['notes' => 'New logo', 'cost' => 80, 'quantity' => 12, 'type_id' => '1']],
        ])->assertStatus(200)->json('data.id');

        // Moved on and expired as time and its client would have, past what
        // the API lets a user save.
        DB::table('quotes')->where('id', $this->decodePrimaryKey($id))->update(['status_id' => $status, 'due_date' => $due_date]);

        return Quote::query()->find($this->decodePrimaryKey($id));
    }

    public function testAPaymentEmailsAReceiptUnlessItSaysNotTo()
    {
        // Why the app always sends `email_receipt`: left out, the client's
        // settings decide, and they email one by default.
        Bus::fake([EmailPayment::class]);
        $this->assertTrue((bool) $this->client->getSetting('client_manual_payment_notification'));
        $sent = fn () => Bus::dispatched(EmailPayment::class)->count();

        // Through MCP, as the app sends it.
        $id = $this->enterPayment(['amount' => 31, 'email_receipt' => 'false'])->assertJsonPath('result.structuredContent.status', 200)->json('result.structuredContent.body.data.id');
        $this->assertSame(0, $sent());
        $this->enterPayment(['amount' => 32, 'email_receipt' => 'true'])->assertJsonPath('result.structuredContent.status', 200);
        $this->assertSame(1, $sent());
        $this->enterPayment(['amount' => 33])->assertJsonPath('result.structuredContent.status', 200);
        $this->assertSame(2, $sent());

        // Emailed afterwards.
        $this->withHeaders($this->headers())->postJson('/api/v1/payments/bulk', ['action' => 'email', 'ids' => [$id]])
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $id);
        $this->assertSame(3, $sent());
    }

    public function testAPaymentPaysItsInvoicesAndKeepsTheRest()
    {
        [$full, $part] = [$this->sentInvoice(100), $this->sentInvoice(80)];
        $pays = fn (Invoice $invoice, float $amount) => ['invoice_id' => $invoice->hashed_id, 'amount' => $amount];
        $enter = fn (array $data) => $this->enterPayment($data + ['email_receipt' => 'false', 'date' => '2026-11-30']);

        // What enter_payment says an invoice can be paid is what the server
        // takes: at most its balance, together at most the payment.
        $enter(['amount' => 101, 'invoices' => [$pays($full, 101)]])->assertJsonPath('result.structuredContent.status', 422);
        $enter(['amount' => 50, 'invoices' => [$pays($full, 60)]])->assertJsonPath('result.structuredContent.status', 422);
        $this->assertEquals(100, $full->fresh()->balance);

        $payment = $enter([
            'amount' => 150,
            'type_id' => '15',
            'transaction_reference' => '1042',
            'invoices' => [$pays($full, 100), $pays($part, 30)],
        ])->assertJsonPath('result.structuredContent.status', 200)->json('result.structuredContent.body.data');

        // All that was sent can be read back: how a client whose request got
        // no answer finds out whether the payment was saved.
        $this->assertEquals([150, 130, '2026-11-30', '15', '1042', true], [$payment['amount'], $payment['applied'], $payment['date'], $payment['type_id'], $payment['transaction_reference'], $payment['is_manual']]);
        $this->assertSame($this->user->hashed_id, $payment['user_id']);
        $this->assertEquals([$full->hashed_id => 100, $part->hashed_id => 30], array_column($payment['paymentables'], 'amount', 'invoice_id'));
        $this->assertEquals([Invoice::STATUS_PAID, 0], [$full->fresh()->status_id, $full->fresh()->balance]);
        $this->assertEquals([Invoice::STATUS_PARTIAL, 50], [$part->fresh()->status_id, $part->fresh()->balance]);

        // Paid: no second payment of it.
        $enter(['amount' => 100, 'invoices' => [$pays($full, 100)]])->assertJsonPath('result.structuredContent.status', 422);

        // How the app says it is undone.
        $this->withHeaders($this->headers())->postJson('/api/v1/payments/bulk', ['action' => 'delete', 'ids' => [$payment['id']]])->assertStatus(200);
        $this->assertEquals([Invoice::STATUS_SENT, 100], [$full->fresh()->status_id, $full->fresh()->balance]);
        $this->assertEquals([Invoice::STATUS_SENT, 80], [$part->fresh()->status_id, $part->fresh()->balance]);
    }

    public function testAReceiptGoesToTheMainContactOrToThoseOfItsInvoice()
    {
        Event::fake([PaymentWasEmailed::class]);
        ClientContact::query()->where('client_id', $this->client->id)->forceDelete();
        $contact = fn (string $email, bool $primary, bool $send_email) => ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'email' => $email,
            'is_primary' => $primary,
            'send_email' => $send_email,
        ]);
        $contact('second@acme.test', false, true);
        $main = $contact('main@acme.test', true, true);
        $muted = $contact('muted@acme.test', false, false);
        $invoice = $this->sentInvoice(100);
        $payment = Payment::query()->find($this->decodePrimaryKey($this->enterPayment([
            'amount' => 100,
            'email_receipt' => 'false',
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 100]],
        ])->json('result.structuredContent.body.data.id')));
        $to = function () use ($payment) {
            $sent = [];
            Event::assertDispatched(PaymentWasEmailed::class, function (PaymentWasEmailed $event) use (&$sent) {
                $sent[] = $event->contact->email;

                return true;
            });

            return end($sent);
        };

        (new EmailPayment($payment, $this->company, null))->handle();
        $this->assertSame('main@acme.test', $to());

        // Set to email all contacts, it goes to those the paid invoice was
        // sent to and who get emails: here the only one does not, so nobody.
        $settings = $this->company->settings;
        $settings->payment_email_all_contacts = true;
        $this->company->settings = $settings;
        $this->company->save();
        $this->client->group_settings_id = null;
        $this->client->save();
        $invoice->invitations()->where('client_contact_id', $main->id)->forceDelete();
        DB::table('invoice_invitations')->where('invoice_id', $invoice->id)->update(['client_contact_id' => $muted->id]);

        Event::fake([PaymentWasEmailed::class]);
        (new EmailPayment($payment->fresh(), $this->company->fresh(), null))->handle();
        Event::assertNotDispatched(PaymentWasEmailed::class);
    }

    /** A payment through MCP, as the app enters one. */
    private function enterPayment(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->mcp('payments', 'store', ['data' => ['client_id' => $this->client->hashed_id] + $data]);
    }

    private function sentInvoice(float $amount): Invoice
    {
        $id = $this->withHeaders($this->headers())->postJson('/api/v1/invoices?mark_sent=true', [
            'client_id' => $this->client->hashed_id,
            'date' => '2026-11-01',
            'line_items' => [['notes' => 'Work', 'cost' => $amount, 'quantity' => 1, 'type_id' => '1']],
        ])->assertStatus(200)->json('data.id');

        return Invoice::query()->find($this->decodePrimaryKey($id));
    }

    public function testANewClientIsBilledInTheCompanysCurrencyAndItsContactEmailed()
    {
        // What the card says the server fills in, as the app sends one.
        $client = $this->saved('clients', [
            'name' => 'Acme Corp',
            'contacts' => [['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@acme.test', 'phone' => '555-0100']],
        ]);
        $this->assertSame((string) $this->company->settings->currency_id, $client['settings']['currency_id']);
        $this->assertSame((string) $this->company->settings->country_id, $client['country_id']);
        $this->assertCount(1, $client['contacts']);
        $this->assertTrue($client['contacts'][0]['send_email']);
        $this->assertSame(['Jane', 'Doe', 'jane@acme.test', '555-0100'], [$client['contacts'][0]['first_name'], $client['contacts'][0]['last_name'], $client['contacts'][0]['email'], $client['contacts'][0]['phone']]);
        $this->assertNotEmpty($client['number']);

        // Its own, and its terms; the server takes a second of the same name.
        $own = $this->saved('clients', ['name' => 'Acme Corp', 'country_id' => '276', 'settings' => ['currency_id' => '3', 'payment_terms' => '30']]);
        $this->assertNotSame($client['id'], $own['id']);
        $this->assertSame(['3', '30', '276'], [$own['settings']['currency_id'], $own['settings']['payment_terms'], $own['country_id']]);

        // How the app finds one like it: by a word of its name, or its email.
        foreach (['acme', 'jane@acme.test'] as $text) {
            $this->assertContains($client['id'], $this->listed('clients', ['filter' => $text, 'status' => 'active,archived']));
        }
    }

    public function testTwoProductsMayShareAKey()
    {
        // Why the app says one is already there.
        $product = ['product_key' => 'Logo design', 'price' => 450, 'notes' => 'Three concepts'];
        $first = $this->saved('products', $product);
        $second = $this->saved('products', $product);
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertEquals([450, 0, 1], [$first['price'], $first['cost'], $first['quantity']]);
        $this->assertEqualsCanonicalizing([$first['id'], $second['id']], $this->listed('products', ['product_key' => 'Logo design', 'status' => 'active,archived']));
    }

    public function testANewVendorTakesTheCompanysCurrencyAndIsFoundByName()
    {
        $vendor = $this->saved('vendors', ['name' => 'Corner Stationers', 'contacts' => [['email' => 'sales@corner.test']]]);
        $this->assertSame((string) $this->company->settings->currency_id, $vendor['currency_id']);
        $this->assertTrue($vendor['contacts'][0]['send_email']);

        foreach (['stationers', 'sales@corner.test'] as $text) {
            $this->assertSame([$vendor['id']], $this->listed('vendors', ['filter' => $text, 'status' => 'active,archived', 'sort' => 'name|asc']));
        }

        // No name, no vendor.
        $this->mcp('vendors', 'store', ['data' => ['contacts' => [['email' => 'x@corner.test']]]])->assertJsonPath('result.structuredContent.status', 422);
    }

    public function testAnExpenseIsSavedAsItIsSent()
    {
        // The company's expense settings are the app's to apply: the server
        // applies none of them to one it is sent.
        $this->company->mark_expenses_paid = true;
        $this->company->mark_expenses_invoiceable = true;
        $this->company->invoice_expense_documents = true;
        $this->company->expense_inclusive_taxes = true;
        $this->company->save();

        $expense = $this->saved('expenses', ['amount' => 42.5, 'date' => '2026-11-30', 'public_notes' => 'Taxi']);
        $this->assertEquals([42.5, '2026-11-30', '', false, false, false, 'Taxi'], [
            $expense['amount'], $expense['date'], $expense['payment_date'], $expense['should_be_invoiced'],
            $expense['invoice_documents'], $expense['uses_inclusive_taxes'], $expense['public_notes'],
        ]);
        $this->assertSame((string) $this->company->settings->currency_id, $expense['currency_id']);

        // Its client is its project's, whoever it was sent for.
        $project = \App\Models\Project::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'client_id' => $this->client->id]);
        $other = $this->saved('clients', ['name' => 'Another']);
        $expense = $this->saved('expenses', ['amount' => 10, 'project_id' => $project->hashed_id, 'client_id' => $other['id']]);
        $this->assertSame($this->client->hashed_id, $expense['client_id']);
    }

    public function testAnExpenseSavedAsPaidEmailsItsVendorWhereTheCompanySaysSo()
    {
        // Why the app saves one as not paid there: the assistant emails nobody
        // it didn't say.
        Bus::fake([\App\Jobs\Expense\VendorExpenseNotify::class]);
        $vendor = $this->saved('vendors', ['name' => 'Corner Stationers', 'contacts' => [['email' => 'sales@corner.test']]]);
        $expense = ['amount' => 12, 'vendor_id' => $vendor['id'], 'payment_date' => '2026-11-30'];
        $sent = fn () => Bus::dispatched(\App\Jobs\Expense\VendorExpenseNotify::class)->count();

        $this->saved('expenses', $expense);
        $this->assertSame(0, $sent());

        $this->company->notify_vendor_when_paid = true;
        $this->company->save();
        $this->saved('expenses', array_diff_key($expense, ['payment_date' => 0]) + ['payment_type_id' => '15', 'transaction_reference' => '1042']);
        $this->assertSame(0, $sent());
        $this->saved('expenses', $expense);
        $this->assertSame(1, $sent());
    }

    public function testExpensesAreFoundAsTheToolSays()
    {
        $vendor = $this->saved('vendors', ['name' => 'Corner Stationers']);
        $category = \App\Models\ExpenseCategory::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'name' => 'Zeppelins']);
        $plain = $this->saved('expenses', ['amount' => 11, 'date' => '2031-01-31']);
        $billable = $this->saved('expenses', ['amount' => 12, 'date' => '2031-01-01', 'should_be_invoiced' => true, 'vendor_id' => $vendor['id'], 'client_id' => $this->client->hashed_id]);
        $paid = $this->saved('expenses', ['amount' => 13, 'date' => '2031-02-01', 'payment_date' => '2031-02-01', 'category_id' => $this->encodePrimaryKey($category->id)]);
        $billed = $this->saved('expenses', ['amount' => 14, 'date' => '2031-01-15', 'should_be_invoiced' => true]);
        DB::table('expenses')->where('id', $this->decodePrimaryKey($billed['id']))->update(['invoice_id' => $this->invoice->id]);
        $find = fn (array $query) => $this->listed('expenses', $query + ['status' => 'active,archived', 'sort' => 'date|desc']);
        $january = ['date_range' => 'date,2031-01-01,2031-01-31 23:59:59'];

        // Both ends of the range, and its order.
        $this->assertSame([$plain['id'], $billed['id'], $billable['id']], $find($january));
        $this->assertSame([$billed['id'], $billable['id'], $plain['id']], $this->listed('expenses', $january + ['status' => 'active,archived', 'sort' => 'amount|desc']));

        $this->assertSame([$billable['id']], $find($january + ['client_status' => 'pending']));
        $this->assertSame([$billed['id']], $find($january + ['client_status' => 'invoiced']));
        $unpaid = $find(['client_status' => 'unpaid', 'date_range' => 'date,2031-01-01,2031-02-28 23:59:59']);
        $this->assertEqualsCanonicalizing([$plain['id'], $billed['id'], $billable['id']], $unpaid);

        $this->assertSame([$billable['id']], $find(['vendor_id' => $vendor['id']]));
        $this->assertSame([$billable['id']], $find($january + ['client_id' => $this->client->hashed_id]));
        $this->assertSame([$paid['id']], $find(['categories' => $this->encodePrimaryKey($category->id)]));
        $this->assertSame([$paid['id']], $find(['filter' => 'zeppelin']));
        $this->assertSame([$billable['id']], $find(['filter' => 'stationers']));
        // How the app finds one entered twice.
        $this->assertSame([$plain['id']], $find(['amount' => '11.0', 'date_range' => 'date,2031-01-31,2031-01-31 23:59:59']));

        $names = fn (array $query) => array_column($this->mcp('expense_categories', 'index', ['query' => $query])->json('result.structuredContent.body.data'), 'name');
        $this->assertSame(['Zeppelins'], $names(['filter' => 'zepp', 'status' => 'active', 'sort' => 'name|asc']));

        $project = \App\Models\Project::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'client_id' => $this->client->id, 'name' => 'Airship']);
        $this->assertSame([$project->hashed_id], $this->listed('projects', ['filter' => 'airsh', 'status' => 'active', 'sort' => 'name|asc']));
        $this->assertContains($project->hashed_id, $this->listed('projects', ['client_id' => $this->client->hashed_id, 'status' => 'active']));
    }

    /** One MCP call, as the app makes it. */
    private function mcp(string $tool, string $operation, array $arguments): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->headers())->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => ['operation' => $operation] + $arguments],
        ])->assertStatus(200);
    }

    /** A new record, through MCP. */
    private function saved(string $tool, array $data): array
    {
        return $this->mcp($tool, 'store', ['data' => $data])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data');
    }

    /** The ids a list read answers, through MCP. */
    private function listed(string $tool, array $query): array
    {
        return array_column($this->mcp($tool, 'index', ['query' => $query + ['per_page' => '25']])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data'), 'id');
    }

    public function testATaskIsSavedAsItsCardSays()
    {
        Bus::fake([\App\Jobs\Task\TaskAssigned::class]);
        $this->client->group_settings_id = null;
        $settings = $this->client->settings;
        $settings->default_task_rate = 80;
        $settings->task_round_up = true;
        $settings->task_round_to_nearest = 900;
        $this->client->settings = $settings;
        $this->client->save();
        $start = 1796288400;

        // Its project's client, whoever it was sent for, and its rate from the
        // project, else the client.
        $project = $this->saved('projects', ['name' => 'Airship', 'client_id' => $this->client->hashed_id, 'task_rate' => 120]);
        $other = $this->saved('clients', ['name' => 'Another']);
        $task = $this->saved('tasks', ['description' => 'Rigging', 'project_id' => $project['id'], 'client_id' => $other['id']]);
        $this->assertSame([$this->client->hashed_id, $project['id']], [$task['client_id'], $task['project_id']]);
        $this->assertEquals(120, $task['rate']);
        $this->assertSame('[]', $task['time_log']);
        $this->assertFalse($task['is_running']);
        $this->assertNotEmpty($task['status_id']);

        $task = $this->saved('tasks', ['description' => 'Rigging', 'client_id' => $this->client->hashed_id, 'rate' => 50]);
        $this->assertEquals(50, $task['rate']);

        // The time it was sent, its end rounded up as the client's settings say.
        $task = $this->saved('tasks', ['description' => 'Rigging', 'client_id' => $this->client->hashed_id, 'time_log' => json_encode([[$start, $start + 1000, '', false]])]);
        $this->assertEquals(80, $task['rate']);
        $this->assertSame([[$start, $start + 1800, '', false]], json_decode($task['time_log'], true));

        // Or down.
        $settings->task_round_up = false;
        $this->client->settings = $settings;
        $this->client->save();
        foreach ([1000 => 900, 1800 => 1800] as $length => $saved) {
            $task = $this->saved('tasks', ['description' => 'Rigging', 'client_id' => $this->client->hashed_id, 'time_log' => json_encode([[$start, $start + $length, '', true]])]);
            $this->assertSame([[$start, $start + $saved, '', true]], json_decode($task['time_log'], true));
        }

        // A timer begun with it.
        $task = $this->saved('tasks', ['description' => 'Rigging', 'time_log' => json_encode([[$start, 0, '', true]])]);
        $this->assertTrue($task['is_running']);

        // Assigning it may email whom it is assigned to; not assigning doesn't.
        Bus::assertNotDispatched(\App\Jobs\Task\TaskAssigned::class);
        $this->saved('tasks', ['description' => 'Rigging', 'assigned_user_id' => $this->user->hashed_id]);
        Bus::assertDispatchedTimes(\App\Jobs\Task\TaskAssigned::class, 1);
    }

    public function testTimersAreStartedAndStoppedAsTheirCardsSay()
    {
        $this->client->group_settings_id = null;
        $settings = $this->client->settings;
        $settings->task_round_up = true;
        $settings->task_round_to_nearest = 900;
        $this->client->settings = $settings;
        $this->client->save();

        $bulk = fn (string $action, array $task) => $this->mcp('tasks', 'bulk', ['data' => ['action' => $action, 'ids' => [$task['id']]]])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data.0');
        $log = fn (array $task) => json_decode($task['time_log'] ?: '[]', true);
        $past = time() - 7200;

        // A new entry after the ones it has, and only one.
        $worked = $this->saved('tasks', ['description' => 'Rigging', 'client_id' => $this->client->hashed_id, 'time_log' => json_encode([[$past, $past + 1800, 'a', false]])]);
        $started = $bulk('start', $worked);
        $this->assertCount(2, $log($started));
        $this->assertSame([0, '', true], array_slice($log($started)[1], 1));
        $this->assertCount(2, $log($bulk('start', $started)));

        // Another's keeps running.
        $fresh = $bulk('start', $this->saved('tasks', ['description' => 'Ballast']));
        $this->assertSame(0, $log($fresh)[0][1]);

        // The app finds what is running by its time log: an entry with no end.
        $running = ['status' => 'active', 'filter' => ',0,"', 'sort' => 'date|desc'];
        $this->assertEqualsCanonicalizing([$started['id'], $fresh['id']], $this->listed('tasks', $running));

        // Stopped: its end rounded up, and no other entry changed.
        DB::table('tasks')->where('id', $this->decodePrimaryKey($started['id']))->update(['time_log' => json_encode([[$past, $past + 1800, 'a', false], [time() - 1000, 0, '', true]])]);
        $stopped = $log($bulk('stop', $started));
        $this->assertSame([$past, $past + 1800, 'a', false], $stopped[0]);
        $this->assertSame(1800, $stopped[1][1] - $stopped[1][0]);
        $this->assertSame($stopped, $log($bulk('stop', $started)));
        $this->assertSame([$fresh['id']], $this->listed('tasks', $running));

        // Not once it is billed; and one booked ahead gets an entry over its own.
        DB::table('tasks')->where('id', $this->decodePrimaryKey($worked['id']))->update(['invoice_id' => $this->invoice->id]);
        $this->assertSame($stopped, $log($bulk('start', $worked)));
        $booked = $this->saved('tasks', ['description' => 'Launch', 'time_log' => json_encode([[time() + 3600, time() + 7200, '', true]])]);
        $this->assertSame(0, $log($bulk('start', $booked))[1][1]);
    }

    public function testTasksAreFoundAsTheToolSays()
    {
        $project = $this->saved('projects', ['name' => 'Airship', 'client_id' => $this->client->hashed_id]);
        $in = $this->saved('tasks', ['description' => 'Rigging', 'project_id' => $project['id']]);
        $for = $this->saved('tasks', ['description' => 'Zeppelin ballast', 'client_id' => $this->client->hashed_id]);
        $billed = $this->saved('tasks', ['description' => 'Rigging', 'project_id' => $project['id']]);
        DB::table('tasks')->where('id', $this->decodePrimaryKey($billed['id']))->update(['invoice_id' => $this->invoice->id]);
        $find = fn (array $query, string $status = 'active') => $this->listed('tasks', $query + ['status' => $status, 'sort' => 'date|desc']);

        $this->assertEqualsCanonicalizing([$in['id'], $billed['id']], $find(['project_id' => $project['id']]));
        $this->assertSame([$in['id']], $find(['project_id' => $project['id'], 'client_status' => 'uninvoiced']));
        $this->assertSame([$billed['id']], $find(['project_id' => $project['id'], 'client_status' => 'invoiced']));
        $this->assertContains($for['id'], $find(['client_id' => $this->client->hashed_id]));
        $this->assertSame([$for['id']], $find(['number' => $for['number']]));
        $this->assertSame([$for['id']], $find(['filter' => 'zeppelin']));
        $this->assertEqualsCanonicalizing([$in['id'], $billed['id']], $find(['filter' => 'airship']));

        // The latest begun first.
        $start = strtotime('2031-02-01 12:00:00');
        $late = $this->saved('tasks', ['description' => 'Skywards', 'time_log' => json_encode([[$start + 864000, $start + 867600, '', true]])]);
        $early = $this->saved('tasks', ['description' => 'Skywards', 'time_log' => json_encode([[$start, $start + 3600, '', true]])]);
        $this->assertSame([$late['id'], $early['id']], $find(['filter' => 'skywards']));
    }

    public function testBillingAProjectIsAnInvoiceTheAppStores()
    {
        $start = strtotime('2026-11-02 09:00:00');
        $project = $this->saved('projects', ['name' => 'Airship', 'client_id' => $this->client->hashed_id]);
        $task = $this->saved('tasks', ['description' => 'Rigging', 'project_id' => $project['id'], 'rate' => 100, 'time_log' => json_encode([[$start, $start + 5400, '', true]])]);
        $expense = $this->saved('expenses', ['amount' => 40, 'project_id' => $project['id'], 'should_be_invoiced' => true]);

        // The bulk action builds an invoice and saves nothing: should it ever
        // save one, invoice_project can move to it.
        $count = fn () => Invoice::withTrashed()->where('company_id', $this->company->id)->count();
        $before = $count();
        $this->mcp('projects', 'bulk', ['data' => ['action' => 'invoice', 'ids' => [$project['id']]]])->assertJsonPath('result.structuredContent.status', 200);
        $this->assertSame($before, $count());

        $invoice = $this->saved('invoices', [
            'client_id' => $this->client->hashed_id,
            'project_id' => $project['id'],
            'is_amount_discount' => false,
            'line_items' => [
                ['notes' => 'Taxi', 'cost' => 40, 'quantity' => 1, 'type_id' => '1', 'expense_id' => $expense['id']],
                ['notes' => 'Rigging', 'cost' => 100, 'quantity' => 1.5, 'type_id' => '2', 'task_id' => $task['id']],
            ],
        ]);
        $this->assertEquals([(string) Invoice::STATUS_DRAFT, 190, $project['id']], [$invoice['status_id'], $invoice['amount'], $invoice['project_id']]);
        // What saving it does outside a transaction, which every test is in.
        Invoice::query()->find($this->decodePrimaryKey($invoice['id']))->service()->linkEntities()->save();
        $invoiceOf = fn (string $tool, string $type, array $row) => $this->mcp($tool, 'show', ['parameters' => [$type => $row['id']]])->json('result.structuredContent.body.data.invoice_id');

        // How the app settles a lost answer, and why it is never billed twice.
        $this->assertSame($invoice['id'], $invoiceOf('tasks', 'task', $task));
        $this->assertSame($invoice['id'], $invoiceOf('expenses', 'expense', $expense));
        $this->assertSame([], $this->listed('tasks', ['project_id' => $project['id'], 'client_status' => 'uninvoiced', 'status' => 'active']));
        $this->assertSame([], $this->listed('expenses', ['project_id' => $project['id'], 'client_status' => 'pending', 'status' => 'active']));

        // Deleting the draft makes them billable again.
        $this->withHeaders($this->headers())->postJson('/api/v1/invoices/bulk', ['action' => 'delete', 'ids' => [$invoice['id']]])->assertStatus(200);
        $this->assertSame('', $invoiceOf('tasks', 'task', $task));
        $this->assertSame('', $invoiceOf('expenses', 'expense', $expense));
    }

    public function testEachTypeIsArchivedAndRestored()
    {
        $project = $this->saved('projects', ['name' => 'Airship', 'client_id' => $this->client->hashed_id]);
        $records = [
            'invoices' => $this->sentInvoice(10)->hashed_id,
            'quotes' => $this->savedQuote(Quote::STATUS_SENT)->hashed_id,
            'clients' => $this->saved('clients', ['name' => 'Acme'])['id'],
            'products' => $this->saved('products', ['product_key' => 'Logo', 'price' => 1])['id'],
            'payments' => $this->saved('payments', ['client_id' => $this->client->hashed_id, 'amount' => 5, 'date' => '2026-11-01', 'email_receipt' => 'false'])['id'],
            'tasks' => $this->saved('tasks', ['description' => 'Rigging'])['id'],
            'expenses' => $this->saved('expenses', ['amount' => 1])['id'],
            'projects' => $project['id'],
            'vendors' => $this->saved('vendors', ['name' => 'Staples'])['id'],
        ];
        $bulk = fn (string $tool, string $action, string $id) => $this->mcp($tool, 'bulk', ['data' => ['action' => $action, 'ids' => [$id]]])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data.0');

        foreach ($records as $tool => $id) {
            $show = fn () => $this->mcp($tool, 'show', ['parameters' => [rtrim($tool, 's') => $id]])->json('result.structuredContent.body.data');

            $this->assertGreaterThan(0, $bulk($tool, 'archive', $id)['archived_at'], $tool);
            $this->assertFalse($show()['is_deleted'], $tool);
            $this->assertContains($id, $this->listed($tool, ['status' => 'archived']), $tool);
            $this->assertNotContains($id, $this->listed($tool, ['status' => 'active']), $tool);

            $this->assertEquals(0, $bulk($tool, 'restore', $id)['archived_at'], $tool);
            $this->assertNotContains($id, $this->listed($tool, ['status' => 'archived']), $tool);
        }

        // What is owed stays owed.
        $invoice = Invoice::query()->find($this->decodePrimaryKey($records['invoices']));
        $this->assertEquals([10, Invoice::STATUS_SENT], [$invoice->balance, $invoice->status_id]);
    }

    /** The forecast's daily buckets from [$start], as the app asks for them, by day. */
    private function forecast(string $start): array
    {
        $buckets = $this->mcp('charts', 'cashflow_forecast', ['data' => [
            'start_date' => $start,
            'end_date' => now()->addDays(90)->toDateString(),
            'bucket_type' => 'daily',
        ]])->assertJsonPath('result.structuredContent.status', 200)->json('result.structuredContent.body.buckets');

        return array_column($buckets, null, 'period');
    }

    public function testTheForecastPutsLateMoneyOnTheServersOwnDay()
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $late = fn (array $days) => $days[$today]['inflows']['outstanding_invoices'] ?? null;

        $before = $late($this->forecast($yesterday));
        // Long past when its client usually pays.
        $invoice = $this->sentInvoice(321);
        $days = $this->forecast($yesterday);

        // A day each, the last one too, and what the app reads of each.
        $this->assertSame(92, count($days));
        $this->assertArrayHasKey(now()->addDays(90)->toDateString(), $days);
        $this->assertEqualsWithDelta($before['amount'] + 321, $late($days)['amount'], 0.01);
        $this->assertSame($before['count'] + 1, $late($days)['count']);

        foreach (['recurring_invoices', 'quote_pipeline'] as $part) {
            $this->assertArrayHasKey('amount', $days[$today]['inflows'][$part]);
        }
        foreach (['recurring_expenses', 'one_off_expenses'] as $part) {
            $this->assertArrayHasKey('amount', $days[$today]['outflows'][$part]);
        }

        // Why the app asks from yesterday: from a device's today that is the
        // server's tomorrow, all of the late money is left out.
        $ahead = $this->forecast(now()->addDay()->toDateString());
        $this->assertEqualsWithDelta(0, collect($ahead)->sum('inflows.outstanding_invoices.amount') - collect($days)->except([$yesterday, $today])->sum('inflows.outstanding_invoices.amount'), 0.01);

        // Other people's invoices are not counted for someone who sees only
        // their own: created by them, whoever they are assigned to.
        $company_user = $this->companyUser();
        $company_user->forceFill(['is_admin' => false, 'is_owner' => false, 'permissions' => 'view_dashboard,view_invoice'])->save();
        $this->assertEqualsWithDelta($late($days)['amount'], $late($this->forecast($yesterday))['amount'], 0.01);
        $colleague = \App\Models\User::factory()->create(['account_id' => $this->account->id, 'email' => Str::random(20).'@example.com', 'phone' => null]);
        DB::table('invoices')->where('id', $invoice->id)->update(['user_id' => $colleague->id, 'assigned_user_id' => $this->user->id]);
        $this->assertEqualsWithDelta($before['amount'], $late($this->forecast($yesterday))['amount'], 0.01);
        $company_user->forceFill(['permissions' => 'view_invoice,view_dashboard,view_all'])->save();
        $this->assertEqualsWithDelta($late($days)['amount'], $late($this->forecast($yesterday))['amount'], 0.01);

        // And no one without the dashboard.
        $company_user->forceFill(['permissions' => 'view_invoice'])->save();
        foreach (['cashflow_forecast', 'client_payment_analytics'] as $operation) {
            $this->assertContains($this->mcp('charts', $operation, [])->json('result.structuredContent.status'), [401, 403]);
        }
    }

    public function testOnlyPaidInvoicesSayHowAClientPays()
    {
        $client = $this->saved('clients', ['name' => 'Acme', 'contacts' => [['first_name' => 'Jane', 'email' => 'jane@acme.test']]])['id'];
        $analytics = fn () => array_column($this->mcp('charts', 'client_payment_analytics', [])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.clients'), null, 'client_id')[$client] ?? null;
        $invoice = fn (string $due) => $this->withHeaders($this->headers())->postJson('/api/v1/invoices?mark_sent=true', [
            'client_id' => $client,
            'date' => '2026-01-01',
            'due_date' => $due,
            'line_items' => [['notes' => 'Work', 'cost' => 10, 'quantity' => 1, 'type_id' => '1']],
        ])->assertStatus(200)->json('data.id');
        $pay = fn (string $invoice, string $date) => $this->saved('payments', [
            'client_id' => $client,
            'amount' => 10,
            'date' => $date,
            'email_receipt' => 'false',
            'invoices' => [['invoice_id' => $invoice, 'amount' => 10]],
        ]);

        // Long overdue, and never paid: no word of it.
        $invoice('2026-01-02');
        $this->assertNull($analytics());

        $pay($invoice('2026-01-10'), '2026-01-31');
        $pay($invoice('2026-01-10'), '2026-01-05');

        // The figures the app shows: days from the invoice's date, and how many
        // came after the due date.
        $row = $analytics();
        $this->assertSame([2, 1], [$row['total_invoices'], $row['late_invoices']]);
        $this->assertEquals(17, $row['avg_payment_days']);
    }

    /**
     * The app never restores what could charge a client's saved card: this is
     * what it reads to tell.
     */
    public function testWhatARestoreCouldChargeCanBeRead()
    {
        $client = $this->client;
        $gateway = \App\Models\CompanyGateway::query()->where('company_id', $this->company->id)->first();
        $token = new \App\Models\ClientGatewayToken();
        $token->forceFill([
            'company_id' => $this->company->id,
            'client_id' => $client->id,
            'company_gateway_id' => $gateway->id ?? 1,
            'gateway_type_id' => \App\Models\GatewayType::CREDIT_CARD,
            'token' => 'pm_1',
            'gateway_customer_reference' => 'cus_1',
        ])->saveQuietly();

        $invoice = $this->sentInvoice(10);
        $invoice->forceFill(['auto_bill_enabled' => true, 'due_date' => now()->subDay()->toDateString()])->saveQuietly();
        $charged = fn () => \App\Jobs\Cron\AutoBillCron::autoBillableInvoicesQuery()->whereKey($invoice->id)->exists();

        // Archiving the client does not stop it, archiving the invoice does.
        $this->assertTrue($charged());
        $client->delete();
        $this->assertTrue($charged());
        $invoice->delete();
        $this->assertFalse($charged());
        $invoice->restore();
        $this->assertTrue($charged());

        $unpaid = $this->mcp('invoices', 'index', ['query' => ['client_id' => $client->hashed_id, 'client_status' => 'unpaid', 'status' => 'active', 'per_page' => '25']])
            ->json('result.structuredContent.body.data');
        $this->assertTrue(array_column($unpaid, 'auto_bill_enabled', 'id')[$invoice->hashed_id]);

        // A payment schedule charges the card whatever the invoice says.
        $show = fn () => $this->mcp('invoices', 'show', ['parameters' => ['invoice' => $invoice->hashed_id], 'query' => ['show_schedule' => 'true']])
            ->json('result.structuredContent.body.data.schedule');
        $this->assertSame([], $show());
        $this->withHeaders($this->headers())->postJson("/api/v1/invoices/{$invoice->hashed_id}/payment_schedule", [
            'next_run' => '2030-01-01',
            'frequency_id' => 5,
            'remaining_cycles' => 2,
            'parameters' => ['auto_bill' => true],
        ])->assertStatus(200);
        $this->assertTrue($show()[0]['auto_bill']);

        // A recurring invoice of the archived client: only the active one that
        // is not archived itself.
        $recurring = fn (int $status) => \App\Models\RecurringInvoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
            'status_id' => $status,
            'auto_bill' => 'always',
        ]);
        $active = $recurring(\App\Models\RecurringInvoice::STATUS_ACTIVE);
        $recurring(\App\Models\RecurringInvoice::STATUS_PAUSED);
        $recurring(\App\Models\RecurringInvoice::STATUS_ACTIVE)->delete();
        $read = fn () => $this->mcp('recurring_invoices', 'index', ['query' => ['client_id' => $client->hashed_id, 'client_status' => 'active', 'status' => 'active', 'per_page' => '25']])
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data');
        $billed = fn () => array_keys(array_column($read(), 'auto_bill', 'id'), 'always', true);
        $this->assertSame([$active->hashed_id], $billed());

        // A user who may not see every record is listed only their own, with
        // nothing in the answer to say there are more. So an empty list does
        // not prove that nothing recurring would charge the client, nor a list
        // of a project's tasks that it has no others to bill.
        $task = $this->saved('tasks', ['description' => 'Rigging', 'client_id' => $client->hashed_id])['id'];
        $this->companyUser()->forceFill(['is_admin' => false, 'is_owner' => false, 'permissions' => 'create_invoice'])->save();
        $colleague = \App\Models\User::factory()->create(['account_id' => $this->account->id, 'email' => Str::random(20).'@example.com', 'phone' => null]);
        DB::table('recurring_invoices')->where('id', $active->id)->update(['user_id' => $colleague->id, 'assigned_user_id' => null]);
        $this->assertSame([], $billed());
        $this->assertContains($task, $this->listed('tasks', ['status' => 'active']));
        DB::table('tasks')->where('id', $this->decodePrimaryKey($task))->update(['user_id' => $colleague->id, 'assigned_user_id' => null]);
        $this->assertNotContains($task, $this->listed('tasks', ['status' => 'active']));
    }

    /** A recurring invoice as the app saves one. */
    private function recurring(array $data = []): array
    {
        return $data + [
            'client_id' => $this->client->hashed_id,
            'date' => now()->toDateString(),
            'is_amount_discount' => false,
            'line_items' => [['notes' => 'Hosting :MONTH', 'cost' => 80, 'quantity' => 1, 'type_id' => '1']],
            'frequency_id' => '5',
            'next_send_date' => now()->toDateString(),
            'remaining_cycles' => -1,
            'due_date_days' => 'terms',
            'auto_bill' => 'off',
        ];
    }

    /** A client with a saved card, whose settings charge it as each recurring invoice goes out, and email them. */
    private function chargesRecurring(): void
    {
        $settings = $this->company->settings;
        $settings->auto_bill = 'always';
        $settings->auto_bill_date = 'on_send_date';
        $settings->auto_email_invoice = true;
        $this->company->settings = $settings;
        $this->company->save();
        // Its group's own settings would win.
        $this->client->group_settings_id = null;
        $this->client->save();

        $token = new \App\Models\ClientGatewayToken();
        $token->forceFill([
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'company_gateway_id' => \App\Models\CompanyGateway::query()->where('company_id', $this->company->id)->value('id') ?? 1,
            'gateway_type_id' => \App\Models\GatewayType::CREDIT_CARD,
            'token' => 'pm_1',
            'gateway_customer_reference' => 'cus_1',
        ])->saveQuietly();

        // Only the one under test is sent.
        DB::table('recurring_invoices')->update(['status_id' => RecurringInvoice::STATUS_PAUSED]);
    }

    public function testARecurringDraftIsNeverSentUntilItIsStarted()
    {
        $this->chargesRecurring();
        Bus::fake([EmailEntity::class, AutoBill::class]);

        // What the app sends, and a status it never would.
        $saved = $this->saved('recurring_invoices', $this->recurring(['status_id' => '2']));
        $this->assertSame([(string) RecurringInvoice::STATUS_DRAFT, 'off', false, -1], [$saved['status_id'], $saved['auto_bill'], $saved['auto_bill_enabled'], $saved['remaining_cycles']]);
        $this->assertNotSame('', $saved['number']);
        $this->assertEquals(80, $saved['amount']);
        $this->assertStringStartsWith(now()->toDateString(), $saved['next_send_date']);

        $id = $this->decodePrimaryKey($saved['id']);
        $made = fn () => Invoice::query()->where('recurring_id', $id)->get();

        // Forty days of its schedule go by, and it makes nothing. (Counted
        // then, requests would fill the API's rate limits until then.)
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->travel(40)->days();
        (new RecurringInvoicesCron())->handle();
        $this->assertCount(0, $made());
        Bus::assertNotDispatched(EmailEntity::class);
        Bus::assertNotDispatched(AutoBill::class);

        // The control: started, as the user starts it, the same run makes one
        // and emails it. Nothing is charged, whatever the client's settings.
        $this->withHeaders($this->headers())->postJson('/api/v1/recurring_invoices/bulk', ['action' => 'start', 'ids' => [$saved['id']]])
            ->assertStatus(200)
            ->assertJsonPath('data.0.status_id', (string) RecurringInvoice::STATUS_ACTIVE);
        (new RecurringInvoicesCron())->handle();
        $this->assertCount(1, $made());
        $this->assertFalse((bool) $made()->first()->auto_bill_enabled);
        $this->assertEquals(Invoice::STATUS_SENT, $made()->first()->status_id);
        $emailed = Bus::dispatched(EmailEntity::class)->count();
        $this->assertGreaterThan(0, $emailed);
        Bus::assertNotDispatched(AutoBill::class);

        // Once for each run while it is behind: what the card says of starting
        // it late. And charged, had it been set to be.
        RecurringInvoice::query()->whereKey($id)->update(['auto_bill' => 'always', 'auto_bill_enabled' => true]);
        (new RecurringInvoicesCron())->handle();
        $this->assertCount(2, $made());
        Bus::assertDispatched(AutoBill::class);

        // Not emailed where the settings say so: left as a draft.
        $settings = $this->company->settings;
        $settings->auto_email_invoice = false;
        $this->company->settings = $settings;
        $this->company->save();
        $draft = $this->saved('recurring_invoices', $this->recurring(['next_send_date' => now()->subDay()->toDateString()]));
        $this->withHeaders($this->headers())->postJson('/api/v1/recurring_invoices/bulk', ['action' => 'start', 'ids' => [$draft['id']]])->assertStatus(200);
        DB::table('recurring_invoices')->where('id', $id)->update(['status_id' => RecurringInvoice::STATUS_PAUSED]);
        $before = Bus::dispatched(EmailEntity::class)->count();
        (new RecurringInvoicesCron())->handle();
        $this->assertEquals([Invoice::STATUS_DRAFT], Invoice::query()->where('recurring_id', $this->decodePrimaryKey($draft['id']))->pluck('status_id')->all());
        $this->assertSame($before, Bus::dispatched(EmailEntity::class)->count());
    }

    public function testWhatWouldStartOrChargeARecurringInvoice()
    {
        // Why the app always sends its five, and nothing else: each of these,
        // through MCP, starts it, sends it or sets it to charge a card.
        $this->chargesRecurring();
        Bus::fake([EmailEntity::class, AutoBill::class]);
        $store = fn (array $data, array $query = []) => $this->mcp('recurring_invoices', 'store', ['data' => $data] + ($query === [] ? [] : ['query' => $query]))
            ->assertJsonPath('result.structuredContent.status', 200)
            ->json('result.structuredContent.body.data');
        $without = fn (string $key) => array_diff_key($this->recurring(), [$key => 1]);

        foreach ([['start' => 'true'], ['send_now' => 'true']] as $extra) {
            $this->assertSame('2', $store($this->recurring(), $extra)['status_id'], json_encode($extra).' in the query');
            $this->assertSame('2', $store($this->recurring($extra))['status_id'], json_encode($extra).' in the body');
        }
        Bus::assertDispatched(EmailEntity::class);

        // Left out, the client's own setting.
        $this->assertSame(['always', true], array_values(array_intersect_key($store($without('auto_bill')), ['auto_bill' => 1, 'auto_bill_enabled' => 1])));

        // None left is completed, and any edit of that to more makes it run.
        $over = $store($this->recurring(['remaining_cycles' => 0]));
        $this->assertSame('4', $over['status_id']);
        $this->withHeaders($this->headers())->putJson("/api/v1/recurring_invoices/{$over['id']}", ['remaining_cycles' => 3] + $this->recurring())
            ->assertStatus(200)
            ->assertJsonPath('data.status_id', '2');

        // What it is refused without, or for.
        foreach ([$without('frequency_id'), $this->recurring(['frequency_id' => '13']), $this->recurring(['next_send_date' => now()->subDays(3)->toDateString()])] as $data) {
            $this->mcp('recurring_invoices', 'store', ['data' => $data])->assertJsonPath('result.structuredContent.status', 422);
        }

        // Gateway fees are never repeated: why the app leaves them out of its
        // total.
        $line = ['notes' => 'Fee', 'cost' => 3, 'quantity' => 1];
        $saved = $store($this->recurring(['line_items' => [['type_id' => '1', 'cost' => 80] + $line, ['type_id' => '3'] + $line, ['type_id' => '4'] + $line]]));
        $this->assertEquals(80, $saved['amount']);
        $this->assertCount(1, $saved['line_items']);
    }

    public function testRecurringInvoicesAreFoundAsTheToolSays()
    {
        $client = $this->saved('clients', ['name' => 'Zeppelin Works'])['id'];
        $one = fn (int $status, string $next, string $frequency, float $cost) => tap(
            $this->saved('recurring_invoices', $this->recurring([
                'client_id' => $client,
                'next_send_date' => now()->addDays(30)->toDateString(),
                'frequency_id' => $frequency,
                'line_items' => [['notes' => 'Hosting', 'cost' => $cost, 'quantity' => 1, 'type_id' => '1']],
            ])),
            // Moved on as time and its user would have.
            fn (array $saved) => DB::table('recurring_invoices')->where('id', $this->decodePrimaryKey($saved['id']))->update(['status_id' => $status, 'next_send_date_client' => $next]),
        );
        $draft = $one(RecurringInvoice::STATUS_DRAFT, '2031-01-01', '5', 10);
        $active = $one(RecurringInvoice::STATUS_ACTIVE, '2031-01-31', '2', 20);
        $later = $one(RecurringInvoice::STATUS_ACTIVE, '2031-02-01', '5', 40);
        $paused = $one(RecurringInvoice::STATUS_PAUSED, '2031-01-15', '5', 30);
        $over = $one(RecurringInvoice::STATUS_COMPLETED, '2031-01-10', '5', 5);

        $find = fn (array $query) => $this->listed('recurring_invoices', $query + ['client_id' => $client, 'status' => 'active', 'filter_deleted_clients' => 'true', 'sort' => 'next_send_date_client|asc']);
        $ids = fn (array ...$rows) => array_column($rows, 'id');

        $this->assertSame($ids($draft, $over, $paused, $active, $later), $find([]));
        $this->assertSame($ids($later, $paused, $active, $draft, $over), $find(['sort' => 'amount|desc']));
        foreach (['draft' => $ids($draft), 'active' => $ids($active, $later), 'paused' => $ids($paused), 'completed' => $ids($over)] as $status => $expected) {
            $this->assertSame($expected, $find(['client_status' => $status]), $status);
        }
        // What the card asks for: those the client has that are not over.
        $this->assertSame($ids($draft, $paused, $active, $later), $find(['client_status' => 'draft,active,paused']));
        $this->assertSame($ids($active), $find(['frequency_id' => '2']));
        $this->assertSame($ids($paused), $find(['number' => $paused['number']]));
        $this->assertSame($ids($active), $find(['client_status' => 'active', 'date_range' => 'next_send_date_client,2031-01-01,2031-01-31 23:59:59']));
        $this->assertContains($draft['id'], $this->listed('recurring_invoices', ['filter' => 'zeppelin', 'status' => 'active']));

        $bulk = fn (string $tool, string $action, string $id) => $this->withHeaders($this->headers())->postJson("/api/v1/{$tool}/bulk", ['action' => $action, 'ids' => [$id]])->assertStatus(200);
        $bulk('recurring_invoices', 'archive', $paused['id']);
        $this->assertSame($ids($paused), $find(['status' => 'archived']));
        $bulk('clients', 'delete', $client);
        $this->assertSame([], $find([]));
    }
}
