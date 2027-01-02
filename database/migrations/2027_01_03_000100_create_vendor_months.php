<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each vendor's parcels by month, kept for the marketing site's client pages. Counts only: no customer and no parcel. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_months', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->date('month');
            $table->json('lines')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('tried_at')->nullable();
            $table->string('problem', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'month'], 'vendor_months_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_months');
    }
};
