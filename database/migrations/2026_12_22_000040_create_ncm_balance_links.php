<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A private link to a company's NCM balance, for a widget on a phone.
 *
 * One row per company, holding the last figures read and nothing about any
 * order or customer. The link itself is not kept: only its hash is, so it is
 * shown once when it is made and replaced if it is lost.
 *
 * No row until somebody makes a link, so deploying this reads nothing and
 * opens nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ncm_balance_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->char('secret_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            // The amount the widget counts towards.
            $table->decimal('goal', 14, 2)->default(700000);

            $table->decimal('pending_cod', 14, 2)->nullable();
            $table->unsignedInteger('pending_cod_parcels')->nullable();
            $table->decimal('pending_value', 14, 2)->nullable();
            $table->unsignedInteger('pending_value_parcels')->nullable();
            // dateTime, not timestamp: MySQL gives the first timestamp column
            // of a table a mind of its own.
            $table->dateTime('read_at')->nullable();

            $table->dateTime('last_attempted_at')->nullable();
            $table->text('last_error')->nullable();
            // Times in a row NCM turned the sign-in away, and when that was
            // enough to stop asking.
            $table->unsignedTinyInteger('refusals')->default(0);
            $table->dateTime('stopped_at')->nullable();

            $table->dateTime('issued_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ncm_balance_links');
    }
};
