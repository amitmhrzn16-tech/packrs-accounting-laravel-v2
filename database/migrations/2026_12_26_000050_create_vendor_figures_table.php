<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_figures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // When the marketing site last asked. Nobody asking means nothing is read from the DMS.
            $table->dateTime('asked_at');
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            // One line per vendor: the DMS's totals, no customer and no parcel number.
            $table->json('lines')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('tried_at')->nullable();
            $table->string('problem', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_figures');
    }
};
