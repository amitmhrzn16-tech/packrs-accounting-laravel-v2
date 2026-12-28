<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a rider should know now: a new pickup, a rejected submission, days to hand in. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            // pickup | pickup_off | rejected | missed
            $table->string('kind', 20);
            // The thing it is about, so the same news is never told twice.
            $table->string('about', 80);
            $table->string('title', 80);
            $table->string('body', 300);
            // A page of the rider portal.
            $table->string('link', 120)->nullable();
            // When the phone app said it had shown it.
            $table->dateTime('shown_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();

            $table->unique(['staff_id', 'about']);
            $table->index(['staff_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rider_alerts');
    }
};
