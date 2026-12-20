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

namespace Tests\Unit\Assistant;

use App\Services\Assistant\AssistantTools;
use Tests\TestCase;

/**
 * App\Services\Assistant\AssistantTools
 */
class AssistantToolsTest extends TestCase
{
    public function testTheReadsAreOfferedInAReadsOnlyConversation()
    {
        $tools = array_column(AssistantTools::definitions(false), null, 'name');
        $properties = fn (string $tool) => (array) $tools[$tool]['input_schema']['properties'];

        foreach ([
            'find_vendors' => [],
            'find_expenses' => [],
            'find_projects' => [],
            'find_tasks' => [],
            'list_expense_categories' => [],
            'find_setting' => ['query'],
            'open_screen' => ['screen'],
            'get_settings' => ['topics'],
            'build_report' => ['report'],
            'review_account' => [],
            'feature_usage' => [],
            'cashflow_outlook' => [],
            'late_payers' => [],
            'explain_invoice' => ['id'],
            'explain_quote' => ['id'],
            'find_recurring_invoices' => [],
            'get_recurring_invoice' => ['id'],
        ] as $name => $required) {
            // Nothing to approve, and never a write.
            $this->assertTrue(AssistantTools::isReadTool($name), $name);
            $this->assertNotContains($name, AssistantTools::WRITE_TOOLS);
            $this->assertSame($required, $tools[$name]['input_schema']['required'], $name);
        }

        // The app's own lists to choose from: never a route, a setting's key
        // or a column of the model's making.
        $this->assertSame(['query'], array_keys($properties('find_setting')));
        $this->assertSame(['screen'], array_keys($properties('open_screen')));
        $screens = $properties('open_screen')['screen']['enum'];
        $this->assertSame(array_unique($screens), $screens);
        $this->assertContains('recurring_invoices', $screens);

        $this->assertSame(['topics'], array_keys($properties('get_settings')));
        $this->assertNotEmpty($properties('get_settings')['topics']['items']['enum']);

        $report = $properties('build_report');
        foreach (['report', 'group_by', 'measure', 'range'] as $property) {
            $this->assertSame(array_unique($report[$property]['enum']), $report[$property]['enum']);
        }
        $this->assertSame('array', $report['status']['type']);
        // Nothing that would email one.
        $this->assertArrayNotHasKey('send_email', $report);

        // Nothing to choose: what is checked, and for which days, is the
        // app's own. An empty object all the same, never a list.
        foreach (['review_account', 'feature_usage', 'cashflow_outlook'] as $name) {
            $this->assertSame('{}', json_encode($tools[$name]['input_schema']['properties']), $name);
        }
        $this->assertSame(['client_id'], array_keys($properties('late_payers')));

        // Each of a pair says when it is the other one.
        foreach (['review_account' => 'feature_usage', 'explain_invoice' => 'explain_quote'] as $one => $other) {
            $this->assertStringContainsString($other, $tools[$one]['description']);
            $this->assertStringContainsString($one, $tools[$other]['description']);
        }
    }

    public function testTheChangesTakeOnlyWhatTheUserMaySet()
    {
        $tools = array_column(AssistantTools::definitions(true), null, 'name');
        $contact = ['contact_first_name', 'contact_last_name', 'contact_email', 'phone', 'address1', 'address2', 'city', 'state', 'postal_code', 'country', 'vat_number'];
        $taxes = ['tax_name1', 'tax_rate1', 'tax_name2', 'tax_rate2', 'tax_name3', 'tax_rate3'];

        foreach ([
            // The ids alone: the bulk action (and the email's template) is
            // the app's to pin, never the model's to choose.
            'email_quotes' => ['quote_ids'],
            'mark_quotes_sent' => ['quote_ids'],
            'convert_quotes' => ['quote_ids'],
            'email_payment_receipts' => ['payment_ids'],
            'start_tasks' => ['task_ids'],
            'stop_tasks' => ['task_ids'],
            'invoice_project' => ['project_id'],
            // What to bill and when: nothing that could start it, send it or
            // charge a card.
            'create_recurring_invoice' => ['client_id', 'line_items', 'frequency', 'first_send_date', 'count', 'due_day', 'po_number', 'public_notes', 'discount', 'is_amount_discount'],
            'make_invoice_recurring' => ['invoice_id', 'frequency', 'first_send_date', 'count', 'due_day'],
            'archive_records' => ['record_type', 'record_ids'],
            'restore_records' => ['record_type', 'record_ids'],
            // Money received, and what of it each invoice gets: nothing that
            // could charge a card, use a credit or say how it was saved.
            'enter_payment' => ['client_id', 'amount', 'invoices', 'date', 'payment_type', 'transaction_reference', 'currency', 'email_receipt'],
            // Nothing that could set a portal password, a lock, stock or an
            // exchange rate, or bill an expense.
            'create_client' => ['name', ...$contact, 'currency', 'payment_terms'],
            'create_product' => ['product_key', 'price', 'notes', 'cost', 'quantity', ...$taxes],
            'create_vendor' => ['name', ...$contact, 'currency'],
            'create_expense' => ['amount', 'currency', 'date', 'vendor_id', 'category_id', 'client_id', 'billable', 'project_id', ...$taxes, 'tax_included', 'paid', 'paid_date', 'payment_type', 'transaction_reference', 'description'],
            'create_task' => ['description', 'client_id', 'project_id', 'rate', 'status', 'assigned_to', 'due_date', 'start_timer', 'time_date', 'start_time', 'end_time', 'minutes', 'billable'],
            'create_project' => ['name', 'client_id', 'due_date', 'budgeted_hours', 'task_rate', 'notes'],
        ] as $name => $properties) {
            $this->assertSame($properties, array_keys((array) $tools[$name]['input_schema']['properties']), $name);
        }

        foreach (['email_quotes' => ['quote_ids'], 'mark_quotes_sent' => ['quote_ids'], 'convert_quotes' => ['quote_ids'], 'email_payment_receipts' => ['payment_ids'], 'enter_payment' => ['client_id', 'amount'], 'create_recurring_invoice' => ['client_id', 'line_items', 'frequency', 'first_send_date'], 'make_invoice_recurring' => ['invoice_id', 'frequency']] as $name => $required) {
            $this->assertSame($required, $tools[$name]['input_schema']['required'], $name);
        }

        $line = ((array) $tools['enter_payment']['input_schema']['properties'])['invoices']['items'];
        $this->assertSame(['invoice_id', 'amount'], array_keys((array) $line['properties']));
        $this->assertFalse($line['additionalProperties']);

        foreach (['archive_records', 'restore_records'] as $name) {
            $type = ((array) $tools[$name]['input_schema']['properties'])['record_type'];
            $this->assertSame(['invoice', 'quote', 'client', 'product', 'payment', 'task', 'expense', 'project', 'vendor'], $type['enum']);
        }
    }
}
