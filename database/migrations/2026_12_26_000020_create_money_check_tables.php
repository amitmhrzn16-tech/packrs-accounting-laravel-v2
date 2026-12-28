<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The nightly money check: the DMS, the riders' entries, Fonepay and the bank
 * side by side.
 *
 *   money_check_settings  one row per company. Off until switched on
 *   money_check_gaps      what did not agree, from the night it was first seen
 *                         to the night it was gone
 *
 * Both are the check's own. No other table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_check_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->foreignUuid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('last_tried_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            // What each check could and could not say last time.
            $table->json('last_result')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('money_check_gaps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('kind', 20);
            // The same difference has the same key every night.
            $table->string('gap_key', 120);
            $table->string('what', 30);
            // Who it is about: a rider, a vendor, or the reference of a transfer.
            $table->string('subject');
            $table->uuid('staff_id')->nullable();
            $table->date('date');
            $table->decimal('expected', 15, 2)->default(0);
            $table->decimal('found', 15, 2)->default(0);
            $table->decimal('difference', 15, 2)->default(0);
            $table->json('detail')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('cleared_at')->nullable();
            $table->timestamp('explained_at')->nullable();
            $table->foreignUuid('explained_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('explanation', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'kind', 'gap_key'], 'money_check_gaps_key');
            $table->index(['company_id', 'cleared_at', 'date'], 'money_check_gaps_open');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_check_gaps');
        Schema::dropIfExists('money_check_settings');
    }
};
