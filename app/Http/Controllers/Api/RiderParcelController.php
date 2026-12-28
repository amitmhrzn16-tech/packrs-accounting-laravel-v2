<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\Attendance;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\RiderDmsCheck;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderDay;
use App\Services\Dms\RiderHandIn;
use App\Services\Hr\AttendancePay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The rider portal's own parcels and month.
 *
 * Everything is read for the signed-in rider and nobody else: no request here
 * takes a staff id.
 */
class RiderParcelController extends Controller
{
    /** Asking again sooner would only queue the same slow read twice. */
    private const CHECK_EVERY_MINUTES = 3;

    /** GET /api/rider/parcels?date= : the parcels assigned to me on a day. */
    public function index(Request $request): JsonResponse
    {
        [$staff, $date, $today] = $this->asked($request);
        $day = new RiderDay($staff, $date);
        $parcels = $day->parcels();
        $states = $parcels->countBy(fn ($p) => RiderDay::state($p));

        return response()->json([
            'date' => $date,
            'linked' => $parcels->isNotEmpty() || $day->isLinked(),
            'read_at' => $day->readAt(),
            'counts' => ['total' => $parcels->count(), 'out' => $states['out'] ?? 0, 'delivered' => $states['delivered'] ?? 0, 'back' => $states['back'] ?? 0],
            'cod_delivered' => round($parcels->filter(fn ($p) => RiderDay::isDelivered($p) && $p->cod_group !== RiderCodGroup::ONLINE_PAY && $p->cod_group !== RiderCodGroup::ONLINE_PAY_VENDOR)->sum(fn ($p) => (float) $p->cod_amount), 2),
            'cod_to_collect' => round($parcels->filter(fn ($p) => RiderDay::state($p) === 'out')->sum(fn ($p) => (float) $p->cod_amount), 2),
            'parcels' => $parcels->map(fn ($p) => $this->row($p)),
            // Today's list also has to say what never got delivered before.
            'earlier' => $date === $today ? $day->stillOut()->map(fn ($p) => $this->row($p)) : [],
        ]);
    }

    /** GET /api/rider/collection-figures?date=&parcels[]= : what the form fills in. */
    public function collection(Request $request): JsonResponse
    {
        [$staff, $date] = $this->asked($request);
        $also = $request->validate(['parcels' => ['sometimes', 'array', 'max:200'], 'parcels.*' => ['string', 'max:64']])['parcels'] ?? [];
        $day = new RiderDay($staff, $date);
        $from = RiderDay::matchFrom((string) $staff->company_id);
        $check = RiderDmsCheck::where('staff_id', $staff->id)->whereDateOn('date', $date)->first();

        return response()->json([
            'date' => $date,
            'must_match' => $from !== null && $date >= $from,
            'read_whole' => (new RiderHandIn($staff))->readWhole($date),
            'linked' => $day->isLinked(),
            'read_at' => $day->readAt(),
            'checking' => $check !== null && $check->finished_at === null,
            'check_failed' => $check?->error !== null,
            'nearby' => $day->nearby()->map(fn ($p) => $this->row($p)),
        ] + collect($day->collection($also))->except('parcels')->all());
    }

    /** GET /api/rider/missed-days : the days I still have to hand in, with what the DMS shows for each. */
    public function missedDays(): JsonResponse
    {
        $staff = $this->staff();
        $mine = new RiderHandIn($staff);
        $days = $mine->days();

        return response()->json([
            'days' => $days,
            'missed' => round((float) collect($days)->where('status', RiderHandIn::MISSED)->sum('amount'), 2),
            'counted_from' => $mine->countedFrom(),
            'linked' => (new RiderDay($staff, $staff->company->today()->toDateString()))->isLinked(),
        ]);
    }

    /** POST /api/rider/dms-check: read my day from the DMS again, within a minute or two. */
    public function checkAgain(Request $request): JsonResponse
    {
        [$staff, $date, $today] = $this->asked($request);
        abort_if($date > $today || $date < CarbonImmutable::parse($today)->subDays(RiderHandIn::CAN_READ)->toDateString(), 422, 'Only the last seven days can be read again.');

        $check = RiderDmsCheck::firstOrNew(['staff_id' => $staff->id, 'date' => $date], ['company_id' => $staff->company_id]);
        if (! $check->exists || ($check->finished_at !== null && $check->finished_at->lt(now()->subMinutes(self::CHECK_EVERY_MINUTES)))) {
            $check->fill(['requested_at' => now(), 'finished_at' => null, 'error' => null])->save();
        }

        return response()->json(['checking' => $check->finished_at === null], 202);
    }

