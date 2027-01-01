<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remove any credential or secret that earlier builds copied into the audit
 * log's stored properties. The log used to record every fillable field on a
 * change, which meant a user's scrambled password and two-factor secret were
 * kept here each time they changed. The code no longer logs those (see
 * App\Models\Concerns\LogsAuditActivity); this clears the ones already stored.
 *
 * It only strips known secret keys out of the JSON `properties`; it keeps the
 * rest of each log row. Safe to run more than once.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $secretKeys = [
        'password', 'password_hash', 'remember_token',
        'totp_secret', 'two_factor_secret', 'two_factor_recovery_codes',
        'api_token', 'token', 'token_hash', 'secret',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('activity_log')) {
            return;
        }

        DB::table('activity_log')
            ->whereNotNull('properties')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $decoded = json_decode((string) $row->properties, true);
                    if (! is_array($decoded)) {
                        continue;
                    }

                    $clean = $this->strip($decoded);
                    if ($clean === $decoded) {
                        continue;
                    }

                    DB::table('activity_log')
                        ->where('id', $row->id)
                        ->update(['properties' => json_encode($clean)]);
                }
            });
    }

    public function down(): void
    {
        // Secrets are not restored on rollback: they should not have been here.
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function strip(array $props): array
    {
        foreach (['attributes', 'old'] as $bag) {
            if (isset($props[$bag]) && is_array($props[$bag])) {
                foreach ($this->secretKeys as $key) {
                    unset($props[$bag][$key]);
                }
            }
        }

        return $props;
    }
};
