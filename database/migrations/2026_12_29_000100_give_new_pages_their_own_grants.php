<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fourteen pages opened with another module's grant and now have their own.
 * Whoever holds the old grant is given the same action on the new one, so
 * nobody loses a page today and nobody opens one they could not open before.
 *
 * The lists are written out, not read from CompanyFeature, so that this still
 * says what it did after that class has moved on. Safe to run twice.
 */
return new class extends Migration
{
    /** new page => [the module it opened with, the actions its routes ask for] */
    private const PAGES = [
        'online_orders' => ['income', ['view', 'edit']],
        'money_check' => ['bank_recon', ['view', 'edit']],
        'hr_analytics' => ['hr', ['view']],
        'hr_onboarding' => ['staff', ['view', 'add']],
        'live_locations' => ['attendance', ['view']],
        'fingerprint_punches' => ['attendance', ['view', 'approve']],
        'delivery_areas' => ['staff', ['view', 'edit']],
        'busy_days' => ['dms_sync', ['view', 'edit']],
        'parcel_sorting' => ['dms_sync', ['view', 'edit']],
        'pickups' => ['dms_sync', ['view', 'edit']],
        'whatsapp_labels' => ['dms_sync', ['view', 'edit']],
        'new_vendors' => ['dms_sync', ['view', 'edit']],
        'dms_cod_report' => ['dms_sync', ['view', 'edit']],
        'rider_cod_check' => ['dms_sync', ['view', 'edit']],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PAGES as $page => [$parent, $actions]) {
            DB::table('company_user_modules')
                ->where('module_key', $parent)
                ->whereIn('action', $actions)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($page, $now) {
                    DB::table('company_user_modules')->insertOrIgnore($rows->map(fn ($row) => [
                        'company_id' => $row->company_id,
                        'user_id' => $row->user_id,
                        'module_key' => $page,
                        'action' => $row->action,
                        'granted_by' => $row->granted_by,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                });
        }
    }

    public function down(): void
    {
        DB::table('company_user_modules')->whereIn('module_key', array_keys(self::PAGES))->delete();
    }
};
