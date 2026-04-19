<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('module_key', 50);
            $table->boolean('enabled')->default(true);
            $table->timestamp('enabled_at')->nullable();
            $table->foreignUuid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'module_key'], 'company_modules_company_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_modules');
    }
};
