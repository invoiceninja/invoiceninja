<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The assistant's daily usage also counts the read tool calls the model
     * made, beside the write calls it proposed.
     */
    public function up(): void
    {
        if (Schema::hasTable('assistant_usages') && ! Schema::hasColumn('assistant_usages', 'reads_proposed')) {
            Schema::table('assistant_usages', function (Blueprint $table) {
                $table->unsignedInteger('reads_proposed')->default(0)->after('writes_proposed');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
    }
};
