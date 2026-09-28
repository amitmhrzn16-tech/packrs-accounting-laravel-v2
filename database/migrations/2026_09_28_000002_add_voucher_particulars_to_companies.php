<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The particulars a company hands out on expense vouchers — fuel, servicing,
 * parking — each optionally carrying the expense category it books to and a
 * usual amount. Riders pick from these rather than typing free text nobody
 * can categorise later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'voucher_particulars')) {
                $table->json('voucher_particulars')->nullable()->after('advance_limit_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'voucher_particulars')) {
                $table->dropColumn('voucher_particulars');
            }
        });
    }
};
