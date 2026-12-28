<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NewVendorRequest;
use App\Models\NewVendorSetting;
use App\Services\Vendors\NewVendor\Kyc;
use App\Services\Vendors\NewVendor\NewVendor;
use App\Services\Vendors\NewVendor\NewVendorRunner;
use App\Services\Vendors\NewVendor\VendorFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What marketing asks about a new vendor: is it there already, please make it,
 * and how far is it. Nothing is made while answering; vendors:make-new does that.
 */
class MarketingNewVendorController extends Controller
{
    public function __construct(private readonly NewVendorRunner $runner) {}

    /** GET /api/marketing/new-vendors/setup */
    public function setup(): JsonResponse
    {
        $setting = NewVendorSetting::for($this->company()->id);

        return response()->json([
            'mode' => $setting->mode,
            'cities' => $setting->choices['cities'] ?? [],
            'branches' => $setting->choices['branches'] ?? [],
        ]);
    }

    /** POST …/check: changes nothing. The DMS is asked only when this is switched on. */
    public function check(Request $request): JsonResponse
    {
        $setting = NewVendorSetting::for($this->company()->id);
        $seen = $this->runner->flow($this->company(), $setting, null, $setting->mode !== VendorFlow::OFF)->look(NewVendor::from($this->vendor($request)));
        // Marketing needs to recognise the shop, not to read our records.
        $short = fn (array $all) => array_map(fn ($rows) => array_map(fn ($x) => ['name' => $x['name'], 'phone' => $x['phone']], $rows), $all);

        return response()->json(['wrong' => (object) $seen['wrong'], 'same' => (object) $short($seen['same']),
            'close' => (object) $short($seen['close']), 'unchecked' => (object) $seen['unchecked']]);
    }

    /** POST /api/marketing/new-vendors: one approved vendor. Handed in twice, it stays one. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'],
            'asked_by' => ['nullable', 'string', 'max:160'],
            'approved_by' => ['required', 'string', 'max:160'],
        ]);
        $typed = $this->vendor($request);
        abort_if(NewVendorSetting::for($this->company()->id)->mode === VendorFlow::OFF, 409, 'Making new vendors is switched off in accounting.');
        $wrong = NewVendor::from($typed)->problems();
        abort_if($wrong !== [], 422, implode(' ', $wrong));

        $made = NewVendorRequest::firstOrCreate(['company_id' => $this->company()->id, 'marketing_ref' => $data['ref']], [
            'vendor' => $typed, 'details' => $this->details($request), 'asked_by' => $data['asked_by'] ?? null, 'approved_by' => $data['approved_by'],
            'steps' => NewVendorRequest::freshSteps(),
        ]);

        return response()->json($made->forMarketing(), $made->wasRecentlyCreated ? 201 : 200);
    }

    public function show(string $ref): JsonResponse
    {
        return response()->json($this->find($ref)->forMarketing());
    }

    /**
     * POST …/{ref}/again: a person has looked at what stopped it, and may have
     * corrected the vendor. A step that is done stays done.
     */
    public function again(Request $request, string $ref): JsonResponse
    {
        // Not while the run is busy with it: it would write over this.
        $lock = Cache::lock("new-vendors:{$this->company()->id}", 10);
        abort_unless($lock->get(), 409, 'Accounting is working on new vendors just now. Try again in a minute.');
        try {
            return $this->startAgain($request, $this->find($ref));
        } finally {
            $lock->release();
        }
    }

