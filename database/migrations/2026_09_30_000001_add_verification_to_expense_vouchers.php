<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The middle link: a voucher is checked before anybody releases money for it.
 *
 * Approval already did two jobs at once — deciding the claim was genuine, and
 * paying it — and one person did both. Verification separates them. It asks
 * only "is this real": no category, no payment method, nothing about where the
 * entry books to, because none of that is knowable by the person who can say
 * whether a rider actually bought the fuel.
 *
 * Failure is not rejection. A voucher that fails verification stays a request
 * and can be corrected and checked again; what it cannot do is be approved.
 *
 * Vouchers approved before this existed are backfilled as verified by whoever
 * approved them. The alternative — leaving them `pending` — would show a wall
 * of unverified paperwork for money that has already left, and every one of
 * them would be unfixable, since an approved voucher is not re-openable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_vouchers', function (Blueprint $table) {
            // pending | verified | failed. Separate from `status` on purpose:
            // they answer different questions, and a voucher can be a failed
            // check and still an open request.
            $table->string('verification_status', 20)->default('pending')->after('status');
            $table->uuid('verified_by')->nullable()->after('verification_status');
            $table->timestamp('verified_at')->nullable()->after('verified_by');
            $table->string('verification_note', 1000)->nullable()->after('verified_at');

            $table->index(['company_id', 'verification_status']);
        });

        // Money already out the door was checked by somebody, whatever the
        // schema could record at the time.
        DB::table('expense_vouchers')
            ->where('status', 'approved')
            ->update([
                'verification_status' => 'verified',
                'verified_by' => DB::raw('approved_by'),
                'verified_at' => DB::raw('approved_at'),
                'verification_note' => 'Approved before verification was introduced.',
            ]);
    }

    public function down(): void
    {
        Schema::table('expense_vouchers', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'verification_status']);
            $table->dropColumn([
                'verification_status', 'verified_by', 'verified_at', 'verification_note',
            ]);
        });
    }
};
