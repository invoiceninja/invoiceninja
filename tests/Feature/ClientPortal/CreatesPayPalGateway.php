<?php

namespace Tests\Feature\ClientPortal;

use App\DataMapper\FeesAndLimits;
use App\Models\CompanyGateway;
use App\Models\GatewayType;

trait CreatesPayPalGateway
{
    private function createPayPalGateway(): CompanyGateway
    {
        $gateway = new CompanyGateway();
        $gateway->company_id = $this->company->id;
        $gateway->user_id = $this->user->id;
        $gateway->gateway_key = '80af24a6a691230bbec33e930ab40665';
        $gateway->config = encrypt(json_encode(['clientId' => 'test', 'secret' => 'test', 'testMode' => true]));
        $gateway->fees_and_limits = (object) [GatewayType::PAYPAL => new FeesAndLimits()];
        $gateway->always_show_required_fields = false;
        $gateway->update_details = false;
        $gateway->save();

        return $gateway;
    }
}
