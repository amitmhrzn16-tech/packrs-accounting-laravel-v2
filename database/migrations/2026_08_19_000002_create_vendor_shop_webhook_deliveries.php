<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An outbox for notifications we owe a vendor's shop.
 *
 * Not sent inline, for two reasons. A DMS sync writes thousands of packages in
 * one run, and doing an HTTP call per row would turn one slow shop into a sync
 * that never finishes. And a shop that is down at 14:02 must still learn about
 * the delivery — a fire-and-forget POST loses that event permanently, which for
 * an accounting link means a ledger that is quietly wrong rather than late.
 *
 * So every event is written here first and drained by a scheduled command with
 * backoff. The row IS the record of what we told them and when.
 *
 *   dedupe_key   unique per connection. A re-sync that re-saves the same
 *                package with the same status enqueues nothing, and the shop is
 *                never asked to relieve the same receivable twice.
 *   payload      the body as it will be sent, minus the fields stamped at send
 *                time (event_id, sent_at) — those change between attempts.
 *   next_attempt_at  when the drain may pick it up. Backoff lives here rather
 *                than in the command so a stuck row is visible in the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_shop_webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('connection_id');
            $table->uuid('company_id');
            $table->uuid('vendor_id')->nullable();

            // handover | delivered | returned | cancelled | settled
            $table->string('event', 16);
            $table->string('dedupe_key', 191);

            // What the event is about, so a delivery can be traced back without
            // parsing the payload: package | cod_cashout.
            $table->string('subject_type', 32)->nullable();
            $table->string('subject_id')->nullable();

            $table->json('payload');

            // pending | sent | failed | dead
            //   failed = will be retried; dead = attempts exhausted, needs a human.
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('last_error')->nullable();

            $table->timestamps();

            $table->unique(['connection_id', 'dedupe_key']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_shop_webhook_deliveries');
    }
};
