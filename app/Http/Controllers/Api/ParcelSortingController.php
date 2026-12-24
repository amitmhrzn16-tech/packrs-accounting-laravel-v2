<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\DmsRiderAssignment;
use App\Models\DmsStatusReport;
use App\Models\ParcelSortingSetting;
use App\Models\SortedParcel;
use App\Models\Staff;
use App\Services\Dms\Sorting\DispatchPractice;
use App\Services\Dms\Sorting\LoadPlanner;
use App\Services\Dms\Sorting\RiderLessons;
use App\Services\Dms\Sorting\RidersIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * New parcels, the rider each was sorted to and why.
 *
 * Changes made here stay here. Nothing on this page writes to the DMS.
 */
class ParcelSortingController extends Controller
{
    /** GET /api/companies/{companyId}/parcel-sorting */
    public function index(Request $request, DispatchPractice $dispatch, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? SortedParcel::where('company_id', $companyId)->where('is_open', true)->max('sorted_for');
        $date = substr((string) ($date ?? $company->now()->toDateString()), 0, 10);

        $parcels = SortedParcel::with(['staff:id,name', 'area:id,name'])
            ->where('company_id', $companyId)
            ->whereDateOn('sorted_for', $date)
            ->orderByDesc('days_waited')->orderBy('booked_on')->orderBy('tracking')
            ->get();
        $riders = RidersIn::on($company, $date);

        return response()->json([
            'date' => $date,
            'settings' => $this->settings(ParcelSortingSetting::for($companyId)),
            'riders' => array_column($riders->in, 'name', 'id'),
            'away' => array_column($riders->away, 'name'),
            'areas' => DeliveryArea::where('company_id', $companyId)->count(),
            'agreement' => $this->agreement($companyId),
            'dispatch' => $dispatch->score($companyId),
            'lessons' => RiderLessons::known($companyId),
            'parcels' => $parcels->map(fn (SortedParcel $p) => $this->row($p)),
        ]);
    }

    /** PUT …/parcel-sorting/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'max_per_rider' => ['sometimes', 'integer', 'between:5,100'],
            'slack_enabled' => ['sometimes', 'boolean'],
            'slack_channel_id' => ['sometimes', 'nullable', 'string', 'regex:/^[CG][A-Z0-9]{7,30}$/'],
            'slack_at' => ['sometimes', 'date_format:H:i'],
            'dispatch_mode' => ['sometimes', Rule::in([DispatchPractice::OFF, DispatchPractice::PRACTICE])],
            'dispatch_sure' => ['sometimes', 'numeric', 'between:0.8,1'],
            'dispatch_daily_limit' => ['sometimes', 'integer', 'between:1,300'],
        ], ['slack_channel_id.regex' => 'That is not a channel id. It looks like C04GKNVFP2R.']);

        $setting = ParcelSortingSetting::for($companyId)->fill($data);

        if ($setting->slack_enabled && ($data['slack_enabled'] ?? false)) {
            $token = DmsStatusReport::where('company_id', $companyId)->first()?->slack_bot_token;
            abort_if(blank($token), 422, 'Paste the Slack bot token under Settings, DMS status report, first.');
            abort_if(blank($setting->slack_channel_id), 422, 'Choose the Slack channel first.');
        }
        if ($setting->enabled && ($data['enabled'] ?? false)) {
            abort_unless(
                Staff::where('company_id', $companyId)->where('is_active', true)->whereHas('areas')->exists(),
                422, 'Give riders their areas on the Staff & Riders page first.',
            );
        }
        $setting->save();

        return response()->json($this->settings($setting));
    }

    /**
     * PUT …/parcel-sorting/learn: read last month's and this month's parcels,
     * rider by rider, to learn from. At night, and only when asked.
     */
    public function learn(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $data = $request->validate(['learning' => ['required', 'boolean']]);

        $today = Company::findOrFail($companyId)->now()->toImmutable()->startOfDay();
        $setting = ParcelSortingSetting::for($companyId);
        $setting->fill([
            'learn_from' => $data['learning'] ? $today->subMonthNoOverflow()->startOfMonth()->toDateString() : null,
            'learn_to' => $data['learning'] ? $today->subDay()->toDateString() : null,
            'learn_note' => $data['learning'] ? 'Reads between 9 PM and 6 AM, starting tonight.' : null,
        ])->save();

        return response()->json($this->settings($setting));
    }

    /** POST …/parcel-sorting/run: within five minutes, by the scheduler. */
    public function run(string $companyId): JsonResponse
    {
        $setting = ParcelSortingSetting::for($companyId);
        abort_unless($setting->exists && $setting->enabled, 422, 'Sorting is switched off.');
        $setting->update(['run_requested_at' => now()]);

        return response()->json($this->settings($setting), 202);
    }

    /** PUT …/parcel-sorting/parcels/{id}: a person picks the rider. Null hands it back to the sorter. */
    public function choose(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate([
            'staff_id' => ['present', 'nullable', 'string', Rule::exists('staff', 'id')->where('company_id', $companyId)->where('is_active', true)],
        ]);
        $parcel = SortedParcel::where('company_id', $companyId)->findOrFail($id);

        $parcel->update($data['staff_id'] === null
            ? ['chosen_by' => null, 'staff_id' => null, 'result' => LoadPlanner::PERSON, 'reason' => 'Handed back. Sorted again at the next run.']
            : [
                'chosen_by' => $request->user()->id,
                'staff_id' => $data['staff_id'],
                'result' => LoadPlanner::HOME,
                'reason' => 'Picked by '.$request->user()->name.'.',
            ]);

        return response()->json($this->row($parcel->load(['staff:id,name', 'area:id,name'])));
    }

