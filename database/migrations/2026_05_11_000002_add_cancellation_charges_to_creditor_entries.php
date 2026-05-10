<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('creditor_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('creditor_entries', 'cancellation_charges')) {
                $table->decimal('cancellation_charges', 15, 2)->default(0)->after('out_of_country_charges');
            }
        });
    }

    public function down(): void
    {
        Schema::table('creditor_entries', function (Blueprint $table) {
            if (Schema::hasColumn('creditor_entries', 'cancellation_charges')) {
                $table->dropColumn('cancellation_charges');
            }
        });
    }
};
