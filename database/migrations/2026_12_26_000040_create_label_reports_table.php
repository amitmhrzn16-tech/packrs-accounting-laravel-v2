<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three times a day: which new parcels from WhatsApp aren't in the DMS.
 *
 *   label_photos.sent   who and what was around the photo, as yes and no: sent
 *                       by our staff, a reply, posted before, messages beside it
 *   label_parcels.chat  what the client wrote about it, as facts and not as
 *                       words: another COD, another phone, that it is new
 *   label_reports       each check: the counts by client, the labels still
 *                       missing, and the Slack messages it would send
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('label_photos', function (Blueprint $table) {
            $table->json('sent')->nullable()->after('labels');
        });
        Schema::table('label_parcels', function (Blueprint $table) {
            $table->json('chat')->nullable()->after('looked_at');
        });
        Schema::create('label_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('day');
            // 12:00, 15:00 or 18:00. Null for one somebody asked for.
            $table->string('slot', 5)->nullable();
            $table->dateTime('made_at');
            $table->json('clients');
            $table->json('open');
            $table->json('messages');
            $table->timestamps();

            $table->index(['company_id', 'made_at'], 'label_reports_made_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_reports');
        Schema::table('label_parcels', fn (Blueprint $table) => $table->dropColumn('chat'));
        Schema::table('label_photos', fn (Blueprint $table) => $table->dropColumn('sent'));
    }
};
