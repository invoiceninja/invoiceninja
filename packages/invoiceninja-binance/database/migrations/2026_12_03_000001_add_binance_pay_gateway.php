<?php

use App\Models\Gateway;
use App\Models\GatewayType;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (Gateway::find(70)) {
            return;
        }

        $gateway = new Gateway();
        $gateway->id = 70;
        $gateway->name = 'Binance Pay';
        $gateway->key = 'b7e8f9a0c1d2e3f4a5b6c7d8e9f0a1b2';
        $gateway->provider = 'BinancePay';
        $gateway->is_offsite = true;
        $gateway->visible = true;
        $gateway->site_url = 'https://pay.binance.com';
        $gateway->default_gateway_type_id = GatewayType::CRYPTO;
        $gateway->fields = json_encode([
            'apiKey' => '',
            'secretKey' => '',
            'merchantId' => '',
            'sandboxMode' => false,
        ]);
        $gateway->save();
    }

    public function down(): void
    {
        Gateway::where('id', 70)
            ->where('key', 'b7e8f9a0c1d2e3f4a5b6c7d8e9f0a1b2')
            ->delete();
    }
};
