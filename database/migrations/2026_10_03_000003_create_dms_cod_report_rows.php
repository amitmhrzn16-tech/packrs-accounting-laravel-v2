<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DMS panel's COD report, kept.
 *
 * Its own table rather than columns on dms_packages, for the same reason NCM's
 * settlement lines got one: this is the panel's statement of what COD a parcel
 * carried on a date, and a package row is what the package list said when it
 * was synced. When the two disagree, that disagreement is the finding — it is
 * not resolved by letting either overwrite the other.
 *
 * A line is kept even when no package is held for it, because the report may
 * cover a parcel older than any history ever pulled, and dropping it would
 * understate the COD position by exactly the amount nobody would notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_cod_report_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('package_no');
            $table->string('vendor_ref')->nullable();
            $table->string('vendor_name')->nullable();
            $table->string('branch')->nullable();
            $table->string('customer')->nullable();
            $table->date('date')->nullable();
            $table->string('status')->nullable();
            // Nullable, not defaulted to zero: a column the report does not
            // carry and a figure that is genuinely nil are different facts, and
            // summing the first as the second understates invisibly.
            $table->decimal('cod_amount', 15, 2)->nullable();
            $table->decimal('charge', 15, 2)->nullable();
            $table->decimal('net_amount', 15, 2)->nullable();
            // The whole row as the panel served it, header text to cell text.
            // A column this mapping does not recognise is still fetched, and a
            // layout change does not lose data already in hand.
            $table->json('raw')->nullable();
            $table->string('fetched_range')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            // One line per parcel per company: re-running a range corrects the
            // figures rather than stacking a second copy of them.
            $table->unique(['company_id', 'package_no'], 'dms_cod_report_company_package_uniq');
            $table->index(['company_id', 'date'], 'dms_cod_report_company_date_idx');
            $table->index(['company_id', 'vendor_ref'], 'dms_cod_report_company_vendor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_cod_report_rows');
    }
};
