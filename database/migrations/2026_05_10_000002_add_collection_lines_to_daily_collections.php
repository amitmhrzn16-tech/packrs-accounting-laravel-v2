<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_collections', function (Blueprint $table) {
            if (! Schema::hasColumn('daily_collections', 'collection_lines')) {
                $table->json('collection_lines')->nullable()->after('return_amount');
            }
        });

        DB::table('daily_collections')
            ->whereNull('collection_lines')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $lines = [];
                    if ((float) $row->cash_in > 0) {
                        $lines[] = ['payment_method' => 'cash', 'amount' => (float) $row->cash_in];
                    }
                    if ((float) $row->fonepay_in > 0) {
                        $lines[] = ['payment_method' => 'fonepay', 'amount' => (float) $row->fonepay_in];
                    }
                    if (empty($lines)) continue;
                    DB::table('daily_collections')
                        ->where('id', $row->id)
                        ->update(['collection_lines' => json_encode($lines)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('daily_collections', function (Blueprint $table) {
            if (Schema::hasColumn('daily_collections', 'collection_lines')) {
                $table->dropColumn('collection_lines');
            }
        });
    }
};
