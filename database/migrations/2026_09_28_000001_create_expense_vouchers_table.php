<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expense vouchers: a rider asks for money out of pocket, an admin approves
 * it, and the approval is what posts the expense.
 *
 * The particulars are held as lines ({label, amount}) rather than one string,
 * because that is what the printed slip shows and what the total is derived
 * from — a voucher whose total disagrees with its lines is a voucher nobody
 * can sign.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->index();
            // Per company and year, EV-2026-00001. Quotable on paper, so it is
            // unique rather than derived from a row count.
            $table->string('voucher_no')->nullable();
            // Who the money is for. A rider's own request fills this with
            // themselves; an admin raising one picks the staff member.
            $table->uuid('staff_id')->nullable()->index();
            $table->date('date');
            $table->json('particulars')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            // Set from the particulars preset when there is one, and confirmed
            // by the approver — who also picks which drawer pays.
            $table->uuid('category_id')->nullable()->index();
            $table->string('payment_method', 100)->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('notes')->nullable();
            // The expense this voucher became, once approved. Null while it is
            // still a request, and the link the voucher list reads to show
            // where the money went.
            $table->uuid('transaction_id')->nullable()->index();
            // Creation and approval, both stamped with who and when: this is
            // what the printed slip shows in place of a wet signature.
            $table->uuid('created_by_id')->nullable();
            $table->uuid('requested_by_staff_id')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 1000)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'voucher_no']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_vouchers');
    }
};
