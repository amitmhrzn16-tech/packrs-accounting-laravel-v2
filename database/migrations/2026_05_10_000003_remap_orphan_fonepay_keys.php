<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sibling fix to 2026_05_10_000001_dedupe_duplicate_payment_methods.
 *
 * The dedupe pass merged within a company when both `fonepay` and
 * `fonepay_qr` existed and picked `fonepay` as canonical. But for
 * companies whose payment_methods table only contains `fonepay_qr`
 * (custom-created, never had the seeded `fonepay`), there's no
 * duplicate to merge — so old historical rows that still reference
 * `fonepay` (an orphan key for that company) get resolved by the
 * hardcoded DEFAULT_METHODS frontend fallback to label "Fonepay QR",
 * while the API-served `fonepay_qr` row resolves to the user-set
 * label (often "Fonepay Qr"). Two cards on the Account Movement
 * Summary, two rows on every per-method group.
 *
 * For each company, find a non-`fonepay` payment_methods row whose
 * lowercased label looks like "fonepay" (covers "Fonepay QR",
 * "Fonepay Qr", "Fonepay", etc.) and remap stray `fonepay` keys in
 * every dependent table to that canonical key.
 */
return new class extends Migration {
    public function up(): void
    {
        $companies = DB::table('payment_methods')->distinct()->pluck('company_id');

        foreach ($companies as $companyId) {
            $rows = DB::table('payment_methods')
                ->where('company_id', $companyId)
                ->get(['key', 'label']);

            $hasFonepay = $rows->contains(fn ($r) => $r->key === 'fonepay');
            if ($hasFonepay) continue; // dedupe already covered this case

            $canonical = null;
            foreach ($rows as $r) {
                $label = strtolower(trim((string) $r->label));
                if (str_contains($label, 'fonepay')) {
                    $canonical = $r->key;
                    break;
                }
            }
            if (! $canonical) continue;

            $this->remap($companyId, 'fonepay', $canonical);
        }
    }

    public function down(): void
    {
        // Irreversible — we don't know which rows used to live under
        // the orphan `fonepay` key per company.
    }

    private function remap(string $companyId, string $oldKey, string $newKey): void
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

        DB::table('contra_entries')
            ->where('company_id', $companyId)
            ->where('from_method', $oldKey)
            ->update(['from_method' => $newKey]);
        DB::table('contra_entries')
            ->where('company_id', $companyId)
            ->where('to_method', $oldKey)
            ->update(['to_method' => $newKey]);

        // payment_method_balances has a unique (company_id, payment_method)
        // constraint — fold the orphan opening_balance into the canonical
        // row, then delete the orphan.
        $orphan = DB::table('payment_method_balances')
            ->where('company_id', $companyId)
            ->where('payment_method', $oldKey)
            ->first();
        if ($orphan) {
            $canonical = DB::table('payment_method_balances')
                ->where('company_id', $companyId)
                ->where('payment_method', $newKey)
                ->first();
            if ($canonical) {
                DB::table('payment_method_balances')
                    ->where('id', $canonical->id)
                    ->update(['opening_balance' => (float) $canonical->opening_balance + (float) $orphan->opening_balance]);
                DB::table('payment_method_balances')->where('id', $orphan->id)->delete();
            } else {
                DB::table('payment_method_balances')
                    ->where('id', $orphan->id)
                    ->update(['payment_method' => $newKey]);
            }
        }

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
