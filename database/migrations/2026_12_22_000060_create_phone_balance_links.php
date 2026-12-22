<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's private link to their companies' account balances, for a widget on
 * their phone. Only the link's hash is kept, so it is shown once and replaced
 * if it is lost. No row until somebody makes one: deploying this opens nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_balance_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->char('secret_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->dateTime('issued_at');
            $table->dateTime('last_read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_balance_links');
    }
};
