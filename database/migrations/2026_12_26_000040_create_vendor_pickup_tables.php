<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor pickups: who is asked in the morning, what they answered, and which
 * rider goes.
 *
 *   pickup_settings  one row per company: the switches and the times
 *   pickup_vendors   how one vendor is asked, and their rider and backup
 *   pickup_areas     the pickup rider and backup of a delivery area
 *   pickup_asks      one row per vendor per day: asked, asked again, answered
 *   pickups          one row per vendor, day and part of the day
 *
 * Everything starts switched off, so deploying this asks nobody anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // link: the app sends nothing, shops answer on their own link. whatsapp | sms: one message each.
            $table->string('send_by', 10)->default('link');
            $table->boolean('ask_again')->default(true);
            $table->boolean('confirm_on')->default(false);
            $table->boolean('saturdays')->default(false);
            $table->string('ask_at', 5)->default('08:00');
            $table->string('again_at', 5)->default('09:30');
            $table->string('list_at', 5)->default('10:00');
            $table->string('close_at', 5)->default('12:00');
            $table->boolean('slack_enabled')->default(false);
            $table->string('slack_channel_id', 40)->nullable();
            $table->date('list_posted_on')->nullable();
            $table->date('last_posted_on')->nullable();
            $table->string('last_note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('pickup_vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->unique()->constrained('dms_vendor_accounts')->cascadeOnDelete();
            // ask: every morning. always: a pickup every day, nobody asks. never: not asked.
            $table->string('ask', 10)->default('never');
            $table->string('slot', 10)->default('morning');
            $table->foreignUuid('rider_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignUuid('backup_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignUuid('area_id')->nullable()->constrained('delivery_areas')->nullOnDelete();
            // The shop's own page to answer on. It shows the shop's name and nothing else.
            $table->char('answer_key', 24)->unique();
            $table->timestamps();

            $table->index(['company_id', 'ask']);
        });

        Schema::create('pickup_areas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('area_id')->unique()->constrained('delivery_areas')->cascadeOnDelete();
            $table->foreignUuid('rider_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignUuid('backup_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pickup_asks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('dms_vendor_accounts')->cascadeOnDelete();
            $table->date('day');
            // waiting | yes | no | unclear | silent
            $table->string('status', 10)->default('waiting');
            $table->string('slots', 20)->nullable();
            $table->unsignedSmallInteger('parcels')->nullable();
            $table->dateTime('asked_at')->nullable();
            $table->dateTime('asked_again_at')->nullable();
            $table->dateTime('answered_at')->nullable();
            // whatsapp | link | office | standing
            $table->string('answered_by', 10)->nullable();
            $table->string('answer', 300)->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['vendor_id', 'day']);
            $table->index(['company_id', 'day', 'status']);
        });

        Schema::create('pickups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('dms_vendor_accounts')->cascadeOnDelete();
            $table->date('day');
            $table->string('slot', 10);
            // scheduled | picked | missed | cancelled
            $table->string('status', 10)->default('scheduled');
            $table->foreignUuid('rider_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('rider_why', 200)->nullable();
            $table->foreignUuid('chosen_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('expected')->nullable();
            $table->unsignedSmallInteger('inside')->nullable();
            $table->unsignedSmallInteger('outside')->nullable();
            $table->dateTime('picked_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['vendor_id', 'day', 'slot']);
            $table->index(['company_id', 'day']);
            $table->index(['rider_id', 'day']);
        });
    }

    public function down(): void
    {
        foreach (['pickups', 'pickup_asks', 'pickup_areas', 'pickup_vendors', 'pickup_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
