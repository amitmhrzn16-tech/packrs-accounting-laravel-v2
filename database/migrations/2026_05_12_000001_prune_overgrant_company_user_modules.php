<?php

use App\Support\CompanyFeature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes rows from company_user_modules whose action exceeds what the
 * member's role permits, left over from the 2026_04_28_000006 backfill
 * that granted all 6 actions to every existing member regardless of role.
 *
 * Safe to run now that:
 *   - Write path (CompanyUserController::sanitizeGrants, commit 6e87e53)
 *     clamps incoming grants to the role cap on store/update.
 *   - Read path (User::hasFeatureAccess, commit 689b2ef) intersects stored
 *     grants with CompanyFeature::actionsForRole() before authorizing.
 *
 * Custom (non-system) roles fall back to the full action set inside
 * actionsForRole(), so their rows are never deleted here.
 * Rows with a null/empty role are skipped — we cannot safely guess.
 */
return new class extends Migration
{
    public function up(): void
    {
        $deleted = 0;

        DB::table('company_users')
            ->whereNotNull('role')
            ->where('role', '!=', '')
            ->orderBy('company_id')
            ->orderBy('user_id')
            ->each(function (object $cu) use (&$deleted): void {
                $allowed = CompanyFeature::actionsForRole($cu->role);

                $count = DB::table('company_user_modules')
                    ->where('company_id', $cu->company_id)
                    ->where('user_id', $cu->user_id)
                    ->whereNotIn('action', $allowed)
                    ->delete();

                $deleted += $count;
            });

        info("prune_overgrant_company_user_modules: deleted {$deleted} stale rows.");
    }

    public function down(): void
    {
        // Intentional no-op. The pruned rows cannot be reconstructed and
        // should not be restored.
    }
};
