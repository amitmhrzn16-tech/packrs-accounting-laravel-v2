<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\Company;
use App\Models\DmsSyncConfig;
use App\Models\NewVendorRequest;
use App\Models\NewVendorSetting;
use App\Services\Dms\ScrapingDmsClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Takes the approved vendors one step further, a company at a time. */
class NewVendorRunner
{
    /** Minutes until the next try, after the first, second and third. */
    private const WAIT = [2, 10, 30];

    /** The DMS answers slowly; what is left waits for the next minute. */
    private const PER_RUN = 5;

    private const KEPT = 'What accounting had filled in already stays, its bank account too.';

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    /** @return list<string> a line for each vendor */
    public function work(): array
    {
        $done = [];
        foreach (NewVendorSetting::where('mode', '!=', VendorFlow::OFF)->get() as $setting) {
            // Never two at once: that is one of the things that keeps a vendor from being made twice.
            Cache::lock("new-vendors:{$setting->company_id}", 1800)->get(function () use ($setting, &$done) {
                $setting->update(['last_run_at' => now()]);
                $this->readChoices($setting);
                $due = NewVendorRequest::where('company_id', $setting->company_id)
                    ->whereIn('state', [NewVendorRequest::APPROVED, NewVendorRequest::TRYING])
                    ->where(fn ($q) => $q->whereNull('next_try_at')->orWhere('next_try_at', '<=', now()))
                    ->orderBy('created_at')->limit(self::PER_RUN)->get();
                foreach ($due as $request) {
                    $done[] = $this->one($request, $setting);
                }
                foreach ($this->kycDue($setting) as $request) {
                    $done[] = $this->kyc($request, $setting);
                }
            });
        }

        return $done;
    }

    /** The DMS's cities and branches, once a week and right after it is switched on. */
    private function readChoices(NewVendorSetting $setting): void
    {
        if ($setting->choices_read_at?->gt(now()->subWeek())) {
            return;
        }
        try {
            $setting->update(['choices' => $this->dms($setting->company, $setting)->choices(), 'choices_read_at' => now()]);
        } catch (NotReached|SaidNo) {
            // The next run asks again. Until then marketing shows what was read last.
        }
    }

    private function one(NewVendorRequest $request, NewVendorSetting $setting): string
    {
        $keep = fn (array $r) => $request->update(['state' => $r['state'], 'steps' => $r['steps']]);
        $r = $this->flow($request->company, $setting, $keep, true, $request->details ?? [])->work([
            'vendor' => $request->vendor, 'state' => $request->state, 'steps' => $request->steps ?? NewVendorRequest::freshSteps(),
        ]);
        $here = &$r['steps']['accounting'];
        if ($setting->mode === VendorFlow::LIVE && $here['state'] === 'linked' && $request->details
            && (new BooksVendors($request->company, $request->details))->fillBlanks((string) $here['ref']) && ! str_contains($here['note'], self::KEPT)) {
            $here['note'] = trim("{$here['note']} ".self::KEPT);
        }
        unset($here);
        $request->update([
            'state' => $r['state'], 'steps' => $r['steps'],
            'next_try_at' => $this->nextTry($r['state'], max($r['steps']['accounting']['tries'], $r['steps']['dms']['tries'])),
            'finished_at' => in_array($r['state'], [NewVendorRequest::DONE, NewVendorRequest::PRACTISED], true) ? now() : null,
        ]);

        return "{$request->marketing_ref}: {$r['state']}";
    }

    /** A KYC goes to the DMS once its vendor is there: it belongs to that user. */
    private function kycDue(NewVendorSetting $setting)
    {
        return NewVendorRequest::where('company_id', $setting->company_id)
            ->whereIn('state', $setting->mode === VendorFlow::LIVE ? [NewVendorRequest::DONE] : [NewVendorRequest::DONE, NewVendorRequest::PRACTISED])
            ->whereIn('kyc_state', [NewVendorRequest::APPROVED, NewVendorRequest::TRYING])
            ->where(fn ($q) => $q->whereNull('kyc_next_try_at')->orWhere('kyc_next_try_at', '<=', now()))
            ->orderBy('updated_at')->limit(self::PER_RUN)->get();
    }

    private function kyc(NewVendorRequest $request, NewVendorSetting $setting): string
    {
        $steps = $request->steps + NewVendorRequest::freshSteps(['kyc']);
        $keep = fn (array $r) => $request->update(['kyc_state' => $r['state'], 'steps' => ['kyc' => $r['steps']['kyc']] + $steps]);
        $place = new DmsKyc($this->panel, DmsSyncConfig::where('company_id', $request->company_id)->first(), $request->kyc ?? [], $steps['dms']['ref'] ?? null);
        $r = (new VendorFlow(['kyc' => $place], $keep, $setting->mode))->work([
            'vendor' => $request->vendor, 'state' => $request->kyc_state, 'steps' => ['kyc' => $steps['kyc']],
        ]);
        $keep($r);
        $request->update(['kyc_next_try_at' => $this->nextTry($r['state'], $r['steps']['kyc']['tries'])]);
        if ($r['state'] === NewVendorRequest::DONE) {
            $k = $request->kyc;
            (new BooksVendors($request->company))->fillBlanks((string) $steps['accounting']['ref'],
                ['pan_vat' => $k['pan'] ?? null, 'citizenship_number' => $k['document_type'] === 'citizenship' ? ($k['document_number'] ?? null) : null]);
            // The DMS has it now, so neither the picture nor the family's names stay here.
            Kyc::drop($k['file'] ?? null);
            $request->update(['kyc' => null]);
        }

        return "{$request->marketing_ref} KYC: {$r['state']}";
    }

    private function nextTry(string $state, int $tries): ?Carbon
    {
        return $state === NewVendorRequest::TRYING ? now()->addMinutes(self::WAIT[min($tries, count(self::WAIT)) - 1] ?? 2) : null;
    }

    public function flow(Company $company, NewVendorSetting $setting, ?callable $keep = null, bool $withDms = true, array $details = []): VendorFlow
    {
        return new VendorFlow(['accounting' => new BooksVendors($company, $details)] + ($withDms ? ['dms' => $this->dms($company, $setting)] : []),
            $keep ?? fn () => null, $setting->mode);
    }

    public function dms(Company $company, NewVendorSetting $setting): DmsUsers
    {
        return new DmsUsers($this->panel, DmsSyncConfig::where('company_id', $company->id)->first(), $setting->dms_messages);
    }
}
