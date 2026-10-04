<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two details an employment agreement needs and the payroll did not hold.
 *
 * The agreement names a citizenship number twice — in the parties clause and
 * again above the employee's signature — and distinguishes a current address
 * from a permanent one. Staff carried a single `address` and no citizenship
 * number, so the document builder left both blank rather than invent them, and
 * whoever filled one in had to find the number again each time.
 *
 * `address` keeps its meaning as the current one, because that is what it has
 * always held and what the agreement's "Current Address" is filled from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            if (! Schema::hasColumn('staff', 'citizenship_no')) {
                $table->string('citizenship_no')->nullable()->after('email');
            }
            if (! Schema::hasColumn('staff', 'permanent_address')) {
                $table->string('permanent_address', 1000)->nullable()->after('address');
            }
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn(['citizenship_no', 'permanent_address']);
        });
    }
};
