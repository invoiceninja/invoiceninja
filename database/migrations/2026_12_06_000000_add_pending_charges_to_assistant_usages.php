<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The provisional charges not settled yet, on the day's usage row they
     * were added to (reservation id => micro dollars), so each is settled or
     * refunded once, whatever the cache lost (AssistantMeter).
     *
     * And, for a database that ran the earlier migrations before they were
     * revised, the usage table's unique key and the settings' column type as
     * they create them now.
     */
    public function up(): void
    {
        if (Schema::hasTable('assistant_usages')) {
            if (! Schema::hasColumn('assistant_usages', 'pending_charges')) {
                Schema::table('assistant_usages', function (Blueprint $table) {
                    $table->json('pending_charges')->nullable()->after('cost_micros');
                });
            }

            // Added before the old ones go: the account's foreign key needs
            // an index to lean on throughout.
            if (! Schema::hasIndex('assistant_usages', ['account_id', 'date', 'user_id', 'company_id'], 'unique')) {
                Schema::table('assistant_usages', function (Blueprint $table) {
                    $table->unique(['account_id', 'date', 'user_id', 'company_id']);
                });
            }

            if (Schema::hasIndex('assistant_usages', ['account_id', 'company_id', 'user_id', 'date'], 'unique')) {
                Schema::table('assistant_usages', function (Blueprint $table) {
                    $table->dropUnique(['account_id', 'company_id', 'user_id', 'date']);
                });
            }

            if (Schema::hasIndex('assistant_usages', ['account_id', 'date'])) {
                Schema::table('assistant_usages', function (Blueprint $table) {
                    $table->dropIndex(['account_id', 'date']);
                });
            }
        }

        // MariaDB's json is a longtext with a check, so there this runs
        // again and changes nothing.
        if (Schema::hasTable('assistant_settings') && Schema::getColumnType('assistant_settings', 'value') !== 'json') {
            Schema::table('assistant_settings', function (Blueprint $table) {
                $table->json('value')->nullable()->change();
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
