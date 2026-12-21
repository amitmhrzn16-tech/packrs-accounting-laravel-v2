<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which rider each parcel was given to, and what each rider owes for the day.
 *
 * The package sync reads the panel's All Packages report, which has no rider
 * column, so every stored package arrived with no rider and the rider
 * reconciliation marked every row unmatched. The Deliveries report does name
 * the rider. These tables hold what it says.
 *
 *  - `dms_rider_assignments`: one row per package, the rider the DMS shows for
 *    it, the date and the COD. A package handed to a second rider keeps the
 *    first one in `previous_rider_name`, so a reassignment is visible.
 *  - `dms_rider_settlements`: one row per rider per day. Delivered COD from the
 *    DMS against what the rider handed in, the difference, and the journal
 *    entry drafted for it.
 *
 * `dms_sync_configs.post_rider_settlements` is the switch for the posting. Off
 * by default: storing the assignments and working out the tally changes no
 * figure in the books, drafting entries does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_rider_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->uuid('sync_log_id')->nullable();

            $table->string('package_number');
            $table->string('rider_name');
            // Lower-cased and squeezed, so "Ram  Bahadur" and "ram bahadur" are
            // one rider for grouping and for finding the staff record.
            $table->string('rider_key');
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('previous_rider_name')->nullable();

            $table->string('vendor_name')->nullable();
            $table->string('branch')->nullable();
            $table->string('status')->nullable();
            $table->decimal('cod_amount', 15, 2)->default(0);
            $table->date('created_date')->nullable();
            $table->date('delivery_date')->nullable();
            // The day the parcel counts for: its delivery date, or the day it
            // was created while it is still out with the rider.
            $table->date('assigned_date')->nullable();
            $table->boolean('is_delivered')->default(false);

            $table->json('raw')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'package_number']);
            $table->index(['company_id', 'assigned_date']);
            $table->index(['company_id', 'rider_key', 'assigned_date']);
        });

        Schema::create('dms_rider_settlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('date');
            $table->string('rider_name');
            $table->string('rider_key');
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();

            $table->integer('assigned_count')->default(0);
            $table->integer('delivered_count')->default(0);
            $table->decimal('delivered_cod', 15, 2)->default(0);

            // What the rider handed in, from their daily collection.
            $table->foreignUuid('daily_collection_id')->nullable()->constrained('daily_collections')->nullOnDelete();
            $table->decimal('handed_cash', 15, 2)->default(0);
            $table->decimal('handed_fonepay', 15, 2)->default(0);
            $table->decimal('handed_total', 15, 2)->default(0);
            // handed_total - delivered_cod: negative means the rider is short.
            $table->decimal('difference', 15, 2)->default(0);
            // matched | short | over | not_handed_in | unknown_rider
            $table->string('status')->default('not_handed_in');

            // The ledger side. `posting_status`:
            //   off           posting switched off for this company
            //   draft         a draft entry waits for someone to post it
            //   posted        a person posted it; never rewritten by the sync
            //   needs_review  posted, and the DMS now says a different amount
            //   error         could not draft (the reason is in posting_note)
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->string('posting_status')->default('off');
            $table->decimal('posted_amount', 15, 2)->nullable();
            $table->text('posting_note')->nullable();

            $table->timestamps();

            $table->unique(['company_id', 'date', 'rider_key']);
            $table->index(['company_id', 'status']);
        });

        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->boolean('post_rider_settlements')->default(false)->after('post_transactions');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('post_rider_settlements');
        });
        Schema::dropIfExists('dms_rider_settlements');
        Schema::dropIfExists('dms_rider_assignments');
    }
};
