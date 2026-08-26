<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a connection say how it is read: a JSON API, or a scraped admin.
 *
 * The two transports have nothing in common. One posts credentials to an
 * endpoint and parses JSON; the other fetches an HTML login form, reads its
 * action and CSRF token, submits it and parses tables. Which one runs was
 * decided by the provider — a named provider that publishes an API got the HTTP
 * client, and everything else fell through to whatever the environment default
 * happened to be.
 *
 * So a connection configured with API paths but no recognised provider was read
 * by the scraper, which fetched `/api/login` expecting a login form and got a
 * 404. Nothing reconciled the paths with the transport, and nothing said which
 * transport was in use, so the 404 read as a wrong URL rather than the wrong
 * kind of client asking for the right one.
 *
 * Nullable, so every existing connection keeps the behaviour it has today:
 * null means "decide as before".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->string('driver')->nullable()->after('provider');
        });
    }

    public function down(): void
    {
        Schema::table('dms_sync_configs', function (Blueprint $table) {
            $table->dropColumn('driver');
        });
    }
};
