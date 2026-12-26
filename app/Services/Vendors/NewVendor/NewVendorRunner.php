<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\Company;
use App\Models\DmsSyncConfig;
use App\Models\NewVendorRequest;
use App\Models\NewVendorSetting;
use App\Services\Dms\ScrapingDmsClient;
use Illuminate\Support\Facades\Cache;

/** Takes the approved vendors one step further, a company at a time. */
class NewVendorRunner
{
    /** Minutes until the next try, after the first, second and third. */
    private const WAIT = [2, 10, 30];

    /** The DMS answers slowly; what is left waits for the next minute. */
    private const PER_RUN = 5;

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
        $r = $this->flow($request->company, $setting, $keep)->work([
            'vendor' => $request->vendor, 'state' => $request->state, 'steps' => $request->steps ?? NewVendorRequest::freshSteps(),
        ]);
        $tries = max(array_column($r['steps'], 'tries'));
        $request->update([
            'state' => $r['state'], 'steps' => $r['steps'],
            'next_try_at' => $r['state'] === NewVendorRequest::TRYING ? now()->addMinutes(self::WAIT[min($tries, count(self::WAIT)) - 1] ?? 2) : null,
            'finished_at' => in_array($r['state'], [NewVendorRequest::DONE, NewVendorRequest::PRACTISED], true) ? now() : null,
        ]);

        return "{$request->marketing_ref}: {$r['state']}";
    }

    public function flow(Company $company, NewVendorSetting $setting, ?callable $keep = null, bool $withDms = true): VendorFlow
    {
        return new VendorFlow(['accounting' => new BooksVendors($company)] + ($withDms ? ['dms' => $this->dms($company, $setting)] : []),
            $keep ?? fn () => null, $setting->mode);
    }

    public function dms(Company $company, NewVendorSetting $setting): DmsUsers
    {
        return new DmsUsers($this->panel, DmsSyncConfig::where('company_id', $company->id)->first(), $setting->dms_messages);
    }
}
