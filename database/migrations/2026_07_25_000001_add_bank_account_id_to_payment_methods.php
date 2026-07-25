<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optionally link a payment method (a channel like "Bank - Nabil") to a real
 * bank_accounts row. Nullable: cash / wallet channels have no bank account.
 * The FK is a UUID because bank_accounts uses a UUID primary key, whereas
 * payment_methods itself keeps its integer id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->foreignUuid('bank_account_id')
                ->nullable()
                ->after('label')
                ->constrained('bank_accounts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
        });
    }
};