    /**
     * GET /api/rider/summary?month= : my salary, advances and COD for a month.
     *
     * The pay is the sum the salary screen makes, so the two cannot disagree.
     * SSF is what the office entered with the salary; the app never works it
     * out, so a month whose salary is not entered has none to show.
     */
    public function summary(Request $request): JsonResponse
    {
        $staff = $this->staff();
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? $staff->company->now()->format('Y-m');
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $end = $start->endOfMonth();
        [$from, $to] = [$start->toDateString(), $end->toDateString()];

        $attendance = Attendance::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->get();
        $pay = AttendancePay::for($staff->company, $staff, $attendance, $start, $end);

        $entries = SalaryPayment::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->where('month', $month)->where('status', '!=', 'cancelled')->get();
        $ssf = $entries->flatMap(fn ($s) => $s->deduction_lines ?? [])
            ->filter(fn ($l) => preg_match('/\bssf\b|social security/i', (string) ($l['label'] ?? '')));

        $advances = AdvancePayment::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->whereNotIn('status', ['rejected', 'cancelled'])->get();

        $cash = DmsRiderAssignment::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', RiderCodGroup::CASH))
            ->where('is_delivered', true)->whereDateFrom('assigned_date', $from)->whereDateUpTo('assigned_date', $to);
        $handed = DailyCollection::where('company_id', $staff->company_id)->where('staff_id', $staff->id)
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->where('status', '!=', 'rejected')->get();

        return response()->json([
            'month' => $month,
            'salary' => [
                'monthly' => (float) $staff->salary,
                'days_counted' => round($pay['paid_days'] + $pay['days_off'], 2),
                'days_in_month' => $pay['working_days'],
                'per_day' => $pay['per_day_rate'],
                'for_days_counted' => $pay['payable'],
                'absent_days' => $pay['absent_days'],
                'absence_fine' => $pay['fine'],
                'entered' => $entries->isNotEmpty(),
                'net' => $entries->isEmpty() ? null : round($entries->sum(fn ($s) => (float) $s->net_amount), 2),
                'paid' => $entries->isNotEmpty() && $entries->every(fn ($s) => $s->status === 'paid'),
                'advance_taken_off' => $entries->isEmpty() ? null : round($entries->sum(fn ($s) => (float) $s->advance_deduction), 2),
                'ssf' => $entries->isEmpty() ? null : round($ssf->sum(fn ($l) => (float) ($l['amount'] ?? 0)), 2),
            ],
            'advances' => [
                'given_this_month' => round($advances->filter(fn ($a) => $a->date?->format('Y-m') === $month)->sum(fn ($a) => (float) $a->amount), 2),
                'left_to_repay' => round($advances->sum(fn ($a) => $a->remaining), 2),
            ],
            'cod' => [
                'delivered' => round((float) $cash->sum('cod_amount'), 2),
                'parcels' => $cash->count(),
                'handed_in' => round($handed->sum(fn ($c) => $c->totalIn()), 2),
                'waiting_for_approval' => round($handed->where('status', 'pending')->sum(fn ($c) => $c->totalIn()), 2),
            ],
            // Beside `cod`, which the app already on riders' phones reads.
            'totals' => (new RiderHandIn($staff))->totals($from, $to),
        ]);
    }

    private function row(DmsRiderAssignment $p): array
    {
        return [
            'tracking' => $p->package_number, 'vendor' => $p->vendor_name,
            'customer_name' => $p->customer_name, 'customer_phone' => $p->customer_phone, 'customer_address' => $p->customer_address,
            'amount' => (float) $p->cod_amount, 'prepaid' => $p->cod_group === RiderCodGroup::PREPAID,
            'status' => $p->status, 'state' => RiderDay::state($p), 'date' => $p->assigned_date?->toDateString(),
        ];
    }

    /** @return array{0: Staff, 1: string, 2: string} the rider, the date asked for, and today here */
    private function asked(Request $request): array
    {
        $staff = $this->staff();
        $today = $staff->company->now()->toDateString();
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? $today;

        return [$staff, $date, $today];
    }

    private function staff(): Staff
    {
        return Auth::guard('staff')->user() ?? abort(401, 'Unauthenticated.');
    }
}
