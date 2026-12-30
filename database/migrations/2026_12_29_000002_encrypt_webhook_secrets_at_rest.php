<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the inbound webhook / shop-API secrets encrypted at rest instead of in
 * plain text.
 *
 * These three secrets were stored as plain strings and looked up by a direct
 * WHERE on the value, so a database or backup leak handed them over ready to
 * use. They are encrypted now (the models cast them with EncryptedLegacyString,
 * which tolerates the old plain rows while they are converted). An encrypted
 * value cannot be matched by equality, so each table gains a deterministic
 * SHA-256 of the secret for the lookup; the secret column widens to hold the
 * ciphertext and its old UNIQUE moves onto the hash.
 *
 * The secrets themselves do not change, so every webhook URL already handed to
 * NCM, WhatChimp or a shop keeps working.
 */
return new class extends Migration
{
    /** @var array<string, string> table => secret column */
    private array $targets = [
        'integration_connections' => 'inbound_secret',
        'ncm_configs' => 'webhook_secret',
        'vendor_message_settings' => 'webhook_secret',
    ];

    public function up(): void
    {
        foreach ($this->targets as $table => $col) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $col)) {
                continue;
            }

            $hashCol = $col.'_hash';

            // 1. Add the lookup hash (not unique yet, so the backfill can fill it).
            if (! Schema::hasColumn($table, $hashCol)) {
                Schema::table($table, function (Blueprint $t) use ($col, $hashCol) {
                    $t->char($hashCol, 64)->nullable()->after($col);
                });
            }

            // 2. Drop the old UNIQUE on the plain value and widen it to hold
            //    ciphertext. A TEXT column cannot carry that UNIQUE on MySQL,
            //    which is why the index has to go before the type changes.
            $this->dropUniqueQuietly($table, $col);
            Schema::table($table, function (Blueprint $t) use ($col) {
                $t->text($col)->nullable()->change();
            });

            // 3. Backfill: hash the current value, then encrypt it in place.
            //    Reading the raw column (query builder, no casts) gives the
            //    plain value on a not-yet-converted row; a row already encrypted
            //    (a re-run) decrypts first, so the result is the same either way.
            DB::table($table)->whereNotNull($col)->orderBy('id')->chunkById(500, function ($rows) use ($table, $col, $hashCol) {
                foreach ($rows as $row) {
                    $raw = (string) $row->{$col};
                    if ($raw === '') {
                        continue;
                    }

                    try {
                        $plain = Crypt::decryptString($raw);
                    } catch (\Throwable) {
                        $plain = $raw; // pre-encryption row
                    }

                    DB::table($table)->where('id', $row->id)->update([
                        $hashCol => hash('sha256', $plain),
                        $col => Crypt::encryptString($plain),
                    ]);
                }
            });

            // 4. Uniqueness now lives on the hash.
            Schema::table($table, function (Blueprint $t) use ($hashCol) {
                $t->unique($hashCol);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->targets as $table => $col) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $col)) {
                continue;
            }

            $hashCol = $col.'_hash';

            // Put the plain values back so the old equality lookup works again.
            DB::table($table)->whereNotNull($col)->orderBy('id')->chunkById(500, function ($rows) use ($table, $col) {
                foreach ($rows as $row) {
                    try {
                        $plain = Crypt::decryptString((string) $row->{$col});
                    } catch (\Throwable) {
                        continue; // already plain
                    }
                    DB::table($table)->where('id', $row->id)->update([$col => $plain]);
                }
            });

            if (Schema::hasColumn($table, $hashCol)) {
                $this->dropUniqueQuietly($table, $hashCol);
                Schema::table($table, function (Blueprint $t) use ($hashCol) {
                    $t->dropColumn($hashCol);
                });
            }
        }
    }

    private function dropUniqueQuietly(string $table, string $column): void
    {
        try {
            Schema::table($table, function (Blueprint $t) use ($column) {
                $t->dropUnique([$column]);
            });
        } catch (\Throwable) {
            // No such index (already dropped, or a re-run): nothing to do.
        }
    }
};
