<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Template;

use App\Jobs\Entity\CreateRawPdf;
use App\Models\Credit;
use App\Models\Design;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use App\Services\Template\TemplateAction;
use App\Services\Template\TemplateMock;
use App\Services\Template\TemplateService;
use App\Utils\HtmlEngine;
use App\Utils\Ninja;
use App\Utils\Number;
use App\Utils\Traits\MakesDates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\App;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 *
 */
class TemplateTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;
    use MakesDates;

    private string $body = '
            
                <ninja>
                    $company.name
                    <table class="min-w-full text-left text-sm font-light">
                        <thead class="border-b font-medium dark:border-neutral-500">
                            <tr class="text-sm leading-normal">
                                <th scope="col" class="px-6 py-4">Item #</th>
                                <th scope="col" class="px-6 py-4">Description</th>
                                <th scope="col" class="px-6 py-4">Ordered</th>
                                <th scope="col" class="px-6 py-4">Delivered</th>
                                <th scope="col" class="px-6 py-4">Outstanding</th>
                            </tr>
                        </thead>
                        <tbody>
                        {% for entity in invoices %}
                        {% for item in entity.line_items|filter(item => item.type_id == "1") %}
                            <tr class="border-b dark:border-neutral-500">
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.product_key }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.notes }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.quantity }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.quantity }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">0</td>
                            </tr>
                        {% endfor %}
                        {% endfor %}
                        </tbody>
                    </table>
                </ninja>
            
            ';

    private string $nested_body = '
            
                <ninja>
                    $company.name
                    <table class="min-w-full text-left text-sm font-light">
                        <thead class="border-b font-medium dark:border-neutral-500">
                            <tr class="text-sm leading-normal">
                                <th scope="col" class="px-6 py-4">Item #</th>
                                <th scope="col" class="px-6 py-4">Description</th>
                                <th scope="col" class="px-6 py-4">Ordered</th>
                                <th scope="col" class="px-6 py-4">Delivered</th>
                                <th scope="col" class="px-6 py-4">Outstanding</th>
                            </tr>
                        </thead>
                        <tbody>
                        {% for entity in invoices %}
                        Client Name: {{ entity.client.name }}
                        Client Name with variables = $client.name
                        {% for item in entity.line_items|filter(item => item.type_id == "1") %}
                            <tr class="border-b dark:border-neutral-500">
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.product_key }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.notes }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.quantity }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ item.quantity }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">0</td>
                            </tr>
                        {% endfor %}
                        {% endfor %}
                        </tbody>
                    </table>
                </ninja>
            
            ';

    private string $payments_body = '
            CoName: $company.name
            ClName: $client.name
            InNumber: $invoice.number
        <ninja>
            CoName: $company.name
            ClName: $client.name
            InNumber: $invoice.number
                <table class="min-w-full text-left text-sm font-light">
                    <thead class="border-b font-medium dark:border-neutral-500">
                        <tr class="text-sm leading-normal">
                            <th scope="col" class="px-6 py-4">Invoice #</th>
                            <th scope="col" class="px-6 py-4">Date</th>
                            <th scope="col" class="px-6 py-4">Due Date</th>
                            <th scope="col" class="px-6 py-4">Total</th>
                            <th scope="col" class="px-6 py-4">Transaction</th>
                            <th scope="col" class="px-6 py-4">Outstanding</th>
                        </tr>
                    </thead>

                    <tbody>
                    {% for invoice in invoices %}
                        <tr class="border-b dark:border-neutral-500">
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.number }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.date }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.due_date }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.amount }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.balance }}</td>
                        </tr>

                        {% for payment in invoice.payments|filter(payment => payment.is_deleted == false) %}
                        
                            {% for pivot in payment.paymentables %}

                            <tr class="border-b dark:border-neutral-500">
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ payment.number }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ payment.date }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">
                                {% if pivot.amount_raw > 0 %}
                                    {{ pivot.amount }} - {{ payment.type.name }}
                                {% else %}
                                    ({{ pivot.refunded }})
                                {% endif %}
                                </td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                            </tr>

                            {% endfor %}
                        {% endfor %}
                    {% endfor%}
                    </tbody>
                </table>
                
            </ninja>
        ';

    private string $broken_twig_template = '
    <tbody>
                    {% for invoice in invoices %}
                        <tr class="border-b dark:border-neutral-500">
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.number }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.date }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.due_date }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.amount }}</td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                            <td class="whitespace-nowrap px-6 py-4 font-medium">{{ invoice.balance }}</td>
                        </tr>

                        {% for payment in invoice.payments|filter(payment => payment.is_deleted == false) %}
                        
                            {% for pivot in payment.paymentables %}

                            <tr class="border-b dark:border-neutral-500">
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ payment.number }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">{{ payment.date }}</td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium">
                                {% if pivot.amount_raw >
                                    {{ pivot.amount }} - {{ payment.type.name }}
                                {% else %}
                                    ({{ pivot.refunded }})
                                {% endif
                                </td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                                <td class="whitespace-nowrap px-6 py-4 font-medium"></td>
                            </tr>

                            {% endfor %}
                        {% endfor %}
                    {% endfor%}
                    </tbody>
    ';

    private string $stack = '<html><div id="company-details" labels="true"></div></html>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();

        $this->withoutMiddleware(
            ThrottleRequests::class
        );

    }

    public function testLintingSuccess()
    {

        $ts = new TemplateService();
        $twig = $ts->twig;

        try {
            $twig->parse($twig->tokenize(new \Twig\Source($this->payments_body, '')));
            $this->assertTrue(true);
            // echo json_encode(['status' => 'ok']);
        } catch (\Twig\Error\SyntaxError $e) {
            // echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }

    }

    public function testLintingFailure()
    {

        $ts = new TemplateService();
        $twig = $ts->twig;

        try {
            $twig->parse($twig->tokenize(new \Twig\Source($this->broken_twig_template, '')));
            // echo json_encode(['status' => 'ok']);
        } catch (\Twig\Error\SyntaxError $e) {
            $this->assertTrue(true);
            // echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }

    }

    public function testPurchaseOrderDataParse()
    {
        $data = [];

        $p = \App\Models\PurchaseOrder::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'vendor_id' => $this->vendor->id,
        ]);

        $data['purchase_orders'][] = $p;

        $ts = new TemplateService();
        $ts->processData($data);

        $this->assertNotNull($ts);
        $this->assertIsArray($ts->getData());
    }

    public function testTaskDataParse()
    {
        $data = [];

        $p = \App\Models\Task::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $data['tasks'][] = $p;

        $ts = new TemplateService();
        $ts->processData($data);

        $this->assertNotNull($ts);
        $this->assertIsArray($ts->getData());
    }

    public function testProjectExpenseDataParse()
    {
        $data = [];

        $p = \App\Models\Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $e = \App\Models\Expense::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $p->id,
        ]);

        $data['projects'][] = $p;

        $ts = new TemplateService();
        $ts->processData($data);

        $this->assertNotNull($ts);
        $this->assertIsArray($ts->getData());

        // nlog($ts->getData());

    }

    public function testProjectTemplateBuildsWhenClientHasNoDocuments()
    {
        $client = \App\Models\Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
            'name' => 'Uninvoiced Project',
        ]);

        $ts = $this->projectTemplate()->setEntity($project)->build([
            'projects' => collect([$project->fresh()]),
        ]);

        $html = $ts->getHtml();

        $this->assertStringContainsString('Uninvoiced Project', $html);
        $this->assertStringContainsString('$client.name', $html);
    }

    public function testProjectTemplateUsesClientInvoiceInvitation()
    {
        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'name' => 'Invoiced Project',
        ]);

        $ts = $this->projectTemplate()->setEntity($project)->build([
            'projects' => collect([$project->fresh()]),
        ]);

        $html = $ts->getHtml();

        $this->assertStringContainsString('Invoiced Project', $html);
        $this->assertStringContainsString($this->client->present()->name(), $html);
        $this->assertStringNotContainsString('$client.name', $html);
    }

    public function testClientInvitationCascadePrefersInvoiceThenQuoteThenCredit()
    {
        $client = \App\Models\Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $contact = \App\Models\ClientContact::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
        ]);

        $resolve = new \ReflectionMethod(TemplateService::class, 'resolveClientInvitation');

        $this->assertNull($resolve->invoke(new TemplateService(), $client));

        $credit = Credit::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
        ]);

        $credit_invitation = \App\Models\CreditInvitation::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_contact_id' => $contact->id,
            'credit_id' => $credit->id,
        ]);

        $invitation = $resolve->invoke(new TemplateService(), $client);
        $this->assertInstanceOf(\App\Models\CreditInvitation::class, $invitation);
        $this->assertSame($credit_invitation->id, $invitation->id);

        $quote = Quote::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
        ]);

        $quote_invitation = \App\Models\QuoteInvitation::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_contact_id' => $contact->id,
            'quote_id' => $quote->id,
        ]);

        $invitation = $resolve->invoke(new TemplateService(), $client);
        $this->assertInstanceOf(\App\Models\QuoteInvitation::class, $invitation);
        $this->assertSame($quote_invitation->id, $invitation->id);

        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
        ]);

        $invitation = $resolve->invoke(new TemplateService(), $client);
        $this->assertInstanceOf(\App\Models\QuoteInvitation::class, $invitation);

        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $client->id,
        ]);

        $invoice_invitation = \App\Models\InvoiceInvitation::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_contact_id' => $contact->id,
            'invoice_id' => $invoice->id,
        ]);

        $invitation = $resolve->invoke(new TemplateService(), $client);
        $this->assertInstanceOf(\App\Models\InvoiceInvitation::class, $invitation);
        $this->assertSame($invoice_invitation->id, $invitation->id);
    }

    public function testMoneyIsFormattedInTheLocaleTheCallerSetsNotTheServerDefault()
    {
        $default = \Locale::getDefault();
        \Locale::setDefault('en_US_POSIX'); // the Docker image's default

        try {
            $settings = $this->client->settings;
            $settings->language_id = '3'; // German groups with dots
            $this->client->settings = $settings;
            $this->client->save();

            // Nothing set: the company's language, even with a client's records in the data.
            $this->assertStringContainsString('Total: $31,323.95', $this->moneyTemplate()->build(['invoices' => collect([$this->invoice->fresh()])])->getHtml());

            // The caller says whose document it is.
            $html = $this->moneyTemplate()->setLocale($this->client->fresh()->locale())->build(['invoices' => collect([$this->invoice->fresh()])])->getHtml();
            $this->assertStringContainsString('Total: 31.323,95', $html);
            // Only format_currency changes: dates keep their existing format.
            $this->assertStringContainsString('Date: Jan 2, 2026', $html);
        } finally {
            \Locale::setDefault($default);
        }
    }

    public function testMoneyInAnInvoiceDesignsNinjaBlockUsesTheClientsLanguage()
    {
        $default = \Locale::getDefault();
        \Locale::setDefault('en_US_POSIX');

        try {
            $settings = $this->client->settings;
            $settings->language_id = '3'; // German
            $this->client->settings = $settings;
            $this->client->save();

            $design = $this->moneyTemplate()->template;
            $design->is_template = false;
            $design->save();

            $invoice = $this->invoice->fresh();
            $invoice->design_id = $design->id;
            $invoice->save();

            $ps = new \App\Services\Pdf\PdfService($invoice->invitations()->first(), 'product', [
                'client' => $invoice->client,
                'invoices' => [$invoice],
            ]);

            $this->assertStringContainsString('Total: 31.323,95', $ps->boot()->getHtml());
        } finally {
            \Locale::setDefault($default);
        }
    }

    public function testPreviewingADesignWithANinjaBlockUsesThePreviewedLanguage()
    {
        // Settings > Invoice Design previews an unsaved mock record (PdfMock), with no client to take a language from.
        $preview = function (string $entity, string $language_id): string {
            $settings = json_decode(json_encode($this->company->settings), true);
            $settings['language_id'] = $language_id;

            return (new \App\Services\Pdf\PdfMock([
                'entity_type' => $entity,
                'settings_type' => 'company',
                'settings' => $settings,
                'design' => ['includes' => '<style></style>', 'header' => '', 'body' => "<div id=\"body\"><ninja>Total: {{ 31323.95|format_currency('USD') }}</ninja></div>", 'footer' => ''],
            ], $this->company))->build()->getHtml();
        };

        foreach (['invoice', 'quote', 'credit', 'purchase_order'] as $entity) {
            $this->assertStringContainsString('Total: $31,323.95', $preview($entity, '1'), $entity);
            $this->assertStringContainsString('Total: 31.323,95', $preview($entity, '3'), $entity); // German
        }
    }

    public function testExpenseReportsGetTheCompanyVariablesOnly()
    {
        $settings = $this->company->settings;
        $settings->name = 'Brightline Studio';
        $this->company->settings = $settings;
        $this->company->save();

        $html = $this->expenseTemplate()->service()->build(['expenses' => collect([$this->companyExpense()])])->getHtml();

        $this->assertStringContainsString('From Brightline Studio', $html);
        $this->assertStringContainsString('1 expense', $html);
        // Client values and labels aren't filled in from some other client's invoice.
        $this->assertStringContainsString('For $client.name', $html);
        $this->assertStringContainsString('$client.name_label', $html);
    }

    public function testRunTemplateWorksOnExpenses()
    {
        $design = $this->expenseTemplate();

        $pdf = (new TemplateAction(
            [$this->companyExpense()->hashed_id],
            $design->hashed_id,
            Expense::class,
            $this->user->id,
            $this->company,
            $this->company->db,
            \Illuminate\Support\Str::random(32),
        ))->handle();

        $this->assertNotEmpty($pdf);
    }

    public function testRunTemplateFormatsAnExpenseForTheCompanyNotItsClient()
    {
        $settings = $this->client->settings;
        $settings->language_id = '3'; // German
        $settings->currency_id = '3'; // EUR
        $this->client->settings = $settings;
        $this->client->save();

        $expense = $this->companyExpense();
        $expense->client_id = $this->client->id;
        $expense->save();

        $action = new TemplateAction([], '', Expense::class, $this->user->id, $this->company, $this->company->db, 'x');
        $formatting = (new \ReflectionMethod($action, 'formatting'))->invoke($action, ...[$expense->fresh()]);

        // The company's language and currency, not the client's.
        $this->assertSame([$this->company->locale(), $this->company->currency()->code], $formatting);

        // The expense's own currency when it has one.
        $expense->currency_id = 2; // GBP
        $expense->save();
        $formatting = (new \ReflectionMethod($action, 'formatting'))->invoke($action, ...[$expense->fresh()]);
        $this->assertSame([$this->company->locale(), 'GBP'], $formatting);

        // A client's own record is the client's.
        $formatting = (new \ReflectionMethod($action, 'formatting'))->invoke($action, ...[$this->invoice->fresh()]);
        $this->assertSame(['de', 'EUR'], $formatting);
    }

    public function testAnExpenseAmountIsInItsOwnCurrencyElseTheCompanys()
    {
        $settings = $this->client->settings;
        $settings->currency_id = '3'; // EUR
        $this->client->settings = $settings;
        $this->client->save();

        $own = $this->companyExpense();
        $own->client_id = $this->client->id;
        $own->currency_id = 2; // GBP
        $own->amount = 100;
        $own->save();

        $none = $this->companyExpense();
        $none->client_id = $this->client->id;
        $none->currency_id = null;
        $none->amount = 100;
        $none->save();

        $ts = (new TemplateService())->setCompany($this->company);
        [$own, $none] = $ts->processExpenses([$own->fresh(), $none->fresh()]);

        $this->assertSame('GBP', $own['currency']);
        $this->assertSame('£100.00', $own['amount']);
        $this->assertSame($this->company->currency()->code, $none['currency']);
        $this->assertSame(Number::formatMoney(100, $this->company), $none['amount']);
        $this->assertStringNotContainsString('€', $none['amount']);
    }

    public function testPreviewingAnExpenseTemplateHasEachExpensesCurrency()
    {
        $design = $this->expenseTemplate();
        $body = $design->design;
        $body->body = '<ninja>{% for expense in expenses %}{{ expense.amount_raw|format_currency(expense.currency) }}{% endfor %}</ninja>';
        $design->design = $body;

        $html = $design->service()->compose()->mock()->getHtml();

        $this->assertStringContainsString('€8.00', html_entity_decode($html));
    }

    private function companyExpense(): Expense
    {
        return Expense::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => null,
        ]);
    }

    private function expenseTemplate(): Design
    {
        $design = Design::find(2)->replicate();
        $design->company_id = $this->company->id;
        $design->user_id = $this->user->id;
        $body = $design->design;
        $body->body = '<p>From $company.name</p><p>For $client.name ($client.name_label)</p><ninja>{{ expenses|length }} expense</ninja>';
        $design->design = $body;
        $design->is_custom = true;
        $design->is_template = true;
        $design->entities = 'expense';
        $design->save();

        return $design;
    }

    private function moneyTemplate(): TemplateService
    {
        $design = Design::find(2)->replicate();
        $design->company_id = $this->company->id;
        $design->user_id = $this->user->id;
        $body = $design->design;
        $body->body = "<ninja>Total: {{ 31323.95|format_currency('USD') }} Date: {{ '2026-01-02'|format_date('medium') }}</ninja>";
        $design->design = $body;
        $design->is_custom = true;
        $design->save();

        return $design->service();
    }

    private function projectTemplate(): TemplateService
    {
        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= 'Token: $client.name <ninja>Project: {{ projects[0].name }}</ninja>';
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        return $replicated_design->service();
    }

    public function testExpenseWithoutClientDateParse()
    {
        $e = \App\Models\Expense::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => null,
            'date' => '2024-01-15',
            'payment_date' => '2024-01-20',
        ]);

        $this->assertNull($e->client);

        $ts = new TemplateService();
        $result = $ts->processExpenses([$e]);

        $this->assertNotEmpty($result[0]['date']);
        $this->assertNotEmpty($result[0]['payment_date']);
        $this->assertSame($this->translateDate($e->date, $this->company->date_format(), $this->company->locale()), $result[0]['date']);
        $this->assertSame($this->translateDate($e->payment_date, $this->company->date_format(), $this->company->locale()), $result[0]['payment_date']);
    }

    public function testExpenseWithClientDateParse()
    {
        $e = \App\Models\Expense::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'date' => '2024-01-15',
            'payment_date' => '2024-01-20',
        ]);

        $ts = new TemplateService();
        $result = $ts->processExpenses([$e]);

        $this->assertSame($this->translateDate($e->date, $this->client->date_format(), $this->client->locale()), $result[0]['date']);
        $this->assertSame($this->translateDate($e->payment_date, $this->client->date_format(), $this->client->locale()), $result[0]['payment_date']);
    }

    public function testInvoiceTagsAreExposed()
    {
        $tag = \App\Models\Tag::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'entity_type' => Invoice::class,
            'name' => 'priority',
        ]);

        $this->invoice->tags()->attach($tag->id);

        $ts = new TemplateService();
        $ts->setCompany($this->company);
        $result = $ts->processInvoices([$this->invoice->fresh()]);

        $this->assertIsArray($result[0]['tags']);
        $this->assertSame(['priority'], $result[0]['tags']);
    }

    public function testInvoiceWithoutTagsReturnsEmptyArray()
    {
        $ts = new TemplateService();
        $ts->setCompany($this->company);
        $result = $ts->processInvoices([$this->invoice->fresh()]);

        $this->assertIsArray($result[0]['tags']);
        $this->assertSame([], $result[0]['tags']);
    }



    public function testQuoteDataParse()
    {
        $data = [];

        $p = \App\Models\Quote::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $data['quotes'][] = $p;

        $ts = new TemplateService();
        $ts->processData($data);

        $this->assertNotNull($ts);
        $this->assertIsArray($ts->getData());

    }

    public function testProjectDataParse()
    {
        $data = [];

        $p = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $data['projects'][] = $p;

        $ts = new TemplateService();
        $ts->processData($data);

        $this->assertNotNull($ts);
        $this->assertIsArray($ts->getData());

    }

    public function testProjectTemplateExposesQuotes()
    {
        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $quote = Quote::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $project->id,
            'number' => 'Q-PROJECT-1',
            'po_number' => 'PO-99',
            'public_notes' => 'Quote public notes',
            'amount' => 150.50,
            'balance' => 150.50,
        ]);

        $ts = new TemplateService();
        $ts->setCompany($this->company);
        $result = $ts->processProjects([$project->fresh()]);

        $this->assertArrayHasKey('quotes', $result[0]);
        $this->assertCount(1, $result[0]['quotes']);
        $this->assertSame('Q-PROJECT-1', $result[0]['quotes'][0]['number']);
        $this->assertSame('PO-99', $result[0]['quotes'][0]['po_number']);
        $this->assertSame('Quote public notes', $result[0]['quotes'][0]['public_notes']);
        $this->assertSame(Quote::stringStatus($quote->status_id), $result[0]['quotes'][0]['status']);
        $this->assertSame($quote->status_id, $result[0]['quotes'][0]['status_id']);
        $this->assertEquals(150.50, $result[0]['quotes'][0]['amount_raw']);
        $this->assertSame(Number::formatMoney(150.50, $this->client), $result[0]['quotes'][0]['amount']);
        $this->assertSame($project->hashed_id, $result[0]['quotes'][0]['project']['id']);
        $this->assertSame($project->name, $result[0]['quotes'][0]['project']['name']);
    }

    public function testProjectQuoteNestingDoesNotCreateLoops()
    {
        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
        ]);

        $quote = Quote::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $project->id,
            'number' => 'Q-LOOP-1',
        ]);

        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $project->id,
        ]);

        $task = Task::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $project->id,
        ]);

        $expense = Expense::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'project_id' => $project->id,
        ]);

        $ts = new TemplateService();
        $ts->setCompany($this->company);

        $project_payload = $ts->processProjects([$project->fresh()])[0];

        $this->assertCount(1, $project_payload['quotes']);
        $this->assertSame('Q-LOOP-1', $project_payload['quotes'][0]['number']);
        $this->assertShallowNestedProject($project_payload['quotes'][0]['project']);

        $invoice_payload = $ts->processInvoices([$invoice->fresh()])[0];
        $this->assertSame($project->hashed_id, $invoice_payload['project']['id']);
        $this->assertShallowNestedProject($invoice_payload['project']);

        $task_payload = $ts->processTasks([$task->fresh()])[0];
        $this->assertSame($project->hashed_id, $task_payload['project']['id']);
        $this->assertShallowNestedProject($task_payload['project']);

        $expense_payload = $ts->processExpenses([$expense->fresh()])[0];
        $this->assertSame($project->hashed_id, $expense_payload['project']['id']);
        $this->assertShallowNestedProject($expense_payload['project']);

        $quote_payload = $ts->processQuotes([$quote->fresh()])[0];
        $this->assertSame($project->hashed_id, $quote_payload['project']['id']);
        $this->assertShallowNestedProject($quote_payload['project']);
    }

    /**
     * @param  array<string, mixed>  $project
     */
    private function assertShallowNestedProject(array $project): void
    {
        $this->assertSame([], $project['quotes']);
        $this->assertSame([], $project['invoices']);
        $this->assertSame([], $project['tasks']);
        $this->assertSame([], $project['expenses']);
    }

    public function testNegativeDivAttribute()
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($this->stack, 'HTML-ENTITIES', 'UTF-8'));

        $node = $dom->getElementById('company-details');
        $x = $node->getAttribute('nonexistentattribute');

        $this->assertEquals('', $x);

    }

    public function testStackResolutionWithLabels()
    {

        $dom = new \DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($this->stack, 'HTML-ENTITIES', 'UTF-8'));

        $node = $dom->getElementById('company-details');
        $x = $node->getAttribute('labels');

        $this->assertEquals('true', $x);

    }


    public function testStackResolution()
    {

        $partials['design']['includes'] = '';
        $partials['design']['header'] = '';
        $partials['design']['body'] = $this->stack;
        $partials['design']['footer'] = '';

        $tm = new TemplateMock($this->company);
        $tm->init();

        $variables = $tm->variables[0];

        $ts = new TemplateService();
        $x = $ts->setTemplate($partials)
            ->setCompany($this->company)
            ->overrideVariables($variables)
            ->parseGlobalStacks()
            ->parseVariables()
            ->getHtml();

        $this->assertIsString($x);

    }

    public function testDataMaps()
    {
        $start = microtime(true);

        Invoice::factory()->count(10)->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'status_id' => Invoice::STATUS_SENT,
            'amount' => 100,
            'balance' => 100,
        ]);

        $invoices = Invoice::orderBy('id', 'desc')->where('client_id', $this->client->id)->take(10)->get()->map(function ($c) {
            return $c->service()->markSent()->applyNumber()->save();
        })->map(function ($i) {
            return ['invoice_id' => $i->hashed_id, 'amount' => rand(1, $i->balance)];
        })->toArray();

        Credit::factory()->count(2)->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'status_id' => Invoice::STATUS_SENT,
            'amount' => 50,
            'balance' => 50,
        ]);

        $credits = Credit::orderBy('id', 'desc')->where('client_id', $this->client->id)->take(2)->get()->map(function ($c) {
            return $c->service()->markSent()->applyNumber()->save();
        })->map(function ($i) {
            return ['credit_id' => $i->hashed_id, 'amount' => rand(1, $i->balance)];
        })->toArray();

        $data = [
            'invoices' => $invoices,
            'credits' => $credits,
            'date' => now()->format('Y-m-d'),
            'client_id' => $this->client->hashed_id,
            'transaction_reference' => 'My Batch Payment',
            'type_id' => "5",
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/payments/', $data);

        $response->assertStatus(200);

        $arr = $response->json();

        $start = microtime(true);

        $p = Payment::with('client', 'invoices', 'paymentables', 'credits')
        ->where('id', $this->decodePrimaryKey($arr['data']['id']))
        ->cursor()
        ->map(function ($payment) {

            $this->transformPayment($payment);

        })->toArray();


        nlog("end payments = " . microtime(true) - $start);

        $this->assertIsArray($data);

        $start = microtime(true);

        \DB::enableQueryLog();

        $invoices = Invoice::with('client', 'payments.client', 'payments.paymentables', 'payments.credits', 'credits.client')
        ->orderBy('id', 'desc')
        ->where('client_id', $this->client->id)
        ->take(10)
        ->get()
        ->map(function ($invoice) {

            $payments = [];
            $payments = $invoice->payments->map(function ($payment) {
                // nlog(microtime(true));
                return $this->transformPayment($payment);
            })->toArray();

            return [
                'amount' => Number::formatMoney($invoice->amount, $invoice->client),
                'balance' => Number::formatMoney($invoice->balance, $invoice->client),
                'balance_raw' => $invoice->balance,
                'number' => $invoice->number ?: '',
                'discount' => $invoice->discount,
                'po_number' => $invoice->po_number ?: '',
                'date' => $this->translateDate($invoice->date, $invoice->client->date_format(), $invoice->client->locale()),
                'last_sent_date' => $this->translateDate($invoice->last_sent_date, $invoice->client->date_format(), $invoice->client->locale()),
                'next_send_date' => $this->translateDate($invoice->next_send_date, $invoice->client->date_format(), $invoice->client->locale()),
                'due_date' => $this->translateDate($invoice->due_date, $invoice->client->date_format(), $invoice->client->locale()),
                'terms' => $invoice->terms ?: '',
                'public_notes' => $invoice->public_notes ?: '',
                'private_notes' => $invoice->private_notes ?: '',
                'uses_inclusive_taxes' => (bool) $invoice->uses_inclusive_taxes,
                'tax_name1' => $invoice->tax_name1 ?? '',
                'tax_rate1' => (float) $invoice->tax_rate1,
                'tax_name2' => $invoice->tax_name2 ?? '',
                'tax_rate2' => (float) $invoice->tax_rate2,
                'tax_name3' => $invoice->tax_name3 ?? '',
                'tax_rate3' => (float) $invoice->tax_rate3,
                'total_taxes' => Number::formatMoney($invoice->total_taxes, $invoice->client),
                'total_taxes_raw' => $invoice->total_taxes,
                'is_amount_discount' => (bool) $invoice->is_amount_discount ?? false,
                'footer' => $invoice->footer ?? '',
                'partial' => $invoice->partial ?? 0,
                'partial_due_date' => $this->translateDate($invoice->partial_due_date, $invoice->client->date_format(), $invoice->client->locale()),
                'custom_value1' => (string) $invoice->custom_value1 ?: '',
                'custom_value2' => (string) $invoice->custom_value2 ?: '',
                'custom_value3' => (string) $invoice->custom_value3 ?: '',
                'custom_value4' => (string) $invoice->custom_value4 ?: '',
                'custom_surcharge1' => (float) $invoice->custom_surcharge1,
                'custom_surcharge2' => (float) $invoice->custom_surcharge2,
                'custom_surcharge3' => (float) $invoice->custom_surcharge3,
                'custom_surcharge4' => (float) $invoice->custom_surcharge4,
                'exchange_rate' => (float) $invoice->exchange_rate,
                'custom_surcharge_tax1' => (bool) $invoice->custom_surcharge_tax1,
                'custom_surcharge_tax2' => (bool) $invoice->custom_surcharge_tax2,
                'custom_surcharge_tax3' => (bool) $invoice->custom_surcharge_tax3,
                'custom_surcharge_tax4' => (bool) $invoice->custom_surcharge_tax4,
                'line_items' => $invoice->line_items ?: (array) [],
                'reminder1_sent' => $this->translateDate($invoice->reminder1_sent, $invoice->client->date_format(), $invoice->client->locale()),
                'reminder2_sent' => $this->translateDate($invoice->reminder2_sent, $invoice->client->date_format(), $invoice->client->locale()),
                'reminder3_sent' => $this->translateDate($invoice->reminder3_sent, $invoice->client->date_format(), $invoice->client->locale()),
                'reminder_last_sent' => $this->translateDate($invoice->reminder_last_sent, $invoice->client->date_format(), $invoice->client->locale()),
                'paid_to_date' => Number::formatMoney($invoice->paid_to_date, $invoice->client),
                'auto_bill_enabled' => (bool) $invoice->auto_bill_enabled,
                'client' => [
                    'name' => $invoice->client->present()->name(),
                    'balance' => $invoice->client->balance,
                    'payment_balance' => $invoice->client->payment_balance,
                    'credit_balance' => $invoice->client->credit_balance,
                ],
                'payments' => $payments,
            ];
        });

        $this->assertIsArray($invoices->toArray());

    }

    private function transformPayment(Payment $payment): array
    {

        $data = [];

        $credits = $payment->credits->map(function ($credit) use ($payment) {
            return [
                'credit' => $credit->number,
                'amount_raw' => $credit->pivot->amount,
                'refunded_raw' => $credit->pivot->refunded,
                'net_raw' => $credit->pivot->amount - $credit->pivot->refunded,
                'amount' => Number::formatMoney($credit->pivot->amount, $payment->client),
                'refunded' => Number::formatMoney($credit->pivot->refunded, $payment->client),
                'net' => Number::formatMoney($credit->pivot->amount - $credit->pivot->refunded, $payment->client),
                'is_credit' => true,
                'created_at' => $this->translateDate($credit->pivot->created_at, $payment->client->date_format(), $payment->client->locale()),
                'updated_at' => $this->translateDate($credit->pivot->updated_at, $payment->client->date_format(), $payment->client->locale()),
                'timestamp' => $credit->pivot->created_at->timestamp,
            ];
        });

        $pivot = $payment->invoices->map(function ($invoice) use ($payment) {
            return [
                'invoice' => $invoice->number,
                'amount_raw' => $invoice->pivot->amount,
                'refunded_raw' => $invoice->pivot->refunded,
                'net_raw' => $invoice->pivot->amount - $invoice->pivot->refunded,
                'amount' => Number::formatMoney($invoice->pivot->amount, $payment->client),
                'refunded' => Number::formatMoney($invoice->pivot->refunded, $payment->client),
                'net' => Number::formatMoney($invoice->pivot->amount - $invoice->pivot->refunded, $payment->client),
                'is_credit' => false,
                'created_at' => $this->translateDate($invoice->pivot->created_at, $payment->client->date_format(), $payment->client->locale()),
                'updated_at' => $this->translateDate($invoice->pivot->updated_at, $payment->client->date_format(), $payment->client->locale()),
                'timestamp' => $invoice->pivot->created_at->timestamp,
            ];
        })->merge($credits)->sortBy('timestamp')->toArray();

        return [
            'status' => $payment->stringStatus($payment->status_id),
            'badge' => $payment->badgeForStatus($payment->status_id),
            'amount' => Number::formatMoney($payment->amount, $payment->client),
            'applied' => Number::formatMoney($payment->applied, $payment->client),
            'balance' => Number::formatMoney(($payment->amount - $payment->refunded - $payment->applied), $payment->client),
            'refunded' => Number::formatMoney($payment->refunded, $payment->client),
            'amount_raw' => $payment->amount,
            'applied_raw' => $payment->applied,
            'refunded_raw' => $payment->refunded,
            'balance_raw' => ($payment->amount - $payment->refunded - $payment->applied),
            'date' => $this->translateDate($payment->date, $payment->client->date_format(), $payment->client->locale()),
            'method' => $payment->translatedType(),
            'currency' => $payment->currency->code,
            'exchange_rate' => $payment->exchange_rate,
            'transaction_reference' => $payment->transaction_reference,
            'is_manual' => $payment->is_manual,
            'number' => $payment->number,
            'custom_value1' => $payment->custom_value1 ?? '',
            'custom_value2' => $payment->custom_value2 ?? '',
            'custom_value3' => $payment->custom_value3 ?? '',
            'custom_value4' => $payment->custom_value4 ?? '',
            'client' => [
                'name' => $payment->client->present()->name(),
                'balance' => $payment->client->balance,
                'payment_balance' => $payment->client->payment_balance,
                'credit_balance' => $payment->client->credit_balance,
            ],
            'paymentables' => $pivot,
        ];

        return $data;




    }

    public function testVariableResolutionViaTransformersForPaymentsInStatements()
    {
        Invoice::factory()->count(20)->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'status_id' => Invoice::STATUS_SENT,
            'amount' => 100,
            'balance' => 100,
        ]);

        $i = Invoice::orderBy('id', 'desc')
                    ->where('client_id', $this->client->id)
                    ->where('status_id', 2)
                    ->cursor()
                    ->each(function ($i) {
                        $i->service()->applyPaymentAmount(random_int(1, 100));
                    });

        $invoices = Invoice::withTrashed()
            ->with('payments.type')
            ->where('is_deleted', false)
            ->where('company_id', $this->client->company_id)
            ->where('client_id', $this->client->id)
            ->whereIn('status_id', [2,3,4])
            ->orderBy('due_date', 'ASC')
            ->orderBy('date', 'ASC')
            ->cursor();

        $invoices->each(function ($i) {

            $rand = [1,2,4,5,6,7,8,9,10,11,12,13,14,15,16,17,24,25,32,49,50];

            $i->payments()->each(function ($p) use ($rand) {
                shuffle($rand);
                $p->type_id = $rand[0];
                $p->save();

            });
        });

        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->payments_body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->is_template = true;
        $replicated_design->entities = 'client';
        $replicated_design->save();

        $data['invoices'] = $invoices;
        $ts = $replicated_design->service()->build($data);

        $this->assertNotNull($ts->getHtml());

    }

    public function testDoubleEntityNestedDataTemplateServiceBuild()
    {
        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->nested_body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        $i2 = Invoice::factory()
        ->for($this->client)
        ->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'status_id' => Invoice::STATUS_SENT,
            'design_id' => $replicated_design->id,
            'balance' => 100,
        ]);

        $data = [];
        $data['invoices'] = collect([$this->invoice, $i2]);

        $ts = $replicated_design->service()->build($data);

        // nlog("results = ");
        // nlog($ts->getHtml());
        $this->assertNotNull($ts->getHtml());
    }

    public function testDoubleEntityTemplateServiceBuild()
    {
        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        $i2 = Invoice::factory()
        ->for($this->client)
        ->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'status_id' => Invoice::STATUS_SENT,
            'design_id' => $replicated_design->id,
            'balance' => 100,
        ]);

        $data = [];
        $data['invoices'] = collect([$this->invoice, $i2]);

        $ts = $replicated_design->service()->build($data);

        // nlog("results = ");
        // nlog($ts->getHtml());
        $this->assertNotNull($ts->getHtml());
    }

    public function testTemplateServiceBuild()
    {
        $design_model = Design::find(2);
        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        $data = [];
        $data['invoices'] = collect([$this->invoice]);

        $ts = $replicated_design->service()->build($data);

        // nlog("results = ");
        // nlog($ts->getHtml());
        $this->assertNotNull($ts->getHtml());
    }

    public function testTemplateService()
    {
        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        $this->assertNotNull($replicated_design->service());
        $this->assertInstanceOf(TemplateService::class, $replicated_design->service());
    }

    public function testTimingOnCleanDesign()
    {
        $design_model = Design::find(2);

        $replicated_design = $design_model->replicate();
        $replicated_design->company_id = $this->company->id;
        $replicated_design->user_id = $this->user->id;
        $design = $replicated_design->design;
        $design->body .= $this->body;
        $replicated_design->design = $design;
        $replicated_design->is_custom = true;
        $replicated_design->save();

        $entity_obj = \App\Models\Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'status_id' => Invoice::STATUS_SENT,
            'design_id' => $replicated_design->id,
        ]);

        $i = \App\Models\InvoiceInvitation::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'invoice_id' => $entity_obj->id,
            'client_contact_id' => $this->client->contacts->first()->id,
        ]);

        $start = microtime(true);

        $pdf = (new CreateRawPdf($i))->handle();

        $end = microtime(true);

        $this->assertNotNull($pdf);

        // nlog("Twig + PDF Gen Time: " . $end-$start);

    }

    public function testStaticPdfGeneration()
    {
        $start = microtime(true);

        $pdf = (new CreateRawPdf($this->invoice->invitations->first()))->handle();

        $end = microtime(true);

        $this->assertNotNull($pdf);

        // nlog("Plain PDF Gen Time: " . $end-$start);
    }

}
