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
use App\Models\ClientContact;
use App\Models\CreditInvitation;
use App\Models\InvoiceInvitation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderInvitation;
use App\Models\QuoteInvitation;
use App\Models\RecurringInvoiceInvitation;
use App\Models\VendorContact;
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
            'contact_key' => 'required_without:entity|nullable|string',
            'company_key' => 'required|string',
        ];
    }


    public function withValidator(Validator $validator)
    {
        $validator->after(function ($validator) {
            
            if($this->input('contact_key')) {
                $contact = $this->resolveContact();

                $route_context = $contact instanceof VendorContact ? 'vendor' : 'client';

                $this->merge(['route_context' => $route_context]);

                if(!$contact || auth()->user()->cannot('view', $this->input('route_context') === 'client' ? $contact->client : $contact->vendor)) {
                    $validator->errors()->add('contact_key', 'You are not authorized to view this contact');
                }
            }

            if($this->input('entity')) {
                $entity = $this->resolveEntity();

                if(!$entity) {
                    $validator->errors()->add('entity', 'Invalid Entity');
                }

                $this->merge(['route_context' => $entity instanceof PurchaseOrder ? 'vendor' : 'client']);

                if(auth()->user()->cannot('view', $entity)) {
                    $validator->errors()->add('entity', 'You are not authorized to view this entity');
                }
            }
            
            if($this->input('context') == 'ninja_plan' && !auth()->user()->isAdmin()){
                $validator->errors()->add('context', 'You are not authorized to view this context');
            }
            
        });
    }

    public function prepareForValidation()
    {
        $input = $this->all();

        $input['company_key'] = auth()->user()->company()->company_key;
        
        $this->replace($input);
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
            return null;
        }

        $invitation = $entity::withTrashed()->where('key', $this->input('key'))->first();

        $entity_type = $this->input('entity');

        return $invitation->{$entity_type} ?? null;
    }

    private function resolveContact()
    {
        $contact = ClientContact::withTrashed()->where('contact_key', $this->input('contact_key'))->first() ?? VendorContact::withTrashed()->where('contact_key', $this->input('contact_key'))->first();

        return $contact ?? null;
    }
}
