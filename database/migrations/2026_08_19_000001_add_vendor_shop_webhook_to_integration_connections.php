<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where to tell a vendor's shop that something happened to its money.
 *
 * The shop already polls us for statements. Polling is fine for a settlement
 * that lands once a day; it is wrong for a delivery, where the shop's own
 * ledger is stale from the moment the parcel is handed over until the next
 * pull. So: we push.
 *
 *   webhook_url      the shop's receiver. Blank means "derive it from
 *                    target_url", because the shop's path is fixed and known
 *                    (/webhooks/packrs) and asking for it twice is a way to
 *                    get one of them wrong.
 *   webhook_enabled  off by default. This writes journals in somebody else's
 *                    accounts — it should be a decision, not a side effect of
 *                    filling in a URL.
 *   webhook_events   which of the five to send. Null means all of them; a shop
 *                    that only wants settlements sets ["settled"] and stops
 *                    receiving per-parcel traffic it would only ignore.
 *   last_webhook_at  last successful delivery, so "is this link alive" is
 *                    answerable without reading the event log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->string('webhook_url', 2048)->nullable()->after('target_url');
            $table->boolean('webhook_enabled')->default(false)->after('pull_enabled');
            $table->json('webhook_events')->nullable()->after('webhook_enabled');
            $table->timestamp('last_webhook_at')->nullable()->after('last_pull_at');
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn(['webhook_url', 'webhook_enabled', 'webhook_events', 'last_webhook_at']);
        });
    }
};
