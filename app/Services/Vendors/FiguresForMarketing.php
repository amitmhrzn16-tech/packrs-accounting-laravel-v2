<?php

namespace App\Services\Vendors;

use App\Models\Company;
use App\Models\DmsVendorAccount;
use App\Models\Vendor;
use App\Models\VendorFigures;
use App\Models\VendorMessageSettings;
use App\Models\VendorParcel;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsVendorClient;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\VendorName;
use App\Services\VendorMessages\EveningCount;
use App\Support\PhoneNormalizer;
use RuntimeException;

/**
 * Every vendor's parcels and COD for the last month, for the marketing site.
 *
 * The DMS's COD report has one line per vendor, so all of them take a sign-in
 * and a few pages. It is read some times a day, and only while the marketing
 * site keeps asking. Reads only: nothing goes into the books or the DMS.
 */
class FiguresForMarketing
{
    public const DAYS_BACK = 30;

    private const READ_EVERY_HOURS = 6;

    private const TRY_AGAIN_MINUTES = 60;

    /** Marketing asks every hour. Two days of silence means it was switched off there. */
    private const FORGET_AFTER_DAYS = 2;

    public function __construct(private readonly GroupProblems $groups) {}

    /** @return array{read_at: ?string, from: ?string, to: ?string, problem: ?string, vendors: list<array<string, mixed>>, groups?: array<string, mixed>} */
    public function answer(Company $company, bool $problems = false): array
    {
        $kept = VendorFigures::updateOrCreate(['company_id' => $company->id], ['asked_at' => now()] + ($problems ? ['problems_asked_at' => now()] : []));

        return [
            'read_at' => $kept->read_at?->toIso8601String(),
            'from' => $kept->from_date?->toDateString(),
            'to' => $kept->to_date?->toDateString(),
            'problem' => $kept->problem,
            'vendors' => $kept->lines ?? [],
        ] + ($problems ? ['groups' => $this->groups->answer($kept)] : []);
    }

    public function isDue(VendorFigures $kept): bool
    {
        return $kept->asked_at->gt(now()->subDays(self::FORGET_AFTER_DAYS))
            && ($kept->read_at === null || $kept->read_at->lte(now()->subHours(self::READ_EVERY_HOURS)))
            && ($kept->tried_at === null || $kept->problem === null || $kept->tried_at->lte(now()->subMinutes(self::TRY_AGAIN_MINUTES)));
    }

    /** What was read before stays when this fails, with the reason beside it. */
    public function read(VendorFigures $kept): void
    {
        $kept->update(['tried_at' => now()]);
        try {
            $config = CashoutsFromInvoices::courierConfig($kept->company_id);
            $client = $config ? app(DmsClientFactory::class)->for($config) : null;
            if (! $client instanceof DmsVendorClient) {
                throw new RuntimeException('The DMS connection is not set up in accounting.');
            }
            $today = $kept->company->today()->toImmutable();
            $from = $today->subDays(self::DAYS_BACK)->toDateString();
            $rows = $client->fetchCodReport($config, $from, $today->toDateString())['rows'];
            if ($rows === []) {
                throw new RuntimeException('The DMS showed no vendors in its COD report.');
            }
            $kept->update(['lines' => $this->lines($kept->company_id, $rows), 'from_date' => $from, 'to_date' => $today->toDateString(), 'read_at' => now(), 'problem' => null]);
        } catch (\Throwable $e) {
            // Only our own sentences go to another system. The rest is for the log here.
            $kept->update(['problem' => $e instanceof RuntimeException && $e::class === RuntimeException::class ? mb_substr($e->getMessage(), 0, 500) : 'The DMS could not be read.']);
            report($e);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function lines(string $companyId, array $rows): array
    {
        $phones = $this->phones($companyId);
        $late = $this->late($companyId);
        $n = fn (array $r, string $k): float => (float) str_replace(',', '', (string) ($r[$k] ?? 0));

        return array_map(function (array $r) use ($phones, $late, $n) {
            $key = VendorName::key((string) $r['vendor_name']);

            return [
                'name' => VendorName::withoutBranch((string) $r['vendor_name']),
                'phone' => $phones[$key] ?? null,
                'last_parcel_on' => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($r['last_package_created_date'] ?? ''), $day) ? $day[0] : null,
                'parcels' => (int) $n($r, 'total_packages'),
                'cancelled' => (int) $n($r, 'total_cancelled_packages'),
                'on_the_way' => (int) $n($r, 'total_ongoing_packages'),
                // Null when nobody counts it: that is not the same as none.
                'late' => $late === null ? null : (int) ($late[$key] ?? 0),
                'cod_paid' => $n($r, 'total_release_cod_amount'),
                'cod_on_the_way' => $n($r, 'total_ongoing_cod_amount'),
                // Delivered, and not yet paid to the vendor: with an invoice or still without one.
                'cod_delivered' => round($n($r, 'total_ready_to_bill_amount') + $n($r, 'total_invoiced_amount'), 2),
                // Of those, the ones on no invoice yet.
                'cod_ready' => $n($r, 'total_ready_to_bill_amount'),
                'charges_due' => $n($r, 'total_pending_delivery_charges'),
            ];
        }, $rows);
    }

    /** @return array<string, string> a name two numbers share is left out: a guess would show one shop's money under another */
    public function phones(string $companyId): array
    {
        $dms = DmsVendorAccount::where('company_id', $companyId)->whereNotNull('phone')->get(['vendor_name', 'phone'])->map(fn ($v) => [$v->vendor_name, $v->phone]);
        $books = Vendor::where('company_id', $companyId)->whereNotNull('phone')->get(['name', 'phone'])->map(fn ($v) => [$v->name, $v->phone]);
        $by = fn ($rows) => $rows->map(fn ($r) => [VendorName::key($r[0]), PhoneNormalizer::canonical($r[1])])->filter(fn ($r) => $r[0] !== '' && $r[1] !== null)
            ->groupBy(0)->map(fn ($same) => $same->pluck(1)->unique())->filter(fn ($p) => $p->count() === 1)->map->first();

        return $by($dms)->all() + $by($books)->all();
    }

    /** @return ?array<string, int> parcels per vendor without a change for two days, from the evening count */
    private function late(string $companyId): ?array
    {
        $s = VendorMessageSettings::with('company')->where('company_id', $companyId)->first();
        $today = $s?->company->today()->toImmutable();
        // The count needs two days of its own before anything in it can be called late.
        if ($s?->counted_on === null || $s->count_first_on === null || $s->counted_on->lt($today->subDays(1)) || $s->count_first_on->gt($s->counted_on->toImmutable()->subDays(EveningCount::LATE_DAYS))) {
            return null;
        }

        return VendorParcel::where('company_id', $companyId)->where('is_open', true)
            ->whereDateUpTo('since', $s->counted_on->toImmutable()->subDays(EveningCount::LATE_DAYS)->toDateString())
            ->selectRaw('vendor_key, count(*) as n')->groupBy('vendor_key')->pluck('n', 'vendor_key')->all();
    }
}
