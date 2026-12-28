<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money a customer paid that goes back to them.
 *
 * The sheet only says that there is a refund, so a person says how much. Until
 * then `refund` is null. Zero means they said it is none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->boolean('refund_noted')->default(false);
            // The figure beside the word, when there is one. A suggestion only.
            $table->decimal('refund_hint', 15, 2)->nullable();
        });
        Schema::table('online_payments', function (Blueprint $table) {
            $table->decimal('refund', 15, 2)->nullable();
            $table->foreignUuid('refund_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('refund_paid_on')->nullable();
            // Entries, without foreign keys for the same reason as transaction_id.
            $table->uuid('refund_transaction_id')->nullable()->index();
            $table->uuid('refund_paid_transaction_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('online_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_by');
            $table->dropIndex(['refund_transaction_id']);
            $table->dropColumn(['refund', 'refund_paid_on', 'refund_transaction_id', 'refund_paid_transaction_id']);
        });
        Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn(['refund_noted', 'refund_hint']));
    }
};
