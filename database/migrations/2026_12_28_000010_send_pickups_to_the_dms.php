<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Finished pickups also go into the DMS's own pickup list. Off to start with. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pickup_settings', function (Blueprint $table) {
            // off | practice | live
            $table->string('dms_mode', 10)->default('off');
            $table->string('dms_note', 500)->nullable();
        });
        Schema::table('pickups', function (Blueprint $table) {
            // null: not looked at. would | sending | done | person
            $table->string('dms_state', 10)->nullable();
            $table->string('dms_note', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pickups', fn (Blueprint $table) => $table->dropColumn(['dms_state', 'dms_note']));
        Schema::table('pickup_settings', fn (Blueprint $table) => $table->dropColumn(['dms_mode', 'dms_note']));
    }
};
