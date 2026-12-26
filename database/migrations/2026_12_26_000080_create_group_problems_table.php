<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What clients raise in their WhatsApp groups, for the marketing site: the
 * kind, when, how often and which parcels. Never the words.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_problems', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('label_client_id')->constrained('label_clients')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedSmallInteger('times')->default(1);
            // The last message of this kind in that reading.
            $table->dateTime('said_at');
            $table->json('parcels')->nullable();
            $table->timestamps();

            $table->unique(['label_client_id', 'kind', 'said_at'], 'group_problems_once');
            $table->index(['company_id', 'said_at'], 'group_problems_said_idx');
        });

        Schema::table('vendor_figures', function (Blueprint $table) {
            $table->dateTime('problems_asked_at')->nullable();
            $table->dateTime('problems_read_at')->nullable();
            // How far that reading came: WhatsApp on the Mac can be behind.
            $table->dateTime('problems_read_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_figures', fn (Blueprint $table) => $table->dropColumn(['problems_asked_at', 'problems_read_at', 'problems_read_to']));
        Schema::dropIfExists('group_problems');
    }
};
