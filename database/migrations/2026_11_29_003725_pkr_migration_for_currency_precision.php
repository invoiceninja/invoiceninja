<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use App\Models\Currency;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['HUF' => 2, 'PKR' => 2, 'UGX' => 0] as $code => $precision) {
            // Unseeded currencies are supplied by CurrenciesSeeder after migration.
            Currency::where('code', $code)->update(['precision' => $precision]);
        }

        Cache::forget('currencies');
        app()->forgetInstance('currencies');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
