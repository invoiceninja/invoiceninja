<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Assistant;

/**
 * The tools the assistant's model is offered.
 *
 * Each tool stands for one MCP call (clone_invoice, make_invoice_recurring
 * and invoice_project first read what they copy or bill), which the client
 * maps, checks and runs with the user's own token, or (find_setting,
 * open_screen, get_settings, build_report, review_account, feature_usage) is
 * answered by the client itself; the server never runs a tool. The schemas
 * carry the descriptions and enums the generic MCP tool schemas do not, so
 * the model fills real filter values. The client validates every input, and
 * is the only one that enforces a limit. The tools are not `strict`:
 * Anthropic takes at most 20 strict tools and 24 optional parameters across
 * them in one request, and refuses the whole request past that.
 */
class AssistantTools
{
    /** Tools that change data. The client asks the user before each one. */
    public const WRITE_TOOLS = [
        'create_invoice',
        'mark_invoices_paid',
        'email_invoices',
        'send_invoice_reminders',
        'mark_invoices_sent',
        'clone_invoice',
        'create_quote',
        'email_quotes',
        'mark_quotes_sent',
        'convert_quotes',
        'create_recurring_invoice',
        'make_invoice_recurring',
        'enter_payment',
        'email_payment_receipts',
        'create_client',
        'create_product',
        'create_vendor',
        'create_expense',
        'create_task',
        'start_tasks',
        'stop_tasks',
        'create_project',
        'invoice_project',
        'archive_records',
        'restore_records',
    ];

    /**
     * The write tools that make a new record: their outcome names the record
     * made, which is not among the ids the write was logged for.
     */
    public const CREATE_TOOLS = [
        'create_invoice',
        'clone_invoice',
        'create_quote',
        'create_recurring_invoice',
        'make_invoice_recurring',
        'enter_payment',
        'create_client',
        'create_product',
        'create_vendor',
        'create_expense',
        'create_task',
        'create_project',
        'invoice_project',
    ];

    /** How often a recurring invoice makes one; the client knows each one's frequency_id. */
    private const FREQUENCIES = ['daily', 'weekly', 'two_weeks', 'four_weeks', 'monthly', 'two_months', 'three_months', 'four_months', 'six_months', 'annually', 'two_years', 'three_years'];

    /** What archive_records and restore_records take: no recurring invoice, as restoring one could resume its billing. */
    private const ARCHIVABLE = ['invoice', 'quote', 'client', 'product', 'payment', 'task', 'expense', 'project', 'vendor'];

