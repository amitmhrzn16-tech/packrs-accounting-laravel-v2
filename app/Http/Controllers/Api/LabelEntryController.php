<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LabelParcel;
use App\Models\LabelReport;
use App\Services\Dms\LabelEntry\LabelEntryRunner;
use App\Services\Dms\LabelEntry\Verdict;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The labels read in WhatsApp: what was entered, what waits for a person, how
 * each client's parcels go, and the switch.
 *
 * Nothing on this page writes to the DMS. The half-hourly run does.
 */
class LabelEntryController extends Controller
{
    private const DAYS = 14;

    /** GET /api/companies/{companyId}/label-entry */
    public function index(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $day = $company->now()->startOfDay();
        if (isset($data['date'])) {
            $day->setDateFrom($data['date']);
        }
        $setting = LabelEntrySetting::for($companyId);

        $parcels = LabelParcel::with(['client', 'photo:id,labels'])->where('company_id', $companyId)
            ->where(fn ($q) => $q
                ->whereBetween('posted_at', [$day->copy()->utc(), $day->copy()->endOfDay()->utc()])
                // What still waits for a person doesn't disappear at midnight.
                ->when(! isset($data['date']), fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where('state', LabelParcel::STAFF)->where('posted_at', '>=', $day->copy()->subDays(3)->utc()))))
            ->orderByDesc('posted_at')->orderBy('bag')->get();
        $clients = LabelClient::where('company_id', $companyId)->withCount(['parcels', 'photos'])->orderBy('chat_name')->get();

