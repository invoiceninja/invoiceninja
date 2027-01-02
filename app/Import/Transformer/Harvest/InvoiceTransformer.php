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

namespace App\Import\Transformer\Harvest;

use App\Import\ImportException;
use App\Models\Invoice;

/**
 * Class InvoiceTransformer.
 */
class InvoiceTransformer extends RecordTransformer
{
    /** @var array<int, array<string, mixed>> the imported invoices with payments that are not in the payments file */
    public array $errors = [];

    /**
     * @param array<string, array<int, array<string, mixed>>> $payments the rows of the payments file, by invoice
     */
    public function __construct($company, private array $payments)
    {
        parent::__construct($company);
    }

    public function transform($record)
    {
        $row = $record['row'];

        /** The file with the lines has no totals and payments */
        if (! isset($row['invoice amount'])) {
            throw new ImportException('No Invoice Amount');
        }

        if ($this->hasInvoice($record['payload']['number'])) {
            throw new ImportException('Invoice number already exists');
        }

        $invoice = parent::transform($record);
        $total = $this->getFloat($row, 'invoice amount');
        $paid = $this->getFloat($row, 'paid amount');

        if ($total <= 0) {
            return $invoice;
        }

        $payments = $this->payments[$record['key']] ?? [];

        if (isset($row['balance'])) {
            $balance = $this->getFloat($row, 'balance');

            if (round($total - $paid - $balance, 2) > 0) {
                throw new ImportException('Written off invoice not imported');
            }

            $invoice['status_id'] = $balance <= 0 ? Invoice::STATUS_PAID : Invoice::STATUS_SENT;
        }

        $listed = array_sum(array_column($payments, 'amount'));
        $missing = ($row['paid amount'] ?? '') !== '' ? round($paid - $listed, 2) : 0;

        if ($missing < 0) {
            throw new ImportException(sprintf('The payments add up to %.2f, the paid amount of the invoice is %.2f', $listed, $paid));
        }

        /** The payments file may not go back as far as the invoices */
        if ($missing > 0) {
            $date = ($row['last payment date'] ?? '') ?: $invoice['date'];

            if ($this->payments) {
                $this->errors[] = [
                    'payment' => $row,
                    'error' => sprintf('%.2f of the paid amount is not in the payments file, it was imported with the date %s', $missing, $date),
                ];
            }

            $payments[] = ['date' => $date, 'amount' => $missing];
        }

        return $invoice + ['payments' => $payments];
    }
}
