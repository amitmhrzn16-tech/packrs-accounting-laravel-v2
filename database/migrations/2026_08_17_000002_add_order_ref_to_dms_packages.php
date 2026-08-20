<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The vendor's own order number, as carried on the parcel.
 *
 * A shop books an order, hands the parcel to the courier, and later receives a
 * settlement statement. Matching one to the other needs a number both sides
 * know — and there wasn't one. `ref_id` on every statement line we served came
 * back null, because the only place an order reference could live was an
 * unindexed corner of the `raw` payload that nothing populated.
 *
 * With this column a settlement line carries the shop's own order serial, so
 * their importer can join it to the order that raised it. It is not unique:
 * a DMS may reuse a reference, and a split shipment legitimately puts one order
 * on several parcels.
 *
 * Backfilled from `raw` where a previous fetch happened to capture something.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_packages', function (Blueprint $table) {
            $table->string('order_ref')->nullable()->after('package_number');
            $table->index(['company_id', 'order_ref']);
        });

        // Recover anything already sitting in the stored payload.
        foreach (DB::table('dms_packages')->whereNotNull('raw')->select('id', 'raw')->cursor() as $row) {
            $raw = json_decode((string) $row->raw, true);

            if (! is_array($raw)) {
                continue;
            }

            foreach (['order_serial_no', 'ref_id', 'order_id', 'reference'] as $key) {
                if (! empty($raw[$key]) && is_scalar($raw[$key])) {
                    DB::table('dms_packages')->where('id', $row->id)
                        ->update(['order_ref' => (string) $raw[$key]]);
                    break;
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('dms_packages', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'order_ref']);
            $table->dropColumn('order_ref');
        });
    }
};
