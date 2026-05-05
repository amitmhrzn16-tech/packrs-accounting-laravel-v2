<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_collections', function (Blueprint $table) {
            if (! Schema::hasColumn('daily_collections', 'return_amount')) {
                $table->decimal('return_amount', 15, 2)->default(0)->after('fonepay_in');
            }
        });
    }

    public function down(): void
    {
        Schema::table('daily_collections', function (Blueprint $table) {
            if (Schema::hasColumn('daily_collections', 'return_amount')) {
                $table->dropColumn('return_amount');
            }
        });
    }
};
