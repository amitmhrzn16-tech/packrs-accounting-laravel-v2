<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('entry_logs')
            ->whereNotNull('field_changes')
            ->get(['id', 'field_changes']);

        foreach ($rows as $row) {
            $raw = $row->field_changes;
            $decoded = json_decode($raw, true);

            // Detect double-encoding: the first decode returns a string
            // whose value is itself a valid JSON object.
            if (is_string($decoded)) {
                $inner = json_decode($decoded, true);
                if (is_array($inner)) {
                    DB::table('entry_logs')
                        ->where('id', $row->id)
                        ->update(['field_changes' => json_encode($inner)]);
                }
            }
        }
    }

    public function down(): void
    {
        // No-op — one-way data fix.
    }
};
