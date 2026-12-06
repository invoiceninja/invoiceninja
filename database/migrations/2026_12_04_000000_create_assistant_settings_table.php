<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The AI assistant's runtime switches (kill switches, the beta allowlist,
     * blocked versions), which must survive a deploy's cache:clear; they live
     * on the first database (AssistantGate::settingsConnection). And the
     * indexes the daily prune reads by (the usage's is also the global daily
     * total's).
     */
    public function up(): void
    {
        if (! Schema::hasTable('assistant_settings')) {
            Schema::create('assistant_settings', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->json('value')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('assistant_usages') && ! Schema::hasIndex('assistant_usages', ['date'])) {
            Schema::table('assistant_usages', function (Blueprint $table) {
                $table->index('date');
            });
        }

        if (Schema::hasTable('assistant_writes') && ! Schema::hasIndex('assistant_writes', ['created_at'])) {
            Schema::table('assistant_writes', function (Blueprint $table) {
                $table->index('created_at');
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
