<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per item added from the template gallery: what was added, at which level, the
     * settings it changed and what they were before (for Undo and Restore previous), and the
     * content hash (to spot later edits). The designs table is unchanged.
     */
    public function up(): void
    {
        Schema::create('gallery_imports', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('item_id', 12);
            $table->unsignedInteger('version')->nullable();
            $table->string('set_id', 42)->nullable();
            $table->string('kind', 20);
            $table->string('source', 10)->default('gallery');
            $table->string('name');
            $table->unsignedInteger('design_id')->nullable();
            $table->string('settings_level', 10)->default('company');
            $table->unsignedInteger('group_settings_id')->nullable();
            $table->unsignedInteger('client_id')->nullable();
            $table->json('applied_settings')->nullable();
            $table->json('previous_values')->nullable();
            $table->string('content_hash', 80);
            $table->unsignedInteger('latest_version')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('withdrawn_reason')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->dateTime('url_rule_removed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'item_id']);
            $table->index('design_id');
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gallery_imports');
    }
};
