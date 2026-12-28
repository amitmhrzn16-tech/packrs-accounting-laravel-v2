<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendors typed once in marketing and made here and in the DMS.
 *
 *   new_vendor_settings   one row per company: off, practice or live. Starts off.
 *   new_vendor_requests   each vendor an admin approved in marketing, and how far it got
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('new_vendor_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // off, practice (nothing is made) or live
            $table->string('mode', 10)->default('off');
            // Whether the DMS may send a new vendor SMS and the daily report from the first day.
            $table->boolean('dms_messages')->default(false);
            $table->foreignUuid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('changed_at')->nullable();
            // The cities and branches of the DMS form, as last read.
            $table->json('choices')->nullable();
            $table->dateTime('choices_read_at')->nullable();
            $table->dateTime('last_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('new_vendor_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // Marketing's own number for it, so the same request handed in twice is one row.
            $table->string('marketing_ref', 40);
            $table->json('vendor');
            $table->string('asked_by', 160)->nullable();
            $table->string('approved_by', 160);
            // approved, trying again, needs a person, practised or done
            $table->string('state', 20)->default('approved');
            $table->json('steps')->nullable();
            $table->dateTime('next_try_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'marketing_ref']);
            $table->index(['state', 'next_try_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('new_vendor_requests');
        Schema::dropIfExists('new_vendor_settings');
    }
};
