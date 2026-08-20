<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DMS sync gains a vendor/package API.
 *
 * Until now the sync collapsed a day's deliveries into one aggregate row per
 * vendor+rider in `dms_synced_transactions`, which can answer "how much COD did
 * this rider owe today" but never "what happened to package PKG-1043". The
 * scraper was already reading per-package rows and throwing the detail away —
 * customer, phone, address, package type and the created/delivery dates had
 * nowhere to land.
 *
 * Three tables:
 *
 *  - `dms_packages` — one row per package, the new source of truth. Aggregates
 *    stay derived from it, so the existing reconciliation page is unaffected.
 *  - `dms_vendor_accounts` — a DMS vendor, its credential when the API is
 *    per-vendor, and its mapping onto an in-app vendor.
 *  - `dms_vendor_ledger_entries` — COD owed to and settled with each vendor,
 *    append-only and keyed for idempotent re-sync.
 *
 * `dms_sync_configs` also gains the API-mode columns: which auth mode the DMS
 * uses, the API paths, and whether a sync is allowed to post transactions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            // How the DMS authenticates a vendor data request:
            //   master            — one credential, response covers every vendor
            //   vendor_key        — each vendor carries its own key/credential
            //   master_per_vendor — one login, but a vendor id per request
            $table->string('auth_mode')->default('master')->after('dms_password');

            // Static API key for a DMS that issues one instead of a login.
            // Encrypted at rest, same as dms_password.
            $table->text('dms_api_key')->nullable()->after('auth_mode');

            $table->string('dms_packages_path')->nullable()->after('dms_fetch_path');
            $table->string('dms_vendors_path')->nullable()->after('dms_packages_path');

            // Auto-posting moves real money into the books, so it is off until
            // a company explicitly turns it on and picks a category.
            $table->boolean('post_transactions')->default(false)->after('sync_enabled');
            $table->uuid('cod_category_id')->nullable()->after('post_transactions');

            $table->foreign('cod_category_id')->references('id')->on('categories')->nullOnDelete();
        });

        // The log counted matched/new aggregate rows only, which says nothing
        // about the package phase of a run.
        Schema::table('dms_sync_logs', function (Blueprint $table) {
            $table->integer('package_count')->default(0)->after('new_count');
            $table->integer('vendor_count')->default(0)->after('package_count');
            $table->integer('posted_count')->default(0)->after('vendor_count');
        });

        Schema::create('dms_vendor_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('config_id')->constrained('dms_sync_configs')->cascadeOnDelete();

            // The vendor as the DMS knows it.
            $table->string('dms_vendor_ref');
            $table->string('vendor_name');

            // Only used by the vendor_key auth mode. Encrypted at rest.
            $table->text('api_key')->nullable();
            $table->string('username')->nullable();
            $table->text('password')->nullable();

            // Mapping onto the app. `vendor_id` is the accounting record;
            // `cashout_vendor_name` matches cod_cashouts.vendor_name, which is
            // free text rather than a foreign key.
            $table->uuid('vendor_id')->nullable();
            $table->string('cashout_vendor_name')->nullable();

            // Per-vendor commission on collected COD, e.g. 0.0250 for 2.5%.
            $table->decimal('commission_rate', 8, 4)->nullable();

            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')->references('id')->on('vendors')->nullOnDelete();
            $table->unique(['config_id', 'dms_vendor_ref']);
            $table->index(['company_id', 'vendor_name']);
        });

        Schema::create('dms_packages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();

            // Which run last wrote this row. Null once that log is pruned — the
            // package outlives its sync log.
            $table->uuid('sync_log_id')->nullable();

            $table->string('package_number');
            $table->string('vendor_name')->default('Unknown');
            $table->string('vendor_ref')->nullable();
            $table->uuid('dms_vendor_account_id')->nullable();

            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->text('customer_address')->nullable();

            $table->string('branch')->nullable();
            $table->string('package_type')->nullable();
            $table->string('status')->nullable();

            $table->decimal('cod_amount', 15, 2)->default(0);
            $table->decimal('delivery_charge', 15, 2)->nullable();

            $table->string('rider_name')->nullable();
            $table->string('rider_ref')->nullable();

            $table->date('created_date')->nullable();
            $table->date('delivery_date')->nullable();

            // Whatever the DMS sent that we have no column for. Keeps a field
            // we didn't anticipate recoverable without a re-fetch.
            $table->json('raw')->nullable();

            $table->timestamps();

            $table->foreign('sync_log_id')->references('id')->on('dms_sync_logs')->nullOnDelete();
            $table->foreign('dms_vendor_account_id')->references('id')->on('dms_vendor_accounts')->nullOnDelete();

            // A package number is the DMS's own identifier, so re-syncing a
            // date updates rows in place instead of duplicating them.
            $table->unique(['company_id', 'package_number']);
            $table->index(['company_id', 'delivery_date']);
            $table->index(['company_id', 'vendor_name', 'delivery_date']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('dms_vendor_ledger_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->uuid('dms_vendor_account_id')->nullable();
            $table->string('vendor_name');

            $table->date('date');

            // cod_collected  — COD we hold on the vendor's behalf (positive)
            // commission     — our cut, reducing what we owe (negative)
            // cashout        — paid out to the vendor (negative)
            // adjustment     — manual correction (either sign)
            $table->string('entry_type');
            $table->decimal('amount', 15, 2);
            $table->integer('package_count')->default(0);

            $table->string('source')->default('dms_sync');
            $table->uuid('source_id')->nullable();
            $table->uuid('transaction_id')->nullable();
            $table->string('description')->nullable();

            // Re-running a sync must not double-count. The key is derived from
            // what the entry represents, so a rewrite replaces rather than adds.
            $table->string('dedupe_key');

            $table->timestamps();

            $table->foreign('dms_vendor_account_id')->references('id')->on('dms_vendor_accounts')->nullOnDelete();
            $table->foreign('transaction_id')->references('id')->on('transactions')->nullOnDelete();

            $table->unique(['company_id', 'dedupe_key']);
            $table->index(['company_id', 'vendor_name', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_vendor_ledger_entries');
        Schema::dropIfExists('dms_packages');
        Schema::dropIfExists('dms_vendor_accounts');

        Schema::table('dms_sync_logs', function (Blueprint $table) {
            $table->dropColumn(['package_count', 'vendor_count', 'posted_count']);
        });

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropForeign(['cod_category_id']);
            $table->dropColumn([
                'auth_mode',
                'dms_api_key',
                'dms_packages_path',
                'dms_vendors_path',
                'post_transactions',
                'cod_category_id',
            ]);
        });
    }
};
