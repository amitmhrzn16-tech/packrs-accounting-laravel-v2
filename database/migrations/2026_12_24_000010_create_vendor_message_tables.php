<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages between Packrs and its vendors: WhatsApp through WhatChimp, SMS
 * through Aakash. Nobody else: the people who receive parcels get none.
 *
 *   dms_vendor_accounts.phone  the vendor's own number, as their DMS record has it
 *   vendor_message_settings    one row per company: keys, switches, answers
 *   vendor_chats               one row per phone: who is waiting, who said stop
 *   vendor_messages            every message in and out, and what became of it
 *   vendor_notices             what each vendor has been told, so nobody hears it twice
 *
 * Starts in practice mode with every switch off, so deploying this sends nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dms_vendor_accounts', function (Blueprint $table) {
            $table->string('phone', 10)->nullable()->after('vendor_name');
            $table->index(['company_id', 'phone']);
        });

        Schema::create('vendor_message_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // practice: nothing leaves the server. test: only the test phone. live: every vendor.
            $table->string('mode', 10)->default('practice');
            $table->boolean('replies_on')->default(false);
            $table->boolean('day_on')->default(false);
            $table->boolean('paid_on')->default(false);
            // Payments made before this are history: switching on must not announce them.
            $table->dateTime('paid_since')->nullable();
            $table->unsignedTinyInteger('day_hour')->default(19);
            // both: WhatsApp, and an SMS to whoever it misses. sms: SMS only.
            $table->string('send_by', 10)->default('both');
            $table->text('whatchimp_token')->nullable();
            $table->string('whatchimp_phone_number_id', 40)->nullable();
            $table->text('aakash_token')->nullable();
            $table->string('test_phone', 10)->nullable();
            // The web address WhatChimp posts to holds this, so it is a credential.
            $table->char('webhook_secret', 40)->nullable()->unique();
            $table->dateTime('webhook_last_at')->nullable();
            // Only the names of the fields of a post we could not read, never what was in them.
            $table->text('webhook_unread')->nullable();
            $table->json('facts')->nullable();
            $table->unsignedSmallInteger('whatsapp_daily_limit')->default(300);
            $table->unsignedSmallInteger('sms_daily_limit')->default(200);
            $table->text('last_problem')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_chats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('phone', 10);
            $table->string('vendor_name');
            $table->dateTime('last_in_at')->nullable();
            $table->dateTime('staff_at')->nullable();
            // Set while a person has to answer; the reason is shown to the team.
            $table->dateTime('needs_person_at')->nullable();
            $table->string('needs_person_why')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'phone']);
            $table->index(['company_id', 'needs_person_at']);
        });

        Schema::create('vendor_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('phone', 10);
            $table->string('vendor_name');
            $table->string('direction', 3);
            $table->string('channel', 10);
            // in: vendor. out: reply | notice | test
            $table->string('kind', 10);
            $table->string('status', 10);
            $table->text('body')->nullable();
            $table->string('provider_id')->nullable();
            $table->string('note')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();

            // WhatChimp may post one message twice.
            $table->unique(['company_id', 'provider_id']);
            $table->index(['company_id', 'phone', 'created_at']);
            $table->index(['company_id', 'direction', 'status']);
            $table->index(['company_id', 'direction', 'channel', 'created_at']);
        });

        Schema::create('vendor_notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // day: the evening summary, about the date. paid: about the cash-out's id.
            $table->string('kind', 10);
            $table->string('about', 36);
            // The vendor for a summary, so one row each. Empty for a payment, which has one vendor.
            $table->string('vendor_ref', 36)->default('');
            $table->string('vendor_name');
            // sent | sms | skipped | failed
            $table->string('status', 10);
            $table->string('note')->nullable();
            // Kept for the SMS that follows a WhatsApp message nobody received.
            $table->string('sms_text')->nullable();
            $table->foreignUuid('message_id')->nullable()->constrained('vendor_messages')->nullOnDelete();
            $table->foreignUuid('sms_id')->nullable()->constrained('vendor_messages')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'kind', 'about', 'vendor_ref'], 'vendor_notices_once');
            $table->index(['company_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_notices');
        Schema::dropIfExists('vendor_messages');
        Schema::dropIfExists('vendor_chats');
        Schema::dropIfExists('vendor_message_settings');
        Schema::table('dms_vendor_accounts', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'phone']);
            $table->dropColumn('phone');
        });
    }
};
