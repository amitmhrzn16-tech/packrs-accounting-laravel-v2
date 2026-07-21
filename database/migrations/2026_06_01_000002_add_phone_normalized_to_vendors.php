<?php

use App\Models\Vendor;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Canonical match key for the marketing client/vendor sync. Holds the
 * normalized phone (see PhoneNormalizer) so vendors dedupe across systems
 * regardless of how the number was typed. Not unique at the DB level —
 * pre-existing duplicates exist and the sync upsert enforces uniqueness in
 * application code; this is purely an indexed lookup column.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('phone_normalized', 10)->nullable()->after('phone');
            $table->index(['company_id', 'phone_normalized']);
        });

        // Backfill existing rows.
        Vendor::query()->select(['id', 'phone'])->chunkById(500, function ($vendors) {
            foreach ($vendors as $vendor) {
                $canonical = PhoneNormalizer::canonical($vendor->phone);
                if ($canonical !== null) {
                    Vendor::whereKey($vendor->id)->update(['phone_normalized' => $canonical]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'phone_normalized']);
            $table->dropColumn('phone_normalized');
        });
    }
};
