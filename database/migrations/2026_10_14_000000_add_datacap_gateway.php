<?php

use App\Models\Gateway;
use App\Models\GatewayType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('gateways') && !Gateway::find(70)) {
            $configuration = new \stdClass();
            // API keys are acquired per MID through the gateway's key endpoints, not entered as fields.
            $configuration->ecommerceMid = '';
            $configuration->tokenKey = '';
            $configuration->achMid = '';
            $configuration->achTokenKey = '';
            $configuration->testMode = false;

            $gateway = new Gateway();
            $gateway->id = 70;
            $gateway->name = 'Datacap Pay API';
            $gateway->key = 'tq9wq0j7rqslkmivchq1tgsqnrebr3qm';
            $gateway->provider = 'Datacap';
            $gateway->is_offsite = false;
            $gateway->sort_order = 32;
            $gateway->fields = \json_encode($configuration);
            $gateway->visible = true;
            $gateway->site_url = 'https://www.datacapsystems.com';
            $gateway->default_gateway_type_id = GatewayType::CREDIT_CARD;
            $gateway->save();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Gateway::where('key', 'tq9wq0j7rqslkmivchq1tgsqnrebr3qm')->delete();
    }
};
