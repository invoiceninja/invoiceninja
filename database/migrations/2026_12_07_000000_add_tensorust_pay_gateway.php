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
        if (Schema::hasTable('gateways') && ! Gateway::find(70)) {
            $gateway = new Gateway();
            $gateway->id = 70;
            $gateway->name = 'Tensorust Pay';
            $gateway->key = 'tnsrstpyi47qvgsjsycirkn91vp953hx';
            $gateway->provider = 'TensorustPay';
            $gateway->is_offsite = true;
            $gateway->sort_order = 32;

            $configuration = new \stdClass();
            $configuration->apiKey = '';
            $configuration->webhookSecret = '';

            $gateway->fields = \json_encode($configuration);
            $gateway->visible = true;
            $gateway->site_url = 'https://qstate.tensorust.com/pay/';
            $gateway->default_gateway_type_id = GatewayType::CRYPTO;
            $gateway->save();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Gateway::where('key', 'tnsrstpyi47qvgsjsycirkn91vp953hx')->delete();
    }
};
