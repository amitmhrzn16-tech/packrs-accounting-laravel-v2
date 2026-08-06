<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link an exchange to the vendor record when the rider picked one from the
 * list, while keeping vendor_name as written.
 *
 * Both, not either: the id makes the entry joinable to the vendor's contact
 * details, and the name is a snapshot that survives the vendor being renamed or
 * removed — and is the only thing there is when a rider types a vendor the
 * system doesn't have yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->foreignUuid('vendor_id')->nullable()->after('vendor_name')
                ->constrained('vendors')->nullOnDelete();
            $table->index(['company_id', 'vendor_id']);
        });
    }

    public function down(): void
    {
        Schema::table('exchange_orders', function (Blueprint $table) {
            $table->dropForeign(['vendor_id']);
            $table->dropIndex(['company_id', 'vendor_id']);
            $table->dropColumn('vendor_id');
        });
    }
};
