<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Collapses payment_methods rows that share a label within the same
 * company down to a single canonical key, then remaps every dependent
 * row (transactions, daily_cash_payments + JSON lines, cod_cashouts,
 * advance_payments, salary_payments, payment_method_balances,
 * contra_entries.from_method/to_method) to that canonical key.
 *
 * Background: Settings let admins create a custom "Fonepay QR" method
 * that slug-keys to `fonepay_qr`, while the seeder already provided
 * `fonepay` with the same label. Result was duplicate columns/rows on
 * the Daily Cash page and duplicate balance cards. This makes the
 * system match what users actually mean — one channel per label.
 */
return new class extends Migration {
    /** Preferred default keys, in priority order, when picking which row to keep. */
    private const PREFERRED_KEYS = ['cash', 'bank', 'esewa', 'fonepay', 'cheque'];

    public function up(): void
    {
        $companies = DB::table('payment_methods')->distinct()->pluck('company_id');

        foreach ($companies as $companyId) {
            $rows = DB::table('payment_methods')
                ->where('company_id', $companyId)
                ->orderBy('id')
                ->get();

            $groups = [];
            foreach ($rows as $r) {
                $bucket = strtolower(trim((string) $r->label));
                $groups[$bucket][] = $r;
            }

            foreach ($groups as $duplicates) {
                if (count($duplicates) < 2) continue;

                $canonical = $this->pickCanonical($duplicates);
                foreach ($duplicates as $dup) {
                    if ($dup->key === $canonical->key) continue;
                    $this->remapKey($companyId, $dup->key, $canonical->key);
                    DB::table('payment_methods')->where('id', $dup->id)->delete();
                }
            }
        }
    }

    public function down(): void
    {
        // Irreversible — no way to know which rows used to live under the
        // duplicate keys before the merge.
    }

    private function pickCanonical(array $rows): object
    {
        foreach (self::PREFERRED_KEYS as $preferred) {
            foreach ($rows as $r) {
                if ($r->key === $preferred) return $r;
            }
        }
        usort($rows, fn ($a, $b) => strlen($a->key) <=> strlen($b->key) ?: ($a->id <=> $b->id));
        return $rows[0];
    }

    private function remapKey(string $companyId, string $oldKey, string $newKey): void
    {
        $simpleTables = [
            'transactions' => 'payment_method',
            'cod_cashouts' => 'payment_method',
            'advance_payments' => 'payment_method',
            'salary_payments' => 'payment_method',
        ];

        foreach ($simpleTables as $table => $col) {
            DB::table($table)
                ->where('company_id', $companyId)
                ->where($col, $oldKey)
                ->update([$col => $newKey]);
        }

        DB::table('contra_entries')->where('company_id', $companyId)->where('from_method', $oldKey)->update(['from_method' => $newKey]);
        DB::table('contra_entries')->where('company_id', $companyId)->where('to_method', $oldKey)->update(['to_method' => $newKey]);

        // payment_method_balances has a unique (company_id, payment_method)
        // constraint — fold the duplicate's opening_balance into the
        // canonical row, then delete the duplicate.
        $dup = DB::table('payment_method_balances')
            ->where('company_id', $companyId)
            ->where('payment_method', $oldKey)
            ->first();
        if ($dup) {
            $canonical = DB::table('payment_method_balances')
                ->where('company_id', $companyId)
                ->where('payment_method', $newKey)
                ->first();
            if ($canonical) {
                DB::table('payment_method_balances')
                    ->where('id', $canonical->id)
                    ->update(['opening_balance' => (float) $canonical->opening_balance + (float) $dup->opening_balance]);
                DB::table('payment_method_balances')->where('id', $dup->id)->delete();
            } else {
                DB::table('payment_method_balances')
                    ->where('id', $dup->id)
                    ->update(['payment_method' => $newKey]);
            }
        }

        // daily_cash_payments has both a top-level column and JSON `lines`.
        DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->where('payment_method', $oldKey)
            ->update(['payment_method' => $newKey]);

        DB::table('daily_cash_payments')
            ->where('company_id', $companyId)
            ->whereNotNull('lines')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($oldKey, $newKey) {
                foreach ($rows as $row) {
                    $lines = is_string($row->lines) ? json_decode($row->lines, true) : null;
                    if (! is_array($lines)) continue;

                    $changed = false;
                    foreach ($lines as &$line) {
                        if (is_array($line) && ($line['payment_method'] ?? null) === $oldKey) {
                            $line['payment_method'] = $newKey;
                            $changed = true;
                        }
                    }
                    unset($line);

                    if ($changed) {
                        DB::table('daily_cash_payments')
                            ->where('id', $row->id)
                            ->update(['lines' => json_encode($lines)]);
                    }
                }
            });
    }
};
