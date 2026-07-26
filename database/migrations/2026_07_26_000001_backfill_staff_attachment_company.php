<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill company_id on rider (staff) attachments that were stored with a
 * null company — those were invisible / 403 to admins, who can only reach a
 * staff-created attachment via its company. A rider belongs to exactly one
 * company, so copy it from the staff record.
 *
 * A correlated subquery keeps this portable across MySQL and sqlite.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('attachments')
            ->whereNull('company_id')
            ->whereNotNull('created_by_staff_id')
            ->update([
                'company_id' => DB::raw(
                    '(select company_id from staff where staff.id = attachments.created_by_staff_id)'
                ),
            ]);
    }

    public function down(): void
    {
        // No safe reversal — we can't tell which rows were backfilled vs. set
        // legitimately, and clearing them would re-break admin access.
    }
};
