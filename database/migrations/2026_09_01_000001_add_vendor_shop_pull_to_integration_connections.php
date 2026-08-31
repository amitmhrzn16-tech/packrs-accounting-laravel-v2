<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The credential and switches for reading a vendor's shop, rather than waiting
 * to be told.
 *
 * Everything the shop link does today is the shop's move: it POSTs its orders
 * when it remembers to, and we push settlements at it. That leaves the courier
 * blind to the half of the vendor's business that never touches a parcel —
 * purchases, stock, the shop's own ledger — and blind to orders on any install
 * where nobody switched the push on.
 *
 *   shop_token          a staff token for the shop's own admin API. The shop
 *                       ships that API already, so pulling needs no deploy on
 *                       their side. Encrypted, and never returned by the API —
 *                       same rule as signing_secret.
 *   shop_pull_enabled   off until somebody turns it on. Separate from
 *                       `pull_enabled`, which drives the module sync
 *                       (vendors/customers) against a partner that speaks our
 *                       protocol; a shop speaks its own.
 *   shop_pull_datasets  which of them to fetch. Null means all of them.
 *   last_shop_pull_at   so "is this link alive" is answerable without reading
 *                       the event log.
 *
 * `target_url` carries the shop's API base, the same value the webhook URL is
 * derived from — one address per connection, not two to keep in step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->text('shop_token')->nullable()->after('signing_secret');
            $table->boolean('shop_pull_enabled')->default(false)->after('pull_enabled');
            $table->json('shop_pull_datasets')->nullable()->after('shop_pull_enabled');
            $table->timestamp('last_shop_pull_at')->nullable()->after('last_pull_at');
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn(['shop_token', 'shop_pull_enabled', 'shop_pull_datasets', 'last_shop_pull_at']);
        });
    }
};
