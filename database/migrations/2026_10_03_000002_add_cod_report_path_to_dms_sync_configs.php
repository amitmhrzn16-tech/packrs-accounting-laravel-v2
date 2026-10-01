<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where this panel keeps its COD report.
 *
 * Nullable, defaulting to /dmsadmin/reports/cod-report in the client. Settable
 * for the same reason the login and packages paths are: these paths are the
 * panel's, not ours, and the last time one moved it took a deploy to follow it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('dms_cod_report_path')->nullable()->after('dms_packages_path');
            /*
             * Why the last fetch found nothing, where the screen can read it.
             *
             * The NCM COD sync spent weeks failing silently because every
             * reason — a refused login, a blocked IP, a changed layout — was
             * caught a layer above and written to a log file nobody reads. From
             * the screen they were one indistinguishable blank.
             */
            $table->text('cod_report_last_error')->nullable();
            $table->timestamp('cod_report_last_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn(['dms_cod_report_path', 'cod_report_last_error', 'cod_report_last_attempted_at']);
        });
    }
};
