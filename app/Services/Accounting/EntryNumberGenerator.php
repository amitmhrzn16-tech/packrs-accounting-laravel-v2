<?php

namespace App\Services\Accounting;

use App\Models\Company;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

class EntryNumberGenerator
{
    public function nextFor(Company $company, string $fiscalYearName, string $prefix = 'JE'): string
    {
        $normalizedFy = preg_replace('/[^A-Za-z0-9]/', '', $fiscalYearName);

        return DB::transaction(function () use ($company, $normalizedFy, $prefix) {
            $pattern = "{$prefix}-{$normalizedFy}-%";
            // A deleted entry keeps its number. Reading past it would hand the
            // same number out again and break the unique key on entry_no.
            $latest = JournalEntry::withoutGlobalScope('company')
                ->withTrashed()
                ->where('company_id', $company->id)
                ->where('entry_no', 'like', $pattern)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->value('entry_no');

            $next = 1;
            if ($latest) {
                $parts = explode('-', $latest);
                $last = (int) end($parts);
                $next = $last + 1;
            }

            return sprintf('%s-%s-%05d', $prefix, $normalizedFy, $next);
        });
    }
}
