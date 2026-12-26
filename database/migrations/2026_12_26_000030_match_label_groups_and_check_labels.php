<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Labels: a group finds its DMS client by itself, and every label says
 * whether it is in the DMS.
 *
 *   label_clients.matched_by   app or person: who chose the client. What a
 *                              person chose, or cleared, is never changed.
 *   label_clients.match_why    what the app went by
 *   label_clients.offers       the clients it could be, for a person to press
 *   label_parcels.looked_at    when its parcel was last looked for in the DMS
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('label_clients', function (Blueprint $table) {
            $table->string('matched_by', 10)->nullable()->after('dms_vendor_name');
            $table->string('match_why', 200)->nullable()->after('matched_by');
            $table->json('offers')->nullable()->after('match_why');
        });
        Schema::table('label_parcels', function (Blueprint $table) {
            $table->dateTime('looked_at')->nullable()->after('compared');
        });
    }

    public function down(): void
    {
        Schema::table('label_clients', fn (Blueprint $table) => $table->dropColumn(['matched_by', 'match_why', 'offers']));
        Schema::table('label_parcels', fn (Blueprint $table) => $table->dropColumn('looked_at'));
    }
};
