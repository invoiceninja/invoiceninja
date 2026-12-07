<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * For a database that ran the first migration before it was revised:
     * deleting a company, or purging a user, no longer deletes their usage,
     * which gave the account that much of its daily allowance back. It goes
     * with the account, or when it is pruned.
     */
    public function up(): void
    {
        if (! Schema::hasTable('assistant_usages')) {
            return;
        }

        foreach (['company_id', 'user_id'] as $column) {
            if (collect(Schema::getForeignKeys('assistant_usages'))->contains(fn (array $key) => $key['columns'] === [$column])) {
                Schema::table('assistant_usages', function (Blueprint $table) use ($column) {
                    $table->dropForeign([$column]);
                });
            }

            // MySQL made this one for the foreign key, and keeps it.
            if (Schema::hasIndex('assistant_usages', "assistant_usages_{$column}_foreign")) {
                Schema::table('assistant_usages', function (Blueprint $table) use ($column) {
                    $table->dropIndex("assistant_usages_{$column}_foreign");
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
    }
};
