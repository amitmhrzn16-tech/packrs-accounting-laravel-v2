<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which supplier an expense was paid to.
 *
 * Transactions could already be tied to a staff member and a vehicle, but not
 * to the party on the other side of the payment — so "how much did we spend
 * with this supplier" was unanswerable without reading every particulars line.
 *
 * Nullable, and stays that way: plenty of expenses (fuel, tea, parking) have no
 * supplier on file, and three of the five companies have no vendor records at
 * all. nullOnDelete so removing a vendor doesn't take the expense history with
 * it — the entry is still a real payment that happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'vendor_id')) {
                $table->uuid('vendor_id')->nullable()->after('staff_id');
                $table->foreign('vendor_id')->references('id')->on('vendors')->nullOnDelete();
                // Supports the per-supplier spend lookup this exists for.
                $table->index(['company_id', 'vendor_id']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'vendor_id')) {
                $table->dropForeign(['vendor_id']);
                $table->dropIndex(['company_id', 'vendor_id']);
                $table->dropColumn('vendor_id');
            }
        });
    }
};
