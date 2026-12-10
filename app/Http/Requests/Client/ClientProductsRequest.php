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

namespace App\Http\Requests\Client;

use App\Http\Requests\Request;
use App\Models\Invoice;

class ClientProductsRequest extends Request
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        if ($this->client->company_id != $user->companyId()) {
            return false;
        }

        // Match InvoicePolicy: global invoice access, or ownership/assignment.
        return $user->hasPermission('view_invoice')
            || Invoice::withTrashed()->company()->where('client_id', $this->client->id)
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)->orWhere('assigned_user_id', $user->id);
                })->exists();
    }
}
