<?php

use App\Models\Gateway;
use App\Models\GatewayType;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {

    public function up(): void
    {
        if (! Gateway::find(70)) {
            $fields = new \stdClass;
            $fields->clientId = '';
            $fields->clientSecret = '';
            $fields->subscriptionKey = '';
            $fields->merchantSerialNumber = '';
            $fields->webhookSecret = '';
            $fields->testMode = false;

            $gateway = new Gateway();
            $gateway->id = 70;
            $gateway->name = 'Vipps MobilePay';
            $gateway->key = 'e5d1a0c93f7b4286b1a9c4d7f3e82a60';
            $gateway->provider = 'Vipps';
            $gateway->is_offsite = true;
            $gateway->fields = \json_encode($fields);
            $gateway->visible = true;
            $gateway->sort_order = 32;
            $gateway->site_url = 'https://developer.vippsmobilepay.com/docs/APIs/epayment-api/';
            $gateway->default_gateway_type_id = GatewayType::MOBILE_PAYMENT;
            $gateway->save();
        }
    }

    public function down(): void
    {
        //
    }
};