    /** POST …/parcel-sorting/parcels/{id}/call: what came of calling the receiver. */
    public function call(Request $request, string $companyId, string $id): JsonResponse
    {
        return $this->noteCall($request, SortedParcel::where('company_id', $companyId)->findOrFail($id));
    }

    /**
     * GET /api/rider/call-list: who the rider should ring before setting off.
     *
     * The rider's own parcels for today, and only theirs. Where the office gave
     * a parcel to somebody else in the DMS, the DMS is right.
     */
    public function riderCallList(): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        $today = $staff->company->now()->toDateString();

        $sorted = SortedParcel::where('company_id', $staff->company_id)
            ->whereDateOn('sorted_for', $today)->get();
        $given = DmsRiderAssignment::where('company_id', $staff->company_id)
            ->whereIn('package_number', $sorted->pluck('tracking'))
            ->whereNotNull('staff_id')->pluck('staff_id', 'package_number');

        $own = $sorted
            ->filter(fn ($p) => (string) ($given[$p->tracking] ?? $p->staff_id) === (string) $staff->id)
            // Not rung yet first; then the ones that waited; then the oldest.
            ->sortBy(fn ($p) => [$p->called_at !== null, -$p->days_waited, (string) $p->booked_on, $p->tracking])
            ->values();

        return response()->json(['date' => $today, 'parcels' => $own->map(fn ($p) => [
            'id' => $p->id, 'tracking' => $p->tracking,
            'customer_name' => $p->customer_name, 'customer_phone' => $p->customer_phone,
            'customer_address' => $p->customer_address, 'amount' => $p->amount,
            'days_waited' => $p->days_waited,
            'call_result' => $p->call_result, 'call_note' => $p->call_note,
        ])]);
    }

    /** POST /api/rider/call-list/{id} */
    public function riderCall(Request $request, string $id): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        $parcel = SortedParcel::where('company_id', $staff->company_id)->findOrFail($id);
        $given = DmsRiderAssignment::where('company_id', $staff->company_id)
            ->where('package_number', $parcel->tracking)->value('staff_id');
        abort_unless((string) ($given ?? $parcel->staff_id) === (string) $staff->id, 404);

        return $this->noteCall($request, $parcel);
    }

    private function noteCall(Request $request, SortedParcel $parcel): JsonResponse
    {
        $data = $request->validate([
            'call_result' => ['required', Rule::in(SortedParcel::CALL_RESULTS)],
            'call_note' => ['nullable', 'string', 'max:500'],
        ]);
        $parcel->update($data + ['call_note' => null, 'called_at' => now()]);

        return response()->json(['id' => $parcel->id, 'call_result' => $parcel->call_result, 'call_note' => $parcel->call_note]);
    }

    /** Of the last 14 days' sorted parcels the DMS has since given a rider: how many went to the same one. */
    private function agreement(string $companyId): array
    {
        $rows = SortedParcel::query()
            ->join('dms_rider_assignments as a', fn ($j) => $j
                ->on('a.package_number', '=', 'sorted_parcels.tracking')
                ->on('a.company_id', '=', 'sorted_parcels.company_id'))
            ->where('sorted_parcels.company_id', $companyId)
            ->where('sorted_parcels.sorted_for', '>=', now()->subDays(14)->toDateString())
            ->whereNotNull('sorted_parcels.staff_id')->whereNull('sorted_parcels.chosen_by')
            ->whereNotNull('a.staff_id')
            ->toBase()
            ->get(['sorted_parcels.staff_id as ours', 'a.staff_id as theirs']);

        return ['checked' => $rows->count(), 'same' => $rows->filter(fn ($r) => $r->ours === $r->theirs)->count()];
    }

    private function row(SortedParcel $p): array
    {
        return [
            'id' => $p->id, 'tracking' => $p->tracking, 'dms_status' => $p->dms_status,
            'vendor_name' => $p->vendor_name, 'customer_name' => $p->customer_name,
            'customer_phone' => $p->customer_phone, 'customer_address' => $p->customer_address,
            'amount' => $p->amount, 'booked_on' => $p->booked_on?->toDateString(),
            'area' => $p->area?->name, 'staff_id' => $p->staff_id, 'rider' => $p->staff?->name,
            'result' => $p->result, 'reason' => $p->reason, 'sureness' => $p->sureness,
            'days_waited' => $p->days_waited, 'chosen' => $p->chosen_by !== null, 'is_open' => $p->is_open,
            'call_result' => $p->call_result, 'call_note' => $p->call_note,
        ];
    }

    private function settings(ParcelSortingSetting $s): array
    {
        return [
            'enabled' => $s->enabled, 'max_per_rider' => $s->max_per_rider,
            'slack_enabled' => $s->slack_enabled, 'slack_channel_id' => $s->slack_channel_id, 'slack_at' => $s->slack_at,
            'dispatch_mode' => $s->dispatch_mode, 'dispatch_sure' => $s->dispatch_sure, 'dispatch_daily_limit' => $s->dispatch_daily_limit,
            'learn_months' => now()->toImmutable()->subMonthNoOverflow()->format('F').' and '.now()->format('F'),
            'learn_from' => $s->learn_from?->toDateString(), 'learn_to' => $s->learn_to?->toDateString(), 'learn_note' => $s->learn_note,
            'run_requested' => $s->run_requested_at !== null,
            'last_run_at' => $s->last_run_at?->toIso8601String(), 'last_run_note' => $s->last_run_note,
        ];
    }

    private function admin(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can change how parcels are sorted.',
        );
    }
}
