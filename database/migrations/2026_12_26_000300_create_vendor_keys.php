<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A key for a vendor's own system: one vendor, a few tools, nothing of ours.
 *
 * It names no user and no accounting company of its own, so there is no login
 * behind it and no module it could open. Only its hash is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            // The last four characters, to tell two keys apart.
            $table->string('token_end', 4);
            // The tools an admin ticked. Empty is nothing.
            $table->json('tools');
            $table->unsignedInteger('daily_limit')->default(1000);
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'vendor_id']);
        });

        Schema::create('vendor_key_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('vendor_key_id')->constrained('vendor_keys')->cascadeOnDelete();
            $table->string('tool', 60);
            // ok, not_allowed, over_limit, bad_input, refused, failed
            $table->string('outcome', 20);
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at');
            $table->index(['vendor_key_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_key_uses');
        Schema::dropIfExists('vendor_keys');
    }
};
