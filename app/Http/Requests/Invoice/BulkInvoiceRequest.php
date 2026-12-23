<?php

/**
 * Invoice Ninja (https://invoiceninja.com)
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Http\Requests\Invoice;

use App\Exceptions\DuplicatePaymentException;
use App\Helpers\Cache\Atomic;
use App\Http\Requests\Request;
use App\Models\Design;
use App\Models\Invoice;
use App\Utils\Ninja;
use App\Utils\Traits\Invoice\ActionsInvoice;
use App\Utils\Traits\MakesHash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BulkInvoiceRequest extends Request
{
    use ActionsInvoice;
    use MakesHash;
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $rules = [
            'action' => ['required', 'bail', 'string', 'in:archive,restore,delete,email,send_email,mark_paid,mark_sent,download,bulk_download,bulk_print,template,cancel,auto_bill,clone_to_invoice,convert_to_purchase_order,set_payment_link,history,delivery_note'],
            'ids' => ['required', 'bail', 'array', 'min:1', Rule::exists('invoices', 'id')->where('company_id', $user->company()->id)],
            'email_type' => 'sometimes|in:reminder1,reminder2,reminder3,reminder_endless,custom1,custom2,custom3,invoice,quote,credit,payment,payment_partial,statement,purchase_order',
            'template' => 'sometimes|string',
            'template_id' => 'sometimes|string',
            'send_email' => 'sometimes|bool',
            'subscription_id' => 'sometimes|string',
        ];

        if ($this->input('action') === 'convert_to_purchase_order') {
            $rules['ids'][] = 'size:1';
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {

        /** @var \App\Models\User $user */
        $user = auth()->user();
        $action = $this->input('action');

        $validator->after(function (Validator $validator) use ($user, $action): void {

            if ($validator->errors()->isNotEmpty()) {
                return;
            }


            Invoice::withTrashed()
                ->whereIn('id', $this->input('ids'))
                ->where('company_id', $user->company()->id)
                ->cursor()
                ->each(function (Invoice $invoice) use ($validator, $action): void {
                    if ($action ==  'delete' && ! $this->invoiceDeletable($invoice)) {
                        $validator->errors()->add('action', 'This invoice cannot be deleted');
                    } elseif ($action == 'cancel' && ! $this->invoiceCancellable($invoice)) {
                        $validator->errors()->add('action', 'This invoice cannot be cancelled');
                    } elseif ($action == 'reverse' && ! $this->invoiceReversable($invoice)) {
                        $validator->errors()->add('action', 'This invoice cannot be reversed');
                    } elseif ($action == 'restore' && ! $this->invoiceRestorable($invoice)) {
                        $validator->errors()->add('action', 'This invoice cannot be restored');
                    } elseif ($action == 'mark_paid' && ! $this->invoicePayable($invoice)) {
                        $validator->errors()->add('action', 'This invoice cannot be marked as paid');
                    }
                });
        });

        if ($this->input('action') == 'template') {
            $validator->after(function (Validator $validator) {
                $user = auth()->user();
                $template = Design::withTrashed()->where('company_id', $user->company()->id)->where('id', $this->decodePrimaryKey($this->input('template_id')))->first();
                if (!$template) {
                    $validator->errors()->add('template_id', 'Template not found');
                }
            });
        }
    }

    public function prepareForValidation()
    {

        /** @var \App\Models\User $user */
        $user = auth()->user();
        if (is_array($this->input('ids'))) {
            $this->merge(['ids' => $this->transformKeys($this->input('ids'))]);
        }

        $key = ($this->ip() . "|" . $this->input('action', 0) . "|" . $user->company()->company_key);

        // Calculate TTL: 1 second base, or up to 3 seconds for delete actions
        $delay = $this->input('action', 'delete') == 'delete' ? (max(1, min(count((array) $this->input('ids')), 3))) : 1;

        // Atomic lock: returns false if key already exists (request in progress)
        if (!Atomic::set($key, true, $delay)) {
            throw new DuplicatePaymentException('Action still processing, please wait. ', 429);
        }

        $this->merge(['lock_key' => $key]);
    }

}