    private function startAgain(Request $request, NewVendorRequest $row): JsonResponse
    {
        abort_if($row->state === NewVendorRequest::DONE, 409, 'This vendor is made already.');
        $typed = $this->vendor($request);
        $wrong = NewVendor::from($typed)->problems();
        abort_if($wrong !== [], 422, implode(' ', $wrong));
        $done = array_filter($row->steps ?? [], fn ($s) => in_array($s['state'], ['made', 'linked'], true));
        abort_if($done !== [] && NewVendor::from($typed)->key() !== NewVendor::from($row->vendor)->key(), 422,
            'The vendor is in accounting with the old number, so the number can\'t be changed here.');
        // One that was sent and not answered is kept too: the list is looked at before anything goes out again.
        $kept = array_filter($row->steps ?? [], fn ($s) => $s['state'] === 'sending');
        // A KYC that was only practised goes the whole way too.
        $kyc = $row->kyc_state === NewVendorRequest::PRACTISED ? ['kyc_state' => NewVendorRequest::APPROVED, 'kyc_next_try_at' => null] : [];
        $row->update($kyc + ['vendor' => $typed, 'details' => $this->details($request) ?? $row->details, 'state' => NewVendorRequest::APPROVED, 'next_try_at' => null, 'finished_at' => null,
            'steps' => array_merge(NewVendorRequest::freshSteps(), $done, $kept)]);

        return response()->json($row->forMarketing());
    }

    /** POST …/{ref}/kyc: the KYC an admin checked in marketing. It goes to the DMS after the vendor. */
    public function kyc(Request $request, string $ref): JsonResponse
    {
        abort_if(NewVendorSetting::for($this->company()->id)->mode === VendorFlow::OFF, 409, 'Making new vendors is switched off in accounting.');
        $row = $this->find($ref);
        $data = $request->validate(Kyc::rules());
        $lock = Cache::lock("new-vendors:{$this->company()->id}", 10);
        abort_unless($lock->get(), 409, 'Accounting is working on new vendors just now. Try again in a minute.');
        try {
            $row->refresh();
            // Handed in twice, it stays one.
            if ($row->kyc_state === NewVendorRequest::DONE) {
                return response()->json($row->forMarketing());
            }
            $file = Kyc::keep($request->file('document'), $row->id);
            if (($was = $row->kyc['file'] ?? null) !== $file) {
                Kyc::drop($was);
            }
            unset($data['document']);
            // One that was sent and not answered stays "sending": the list is looked at before anything goes out again.
            $sent = ($row->steps['kyc']['state'] ?? '') === 'sending' ? [] : NewVendorRequest::freshSteps(['kyc']);
            $row->update(['kyc' => $data + ['file' => $file], 'kyc_state' => NewVendorRequest::APPROVED, 'kyc_next_try_at' => null, 'steps' => $sent + ($row->steps ?? NewVendorRequest::freshSteps())]);
        } finally {
            $lock->release();
        }

        return response()->json($row->forMarketing());
    }

    /** PAN, COD days and bank, or null when none was typed. */
    private function details(Request $request): ?array
    {
        $text = ['nullable', 'string', 'max:100'];
        $data = $request->validate(['details' => ['nullable', 'array'], 'details.pan' => ['nullable', 'string', 'max:40'],
            'details.cod_days' => ['nullable', 'array', 'max:7'], 'details.cod_days.*' => ['in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday'],
            'details.bank' => ['nullable', 'array'], 'details.bank.name' => $text, 'details.bank.branch' => $text, 'details.bank.holder' => $text, 'details.bank.number' => ['nullable', 'string', 'max:50']]);

        return $data['details'] ?? null ?: null;
    }

    /** @return array<string, string> */
    private function vendor(Request $request): array
    {
        $text = fn (int $max) => ['nullable', 'string', "max:{$max}"];
        $data = $request->validate([
            'vendor' => ['required', 'array'], 'vendor.shop' => $text(160), 'vendor.firstName' => $text(80), 'vendor.lastName' => $text(80),
            'vendor.phone' => $text(40), 'vendor.email' => $text(160), 'vendor.city' => $text(80), 'vendor.branch' => $text(80),
            'vendor.address' => $text(255), 'vendor.kind' => $text(120), 'vendor.middleName' => $text(80), 'vendor.otherPhone' => $text(40), 'vendor.postalCode' => $text(20),
        ]);

        return array_map(fn ($v) => (string) $v, $data['vendor']);
    }

    private function find(string $ref): NewVendorRequest
    {
        return NewVendorRequest::where('company_id', $this->company()->id)->where('marketing_ref', $ref)->firstOrFail();
    }

    private function company(): Company
    {
        return app('currentCompany');
    }
}
