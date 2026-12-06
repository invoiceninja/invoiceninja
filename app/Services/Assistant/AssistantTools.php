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
 * Each tool stands for exactly one MCP call, which the client maps, checks
 * and runs with the user's own token; the server never runs a tool. The
 * schemas carry the descriptions and enums the generic MCP tool schemas do
 * not, so the model fills real filter values. The client validates every
 * input, and is the only one that enforces a limit. The tools are not
 * `strict`: Anthropic takes at most 20 strict tools and 24 optional
 * parameters across them in one request, and refuses the whole request past
 * that.
 */
class AssistantTools
{
    /** Tools that change data. The client asks the user before each one. */
    public const WRITE_TOOLS = ['create_invoice', 'mark_invoices_paid', 'email_invoices', 'send_invoice_reminders', 'mark_invoices_sent', 'clone_invoice', 'create_quote'];

    /**
     * The write tools that make a new record: their outcome names the record
     * made, which is not among the ids the write was logged for.
     */
    public const CREATE_TOOLS = ['create_invoice', 'clone_invoice', 'create_quote'];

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
            fn (array $tool) => self::supports($tool['name'], $client_version),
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
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('get_invoice', 'Read one invoice in full, including its line items. Use when the user asks what an invoice contains.', [
                'id' => self::string('The invoice id from find_invoices.'),
            ], ['id']),
            self::tool('find_clients', 'Search clients, with their balance and paid to date. Use to find a client by name before acting for them, or to rank clients by what they owe. Example: {"search": "acme"}.', [
                'search' => self::string('Free text matched against name, number and contacts.'),
                'number' => self::string('Exact client number.'),
                'sort' => self::enum(['balance_desc', 'name_asc', 'paid_to_date_desc'], 'Order of the rows. Defaults to name_asc.'),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('get_client', 'Read one client in full.', [
                'id' => self::string('The client id from find_clients.'),
            ], ['id']),
            self::tool('find_payments', 'Search payments received, newest first. Use for questions about money that came in. Example: {"date_from": "2026-11-01", "date_to": "2026-11-30"}.', [
                'client_id' => self::string('Only this client\'s payments.'),
                'date_from' => self::date('First payment date, inclusive.'),
                'date_to' => self::date('Last payment date, inclusive. Required with date_from.'),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('find_products', 'Search the product list for line items: the product_key, notes and price to put on an invoice. A product\'s price is `price`.', [
                'search' => self::string('Free text matched against product key and notes.'),
                'product_key' => self::string('Exact product key.'),
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('list_tax_rates', 'List the company\'s tax rates, to put a tax on a line item by name and rate.', [
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('list_payment_terms', 'List the company\'s payment terms (net days).', [
                'page' => self::integer('Page number, from 1.'),
            ]),
            self::tool('get_aging_totals', 'What is owed in total, per currency, and how much of it is overdue, by age (0-30, 31-60, 61-90, 91-120, 120+ days). Use for "how much am I owed" or "how much is overdue" instead of adding up invoices.', []),
            self::tool('find_quotes', 'Search quotes (estimates, proposals). Use for any question about quotes: which are waiting for an answer, approved or expired, what a client was quoted, quotes in a date range. Returns up to 25 rows per page and meta.total; each row\'s `status` is in words, and `valid_until` is the last day the client can accept it. Status: draft = not yet sent; sent = waiting for the client, not expired; approved = accepted, not yet an invoice; rejected; expired = sent and past valid_until; converted = turned into an invoice (`invoice_id`); cancelled. A quote is not money owed, and its id is never an invoice id: do not pass one to an invoice tool. A quote with no valid_until never expires, and comes first in valid_until_asc: for what expires soon, give a valid_until range instead. Numbers can carry a prefix (Q-): if `number` matches nothing, retry once with `search`. Example: {"status": "sent", "date_field": "valid_until", "date_from": "2026-12-07", "date_to": "2026-12-21"}.', [
                'status' => self::enum(['draft', 'sent', 'approved', 'rejected', 'expired', 'converted', 'cancelled'], 'Quote status.'),
                'client_id' => self::string('Only this client\'s quotes; the id from find_clients.'),
                'number' => self::string('Exact quote number.'),
                'search' => self::string('Free text matched against the number and the client.'),
                'date_field' => self::enum(['date', 'valid_until'], 'Which date date_from and date_to apply to. Defaults to the quote date.'),
                'date_from' => self::date('First day of the range, inclusive.'),
                'date_to' => self::date('Last day of the range, inclusive. Required with date_from.'),
                'sort' => self::enum(['date_desc', 'valid_until_asc', 'amount_desc'], 'Order of the rows. Defaults to date_desc.'),
                'page' => self::integer('Page number, from 1. Ask for the next page only if meta says there are more rows.'),
            ]),
            self::tool('get_quote', 'Read one quote in full, including its line items. Use when the user asks what a quote contains. You can not send, edit, approve or convert a quote: name the quote\'s own screen for that, and never rebuild it with create_invoice, which would bill it twice once it is converted.', [
                'id' => self::string('The quote id from find_quotes.'),
            ], ['id']),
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
            $tools[] = self::tool('mark_invoices_paid', 'Mark invoices paid in full. Records a payment for each balance; a draft is marked sent first. The user sees a card with every invoice and approves it first. Example: {"invoice_ids": ["Wpmbk5ezJn"]}.', [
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
            $tools[] = self::tool('create_quote', 'Create a draft quote (an estimate or proposal): a price the client can accept before any invoice. Use when the user asks for a quote, estimate or proposal; to bill the client, use create_invoice. The user sees a card with every line and the total and approves it before anything is saved; nothing is sent. Take the client id from find_clients, and product keys and prices from find_products or the user\'s words; never invent a price. Example: {"client_id": "Wpmbk5ezJn", "line_items": [{"product_key": "Design", "notes": "New logo", "cost": 80, "quantity": 12}], "valid_until": "2027-01-31"}.', [
                'client_id' => self::string('The client id from find_clients.'),
                'line_items' => self::lineItems('quote'),
                'date' => self::date('Quote date. Defaults to today.'),
                'valid_until' => self::date('The last day the client can accept it; not in the past. Set it only when the user says; otherwise the company\'s setting applies when the quote is sent.'),
                'po_number' => self::string('Purchase order number.'),
                'public_notes' => self::string('Notes printed on the quote.'),
                'discount' => self::number('Discount on the whole quote: a percentage (0-100), or an amount when is_amount_discount is true.'),
                'is_amount_discount' => self::boolean('Whether every discount on this quote, on the lines too, is an amount rather than a percentage.'),
            ], ['client_id', 'line_items']);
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
     * The tool names of the set with this hash for a client of
     * [$client_version], or null for an unknown hash.
     *
     * @param  string $hash
     * @param  string|null $client_version
     * @return array<int, string>|null
     */
    public static function namesFor(string $hash, ?string $client_version = null): ?array
    {
        foreach ([true, false] as $include_writes) {
            if (hash_equals(self::hash($include_writes, $client_version), $hash)) {
                return array_column(self::definitions($include_writes, $client_version), 'name');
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
        return ['type' => 'string', 'format' => 'date', 'description' => $description.' YYYY-MM-DD.'];
    }

    private static function enum(array $values, string $description): array
    {
        return ['type' => 'string', 'enum' => $values, 'description' => $description];
    }

    private static function ids(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $description];
    }
}
