<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A settlement needs a document number a human can quote.
 *
 * `reference_no` is free text — an operator types whatever they like, and the
 * sync's drafts carry a machine key like `DMS-2026-08-16-abc company`. Neither
 * is something a vendor can put on a query, and the shop system reconciling its
 * own books has nothing stable to file a settlement under.
 *
 * `invoice_no` is that number: sequential per company, `CO-{year}-{00001}`,
 * unique so two operators settling at once can't land on the same one.
 *
 * Backfilled for existing rows in date order, so historical numbering runs the
 * way somebody reading a ledger would expect rather than by insert order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->string('invoice_no', 40)->nullable()->after('reference_no');
            $table->unique(['company_id', 'invoice_no']);
        });

        foreach (DB::table('cod_cashouts')->distinct()->pluck('company_id') as $companyId) {
            $rows = DB::table('cod_cashouts')
                ->where('company_id', $companyId)
                ->orderBy('date')
                ->orderBy('created_at')
                ->get(['id', 'date']);

            $counters = [];
            foreach ($rows as $row) {
                $year = $row->date ? substr((string) $row->date, 0, 4) : date('Y');
                $counters[$year] = ($counters[$year] ?? 0) + 1;

                DB::table('cod_cashouts')->where('id', $row->id)->update([
                    'invoice_no' => sprintf('CO-%s-%05d', $year, $counters[$year]),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'invoice_no']);
            $table->dropColumn('invoice_no');
        });
    }
};
