<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the reason the COD sync last failed, where somebody can read it.
 *
 * Every way this can fail — no portal password, a rejected login, NCM's bot
 * protection blocking the server's IP, a changed page layout, the API client
 * being configured instead of the portal one — was caught and written to a
 * server log file. From the screen all of them looked identical: no
 * settlements, no error, nothing to act on. The hourly run failed the same way
 * every hour and said nothing at all.
 *
 * The client already produces good messages and names bot protection
 * specifically so it is not mistaken for a wrong password. They were simply
 * being thrown away one layer above. This is where they live now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->timestamp('cod_last_attempted_at')->nullable()->after('pending_cod_fetched_at');
            // Null means the last attempt succeeded. Text rather than a code:
            // what makes these messages useful is the detail in them.
            $table->text('cod_last_error')->nullable()->after('cod_last_attempted_at');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn(['cod_last_attempted_at', 'cod_last_error']);
        });
    }
};
