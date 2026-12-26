<?php

use App\Models\Currency;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Currency::where('code', 'IRR')->exists()) {
            return;
        }

        $currency = new Currency();
        $currency->id = 145;
        $currency->name = 'Iranian Rial';
        $currency->code = 'IRR';
        $currency->symbol = 'ریال';
        $currency->precision = 0;
        $currency->thousand_separator = ',';
        $currency->decimal_separator = '.';
        $currency->swap_currency_symbol = true;
        $currency->save();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Currency IDs may be referenced by existing records, so this is intentionally irreversible.
    }
};
