<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nepal Can Move (NCM) vendor-API integration.
 *
 * Mirrors the DMS sync shape: one config per company, one log per run, and a
 * normalised row per NCM order that the reconciliation view reads from. The
 * endpoint paths live in the config rather than in code because the NCM API
 * contract could not be verified from this environment — pointing at a
 * corrected path is a settings change, not a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ncm_configs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();

            // 'demo' or 'production' — only used to pick the default base URL
            // and to label the page, so a mis-set value can't cross the wires.
            $table->string('environment')->default('production');
            $table->string('base_url');
            $table->string('orders_path')->nullable();
            $table->string('order_detail_path')->nullable();
            $table->string('statuses_path')->nullable();
            $table->string('branches_path')->nullable();

            // Encrypted at rest; only HttpNcmClient reads it back.
            $table->text('api_token')->nullable();
            $table->string('vendor_email')->nullable();

            // Keyword buckets used to classify NCM's free-text delivery status
            // into in_transit / cod_pending / released / cancelled. Overridable
            // per company because the vocabulary is not contractual.
            $table->json('status_map')->nullable();

            $table->boolean('sync_enabled')->default(true);
            $table->string('sync_frequency')->default('hourly');
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamps();

            $table->unique('company_id');
        });

        Schema::create('ncm_sync_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('config_id')->constrained('ncm_configs')->cascadeOnDelete();
            $table->string('sync_type');
            $table->string('status');
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->integer('fetched_count')->default(0);
            $table->integer('created_count')->default(0);
            $table->integer('updated_count')->default(0);
            $table->integer('matched_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
        });

        Schema::create('ncm_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->uuid('sync_log_id')->nullable();

            $table->string('ncm_order_id');
            $table->string('vendor_order_ref')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('customer_address')->nullable();
            $table->string('pickup_branch')->nullable();
            $table->string('destination_branch')->nullable();

            $table->decimal('cod_amount', 15, 2)->default(0);
            $table->decimal('delivery_charge', 15, 2)->default(0);
            $table->decimal('other_charges', 15, 2)->default(0);
            // COD minus NCM's charges — what the vendor should actually receive.
            $table->decimal('payable_amount', 15, 2)->default(0);

            // Raw status string straight from NCM, plus the bucket we derived
            // from it. Keeping both means a wrong keyword map can be corrected
            // and re-derived without re-fetching.
            $table->string('ncm_status')->nullable();
            $table->string('payment_bucket')->default('unknown');

            $table->date('order_date')->nullable();
            $table->date('delivered_at')->nullable();
            $table->date('released_at')->nullable();
            $table->json('raw')->nullable();

            $table->uuid('cod_cashout_id')->nullable();
            $table->string('match_status')->default('unmatched');
            $table->timestamps();

            $table->unique(['company_id', 'ncm_order_id']);
            $table->index(['company_id', 'payment_bucket']);
            $table->index(['company_id', 'order_date']);

            $table->foreign('sync_log_id')->references('id')->on('ncm_sync_logs')->nullOnDelete();
            $table->foreign('cod_cashout_id')->references('id')->on('cod_cashouts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ncm_orders');
        Schema::dropIfExists('ncm_sync_logs');
        Schema::dropIfExists('ncm_configs');
    }
};
