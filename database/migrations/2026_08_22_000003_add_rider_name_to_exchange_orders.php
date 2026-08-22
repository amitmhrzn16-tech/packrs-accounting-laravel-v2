<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carry the rider's name on the exchange itself.
 *
 * `staff_id` points at the courier's staff table, and that person is not an
 * employee of the vendor's shop — so a mirrored exchange has to leave the link
 * empty. The name was being folded into the notes instead, which meant the
 * vendor's copy displayed "Logged by —" and the one fact they actually want
 * (who collected the goods) was buried in a sentence.
 *
 * A column, not a parsed prefix: the notes are free text a human edits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->string('rider_name')->nullable()->after('staff_id');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->dropColumn('rider_name');
        });
    }
};