    /**
     * The curated tools without the writes and with them (curated()): fixed,
     * so built once, however many companies a login lists.
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private static array $curated = [];

    /**
     * The tool definitions sent to the model, in a fixed order so their hash
     * is stable: the curated set, less any tool newer than the client.
     *
     * A tool may carry a `min_client_version` (config `assistant.tools`): a
     * client older than that can not map its calls, so it is never offered
     * the tool, and the hash it pins is of the set it can use. A client that
     * sends no version is taken for the oldest and gets only the tools with
     * no minimum.
     *
     * @param  bool $include_writes
     * @param  string|null $client_version The request's X-CLIENT-VERSION, or null.
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(bool $include_writes = true, ?string $client_version = null): array
    {
        return array_values(array_filter(
            self::curated($include_writes),
            fn(array $tool) => self::supports($tool['name'], $client_version),
        ));
    }

    /**
     * The X-CLIENT-VERSION of the current request, or null when it sent none.
     */
    public static function clientVersion(): ?string
    {
        $version = request()->header('X-CLIENT-VERSION');

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Whether [$name] is one of the curated read tools, whatever a client's
     * version.
     */
    public static function isReadTool(string $name): bool
    {
        return in_array($name, array_column(self::curated(false), 'name'), true);
    }

    /**
     * Whether a client of [$client_version] may be offered [$name].
     */
    private static function supports(string $name, ?string $client_version): bool
    {
        $minimum = config("assistant.tools.{$name}.min_client_version");

        if (! is_string($minimum) || $minimum === '') {
            return true;
        }

        return $client_version !== null && version_compare($client_version, $minimum, '>=');
    }

    /**
     * Every curated tool, whatever a client's version.
     *
     * @param  bool $include_writes
     * @return array<int, array<string, mixed>>
     */
    private static function curated(bool $include_writes): array
    {
        return self::$curated[(int) $include_writes] ??= self::build($include_writes);
    }

    /**
     * @param  bool $include_writes
     * @return array<int, array<string, mixed>>
     */
    private static function build(bool $include_writes): array
    {
        $tools = [
            self::tool('find_invoices', 'Search invoices. Use for any question about invoices: what is overdue, unpaid or paid, what a client owes, invoices in a date range. Returns up to 25 rows per page and meta.total. Status: draft = not yet sent; unpaid = sent with a balance (includes partially paid); overdue = past due with a balance; paid; cancelled. Numbers can carry a prefix (INV-): if `number` matches nothing, retry once with `search`. Example: {"status": "overdue", "sort": "balance_desc"}.', [
                'status' => self::enum(['draft', 'unpaid', 'overdue', 'paid', 'cancelled'], 'Invoice status.'),
                'client_id' => self::string('Only this client\'s invoices; the id from find_clients.'),
                'number' => self::string('Exact invoice number.'),
                'search' => self::string('Free text matched against number, PO number, notes and the client.'),
                'date_field' => self::enum(['date', 'due_date'], 'Which date date_from and date_to apply to. Defaults to the invoice date.'),
                'date_from' => self::date('First day of the range, inclusive.'),
                'date_to' => self::date('Last day of the range, inclusive. Required with date_from.'),
                'sort' => self::enum(['date_desc', 'due_date_asc', 'balance_desc'], 'Order of the rows. Overdue invoices default to due_date_asc, others to date_desc.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('get_invoice', 'Read one invoice in full, including its line items. Use when the user asks what an invoice contains.', [
                'id' => self::string('The invoice id from find_invoices.'),
            ], ['id']),
            self::tool('explain_invoice', 'Show how one invoice comes to its total: its items, discounts, taxes (added on top or already in the prices), fees and surcharges, then what was paid and what is still due. The app draws the steps. Use when the user asks to explain, check or break down an invoice\'s total or balance, or why it is what it is. For what is on it (its lines and their descriptions) use get_invoice; for a quote, explain_quote. Example: {"id": "Wpmbk5ezJn"}.', [
                'id' => self::string('The invoice id from find_invoices. Never a quote id.'),
            ], ['id']),
            self::tool('find_clients', 'Search clients, with their balance and paid to date. Use to find a client by name before acting for them, or to rank clients by what they owe. Example: {"search": "acme"}.', [
                'search' => self::string('Free text matched against name, number and contacts.'),
                'number' => self::string('Exact client number.'),
                'sort' => self::enum(['balance_desc', 'name_asc', 'paid_to_date_desc'], 'Order of the rows. Defaults to name_asc.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('get_client', 'Read one client in full.', [
                'id' => self::string('The client id from find_clients.'),
            ], ['id']),
            self::tool('find_payments', 'Search payments, newest first. Use for questions about money that came in. Each row\'s `status` is in words (completed = money received), and its `invoice_ids` are the invoices it paid: to find an invoice\'s payment, search its client\'s. Example: {"date_from": "2026-11-01", "date_to": "2026-11-30"}.', [
                'client_id' => self::string('Only this client\'s payments; the id from find_clients.'),
                'number' => self::string('Exact payment number.'),
                'date_from' => self::date('First payment date, inclusive.'),
                'date_to' => self::date('Last payment date, inclusive. Required with date_from.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('find_products', 'Search the product list for line items: the product_key, notes and price to put on an invoice. A product\'s price is `price`.', [
                'search' => self::string('Free text matched against product key and notes.'),
                'product_key' => self::string('Exact product key.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('list_tax_rates', 'List the tax rates the company can put on a line item, by name and rate. For the tax it charges by default, use get_settings.', [
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('list_payment_terms', 'List the payment terms (net days) the company can choose from. For the one its invoices have by default, use get_settings.', [
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('get_aging_totals', 'What is owed in total, per currency, and how much of it is overdue, by age (0-30, 31-60, 61-90, 91-120, 120+ days). Use for "how much am I owed" or "how much is overdue" instead of adding up invoices.', []),
            self::tool('cashflow_outlook', 'Estimate what the unpaid invoices should bring in over the next 90 days, in the company\'s currency, and when: expected by now, in the next 30 days, in 31 to 60 and in 61 to 90. Each invoice is expected as many days after its date as its client takes to pay on average (as all clients do, for one who has not paid yet; 14 days where nobody has). The app shows it, with recurring invoices still to be sent, open quotes and upcoming expenses beside it, not added in. Use when the user asks what money is coming in, when they will be paid, or about their cash flow. For what is owed right now, and how much of it is overdue, use get_aging_totals; for money that came in already, find_payments or build_report. It takes nothing.', []),
            self::tool('late_payers', 'See which clients have paid invoices whose first payment came after the due date, the most often first, and how many days from the invoice\'s date to that payment, on average. Use when the user asks who pays late or takes long to pay, or how one client pays ("does Acme pay on time?": give its client_id). An invoice with no due date counts as paid, never late. Only paid invoices count, so it says nothing about a client who has not paid: for what is unpaid and late, use find_invoices with status overdue. Example: {"client_id": "Wpmbk5ezJn"}.', [
                'client_id' => self::string('Only this client; the id from find_clients. Omit for whoever pays late most often.'),
            ]),
            self::tool('find_quotes', 'Search quotes (estimates, proposals). Use for any question about quotes: which are waiting for an answer, approved or expired, what a client was quoted, quotes in a date range. Returns up to 25 rows per page and meta.total; each row\'s `status` is in words, and `valid_until` is the last day the client can accept it. Status: draft = not yet sent; sent = waiting for the client, not expired; approved = accepted, not yet an invoice; rejected; expired = sent and past valid_until; converted = turned into an invoice (`invoice_id`); cancelled. A quote is not money owed, and its id is never an invoice id: never pass it to an invoice tool, and once it is converted pass its `invoice_id` to those. A quote with no valid_until never expires, and comes first in valid_until_asc: for what expires soon, give a valid_until range instead. Numbers can carry a prefix (Q-): if `number` matches nothing, retry once with `search`. Example: {"status": "sent", "date_field": "valid_until", "date_from": "2026-12-07", "date_to": "2026-12-21"}.', [
                'status' => self::enum(['draft', 'sent', 'approved', 'rejected', 'expired', 'converted', 'cancelled'], 'Quote status.'),
                'client_id' => self::string('Only this client\'s quotes; the id from find_clients.'),
                'number' => self::string('Exact quote number.'),
                'search' => self::string('Free text matched against the number and the client.'),
                'date_field' => self::enum(['date', 'valid_until'], 'Which date date_from and date_to apply to. Defaults to the quote date.'),
                'date_from' => self::date('First day of the range, inclusive.'),
                'date_to' => self::date('Last day of the range, inclusive. Required with date_from.'),
                'sort' => self::enum(['date_desc', 'valid_until_asc', 'amount_desc'], 'Order of the rows. Defaults to date_desc.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('get_quote', 'Read one quote in full, including its line items. Use when the user asks what a quote contains. To send one or turn it into an invoice, use email_quotes, mark_quotes_sent or convert_quotes if you have them, else name the quote\'s own screen. You can not edit, approve or cancel a quote. Never rebuild one with create_invoice: it would be billed twice once it is converted.', [
                'id' => self::string('The quote id from find_quotes.'),
            ], ['id']),
            self::tool('explain_quote', 'Show how one quote comes to its total: its items, discounts, taxes and surcharges, as explain_invoice does for an invoice. The app draws the steps. Use when the user asks to explain, check or break down a quote\'s total; for what is on it, use get_quote. Example: {"id": "Wpmbk5ezJn"}.', [
                'id' => self::string('The quote id from find_quotes. Never an invoice id.'),
            ], ['id']),
            self::tool('find_recurring_invoices', 'Search recurring invoices: the schedules that make an invoice every week, month or year. Use for which ones there are, what goes out next, or a client\'s. Status: draft = never started; active; paused; completed. `amount` is each invoice\'s total, not money owed. Its id is never an invoice id. Example: {"status": "active"}.', [
                'status' => self::enum(['draft', 'active', 'paused', 'completed'], 'Status. Omit for all but the completed ones.'),
                'client_id' => self::string('Only this client\'s; the id from find_clients.'),
                'number' => self::string('Exact number.'),
                'search' => self::string('Free text matched against the number, the client and the lines.'),
                'frequency' => self::enum(self::FREQUENCIES, 'Only those made this often.'),
                'next_send_from' => self::date('First day the next invoice goes out, inclusive. Active ones only.'),
                'next_send_to' => self::date('Last day, inclusive. Required with next_send_from.'),
                'sort' => self::enum(['next_send_date_asc', 'amount_desc'], 'Order of the rows. next_send_date_asc = only the active ones, soonest first, unless a status is given.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('get_recurring_invoice', 'Read one recurring invoice in full, with its lines. You can not start, stop, send or edit one: the user does that on its screen.', [
                'id' => self::string('The id from find_recurring_invoices. Never an invoice id.'),
            ], ['id']),
            self::tool('find_vendors', 'Search vendors: the suppliers the user buys from. Use to find a vendor by name before recording an expense from it (create_expense) or asking what was spent with it (find_expenses); for someone the user bills, use find_clients. Example: {"search": "staples"}.', [
                'search' => self::string('One word of the name, or text matched against the name and the contacts.'),
                'number' => self::string('Exact vendor number.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('find_expenses', 'Search expenses: what the user spent. Use for any question about spending: in a period, with a vendor, in a category, for a client or a project, or what is still to be billed to a client. For money that came in, use find_payments. Each row has its vendor, category and client, its `total` with taxes, and a `payment_date` once it is marked paid. The total of a list comes only with one whole page (25 rows): for a longer one, or by month, category or vendor, use build_report (expense), whose amounts have their taxes too. Example: {"date_from": "2026-11-01", "date_to": "2026-11-30"}.', [
                'status' => self::enum(['unpaid', 'to_invoice', 'invoiced'], 'unpaid = no payment date and no transaction reference;to_invoice = marked to be billed to a client and not billed yet; invoiced = on an invoice.'),
                'vendor_id' => self::string('Only this vendor\'s; the id from find_vendors.'),
                'category_id' => self::string('Only this category\'s; the id from list_expense_categories.'),
                'client_id' => self::string('Only those for this client; the id from find_clients.'),
                'project_id' => self::string('Only this project\'s; the id from find_projects.'),
                'number' => self::string('Exact expense number.'),
                'search' => self::string('Free text matched against the number, the notes, and the names of the category, vendor and client.'),
                'date_from' => self::date('First expense date, inclusive.'),
                'date_to' => self::date('Last expense date, inclusive. Required with date_from.'),
                'sort' => self::enum(['date_desc', 'amount_desc'], 'Order of the rows. Defaults to date_desc.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('list_expense_categories', 'List the company\'s expense categories, to file a new expense under one (create_expense) or to look up the expenses of one (find_expenses). You can not add one.', [
                'search' => self::string('Text matched against the name.'),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('find_projects', 'Search projects, each with its client: the active ones, or the archived with archived true. Use to find the project a task or an expense is for, to bill one (invoice_project), or to look up its tasks (find_tasks) or expenses (find_expenses).', [
                'search' => self::string('Text matched against the project\'s name and its client\'s.'),
                'client_id' => self::string('Only this client\'s; the id from find_clients.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('find_tasks', 'Search tasks: the work the user tracks time on, the latest begun first. Use for any question about tasks and timers (what is running, what is not billed yet), and to find a task before starting or stopping its timer. For hours added up over a period, use build_report (task_item). Each row has `time`, what was worked on it so far in hours and minutes; its `status` in the company\'s own words; `running` while its timer is on; `billed` once it is on an invoice; and `mine` when it is the signed-in user\'s. Example: {"status": "running"}.', [
                'status' => self::enum(['running', 'unbilled', 'billed'], 'running = its timer is on now (not together with search); unbilled = on no invoice yet; billed = on an invoice.'),
                'client_id' => self::string('Only this client\'s; the id from find_clients.'),
                'project_id' => self::string('Only this project\'s; the id from find_projects.'),
                'number' => self::string('Exact task number.'),
                'search' => self::string('Text matched against the description, the number, and the names of the project and the client.'),
                'archived' => self::archived(),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('find_setting', 'Find a setting in the app and show the user a link that opens its page at that field. Use when the user asks where or how to change, set up or turn on something (the invoice footer, payment reminders, the logo, number formats, taxes, users, dark mode), and when they ask you to change a setting, which you can not do yourself. It does not tell you what the setting is now: get_settings does. For a list of records or a main screen, use open_screen. Example: {"query": "invoice footer"}.', [
                'query' => self::string('One to three words that name the setting, in English or the user\'s language.'),
            ], ['query']),
            self::tool('open_screen', 'Show the user a link to one of the app\'s main screens. Use when they ask to go to, open or find one ("take me to recurring invoices"). Never as the answer to a question about the records themselves: look those up. For a setting, use find_setting. Example: {"screen": "recurring_invoices"}.', [
                'screen' => self::enum(['dashboard', 'clients', 'products', 'invoices', 'recurring_invoices', 'payments', 'quotes', 'credits', 'projects', 'tasks', 'vendors', 'purchase_orders', 'expenses', 'recurring_expenses', 'transactions', 'documents', 'reports', 'activity', 'outbox', 'settings'], 'The screen. transactions = bank transactions; documents = attached files; activity = what was done in the account; outbox = changes on this device not yet sent to the server.'),
            ], ['screen']),
            self::tool('get_settings', 'Read how the company is set up. Use when the user asks what something is set to ("what are my payment terms?", "when do reminders go out?", "is online payment on?", "what tax do I charge?"). Returns the settings of each topic with their values; the app shows them with a link to change each, so do not call find_setting too. These are the company\'s own settings: not one client\'s, and never passwords, keys, bank details, email addresses or the wording of terms and footers (only whether there are any), which you can not read. Only an admin or the owner can have them read. Example: {"topics": ["reminders"]}.', [
                'topics' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['payment_terms', 'invoices', 'quotes', 'numbering', 'reminders', 'online_payments', 'taxes', 'localization', 'client_portal', 'emails']], 'description' => 'Only what was asked about. payment_terms = when invoices fall due and how long quotes stand; invoices and quotes = their terms, footer and what happens to them automatically; numbering = number patterns and counters; reminders = which go out and when, with late fees; online_payments = whether clients can pay online, and auto-billing; taxes = the taxes charged by default; localization = currency, language, time zone, date format; client_portal = what clients can do there; emails = attachments and payment emails.'],
            ], ['topics']),
            self::tool('build_report', 'Run one of the app\'s reports and show its chart, its largest groups and its total. Use for figures compared or over time: revenue by month, client or product, payments received, expenses by category, hours by project. To list records use the find_ tools; for what is owed now use get_aging_totals; for what needs doing in the account, review_account. Revenue and sales mean the invoice report (what was billed) unless the user says money received, which is payment (before refunds); by product, invoice_item. Every figure is the report\'s: never add them up yourself. It can take up to a minute. The reports marked (page) have no figures for you: the app shows a link to them. Example: {"report": "invoice", "group_by": "client", "range": "this_year"}.', [
                'report' => self::enum(['invoice', 'invoice_item', 'payment', 'quote', 'credit', 'recurring_invoice', 'expense', 'recurring_expense', 'purchase_order', 'task_item', 'transaction', 'client', 'product', 'profitloss', 'aged_receivable_summary_report', 'aged_receivable_detailed_report', 'client_balance_report', 'client_sales_report', 'product_sales', 'user_sales_report', 'tax_summary_report', 'tax_period_report', 'project'], 'invoice_item = invoice lines, by product; task_item = time entries (hours); transaction = bank transactions; client = client balances now and product = stock now, neither of them of a period. (page): profitloss = profit and loss, and the rest of the list after it.'),
                'group_by' => self::enum(['day', 'week', 'month', 'quarter', 'year', 'client', 'product', 'status', 'payment_type', 'category', 'vendor', 'project', 'user', 'bank_account', 'frequency', 'country'], 'What each figure is for. A period works on most reports that have a date; whatever the report does not have comes back as an error with what it has. Omit for the report\'s usual one.'),
                'measure' => self::enum(['amount', 'balance', 'paid_to_date', 'applied', 'refunded', 'net_amount', 'tax_amount', 'line_total', 'quantity', 'duration', 'deposit', 'withdrawal', 'stock_value', 'in_stock_quantity', 'count'], 'What is added up; count = how many. Omit for the report\'s usual one (amount, where it has one).'),
                'range' => self::enum(['today', 'yesterday', 'last_7_days', 'last_30_days', 'last_365_days', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year', 'all_time'], 'The period. Omit it and the dates for the report\'s usual one, which the app names, and for client and product, which have none.'),
                'date_from' => self::date('First day, instead of range.'),
                'date_to' => self::date('Last day, inclusive. Required with date_from.'),
                'client_id' => self::string('Only this client; the id from find_clients. Not on every report.'),
                'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['draft', 'sent', 'paid', 'unpaid', 'cancelled', 'approved', 'expired', 'converted', 'partial', 'applied', 'completed', 'pending', 'failed', 'partially_refunded', 'refunded', 'logged', 'invoiced', 'uninvoiced', 'accepted', 'active', 'paused', 'unmatched', 'matched']], 'description' => 'Only these statuses, of the ones the report has. Omitted, invoices are the ones billed (no drafts or cancelled ones) and payments the ones received.'],
                'compare' => self::boolean('Whether to set it against the period before. Only when the user asks for that.'),
            ], ['report']),
            self::tool('review_account', 'Look the account over for problems and show them as a checklist, each with a button to deal with it: money at risk (overdue, drafts never sent, work not invoiced, failed payments, quotes about to expire), setup left undone, housekeeping. Use when the user asks to review or check their account, what needs attention, what they are missing or what to do first. For one of these on its own ("what is overdue?") use its find_ tool; for features worth trying, feature_usage. It takes nothing.', []),
            self::tool('feature_usage', 'See which features this account does not use yet and has use for, and show up to three, each with the reason and a link to set it up. Use when the user asks what else the app can do for them, which features they should use, or how to get more out of it. For problems in the account use review_account; for where a feature they name is, find_setting. It takes nothing.', []),
        ];

        if ($include_writes) {
            $tools[] = self::tool('create_invoice', 'Create a draft invoice. The user sees a card with every line and the total and approves it before anything is saved. Take the client id from find_clients, and product keys and prices from find_products or the user\'s words; never invent a price. Example: {"client_id": "Wpmbk5ezJn", "line_items": [{"product_key": "Consulting", "notes": "October", "cost": 150, "quantity": 10}]}.', [
                'client_id' => self::string('The client id from find_clients.'),
                'line_items' => self::lineItems('invoice'),
                'date' => self::date('Invoice date. Defaults to today.'),
                'due_date' => self::date('Due date. Defaults to the client\'s payment terms.'),
                'po_number' => self::string('Purchase order number.'),
                'public_notes' => self::string('Notes printed on the invoice.'),
                'discount' => self::number('Discount on the whole invoice: a percentage (0-100), or an amount when is_amount_discount is true.'),
                'is_amount_discount' => self::boolean('Whether every discount on this invoice, on the lines too, is an amount rather than a percentage.'),
            ], ['client_id', 'line_items']);
            $tools[] = self::tool('mark_invoices_paid', 'Mark invoices paid in full. Records a payment for each balance; a draft is marked sent first, and a client set to get receipts is emailed one. Use when all the user says is that invoices were paid; when they say how much, how or when, for part of an invoice, or for one payment of several invoices, use enter_payment. The user sees a card with every invoice and approves it first. Example: {"invoice_ids": ["Wpmbk5ezJn"]}.', [
                'invoice_ids' => self::ids('The invoice ids, from find_invoices; 1 to 25.'),
            ], ['invoice_ids']);
            $tools[] = self::tool('email_invoices', 'Email invoices to the client\'s contacts with the invoice email template: to send an invoice for the first time, or again as the invoice itself. A draft is marked sent first. To chase an unpaid invoice, use send_invoice_reminders; to mark one sent without emailing it, mark_invoices_sent. The user sees the recipients and approves it first; an email cannot be unsent. Example: {"invoice_ids": ["Wpmbk5ezJn"]}.', [
                'invoice_ids' => self::ids('The invoice ids, from find_invoices; 1 to 25.'),
            ], ['invoice_ids']);
            $tools[] = self::tool('send_invoice_reminders', 'Send a payment reminder email for invoices that were already sent. Use to chase, remind or nudge a client about invoices they have not paid, usually overdue ones (find_invoices with status overdue); to send an invoice for the first time, use email_invoices. reminder: 1, 2 or 3 if the user names which; omit to send the next one each invoice is due. One change sends one reminder to all its invoices: the lowest any of them is due next. Drafts are left out. The user sees each invoice, the reminder and the recipients and approves it first; an email cannot be unsent. Example: {"invoice_ids": ["Wpmbk5ezJn"]}.', [
                'invoice_ids' => self::ids('The invoice ids, from find_invoices; 1 to 25.'),
                'reminder' => ['type' => 'integer', 'enum' => [1, 2, 3], 'description' => 'Which reminder to send (1 = first, 2 = second, 3 = third), only when the user names one.'],
            ], ['invoice_ids']);
            $tools[] = self::tool('mark_invoices_sent', 'Mark draft invoices sent without emailing them. Use when the user wants an invoice marked sent but not emailed, for example because they delivered it themselves (printed, by hand, or a PDF they sent); to send an invoice to the client, use email_invoices. Marking sent assigns the invoice number and due date where they are missing and adds the amount to the client\'s balance; it cannot be turned back into a draft. Only drafts change: invoices already sent are left out. The user sees a card with every invoice and approves it first. Example: {"invoice_ids": ["Wpmbk5ezJn"]}.', [
                'invoice_ids' => self::ids('The draft invoice ids, from find_invoices (status draft); 1 to 25.'),
            ], ['invoice_ids']);
            $tools[] = self::tool('clone_invoice', 'Duplicate one invoice as a new draft for the same client: the same lines, notes, terms, PO number, discount and taxes, dated today, with a number of its own and nothing paid; documents and payments are not copied, and the original is not changed. Use when the user wants a copy of an existing invoice, for example "the same as last month\'s invoice for Acme" (find the invoice with find_invoices first). To change the copy, the user edits it on the invoice screen afterwards; to make a new invoice from scratch, use create_invoice. The user sees the invoice to be copied and approves it first. Example: {"invoice_id": "Wpmbk5ezJn"}.', [
                'invoice_id' => self::string('The id of the invoice to copy, from find_invoices.'),
            ], ['invoice_id']);
            $tools[] = self::tool('create_quote', 'Create a draft quote (an estimate or proposal): a price the client can accept before any invoice. Use when the user asks for a quote, estimate or proposal; to bill the client, use create_invoice, and to bill a quote they were already sent, convert_quotes. The user sees a card with every line and the total and approves it before anything is saved; nothing is sent (once it is saved, email_quotes sends it). Take the client id from find_clients, and product keys and prices from find_products or the user\'s words; never invent a price. Example: {"client_id": "Wpmbk5ezJn", "line_items": [{"product_key": "Design", "notes": "New logo", "cost": 80, "quantity": 12}], "valid_until": "2027-01-31"}.', [
                'client_id' => self::string('The client id from find_clients.'),
                'line_items' => self::lineItems('quote'),
                'date' => self::date('Quote date. Defaults to today.'),
                'valid_until' => self::date('The last day the client can accept it; not in the past. Set it only when the user says; otherwise the company\'s setting applies when the quote is sent.'),
                'po_number' => self::string('Purchase order number.'),
                'public_notes' => self::string('Notes printed on the quote.'),
                'discount' => self::number('Discount on the whole quote: a percentage (0-100), or an amount when is_amount_discount is true.'),
                'is_amount_discount' => self::boolean('Whether every discount on this quote, on the lines too, is an amount rather than a percentage.'),
            ], ['client_id', 'line_items']);
            $tools[] = self::tool('email_quotes', 'Email quotes to the client\'s contacts with the quote email template, for the first time or again. A draft is marked sent first. For invoices use email_invoices; to mark a quote sent without emailing it, mark_quotes_sent. Quotes that expired or were cancelled or converted are left out: email a converted one\'s invoice instead. The user sees the recipients and approves it first; an email cannot be unsent. Example: {"quote_ids": ["Wpmbk5ezJn"]}.', [
                'quote_ids' => self::ids('The quote ids, from find_quotes or a quote just created; 1 to 25. Never invoice ids.'),
            ], ['quote_ids']);
            $tools[] = self::tool('mark_quotes_sent', 'Mark draft quotes sent without emailing them. Use when the user delivered a quote themselves (printed, by hand, or a PDF they sent) or asks for it to be marked sent; to send it to the client, use email_quotes. Marking sent assigns the quote number and the valid-until date where they are missing; it cannot be turned back into a draft. Only drafts change: quotes already sent are left out. The user sees a card with every quote and approves it first. Example: {"quote_ids": ["Wpmbk5ezJn"]}.', [
                'quote_ids' => self::ids('The draft quote ids, from find_quotes (status draft); 1 to 25. Never invoice ids.'),
            ], ['quote_ids']);
            $tools[] = self::tool('convert_quotes', 'Convert quotes into invoices: each quote becomes one new draft invoice for the same client, with the same lines and dated today, and the quote then reads converted. Use when the user wants to bill, invoice or convert a quote, usually an approved one (find_quotes with status approved); never rebuild a quote with create_invoice. A quote the client has not approved can be converted too, if the user asks for it. Quotes already converted, expired or cancelled are left out. Nothing is sent: the result names each new invoice, to email with email_invoices. The user sees a card with every quote and approves it first. Example: {"quote_ids": ["Wpmbk5ezJn"]}.', [
                'quote_ids' => self::ids('The quote ids, from find_quotes; 1 to 25. Never invoice ids.'),
            ], ['quote_ids']);
            $tools[] = self::tool('create_recurring_invoice', 'Save a draft recurring invoice: the same invoice, made again on a schedule. Nothing is sent until the user presses Start themselves; you can not start it. Use when they want to bill a client every week, month or year; to repeat an invoice they already have, make_invoice_recurring. In line notes, :MONTH and :YEAR become each invoice\'s own month and year. Never invent a price. The user sees a card first. Example: {"client_id": "Wpmbk5ezJn", "frequency": "monthly", "first_send_date": "2027-01-01", "line_items": [{"notes": "Hosting :MONTH :YEAR", "cost": 80, "quantity": 1}]}.', [
                'client_id' => self::string('The client id from find_clients.'),
                'line_items' => self::lineItems('recurring invoice'),
                'frequency' => self::enum(self::FREQUENCIES, 'How often.'),
                'first_send_date' => self::date('The first invoice\'s day, today or later. "Every 1st" is the next 1st. Ask if unclear.'),
                'count' => self::integer('How many in all; omit for no end.'),
                'due_day' => self::integer('The day of the month each is due: 1 to 31, 31 = the last. Only if the user says; else the client\'s terms.'),
                'po_number' => self::string('Purchase order number.'),
                'public_notes' => self::string('Notes printed on each invoice.'),
                'discount' => self::number('Discount on each whole invoice: a percentage (0-100), or an amount when is_amount_discount is true.'),
                'is_amount_discount' => self::boolean('Whether every discount, on the lines too, is an amount rather than a percentage.'),
            ], ['client_id', 'line_items', 'frequency', 'first_send_date']);
            $tools[] = self::tool('make_invoice_recurring', 'Save a draft recurring invoice from one invoice: same client, lines, notes and taxes. The invoice is not changed. Nothing is sent until the user presses Start. For one more copy of it now, clone_invoice. Example: {"invoice_id": "Wpmbk5ezJn", "frequency": "monthly"}.', [
                'invoice_id' => self::string('The invoice id from find_invoices.'),
                'frequency' => self::enum(self::FREQUENCIES, 'How often.'),
                'first_send_date' => self::date('The first one\'s day, today or later. Omit for one period after the invoice\'s date.'),
                'count' => self::integer('How many in all; omit for no end.'),
                'due_day' => self::integer('The day of the month each is due: 1 to 31, 31 = the last. Only if the user says; else the client\'s terms.'),
            ], ['invoice_id', 'frequency']);
            $tools[] = self::tool('enter_payment', 'Record a payment the user received from one client: a check, cash, a bank transfer, part of an invoice, or one payment for several invoices. It only records the money; it never charges, refunds or uses a credit. When all the user says is that invoices were paid in full, use mark_invoices_paid instead. Say which invoices it pays and how much of each: sent invoices of this client that still owe (find_invoices with its client_id and status unpaid), each at most its balance, together at most the amount. A draft can not be paid until it is sent or marked sent. Money that pays no invoice stays on the payment, unapplied; never spread it over invoices the user did not mean: if it is not clear which it is for, ask. No receipt is emailed unless the user asks for one. The user sees a card with every invoice and what is left to pay, and approves it first. Example: {"client_id": "Wpmbk5ezJn", "amount": 500, "payment_type": "Check", "transaction_reference": "1042", "invoices": [{"invoice_id": "Xrtq1oa8Aq", "amount": 500}]}.', [
                'client_id' => self::string('The client who paid; the id from find_clients.'),
                'amount' => self::number('What was received, in the client\'s own currency; more than zero. Never guess it.'),
                'invoices' => [
                    'type' => 'array',
                    'description' => 'The invoices it pays, at most 25; leave out when it pays none.',
                    'items' => self::object([
                        'invoice_id' => self::string('The invoice id from find_invoices, of the same client.'),
                        'amount' => self::number('How much of the payment goes to this invoice; at most its balance.'),
                    ], ['invoice_id', 'amount']),
                ],
                'date' => self::date('The day it was received; not in the future. Defaults to today.'),
                'payment_type' => self::string('How it was paid, only when the user says: Bank Transfer, Cash, Check, Credit Card Other, PayPal, Venmo, Zelle. Any other name must be one of the company\'s payment types.'),
                'transaction_reference' => self::string('A check number or bank reference, only when the user gives one.'),
                'currency' => self::string('The currency code of the money received (EUR), only when the user names one. A payment in another currency than the client\'s can not be recorded here.'),
                'email_receipt' => self::boolean('true only when the user asks for a receipt to be emailed to the client.'),
            ], ['client_id', 'amount']);
            $tools[] = self::tool('email_payment_receipts', 'Email the client the receipt of payments already recorded, with the payment email template. Use when the user wants a payment receipt or confirmation sent, for the first time or again; to record a payment, use enter_payment, and to send an invoice, email_invoices. Payments that failed, were refunded in full or have not gone through yet are left out. The user sees the recipients and approves it first; an email cannot be unsent. Example: {"payment_ids": ["Wpmbk5ezJn"]}.', [
                'payment_ids' => self::ids('The payment ids, from find_payments or a payment just recorded; 1 to 25. Never invoice ids.'),
            ], ['payment_ids']);
            $tools[] = self::tool('create_client', 'Add a new client: someone the user bills. Use only when the user asks to add a client, or agrees to once find_clients has found none; look for it first. Never add one just because a name in a request for an invoice or a quote was not found: it may be misspelt, so ask. For a supplier the user buys from, use create_vendor. Put in only what the user gave you. Nothing is sent to the client. The user sees a card with every detail, and any client like it, and approves it first. Example: {"name": "Acme Corp", "contact_first_name": "Jane", "contact_last_name": "Doe", "contact_email": "jane@acme.com"}.', [
                'name' => self::string('The client\'s name: a company\'s, or a person\'s own.'),
                ...self::contact('client'),
                'currency' => self::string('The currency code they are billed in (EUR), only when the user says. Defaults to the company\'s.'),
                'payment_terms' => self::integer('Days they have to pay, only when the user says; one of list_payment_terms\' num_days. 0 = due on receipt.'),
            ], ['name']);
            $tools[] = self::tool('create_product', 'Add a product or service to the product list, to put on invoices and quotes later. Use only when the user asks for it to be added or saved as a product; a line on one invoice or quote needs none. It can not change a product that is already there. Never invent a price. The user sees a card with every detail, and any product of the same name, and approves it first. Example: {"product_key": "Logo design", "price": 450, "notes": "Three concepts, two rounds of changes"}.', [
                'product_key' => self::string('Its name or code.'),
                'price' => self::number('What the user charges for one, before tax unless their prices include it.'),
                'notes' => self::string('The description put on an invoice line.'),
                'cost' => self::number('What one costs the user, only when they say. Never the price.'),
                'quantity' => self::number('How many go on a line by default, only when the user says.'),
                ...self::taxes(),
            ], ['product_key', 'price']);
            $tools[] = self::tool('create_vendor', 'Add a new vendor: a supplier the user buys from. Use only when the user asks to add one, or agrees to once find_vendors has found none; look for it first. For someone the user bills, use create_client. Put in only what the user gave you. Nothing is sent to the vendor. The user sees a card with every detail, and any vendor like it, and approves it first. Example: {"name": "Staples"}.', [
                'name' => self::string('The vendor\'s name.'),
                ...self::contact('vendor'),
                'currency' => self::string('The currency code they charge in (EUR), only when the user says. Defaults to the company\'s.'),
            ], ['name']);
            $tools[] = self::tool('create_expense', 'Record an expense: money the user spent. It pays nobody, bills nobody and sends nothing. For money they received, use enter_payment. Take the vendor from find_vendors and the category from list_expense_categories. If the vendor is not there, ask whether to add it (create_vendor) or leave it out; if no category fits, leave it out. Never invent an amount. The user sees a card with every detail, and an expense like it already recorded, and approves it first. Example: {"amount": 42.5, "vendor_id": "Wpmbk5ezJn", "category_id": "Xrtq1oa8Aq", "date": "2026-12-01", "description": "Taxi to the airport"}.', [
                'amount' => self::number('What was spent, more than zero. With taxes added on top unless tax_included is true.'),
                'currency' => self::string('The currency code of the amount (EUR), when the user names one. Defaults to the vendor\'s currency, else the company\'s.'),
                'date' => self::date('The day it was spent. Defaults to today.'),
                'vendor_id' => self::string('Who it was bought from; the id from find_vendors.'),
                'category_id' => self::string('The id from list_expense_categories.'),
                'client_id' => self::string('The client it was for, only when the user says; the id from find_clients.'),
                'billable' => self::boolean('true only when the user says to charge it to the client later. Left out, the company\'s setting applies.'),
                'project_id' => self::string('The project it was for, only when the user says; the id from find_projects. Its client goes with it.'),
                ...self::taxes(),
                'tax_included' => self::boolean('Whether the amount already includes the tax, when the user says. Left out, the company\'s setting applies.'),
                'paid' => self::boolean('Whether it is paid, only when the user says it is or is not. Left out, the company\'s setting applies.'),
                'paid_date' => self::date('The day the user paid it, only when they say. Defaults to the day of the expense if it is paid.'),
                'payment_type' => self::string('How it was paid, only when the user says: Bank Transfer, Cash, Check, Credit Card Other, PayPal. Any other name must be one of the company\'s payment types.'),
                'transaction_reference' => self::string('A check number or bank reference, only when the user gives one.'),
                'description' => self::string('What it was for. It goes on the invoice if the expense is billed.'),
            ], ['amount']);
            $tools[] = self::tool('create_task', 'Add a task: work to be done, or time spent on something that has no task yet. Use when the user asks for a task or to log time; for a task that is already there (find_tasks), start_tasks and stop_tasks run its timer, and time is added to it on its own screen. No timer runs unless the user asks for one (start_timer). For time already worked, give start_time and end_time, or minutes, as the user said them; never guess. For work since a time today ("since 9"), give only start_time: it is logged until now. The user sees a card with every detail and approves it first. Example: {"description": "Logo sketches", "project_id": "Wpmbk5ezJn", "time_date": "2026-12-05", "start_time": "09:00", "end_time": "11:30"}.', [
                'description' => self::string('What the work is.'),
                'client_id' => self::string('The client it is for; the id from find_clients. Left out with project_id, whose client goes with it.'),
                'project_id' => self::string('The project it is part of; the id from find_projects.'),
                'rate' => self::number('What an hour is charged at, only when the user says. Left out, the project\'s, the client\'s or the company\'s rate applies.'),
                'status' => self::string('The name of one of the company\'s task statuses, only when the user says.'),
                'assigned_to' => self::string('Who is to do it, only when the user says: "me", or the teammate\'s name as the user wrote it. The teammate may be emailed.'),
                'due_date' => self::date('The day it is due.'),
                'start_timer' => self::boolean('true only when the user asks for its timer to run now. Not together with any time below.'),
                'time_date' => self::date('The day the time was worked. Defaults to today.'),
                'start_time' => self::time('When it was begun, in the user\'s own time. With end_time or minutes; alone, the work is logged until now.'),
                'end_time' => self::time('When it was stopped; not in the future. One before start_time is on the next day.'),
                'minutes' => self::integer('How long it took, when the user gives no end time. Without a start_time too, time worked today is logged as ending now, and on another day as starting at 09:00.'),
                'billable' => self::boolean('false only when the user says the time is not to be billed.'),
            ], ['description']);
            $tools[] = self::tool('start_tasks', 'Start the timer of tasks that are already there. Use when the user wants to start, resume or track time on a task; find it with find_tasks first. For new work with no task yet, use create_task with start_timer. Other timers keep running: to switch from one task to another, stop the other one too. Tasks that are running already, on an invoice or archived are left out. The user sees a card with every task and approves it first. Example: {"task_ids": ["Wpmbk5ezJn"]}.', [
                'task_ids' => self::ids('The task ids, from find_tasks or a task just added; 1 to 25.'),
            ], ['task_ids']);
            $tools[] = self::tool('stop_tasks', 'Stop the timer of tasks that are running. Use when the user is done or takes a break: "stop the timer" means the running task that is theirs (find_tasks with status running). Tasks that are not running are left out. The user sees a card with the time so far and approves it first; the timer runs until they do. Example: {"task_ids": ["Wpmbk5ezJn"]}.', [
                'task_ids' => self::ids('The running tasks\' ids, from find_tasks (status running); 1 to 25.'),
            ], ['task_ids']);
            $tools[] = self::tool('create_project', 'Add a project for a client, to file tasks and expenses under and bill together. Use only when the user asks for a project; look for it first (find_projects). The user sees a card with every detail, and any project like it, and approves it first. Example: {"name": "Website redesign", "client_id": "Wpmbk5ezJn", "budgeted_hours": 40}.', [
                'name' => self::string('The project\'s name.'),
                'client_id' => self::string('The client it is for; the id from find_clients.'),
                'due_date' => self::date('The day it is due.'),
                'budgeted_hours' => self::number('How many hours it is planned to take.'),
                'task_rate' => self::number('What an hour of its work is charged at, only when the user says. Left out, the client\'s or the company\'s rate applies.'),
                'notes' => self::string('Notes for the user\'s own team; the client never sees them.'),
            ], ['name', 'client_id']);
            $tools[] = self::tool('invoice_project', 'Bill a project\'s work: one new draft invoice for its client with every task that has billable time and is on no invoice yet, and every expense marked to be billed, unless it is in another currency than the client is billed in. Use when the user wants to invoice or bill a project; never rebuild its hours with create_invoice, which would leave them to be billed again. A task whose timer is running is left out: offer to stop it first. One project at a time. Nothing is sent: email_invoices does that once it is saved. The user sees a card with every line and the total and approves it first. Example: {"project_id": "Wpmbk5ezJn"}.', [
                'project_id' => self::string('The project id from find_projects.'),
            ], ['project_id']);
            $tools[] = self::tool('archive_records', 'Archive records: they leave the lists but nothing is deleted, and restore_records brings them back. Use when the user asks to archive, hide or put away records, and never in place of deleting, cancelling or marking paid: an archived invoice is still owed. Archiving a client also stops its reminders and recurring invoices, but not the automatic card payments of invoices it already has. One type at a time, and the ids must be that type\'s own: an id can belong to a client and to an invoice as well. The user sees a card with every record and approves it first. Example: {"record_type": "quote", "record_ids": ["Wpmbk5ezJn"]}.', [
                'record_type' => self::enum(self::ARCHIVABLE, 'What the records are.'),
                'record_ids' => self::ids('Their ids, from the lookup of that type; 1 to 25.'),
            ], ['record_type', 'record_ids']);
            $tools[] = self::tool('restore_records', 'Bring archived records back to the lists. Find them with the lookup of their type and archived true. It can not bring back deleted records, and leaves out an invoice or a client whose saved card restoring it could charge: the user does that from its own screen. Restoring a client also starts its reminders and recurring invoices again. One type at a time, and the ids must be that type\'s own. The user sees a card with every record and approves it first. Example: {"record_type": "client", "record_ids": ["Wpmbk5ezJn"]}.', [
                'record_type' => self::enum(self::ARCHIVABLE, 'What the records are.'),
                'record_ids' => self::ids('Their ids, from the lookup of that type with archived true; 1 to 25.'),
            ], ['record_type', 'record_ids']);
        }

        return $tools;
    }

    /**
     * Identifies a tool set: a conversation keeps the set it started with.
     * The set is the one a client of [$client_version] is offered, so
     * `/refresh` (AssistantGate::availability) and `/assistant/messages`
     * hash the same tools for the same client.
     *
     * @param  bool $include_writes
     * @param  string|null $client_version
     * @return string
     */
    public static function hash(bool $include_writes = true, ?string $client_version = null): string
    {
        return substr(hash('sha256', json_encode(self::definitions($include_writes, $client_version))), 0, 16);
    }

    /**
     * The set with this hash for a client of [$client_version], or null for
     * one it is no longer offered: an unknown hash (the tools changed), or
     * the set with the changes while they are off.
     *
     * @param  string $hash
     * @param  string|null $client_version
     * @return array<int, array<string, mixed>>|null
     */
    public static function forHash(string $hash, ?string $client_version = null): ?array
    {
        foreach (AssistantGate::offersWrites() ? [true, false] : [false] as $include_writes) {
            if (hash_equals(self::hash($include_writes, $client_version), $hash)) {
                return self::definitions($include_writes, $client_version);
            }
        }

        return null;
    }

    /**
     * The line items of a new [$document] (invoice, quote).
     */
    private static function lineItems(string $document): array
    {
        return [
            'type' => 'array',
            'description' => 'One to 50 lines.',
            'items' => self::object([
                'product_key' => self::string('The product or service name.'),
                'notes' => self::string('The line description.'),
                'cost' => self::number('Unit price.'),
                'quantity' => self::number('Quantity; not zero.'),
                'discount' => self::number("Discount on this line: a percentage (0-100), or an amount when the {$document}'s is_amount_discount is true."),
                'type_id' => self::enum(['1', '2'], '1 = product, 2 = service (task time). Defaults to 1.'),
                'tax_name1' => self::string('Tax name, with tax_rate1.'),
                'tax_rate1' => self::number('Tax rate in percent, with tax_name1.'),
                'tax_name2' => self::string('Second tax name.'),
                'tax_rate2' => self::number('Second tax rate.'),
                'tax_name3' => self::string('Third tax name.'),
                'tax_rate3' => self::number('Third tax rate.'),
            ], ['cost', 'quantity']),
        ];
    }

    /**
     * The contact and address of a new [$record] (client, vendor).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function contact(string $record): array
    {
        return [
            'contact_first_name' => self::string("The first name of the person at the {$record}."),
            'contact_last_name' => self::string('Their last name.'),
            'contact_email' => ['type' => 'string', 'format' => 'email', 'description' => 'Their email address, exactly as the user gave it.'],
            'phone' => self::string('Their phone number.'),
            'address1' => self::string('Street address.'),
            'address2' => self::string('Apartment, suite or floor.'),
            'city' => self::string('City.'),
            'state' => self::string('State or province.'),
            'postal_code' => self::string('Postal code.'),
            'country' => self::string('Two-letter ISO country code (US, DE). Defaults to the company\'s country.'),
            'vat_number' => self::string('VAT number.'),
        ];
    }

    /**
     * Up to three taxes, each a name with its rate.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function taxes(): array
    {
        return [
            'tax_name1' => self::string('Tax name, with tax_rate1; from list_tax_rates or the user\'s words.'),
            'tax_rate1' => self::number('Tax rate in percent, with tax_name1.'),
            'tax_name2' => self::string('Second tax name.'),
            'tax_rate2' => self::number('Second tax rate.'),
            'tax_name3' => self::string('Third tax name.'),
            'tax_rate3' => self::number('Third tax rate.'),
        ];
    }

    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'input_schema' => self::object($properties, $required),
        ];
    }

    private static function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => (object) $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private static function string(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }

    private static function number(string $description): array
    {
        return ['type' => 'number', 'description' => $description];
    }

    private static function integer(string $description): array
    {
        return ['type' => 'integer', 'description' => $description];
    }

    private static function boolean(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    private static function date(string $description): array
    {
        return ['type' => 'string', 'format' => 'date', 'description' => $description . ' YYYY-MM-DD.'];
    }

    private static function time(string $description): array
    {
        return ['type' => 'string', 'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]$', 'description' => $description . ' HH:MM on a 24-hour clock.'];
    }

    private static function enum(array $values, string $description): array
    {
        return ['type' => 'string', 'enum' => $values, 'description' => $description];
    }

    private static function archived(): array
    {
        return self::boolean('true = only archived ones, when the user asks about those.');
    }

    private static function ids(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $description];
    }
}
