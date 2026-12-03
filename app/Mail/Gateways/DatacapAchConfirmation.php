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

namespace App\Mail\Gateways;

use App\Models\Company;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\App;

/**
 * Confirmation of a customer's ACH debit authorization, which Datacap's ACH processor requires
 * for WEB and CCD payments.
 */
class DatacapAchConfirmation extends Mailable
{
    use SerializesModels;

    /**
     * @param array{intro: string, rows: array<string, string>, notice: string, authorization: string} $details
     */
    public function __construct(public Company $company, public array $details)
    {
    }

    public function build()
    {
        App::setLocale($this->company->getLocale());

        return $this
            ->subject(ctrans('texts.datacap_ach_confirmation_subject'))
            ->text('email.gateways.datacap-ach-confirmation_text', ['details' => $this->details, 'company' => $this->company])
            ->view('email.gateways.datacap-ach-confirmation', [
                'logo' => $this->company->present()->logo(),
                'settings' => $this->company->settings,
                'company' => $this->company,
                'details' => $this->details,
            ]);
    }
}
