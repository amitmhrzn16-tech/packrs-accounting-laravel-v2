<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company connections to an outside system, syncing both ways.
 *
 * The marketing, DMS and NCM integrations each hardcode one partner: a config
 * table, a client, a command, a schedule entry. That is the right shape when
 * the partner's API is known and odd. It is the wrong shape when someone just
 * wants to point a company at a system that speaks plain JSON over HTTP —
 * which needed a release every time.
 *
 * So: a connection row per partner system, with the module list stored as data
 * rather than expressed in code. Push is an outbound POST when a record
 * changes; pull is an inbound GET on a schedule; and the partner can POST to us
 * on our own webhook URL. All three are the same connection, which is what
 * makes the two systems track each other rather than drift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name');

            // Where we push to and pull from. Module paths hang off this, so
            // https://partner.example/api + module `vendors` = /api/vendors.
            $table->string('target_url')->nullable();

            // The unguessable half of OUR inbound webhook URL. Unique across
            // companies because it is the only thing identifying the caller —
            // it resolves the connection, and through it the company, before
            // any payload is read.
            $table->string('inbound_secret', 64)->unique();

            // Shared HMAC key. Signs what we send and verifies what we receive,
            // so possession of the URL alone isn't enough to write to a ledger.
            $table->text('signing_secret')->nullable();

            // Which modules this connection carries, e.g. ["vendors"].
            // Data, not code: adding one is an edit in Settings.
            $table->json('modules')->nullable();

            $table->boolean('push_enabled')->default(true);
            $table->boolean('pull_enabled')->default(false);
            $table->boolean('is_active')->default(false);

            $table->timestamp('last_push_at')->nullable();
            $table->timestamp('last_pull_at')->nullable();

            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });

        Schema::create('integration_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('connection_id');
            $table->uuid('company_id');

            // push = we sent a change out; inbound = they posted to us;
            // pull = we fetched from them.
            $table->string('direction', 16);
            $table->string('module', 64)->nullable();
            $table->string('action', 32)->nullable();
            $table->string('record_id')->nullable();

            $table->string('status', 16);
            $table->unsignedSmallInteger('http_status')->nullable();

            // Truncated before it gets here — a log that can be filled by a
            // chatty partner is a disk-space bug waiting to happen.
            $table->text('message')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'created_at']);
            $table->index(['connection_id', 'direction']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_events');
        Schema::dropIfExists('integration_connections');
    }
};
