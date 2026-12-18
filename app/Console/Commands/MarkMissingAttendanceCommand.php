<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Staff;
use App\Services\Hr\FingerprintAttendance;
use App\Services\Hr\OfficeAttendanceRules;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Close off a day: anybody who had to check in and never did is marked absent.
 *
 * This is what makes the check-in mandatory rather than merely expected. It
 * only ever *adds* a row — a day somebody already marked by hand, a leave, a
 * holiday, a half day earned by arriving late, all stay exactly as they are.
 *
 * Runs for yesterday by default, because running it for today would mark
 * everybody absent at breakfast.
 */
class MarkMissingAttendanceCommand extends Command
{
    protected $signature = 'attendance:mark-missing
                            {--date= : The day to close off (Y-m-d), default yesterday}
                            {--company= : Limit to one company id}
                            {--dry-run : Report what would be marked and write nothing}';

    protected $description = 'Mark office staff absent for a day they never checked in';

    public function handle(): int
    {
        $companies = Company::query()
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        $marked = 0;
        $skippedDays = 0;

        foreach ($companies as $company) {
            $rules = OfficeAttendanceRules::for($company);

            // Yesterday on the company's own clock. Read off UTC this runs at
            // 02:00 there, which is still the previous evening in Kathmandu,
            // and would close off a day that has not finished.
            $date = $this->option('date')
                ? Carbon::parse($this->option('date'), $rules->timezone())->startOfDay()
                : $rules->now()->subDay()->startOfDay();

            $staff = Staff::where('company_id', $company->id)
                ->where('is_active', true)
                ->where('requires_office_checkin', true)
                ->get();

            if ($staff->isEmpty()) {
                continue;
            }

            // A day off, the office's or their own, is not a day anybody failed
            // to attend.
            $staff = $staff->filter(fn (Staff $member) => $rules->isWorkingDay($date, $member));
            if ($staff->isEmpty()) {
                $skippedDays++;

                continue;
            }

            // One query for the whole company rather than one per person: this
            // runs nightly over every company at once.
            $already = Attendance::where('company_id', $company->id)
                ->whereDateOn('date', $date->toDateString())
                ->whereIn('staff_id', $staff->pluck('id'))
                ->pluck('staff_id')
                ->all();

            foreach ($staff as $member) {
                if (in_array($member->id, $already, true)) {
                    continue;
                }

                $this->line(sprintf('  %s — %s: no check-in', $date->toDateString(), $member->name));
                $marked++;

                if ($this->option('dry-run')) {
                    continue;
                }

                Attendance::create([
                    'company_id' => $company->id,
                    'staff_id' => $member->id,
                    'date' => $date->toDateString(),
                    'status' => 'absent',
                    'paid_factor' => 0,
                    'notes' => 'Marked absent automatically: no check-in recorded.',
                    'source' => FingerprintAttendance::ASSUMED_ABSENT,
                ]);
            }
        }

        $this->info(sprintf(
            '%s %d staff absent.%s',
            $this->option('dry-run') ? 'Would mark' : 'Marked',
            $marked,
            $skippedDays ? " Skipped {$skippedDays} company(s) — not a working day." : '',
        ));

        return self::SUCCESS;
    }
}
