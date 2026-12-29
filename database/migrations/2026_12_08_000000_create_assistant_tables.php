<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The in-app AI assistant: each user's consent, their conversations
     * (kept for a day), the daily usage it is metered by, a log of the
     * changes users approved (no record contents), and its switches.
     */
    public function up(): void
    {
        // Made by this migration's unreleased versions.
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
        Schema::dropIfExists('assistant_usages');
        Schema::dropIfExists('assistant_writes');
        Schema::dropIfExists('assistant_settings');

        if (! Schema::hasColumn('company_user', 'assistant_consent')) {
            Schema::table('company_user', function (Blueprint $table) {
                $table->text('assistant_consent')->nullable();
            });
        }

        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id');
            $table->string('tools_hash', 64);
            $table->timestamps();

            $table->index(['company_id', 'user_id']);
            $table->index('updated_at');
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade')->onUpdate('cascade');
        });

        // One row is a message and its reply, so a conversation is its rows
        // in order.
        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id');
            $table->uuid('idempotency_key');
            $table->string('status', 16);
            // 1, or null once it ended: one message in progress per user.
            $table->unsignedTinyInteger('in_progress')->nullable();
            $table->unsignedSmallInteger('attempt')->default(1);
            // Encrypted, so neither can be a json column.
            $table->mediumText('input');
            $table->mediumText('output')->nullable();
            $table->string('stop_reason', 32)->nullable();
            $table->string('error_type', 32)->nullable();
            $table->unsignedSmallInteger('retry_after')->nullable();
            $table->unsignedInteger('tokens')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'user_id', 'in_progress']);
            $table->unique(['company_id', 'user_id', 'idempotency_key']);
        });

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
            // Replies that gave the user nothing.
            $table->unsignedBigInteger('unanswered_micros')->default(0);
            $table->unsignedInteger('writes_proposed')->default(0);
            $table->unsignedInteger('reads_proposed')->default(0);
            $table->timestamps();

            // Also serves the account's and the user's totals for a day.
            $table->unique(['account_id', 'date', 'user_id', 'company_id']);
            $table->index('date');
            // The company and the user have no foreign key: a row must
            // outlive them, or deleting one would hand the account back
            // what was spent there.
            $table->foreign('account_id')->references('id')->on('accounts')->onDelete('cascade')->onUpdate('cascade');
        });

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

        // The runtime switches, which must survive a deploy's cache:clear.
        // They live on the first database (AssistantGate::settingsConnection).
        Schema::create('assistant_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
    }
};
