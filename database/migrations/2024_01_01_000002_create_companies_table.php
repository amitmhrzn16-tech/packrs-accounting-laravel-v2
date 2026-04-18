<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('pan_vat')->nullable();
            $table->string('fiscal_year_start')->default('01-01');
            $table->string('currency')->default('NPR');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->string('logo_url')->nullable();
            $table->string('slack_webhook_url')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->foreignUuid('created_by_id')->constrained('users');
            $table->timestamps();
        });

        Schema::create('company_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->enum('role', ['company_admin', 'accountant', 'viewer'])->default('viewer');
            $table->timestamps();
            $table->unique(['user_id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_users');
        Schema::dropIfExists('companies');
    }
};
