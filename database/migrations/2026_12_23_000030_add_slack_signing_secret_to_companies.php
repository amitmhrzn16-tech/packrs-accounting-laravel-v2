<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Slack app's Signing Secret, saved from Settings instead of the server.
 *
 * Until now the /packrs command needed SLACK_SIGNING_SECRET in the server's
 * .env, which is a step only somebody with server access can take. An admin
 * can now paste it in Settings → Integrations, the way the DMS report's bot
 * token already is. Encrypted at rest, never sent back to the browser, and
 * not fillable, so it never reaches the activity log either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->text('slack_signing_secret')->nullable()->after('slack_actions_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('slack_signing_secret');
        });
    }
};
