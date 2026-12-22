<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank lines sorted together, so that they can be taken back together.
 *
 * Years of a person's own statement are thousands of lines and a few dozen
 * habits. One row here is one habit sorted: "everything out to this shop is
 * groceries".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_sorts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained('bank_accounts')->cascadeOnDelete();
            // income, expense or transfer.
            $table->string('kind', 20);
            // Which lines were asked for and what they were called, in words.
            $table->string('label', 500);
            $table->unsignedInteger('line_count');
            $table->decimal('total', 15, 2);
            // The transfers this sort wrote, as opposed to ones it found.
            $table->json('contra_ids')->nullable();
            $table->foreignUuid('sorted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'bank_account_id']);
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->foreignUuid('bank_sort_id')->nullable()->constrained('bank_sorts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_sort_id');
        });
        Schema::dropIfExists('bank_sorts');
    }
};
