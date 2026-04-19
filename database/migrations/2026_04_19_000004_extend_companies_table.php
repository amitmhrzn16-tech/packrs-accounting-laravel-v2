<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('legal_name')->nullable()->after('name');
            $table->string('pan', 50)->nullable()->after('legal_name');
            $table->string('vat_number', 50)->nullable()->after('pan');
            $table->boolean('is_vat_registered')->default(false)->after('vat_number');
            $table->foreignId('base_currency_id')->nullable()->after('currency')->constrained('currencies')->nullOnDelete();
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(4)->after('fiscal_year_start');
            $table->enum('date_preference', ['ad', 'bs', 'both'])->default('both')->after('fiscal_year_start_month');
            $table->enum('locale', ['en', 'ne'])->default('en')->after('date_preference');
            $table->enum('rounding_policy', ['round_half_up', 'bankers'])->default('round_half_up')->after('locale');
            $table->string('email')->nullable()->after('rounding_policy');
            $table->string('phone', 50)->nullable()->after('email');
            $table->text('address')->nullable()->after('phone');
            $table->softDeletes();

            $table->unique('pan', 'companies_pan_unique');
            $table->unique('vat_number', 'companies_vat_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique('companies_pan_unique');
            $table->dropUnique('companies_vat_number_unique');
            $table->dropForeign(['base_currency_id']);
            $table->dropSoftDeletes();
            $table->dropColumn([
                'legal_name',
                'pan',
                'vat_number',
                'is_vat_registered',
                'base_currency_id',
                'fiscal_year_start_month',
                'date_preference',
                'locale',
                'rounding_policy',
                'email',
                'phone',
                'address',
            ]);
        });
    }
};
