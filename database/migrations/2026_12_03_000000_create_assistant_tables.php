<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The in-app AI assistant: each user's consent, the daily usage it is
     * metered by, a log of the changes users approved (no record contents),
     * kept for support, and its runtime switches (kill switches, beta
     * allowlist), which must survive a deploy's cache:clear.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('company_user', 'assistant_consent')) {
            Schema::table('company_user', function (Blueprint $table) {
                $table->text('assistant_consent')->nullable();
            });
        }

        if (! Schema::hasTable('assistant_usages')) {
            Schema::create('assistant_usages', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('account_id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('user_id');
                $table->date('date');
                $table->unsignedInteger('requests')->default(0);
                $table->unsignedBigInteger('input_tokens')->default(0);
                $table->unsignedBigInteger('output_tokens')->default(0);
                $table->unsignedBigInteger('cache_read_tokens')->default(0);
                $table->unsignedBigInteger('cache_write_tokens')->default(0);
                $table->unsignedBigInteger('cost_micros')->default(0);
                $table->unsignedInteger('writes_proposed')->default(0);
                $table->timestamps();

                $table->unique(['account_id', 'company_id', 'user_id', 'date']);
                $table->index(['account_id', 'date']);
                $table->index('date');
                $table->foreign('account_id')->references('id')->on('accounts')->onDelete('cascade')->onUpdate('cascade');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade')->onUpdate('cascade');
            });
        }

        if (! Schema::hasTable('assistant_writes')) {
            Schema::create('assistant_writes', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('account_id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('token_id')->nullable();
                $table->string('tool');
                $table->text('ids');
                $table->string('tool_use_id');
                $table->string('args_hash');
                $table->string('client_version')->nullable();
                $table->string('client_platform')->nullable();
                $table->string('status')->default('pending');
                $table->text('executed_ids')->nullable();
                $table->text('skipped_ids')->nullable();
                $table->timestamps();

                $table->index(['account_id', 'created_at']);
                $table->index('created_at');
                $table->foreign('account_id')->references('id')->on('accounts')->onDelete('cascade')->onUpdate('cascade');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade')->onUpdate('cascade');
            });
        }

        if (! Schema::hasTable('assistant_settings')) {
            Schema::create('assistant_settings', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->longText('value')->nullable();
                $table->timestamps();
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
