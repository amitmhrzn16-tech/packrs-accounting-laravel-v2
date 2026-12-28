<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\DmsStatusReport;
use App\Models\DmsVendorAccount;
use App\Models\Pickup;
use App\Models\PickupArea;
use App\Models\PickupAsk;
use App\Models\PickupSetting;
use App\Models\PickupVendor;
use App\Models\VendorMessageSettings;
use App\Services\Pickups\AnswerReader;
use App\Services\Pickups\PickupDay;
use App\Services\Pickups\PickupSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Vendor pickups: the day's list, who goes where, the rider's own list and the vendor's own page. */
class PickupController extends Controller
{
    private const SLOTS = ['morning', 'afternoon'];

    public function __construct(private readonly PickupDay $day) {}

    /** GET /api/companies/{companyId}/pickups?date= */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? $company->now()->toDateString();
        $asks = PickupAsk::where('company_id', $companyId)->whereDateOn('day', $date)->with('vendor:id,vendor_name')->get();
        $away = $this->day->away($company, $date);
        $riders = $this->day->riders($company, $date);

        return response()->json([
            'date' => $date,
            'today' => $company->now()->toDateString(),
            'settings' => $this->settings(PickupSetting::for($companyId)),
            'riders' => $riders->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'away' => isset($away[(string) $r->id])])->values(),
            'asks' => $asks->map(fn (PickupAsk $a) => [
                'id' => $a->id, 'vendor_id' => $a->vendor_id, 'vendor' => $a->vendor?->vendor_name, 'status' => $a->status,
                'slots' => $a->slots === null ? [] : explode(',', $a->slots), 'answer' => $a->answer, 'answered_by' => $a->answered_by,
                'asked_at' => $a->asked_at?->toIso8601String(), 'asked_again_at' => $a->asked_again_at?->toIso8601String(),
                'answered_at' => $a->answered_at?->toIso8601String(), 'note' => $a->note,
            ])->sortBy(fn ($a) => mb_strtolower((string) $a['vendor']))->values(),
            'pickups' => Pickup::with(['vendor:id,vendor_name', 'rider:id,name', 'verifier:id,name'])
                ->where('company_id', $companyId)->whereDateOn('day', $date)->get()->map(fn (Pickup $p) => $this->row($p)),
        ]);
    }

    /** GET …/pickups/setup: every vendor and area with its rider and backup. */
    public function setup(string $companyId): JsonResponse
    {
        $mine = PickupVendor::where('company_id', $companyId)->get()->keyBy('vendor_id');
        $areas = PickupArea::where('company_id', $companyId)->get()->keyBy('area_id');

        return response()->json([
            'vendors' => DmsVendorAccount::where('company_id', $companyId)->where('is_active', true)->orderBy('vendor_name')
                ->get(['id', 'vendor_name', 'phone'])->map(fn ($v) => $this->vendorRow($v, $mine->get($v->id))),
            'areas' => DeliveryArea::with('riders:staff.id,staff.name')->where('company_id', $companyId)->orderBy('name')->get()
                ->map(fn (DeliveryArea $a) => [
                    'id' => $a->id, 'name' => $a->name, 'delivers' => $a->riders->pluck('name')->values(),
                    'rider_id' => $areas->get($a->id)?->rider_id, 'backup_id' => $areas->get($a->id)?->backup_id,
                ]),
        ]);
    }

    /** PUT …/pickups/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $time = ['sometimes', 'date_format:H:i'];
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'send_by' => ['sometimes', Rule::in([PickupSetting::LINK, PickupSetting::WHATSAPP, PickupSetting::SMS])],
            'ask_again' => ['sometimes', 'boolean'],
            'confirm_on' => ['sometimes', 'boolean'],
            'saturdays' => ['sometimes', 'boolean'],
            'ask_at' => $time, 'again_at' => $time, 'list_at' => $time, 'close_at' => $time,
            'slack_enabled' => ['sometimes', 'boolean'],
            'dms_mode' => ['sometimes', Rule::in([PickupSetting::DMS_OFF, PickupSetting::DMS_PRACTICE, PickupSetting::DMS_LIVE])],
            'slack_channel_id' => ['sometimes', 'nullable', 'string', 'regex:/^[CG][A-Z0-9]{7,30}$/'],
        ], ['slack_channel_id.regex' => 'That is not a channel id. It looks like C04GKNVFP2R.']);

        $setting = PickupSetting::for($companyId)->fill($data);
        abort_unless(
            '06:00' <= $setting->ask_at && $setting->ask_at < $setting->again_at && $setting->again_at <= $setting->list_at
                && $setting->list_at < $setting->close_at && $setting->close_at <= '18:00',
            422, 'The times go in order between 6 AM and 6 PM: first message, second message, list, closing.',
        );
        if ($setting->slack_enabled) {
            abort_if(blank(DmsStatusReport::where('company_id', $companyId)->first()?->slack_bot_token), 422, 'Paste the Slack bot token under Settings, DMS status report, first.');
            abort_if(blank($setting->slack_channel_id), 422, 'Choose the Slack channel first.');
        }
        if ($setting->enabled && $setting->send_by !== PickupSetting::LINK) {
            $s = VendorMessageSettings::where('company_id', $companyId)->first();
            $ready = $setting->send_by === PickupSetting::SMS ? filled($s?->aakash_token) : ($s?->hasWhatChimp() ?? false);
            abort_unless($ready, 422, 'Save the '.($setting->send_by === PickupSetting::SMS ? 'Aakash' : 'WhatChimp').' key under Integrations first.');
        }
        $setting->isDirty('dms_mode') && $setting->dms_note = null;
        $setting->save();

        return response()->json($this->settings($setting->refresh()));
    }

    /** PUT …/pickups/vendors/{vendorId}: how they are asked, and who goes. */
    public function updateVendor(Request $request, string $companyId, string $vendorId): JsonResponse
    {
        $vendor = DmsVendorAccount::where('company_id', $companyId)->findOrFail($vendorId);
        $v = $this->day->of($companyId, $vendor->id);
        $v->update($request->validate([
            'ask' => ['sometimes', Rule::in([PickupVendor::ASK, PickupVendor::ALWAYS, PickupVendor::NEVER])],
            'slot' => ['sometimes', Rule::in(self::SLOTS)],
            'area_id' => ['sometimes', 'nullable', Rule::exists('delivery_areas', 'id')->where('company_id', $companyId)],
        ] + $this->riderRules($companyId)));

        return response()->json($this->vendorRow($vendor, $v));
    }

    /** PUT …/pickups/areas/{areaId} */
    public function updateArea(Request $request, string $companyId, string $areaId): JsonResponse
    {
        $area = DeliveryArea::where('company_id', $companyId)->findOrFail($areaId);
        $set = PickupArea::firstOrNew(['area_id' => $area->id], ['company_id' => $companyId]);
        $set->fill($request->validate($this->riderRules($companyId)))->save();

        return response()->json(['id' => $area->id, 'rider_id' => $set->rider_id, 'backup_id' => $set->backup_id]);
    }

    /** POST …/pickups/paste: riders and backups for many vendors, from a sheet. */
    public function paste(Request $request, PickupSetup $setup, string $companyId): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:60000']]);

        return response()->json($setup->paste(Company::findOrFail($companyId), $data['text']));
    }

    /** PUT …/pickups/answers/{vendorId}: what the vendor said in the group or on the phone. */
    public function answer(Request $request, string $companyId, string $vendorId): JsonResponse
    {
        $vendor = DmsVendorAccount::where('company_id', $companyId)->findOrFail($vendorId);
        $this->day->answer($this->askOf(Company::findOrFail($companyId), $vendor), $this->said($request), 'office', null);

        return $this->index(new Request, $companyId);
    }

    /** PUT …/pickups/{id}: the rider by hand, what came back, or the check. */
    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $p = Pickup::where('company_id', $companyId)->findOrFail($id);
        $data = $request->validate([
            'rider_id' => ['sometimes', 'nullable', Rule::exists('staff', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'verified' => ['sometimes', 'boolean'],
        ] + $this->resultRules());
        $user = $request->user();

        if (array_key_exists('rider_id', $data)) {
            $p->fill($data['rider_id'] === null
                ? ['rider_id' => null, 'chosen_by' => null, 'rider_why' => 'Handed back']
                : ['rider_id' => $data['rider_id'], 'chosen_by' => $user->id, 'rider_why' => mb_substr("Picked by {$user->name}", 0, 200)]);
        }
        $this->result($p, $data);
        if (isset($data['verified'])) {
            abort_if($data['verified'] && $p->status !== Pickup::PICKED, 422, 'Only a pickup that was done can be checked.');
            $p->fill(['verified_by' => $data['verified'] ? $user->id : null, 'verified_at' => $data['verified'] ? now() : null]);
        }
        $p->changedForDms();
        $p->save();

        return response()->json($this->row($p->load(['vendor:id,vendor_name', 'rider:id,name', 'verifier:id,name'])));
    }

    /** GET /api/rider/pickups: today's, for the signed-in rider and nobody else. */
    public function riderIndex(): JsonResponse
    {
        $staff = Auth::guard('staff')->user();

        return response()->json(['pickups' => Pickup::with('vendor:id,vendor_name,phone')
            ->where('rider_id', $staff->id)->whereDateOn('day', Company::findOrFail($staff->company_id)->now()->toDateString())
            ->where('status', '!=', Pickup::CANCELLED)->orderByDesc('slot')->get()
            ->map(fn (Pickup $p) => $this->riderRow($p))]);
    }

    /** PUT /api/rider/pickups/{id} */
    public function riderUpdate(Request $request, string $id): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        $p = Pickup::with('vendor:id,vendor_name,phone')->where('rider_id', $staff->id)->findOrFail($id);
        abort_if($p->verified_at !== null, 422, 'The office has checked this one already.');
        abort_if($p->status === Pickup::CANCELLED, 422, 'This pickup was cancelled.');
        $this->result($p, $request->validate(['status' => ['required', Rule::in([Pickup::SCHEDULED, Pickup::PICKED, Pickup::MISSED])]] + $this->resultRules()));
        $p->save();

        return response()->json($this->riderRow($p));
    }

    /** GET /api/pickup-answer/{key}: the vendor's own page. Their name and today's answer, nothing else. */
    public function show(string $key): JsonResponse
    {
        [$company, $vendor] = $this->keyed($key);
        $ask = PickupAsk::where('vendor_id', $vendor->id)->whereDateOn('day', $company->now()->toDateString())->first();

        return response()->json([
            'vendor' => $vendor->vendor_name, 'day' => $company->now()->toDateString(), 'open' => $this->open($company),
            'answer' => $ask?->answered_at === null ? null : $ask->status,
            'slots' => $ask?->slots === null ? [] : explode(',', $ask->slots), 'parcels' => $ask?->parcels,
        ]);
    }

    /** POST /api/pickup-answer/{key} */
    public function shopAnswer(Request $request, string $key): JsonResponse
    {
        [$company, $vendor] = $this->keyed($key);
        abort_unless($this->open($company), 422, 'Today is closed. Please write in the group or call the office.');
        $this->day->answer($this->askOf($company, $vendor), $this->said($request), 'link');

        return $this->show($key);
    }

    /** @return array{Company, DmsVendorAccount} */
    private function keyed(string $key): array
    {
        $v = PickupVendor::with('vendor')->where('answer_key', $key)->first();
        abort_if($v?->vendor === null || ! $v->vendor->is_active, 404, 'This link does not work any more.');

        return [Company::findOrFail($v->company_id), $v->vendor];
    }

    /** From midnight until closing time, while pickups are switched on. */
    private function open(Company $company): bool
    {
        $setting = PickupSetting::for((string) $company->id);

        return $setting->enabled && $company->now()->format('H:i') < $setting->close_at;
    }

    private function askOf(Company $company, DmsVendorAccount $vendor): PickupAsk
    {
        $day = $company->now()->toDateString();

        return PickupAsk::where('vendor_id', $vendor->id)->whereDateOn('day', $day)->first()
            ?? PickupAsk::create(['company_id' => $company->id, 'vendor_id' => $vendor->id, 'day' => $day]);
    }

    /** @return array{answer: string, slots: list<string>, parcels: ?int} */
    private function said(Request $request): array
    {
        $data = $request->validate([
            'answer' => ['required', Rule::in([AnswerReader::YES, AnswerReader::NO])],
            'slots' => ['nullable', 'array', 'max:2'],
            'slots.*' => [Rule::in(self::SLOTS), 'distinct'],
            'parcels' => ['nullable', 'integer', 'between:1,999'],
        ]);

        return [
            'answer' => $data['answer'], 'slots' => array_values(array_intersect(self::SLOTS, $data['slots'] ?? [])),
            'parcels' => isset($data['parcels']) ? (int) $data['parcels'] : null,
        ];
    }

    private function riderRules(string $companyId): array
    {
        $rider = ['sometimes', 'nullable', Rule::exists('staff', 'id')->where('company_id', $companyId)->where('is_active', true)];

        return ['rider_id' => $rider, 'backup_id' => [...$rider, 'different:rider_id']];
    }

    private function resultRules(): array
    {
        return [
            'status' => ['sometimes', Rule::in([Pickup::SCHEDULED, Pickup::PICKED, Pickup::MISSED, Pickup::CANCELLED])],
            'inside' => ['sometimes', 'nullable', 'integer', 'between:0,999'],
            'outside' => ['sometimes', 'nullable', 'integer', 'between:0,999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    private function result(Pickup $p, array $data): void
    {
        $p->fill(array_intersect_key($data, array_flip(['status', 'inside', 'outside', 'note'])));
        if ($p->isDirty('status')) {
            abort_if($p->status === Pickup::PICKED && ($p->inside ?? 0) + ($p->outside ?? 0) === 0, 422, 'Write how many parcels, inside and outside the valley.');
            $p->picked_at = $p->status === Pickup::PICKED ? now() : null;
        }
    }

    private function vendorRow(DmsVendorAccount $v, ?PickupVendor $p): array
    {
        return [
            'id' => $v->id, 'name' => $v->vendor_name, 'has_phone' => filled($v->phone),
            'ask' => $p?->ask ?? PickupVendor::NEVER, 'slot' => $p?->slot ?? 'morning',
            'rider_id' => $p?->rider_id, 'backup_id' => $p?->backup_id, 'area_id' => $p?->area_id, 'link' => $p?->link(),
        ];
    }

    private function row(Pickup $p): array
    {
        return [
            'id' => $p->id, 'vendor_id' => $p->vendor_id, 'vendor' => $p->vendor?->vendor_name, 'slot' => $p->slot, 'status' => $p->status,
            'rider_id' => $p->rider_id, 'rider' => $p->rider?->name, 'rider_why' => $p->rider_why, 'by_hand' => $p->chosen_by !== null,
            'expected' => $p->expected, 'inside' => $p->inside, 'outside' => $p->outside, 'note' => $p->note,
            'picked_at' => $p->picked_at?->toIso8601String(), 'verified_by' => $p->verifier?->name,
            'dms_state' => $p->dms_state, 'dms_note' => $p->dms_note,
        ];
    }

    private function riderRow(Pickup $p): array
    {
        return [
            'id' => $p->id, 'vendor' => $p->vendor?->vendor_name, 'phone' => $p->vendor?->phone, 'slot' => $p->slot, 'status' => $p->status,
            'expected' => $p->expected, 'inside' => $p->inside, 'outside' => $p->outside, 'note' => $p->note, 'checked' => $p->verified_at !== null,
        ];
    }

    private function settings(PickupSetting $s): array
    {
        return $s->only([
            'enabled', 'send_by', 'ask_again', 'confirm_on', 'saturdays', 'ask_at', 'again_at', 'list_at', 'close_at',
            'slack_enabled', 'slack_channel_id', 'last_note', 'dms_mode', 'dms_note',
        ]) + ['messages_mode' => VendorMessageSettings::where('company_id', $s->company_id)->value('mode')];
    }

    private function admin(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can change how vendors are asked.',
        );
    }
}
