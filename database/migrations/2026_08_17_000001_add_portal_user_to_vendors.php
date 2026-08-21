<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which user account is the vendor's own way into their portal.
 *
 * Provisioning a portal creates the company and attaches the courier admin who
 * pressed the button — so the vendor got a full workspace and no way to reach
 * it. Several people can legitimately hold access to a portal company (courier
 * staff who administer it, the vendor's own colleagues), so "the vendor's
 * login" has to be recorded rather than inferred from the membership list.
 *
 * nullOnDelete: deleting the user revokes the login without destroying the
 * vendor record or its portal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->uuid('portal_user_id')->nullable()->after('portal_profile');
            $table->foreign('portal_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropForeign(['portal_user_id']);
            $table->dropColumn('portal_user_id');
        });
    }
};
