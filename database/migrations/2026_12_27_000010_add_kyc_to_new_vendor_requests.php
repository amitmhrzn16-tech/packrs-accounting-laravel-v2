<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What marketing sends along with a new vendor.
 *
 *   details    PAN, COD days and bank, encrypted: they go to the vendor here
 *   kyc        the KYC an admin checked in marketing, encrypted: it goes to the DMS
 *   kyc_state  how far that is, in the same words as state. Null: none has come
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_vendor_requests', function (Blueprint $table) {
            $table->text('details')->nullable()->after('vendor');
            $table->text('kyc')->nullable()->after('details');
            $table->string('kyc_state', 20)->nullable()->after('state');
            $table->dateTime('kyc_next_try_at')->nullable()->after('next_try_at');
            $table->index(['kyc_state', 'kyc_next_try_at']);
        });
    }

    public function down(): void
    {
        Schema::table('new_vendor_requests', function (Blueprint $table) {
            $table->dropIndex(['kyc_state', 'kyc_next_try_at']);
            $table->dropColumn(['details', 'kyc', 'kyc_state', 'kyc_next_try_at']);
        });
    }
};
