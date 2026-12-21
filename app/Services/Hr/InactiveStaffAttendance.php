<?php

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;

/**
 * The company setting "Clear attendance and punches for inactive staff and
 * riders" (companies.clear_inactive_staff_attendance, off by default).
 *
 * While it is on:
 *
 *  1. The attendance list and the fingerprint punch list leave out inactive
 *     staff and riders. Nothing is deleted for this: their rows are still in
 *     the database, they come back the moment the person is reactivated or the
 *     setting is turned off, and a list asked for one named person
 *     (staff_id=…) or with include_inactive=1 still shows them.
 *
 *  2. Fingerprint punches from an inactive person no longer turn into
 *     attendance. The punches themselves are still stored, so nothing the
 *     device sent is lost.
 *
 *  3. When somebody is set to inactive, every attendance row dated after
 *     their last working day is removed — the leaving date on their record if
 *     it has one, otherwise the day they were made inactive. Their last working
 *     day and every day before it are left exactly as they are, because the
 *     final salary is worked out from those. Each removed row goes to
 *     Settings → Deleted Entries with the reason, and can be restored from
 *     there. A row with rider location history or an attendance change request
 *     attached is kept (only hidden), since deleting it would also delete
 *     those, and they cannot be restored.
 *
 * Payroll, the attendance summary and the nightly absence sweep already leave
 * inactive staff out, with or without this setting.
 */
class InactiveStaffAttendance
{
    public static function enabledFor(Company|string|null $company): bool
    {
        if ($company === null) {
            return false;
        }
        if (is_string($company)) {
            $company = Company::find($company);
        }

        return (bool) $company?->clear_inactive_staff_attendance;
    }

    /**
     * Limit a query on a table with a staff_id column to rows of active staff.
     * Rows with no staff at all (an unlinked fingerprint user) stay in.
     */
    public static function onlyActiveStaff(Builder $query, string $companyId): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->where(fn ($q) => $q
            ->whereNull("{$table}.staff_id")
            ->orWhereIn("{$table}.staff_id", Staff::query()
                ->select('id')
                ->where('company_id', $companyId)
                ->where('is_active', true)));
    }

    /** Whether the device should skip making attendance for this person. */
    public static function skipsDeviceAttendanceFor(Staff $staff): bool
    {
        return ! $staff->is_active && self::enabledFor($staff->company ?? $staff->company_id);
    }

    /** The last day a person who was just made inactive counts as working. */
    public static function lastWorkingDay(Staff $staff): string
    {
        if ($staff->left_on !== null) {
            return $staff->left_on->toDateString();
        }

        $company = $staff->company ?? Company::find($staff->company_id);

        return ($company?->today() ?? now()->startOfDay())->toDateString();
    }

    /**
     * Run when a staff member or rider is set to inactive.
     *
     * @return int how many attendance rows were removed
     */
    public static function whenDeactivated(Staff $staff): int
    {
        if (! self::enabledFor($staff->company ?? $staff->company_id)) {
            return 0;
        }

        $lastDay = self::lastWorkingDay($staff);

        $rows = Attendance::where('company_id', $staff->company_id)
            ->where('staff_id', $staff->id)
            ->whereDateAfter('date', $lastDay)
            ->whereDoesntHave('locationPings')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('attendance_change_requests')
                ->whereColumn('attendance_change_requests.attendance_id', 'attendances.id'))
            ->get();

        foreach ($rows as $row) {
            $row->deletionReason = sprintf(
                '%s was set to inactive. Attendance after their last working day (%s) is cleared '
                .'automatically by the setting "Clear attendance and punches for inactive staff and riders".',
                $staff->name,
                $lastDay,
            );
            $row->delete();
        }

        return $rows->count();
    }
}
