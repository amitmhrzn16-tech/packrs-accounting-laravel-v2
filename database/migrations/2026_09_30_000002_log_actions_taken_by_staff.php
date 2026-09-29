<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let the entry log record something a rider did.
 *
 * `performed_by` is a foreign key to `users`, and a rider is a Staff row, not a
 * user. So every log write from the rider portal violated the constraint, threw,
 * and was swallowed by the trait's catch — which is why nothing a rider has ever
 * done appears in any entry log. It failed silently and looked like a feature
 * nobody used.
 *
 * Rather than drop the constraint — it is doing its job for the column it
 * guards — the actor is recorded in whichever column fits: a user in
 * `performed_by`, a staff member in `performed_by_staff_id`, and
 * `performed_by_type` saying which to read. The name has always been stored
 * separately and is what the screens show, so old rows keep reading correctly
 * and are backfilled as 'user', which is the only thing they can have been.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->uuid('performed_by_staff_id')->nullable()->after('performed_by');
            $table->string('performed_by_type', 10)->nullable()->after('performed_by_staff_id');
        });

        // Everything already in the log was written by a user, because until
        // now nothing else could get a row in.
        Schema::getConnection()
            ->table('entry_logs')
            ->whereNotNull('performed_by')
            ->update(['performed_by_type' => 'user']);
    }

    public function down(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->dropColumn(['performed_by_staff_id', 'performed_by_type']);
        });
    }
};
