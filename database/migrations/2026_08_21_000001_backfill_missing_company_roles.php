<?php

use App\Models\CompanyRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Give every company its system roles back.
 *
 * `company_roles` was seeded by two migrations in April, each inserting rows
 * for the companies that existed when it ran. Nothing seeded them afterwards —
 * provisioning creates the Spatie permission roles, which are a different table
 * entirely — so every company created since has had an empty role list.
 *
 * That is not cosmetic. `CompanyUserController` validates the submitted role
 * against this table and the UI disables its role picker when the list comes
 * back empty, so on those companies "add a user" was impossible: the button
 * never enabled, with nothing on screen to say why. A vendor could be given a
 * login and then never be attached to their own portal.
 *
 * Idempotent, by key: a company that renamed a role keeps its label, and only
 * genuinely missing rows are inserted.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            CompanyRole::provisionSystemRoles($companyId);
        }
    }

    public function down(): void
    {
        // Deliberately irreversible. Rolling back would delete roles that
        // company_users rows point at, orphaning real people's access to
        // repair a state that was never intended in the first place.
    }
};
