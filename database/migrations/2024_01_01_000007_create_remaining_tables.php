<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // COD Cashouts
        Schema::create('cod_cashouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('vendor_name');
            $table->date('date');
            $table->decimal('collection_amount', 15, 2)->default(0);
            $table->decimal('cashout_amount', 15, 2)->default(0);
            $table->decimal('commission', 15, 2)->default(0);
            $table->decimal('total_cod_payment', 15, 2)->default(0);
            $table->decimal('inside_valley_charges', 15, 2)->default(0);
            $table->decimal('outside_valley_charges', 15, 2)->default(0);
            $table->decimal('banking_charges', 15, 2)->default(0);
            $table->decimal('cancellation_charges', 15, 2)->default(0);
            $table->decimal('additional_charges', 15, 2)->default(0);
            $table->string('additional_charges_label')->nullable();
            $table->string('payment_method')->default('bank');
            $table->string('reference_no')->nullable();
            $table->text('description')->nullable();
            $table->enum('status', ['pending', 'completed', 'cancelled'])->default('pending');
            $table->string('attachment_url')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
        });

        // Vendors
        Schema::create('vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('pan_vat')->nullable();
            $table->string('vendor_type')->default('vendor');
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
        });

        // Payment Method Balances
        Schema::create('payment_method_balances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('payment_method');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'payment_method']);
        });

        // Chat Messages
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('sender_id')->constrained('users');
            $table->uuid('recipient_id')->nullable();
            $table->uuid('company_id')->nullable();
            $table->text('content');
            $table->timestamps();

            $table->foreign('recipient_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
        });

        // Transaction Comments
        Schema::create('transaction_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users');
            $table->text('content');
            $table->timestamps();
        });

        // Attachments
        Schema::create('attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('entity_type');
            $table->uuid('entity_id');
            $table->string('url');
            $table->string('file_name');
            $table->integer('file_size')->default(0);
            $table->string('file_type')->nullable();
            $table->foreignUuid('created_by_id')->constrained('users');
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
        });

        // Audit Logs
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->uuid('company_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->uuid('entity_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
        });

        // Entry Logs
        Schema::create('entry_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('module');
            $table->uuid('entry_id');
            $table->string('action');
            $table->json('field_changes')->nullable();
            $table->foreignUuid('performed_by')->constrained('users');
            $table->string('performed_by_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Recurring Entries
        Schema::create('recurring_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->enum('type', ['income', 'expense']);
            $table->decimal('amount', 15, 2);
            $table->uuid('category_id')->nullable();
            $table->string('frequency')->default('monthly');
            $table->date('next_run_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('category_id')->references('id')->on('categories')->nullOnDelete();
        });

        // DMS Sync
        Schema::create('dms_sync_configs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('dms_base_url');
            $table->string('dms_username');
            $table->string('dms_password');
            $table->string('branch_id')->default('1');
            $table->string('branch_name')->default('Head Office');
            $table->boolean('sync_enabled')->default(true);
            $table->string('sync_frequency')->default('daily');
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamps();
            $table->unique('company_id');
        });

        Schema::create('dms_sync_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('config_id')->constrained('dms_sync_configs')->cascadeOnDelete();
            $table->string('sync_type');
            $table->string('status');
            $table->date('sync_date');
            $table->integer('income_count')->default(0);
            $table->integer('expense_count')->default(0);
            $table->integer('matched_count')->default(0);
            $table->integer('new_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
        });

        Schema::create('dms_synced_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('sync_log_id')->constrained('dms_sync_logs')->cascadeOnDelete();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('dms_type');
            $table->date('dms_date');
            $table->string('dms_account');
            $table->string('dms_category')->nullable();
            $table->string('dms_particulars')->nullable();
            $table->decimal('dms_amount', 15, 2);
            $table->string('dms_branch');
            $table->string('match_status');
            $table->uuid('transaction_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('transaction_id')->references('id')->on('transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_synced_transactions');
        Schema::dropIfExists('dms_sync_logs');
        Schema::dropIfExists('dms_sync_configs');
        Schema::dropIfExists('recurring_entries');
        Schema::dropIfExists('entry_logs');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('transaction_comments');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('payment_method_balances');
        Schema::dropIfExists('vendors');
        Schema::dropIfExists('cod_cashouts');
    }
};
