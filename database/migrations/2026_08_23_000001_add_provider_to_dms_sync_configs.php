<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which delivery system a company is actually wired to.
 *
 * Until now every install was configured by hand: a base URL, four paths, an
 * auth mode and a credential, all of which the operator had to be told by
 * whoever ran the DMS. Nothing recorded what the far end *was*, so nothing
 * could offer sensible defaults or check the endpoints that system is known
 * to expose.
 *
 * `custom` keeps every existing config behaving exactly as it does today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('provider', 32)->default('custom')->after('company_id');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('provider');
        });
    }
};
