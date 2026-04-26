<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_collections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('total_parcels')->default(0);
            $table->decimal('parcel_amount', 15, 2)->default(0);
            $table->unsignedInteger('delivery_count')->default(0);
            $table->unsignedInteger('return_count')->default(0);
            $table->decimal('cash_in', 15, 2)->default(0);
            $table->decimal('fonepay_in', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('status')->default('pending'); // pending|approved|rejected
            $table->text('review_comment')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('daily_cash_payment_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'date']);
            $table->index(['staff_id', 'date']);
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('daily_cash_payment_id')->references('id')->on('daily_cash_payments')->nullOnDelete();
        });

        // Link daily_cash_payments back to its source rider collection (if any).
        Schema::table('daily_cash_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('daily_cash_payments', 'daily_collection_id')) {
                $table->uuid('daily_collection_id')->nullable()->after('transaction_id');
                $table->foreign('daily_collection_id')->references('id')->on('daily_collections')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('daily_cash_payments', function (Blueprint $table) {
            if (Schema::hasColumn('daily_cash_payments', 'daily_collection_id')) {
                $table->dropForeign(['daily_collection_id']);
                $table->dropColumn('daily_collection_id');
            }
        });

        Schema::dropIfExists('daily_collections');
    }
};
