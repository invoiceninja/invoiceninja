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

namespace App\Http\Requests\OneTimeToken;

use App\Http\Requests\Request;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use Illuminate\Validation\Validator;

class OneTimeUrlRequest extends Request
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'context' => 'required|string',
            'entity' => 'sometimes|nullable|string|in:invoice,quote,credit,recurring_invoice,purchase_order',
            'key' => 'required_with:entity',
            'portal_only' => 'sometimes|nullable|boolean'
        ];
    }


    public function withValidator(Validator $validator)
    {
        $validator->after(function ($validator) {
            
            $entity = $this->resolveEntity();

            if(!$entity) {
                $validator->addError('entity', 'Invalid Entity');
            }

            if(auth()->user()->cannot('view', $entity)) {
                $validator->addError('entity', 'You are not authorized to view this entity');
            }

        });
    }

    public function prepareForValidation()
    {
        // $input = $this->all();
        // $this->replace($input);
    }

    private function resolveEntity()
    {
        $entity = match($this->input('entity')) {
            'invoice' => InvoiceInvitation::class,
            'quote' => QuoteInvitation::class,
            'credit' => CreditInvitation::class,
            'recurring_invoice' => RecurringInvoiceInvitation::class,
            'purchase_order' => PurchaseOrderInvitation::class,
            default => null,
        };

        if (!$entity) {
            $this->addError('entity', 'Invalid entity');
        }

        $invitation = $entity::withTrashed()->where('key', $this->input('key'))->first();

        $entity_type = $this->input('entity');

        return $invitation->{$entity_type} ?? null;
    }
}
