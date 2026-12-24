<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rider's collection checked against the parcels the DMS shows delivered.
 *
 *   dms_rider_assignments.daily_collection_id  the collection a parcel was
 *                             handed in with, so none is counted twice
 *   daily_collections.dms_amount        the COD the DMS showed for it
 *   daily_collections.mismatch_reason   why the rider's amount differs. Set,
 *                             it needs an admin to approve
 *   dms_sync_configs.collection_match_from  the check applies to collections
 *                             from this day. Null: off, as it starts
 *   rider_dms_checks          a rider asked for their day to be read again
 *   expense_vouchers.above_usual_reason  why a claim is above the usual
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_rider_assignments', function (Blueprint $table) {
            $table->foreignUuid('daily_collection_id')->nullable()->constrained('daily_collections')->nullOnDelete();
        });
        Schema::table('daily_collections', function (Blueprint $table) {
            $table->decimal('dms_amount', 14, 2)->nullable();
            $table->string('mismatch_reason', 500)->nullable();
        });
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->date('collection_match_from')->nullable();
        });
        Schema::table('expense_vouchers', function (Blueprint $table) {
            $table->string('above_usual_reason', 500)->nullable();
        });
        Schema::create('rider_dms_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            $table->dateTime('requested_at');
            $table->dateTime('finished_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->unique(['staff_id', 'date'], 'rider_dms_checks_staff_date_uniq');
            $table->index('finished_at', 'rider_dms_checks_finished_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_dms_checks');
        Schema::table('expense_vouchers', fn (Blueprint $table) => $table->dropColumn('above_usual_reason'));
        Schema::table('dms_sync_configs', fn (Blueprint $table) => $table->dropColumn('collection_match_from'));
        Schema::table('daily_collections', fn (Blueprint $table) => $table->dropColumn(['dms_amount', 'mismatch_reason']));
        Schema::table('dms_rider_assignments', fn (Blueprint $table) => $table->dropConstrainedForeignId('daily_collection_id'));
    }
};
