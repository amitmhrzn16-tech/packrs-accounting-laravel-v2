<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fill company_id on attachments that never got one — chiefly rows whose
 * entity_type isn't the literal table name (daily_cash → daily_cash_payments),
 * so the upload-time company lookup returned null. Resolving it from the linked
 * record lets those files show up in the company-scoped attachments library.
 */
return new class extends Migration
{
    /** entity_type → actual table, when they differ. */
    private const ALIASES = [
        'daily_cash' => 'daily_cash_payments',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('attachments', 'company_id')) {
            return;
        }

        $types = DB::table('attachments')
            ->whereNull('company_id')
            ->whereNotNull('entity_type')
            ->whereNotNull('entity_id')
            ->distinct()
            ->pluck('entity_type');

        foreach ($types as $type) {
            if (! preg_match('/^[a-z][a-z0-9_]*$/', (string) $type)) {
                continue;
            }
            $table = self::ALIASES[$type] ?? $type;
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'company_id')) {
                continue;
            }

            DB::table('attachments')
                ->whereNull('company_id')
                ->where('entity_type', $type)
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($table) {
                    foreach ($rows as $row) {
                        $companyId = DB::table($table)->where('id', $row->entity_id)->value('company_id');
                        if ($companyId) {
                            DB::table('attachments')->where('id', $row->id)->update(['company_id' => $companyId]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        // No-op: we can't tell backfilled values from originals.
    }
};