        return response()->json([
            'date' => $day->toDateString(),
            'settings' => $this->settings($setting),
            'choices' => [
                'vendors' => (object) $setting->list('vendors'),
                'branches' => (object) $setting->list('branches'),
                'from' => (object) $setting->list('from'),
            ],
            'practice' => $this->practice($companyId),
            'report' => $this->report($company),
            'parcels' => $parcels->map(fn (LabelParcel $p) => $this->row($p, $company))->values(),
            'clients' => $clients->map(fn (LabelClient $c) => $this->client($c)
                + ['labels' => $c->parcels_count, 'photos' => $c->photos_count])->values(),
        ]);
    }

    /** The latest check, as it would go to Slack, and the labels to type in. */
    private function report(Company $company): ?array
    {
        $report = LabelReport::where('company_id', $company->id)->latest('made_at')->first();
        if ($report === null) {
            return null;
        }
        $open = LabelParcel::with(['client', 'photo:id,labels'])->where('company_id', $company->id)
            ->whereKey($report->open)->orderBy('posted_at')->orderBy('bag')->get();

        return [
            'made_at' => $report->made_at,
            'messages' => $report->messages,
            'changes' => array_merge([], ...array_column($report->clients, 'changes')),
            'texts' => array_merge([], ...array_map(fn (array $c) => array_map(
                fn (string $text) => ['client' => $c['name'], 'text' => $text], $c['texts']), $report->clients)),
            'open' => $open->map(fn (LabelParcel $p) => ['amount' => $p->expected(), 'from_chat' => isset($p->chat['cod']),
                'note' => $p->reading()->note] + $this->row($p, $company))->values(),
        ];
    }

    /** PUT …/label-entry/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $setting = LabelEntrySetting::for($companyId);
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in([LabelEntrySetting::OFF, LabelEntrySetting::PRACTICE, LabelEntrySetting::LIVE])],
            'branch_id' => ['sometimes', 'nullable', Rule::in(array_map('strval', array_keys($setting->list('branches'))))],
            'from_location_id' => ['sometimes', 'nullable', Rule::in(array_map('strval', array_keys($setting->list('from'))))],
            'max_per_run' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $setting->fill($data);
        if ($setting->mode === LabelEntrySetting::LIVE) {
            abort_if(blank($setting->branch_id) || blank($setting->from_location_id), 422,
                'Choose the branch and where parcels leave from first. Run it in practice once to fill those lists.');
        }
        if ($setting->isDirty('mode')) {
            $setting->fill(['mode_changed_by' => $request->user()->id, 'mode_changed_at' => now()]);
        }
        $setting->save();

        return response()->json($this->settings($setting));
    }

    /** POST …/label-entry/run: within five minutes, by the scheduler. */
    public function run(string $companyId): JsonResponse
    {
        $setting = LabelEntrySetting::for($companyId);
        abort_if(! $setting->exists || $setting->mode === LabelEntrySetting::OFF, 422, 'It is switched off.');
        $setting->update(['run_requested_at' => now()]);

        return response()->json($this->settings($setting), 202);
    }

    /** PUT …/label-entry/clients/{id}: which DMS client a group is, and how its parcels go. */
    public function updateClient(Request $request, string $companyId, string $id): JsonResponse
    {
        $client = LabelClient::where('company_id', $companyId)->findOrFail($id);
        $vendors = LabelEntrySetting::for($companyId)->list('vendors');
        $data = $request->validate([
            'dms_vendor_id' => ['sometimes', 'nullable', Rule::in(array_map('strval', array_keys($vendors)))],
            'inside_by_packrs' => ['sometimes', 'boolean'],
            'outside_by_ncm' => ['sometimes', 'boolean'],
            'outside_delivery' => ['sometimes', 'nullable', Rule::in(array_keys(Verdict::DELIVERY))],
            'charge' => ['sometimes', 'nullable', 'integer', 'between:0,2000'],
            'by_hand' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('dms_vendor_id', $data)) {
            $data['dms_vendor_name'] = $vendors[$data['dms_vendor_id']] ?? null;
            $data += ['matched_by' => LabelClient::BY_PERSON, 'match_why' => null];
        }
        $client->update($data + ['changed_by' => $request->user()->id]);
        LabelEntryRunner::askAgain($client);

        return response()->json($this->client($client));
    }

    /** PUT …/label-entry/parcels/{id}: a person took care of it, or didn't after all. */
    public function handled(Request $request, string $companyId, string $id): JsonResponse
    {
        $done = $request->validate(['done' => ['required', 'boolean']])['done'];
        $parcel = LabelParcel::with('client')->where('company_id', $companyId)->findOrFail($id);
        abort_unless($parcel->state === ($done ? LabelParcel::STAFF : LabelParcel::DONE), 409, 'This one has changed meanwhile. Load the page again.');
        $parcel->update([
            'state' => $done ? LabelParcel::DONE : LabelParcel::STAFF,
            'handled_by' => $done ? $request->user()->id : null,
        ]);

        return response()->json($this->row($parcel, Company::findOrFail($companyId)));
    }

    /** How the labels it was sure of compare with what the office typed. */
    private function practice(string $companyId): array
    {
        $rows = LabelParcel::where('company_id', $companyId)->where('state', LabelParcel::WOULD)
            ->whereNotNull('compared')->where('posted_at', '>=', now()->subDays(self::DAYS))->get(['id', 'compared']);
        $found = $rows->filter(fn ($p) => $p->compared['found']);

        return [
            'checked' => $found->count(),
            'same' => $found->filter(fn ($p) => $p->compared['differs'] === [])->count(),
            'not_in_dms' => $rows->count() - $found->count(),
        ];
    }

    private function row(LabelParcel $p, Company $company): array
    {
        return [
            'id' => $p->id, 'state' => $p->state, 'reason' => $p->reason,
            'posted_at' => $p->posted_at->setTimezone($company->timezoneName())->format('Y-m-d H:i'),
            'group' => $p->client?->chat_name, 'client' => $p->client?->dms_vendor_name,
            'bag' => $p->bag, 'bags' => $p->photo?->labels,
            'customer_name' => $p->customer_name, 'phone' => $p->phone, 'second_phone' => $p->second_phone,
            'address' => $p->address, 'amount' => $p->amount ?? $p->reading()->amount,
            'side' => $p->side, 'town' => $p->town,
            'delivery' => array_search($p->delivery_type, Verdict::DELIVERY, true) ?: null,
            'package_number' => $p->package_number, 'compared' => $p->compared,
            'in_dms' => $p->inDms(),
        ];
    }

    private function client(LabelClient $c): array
    {
        return $c->only(['id', 'chat_name', 'dms_vendor_id', 'dms_vendor_name', 'inside_by_packrs', 'outside_by_ncm',
            'outside_delivery', 'charge', 'by_hand', 'matched_by', 'match_why', 'offers']);
    }

    private function settings(LabelEntrySetting $s): array
    {
        return [
            'mode' => $s->mode, 'branch_id' => $s->branch_id, 'from_location_id' => $s->from_location_id,
            'max_per_run' => $s->max_per_run, 'run_requested' => $s->run_requested_at !== null,
            'last_run_at' => $s->last_run_at?->toIso8601String(), 'last_run_note' => $s->last_run_note,
            'last_photo_at' => $s->last_photo_at?->toIso8601String(),
        ];
    }

    private function admin(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can switch this on or off.');
    }
}
