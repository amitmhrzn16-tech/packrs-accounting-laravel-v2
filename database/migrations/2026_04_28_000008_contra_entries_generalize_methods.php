<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contra_entries', function (Blueprint $table) {
            $table->string('from_method', 50)->nullable()->after('reference');
            $table->string('to_method', 50)->nullable()->after('from_method');
        });

        DB::table('contra_entries')->whereNull('from_method')->update([
            'from_method' => 'bank',
            'to_method' => 'bank',
        ]);

        Schema::table('contra_entries', function (Blueprint $table) {
            $table->dropForeign(['from_account_id']);
            $table->dropForeign(['to_account_id']);
        });

        Schema::table('contra_entries', function (Blueprint $table) {
            $table->uuid('from_account_id')->nullable()->change();
            $table->uuid('to_account_id')->nullable()->change();
        });

        Schema::table('contra_entries', function (Blueprint $table) {
            $table->foreign('from_account_id')->references('id')->on('bank_accounts')->nullOnDelete();
            $table->foreign('to_account_id')->references('id')->on('bank_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contra_entries', function (Blueprint $table) {
            $table->dropColumn(['from_method', 'to_method']);
        });
    }
};
