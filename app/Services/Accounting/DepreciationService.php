<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\DepreciationSchedule;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class DepreciationService
{
    public const SCALE = 4;

    public function __construct(private readonly PostingService $posting) {}

    /**
     * Generate a straight-line schedule from in_service_date across
     * useful_life_months, each entry on the last day of the month.
     * Last period absorbs rounding residue.
     */
    public function generateSchedule(FixedAsset $asset): void
    {
        DB::transaction(function () use ($asset) {
            // Clear any existing unposted schedule rows; posted ones remain immutable.
            DepreciationSchedule::where('asset_id', $asset->id)
                ->where('is_posted', false)
                ->delete();

            $start = CarbonImmutable::parse($asset->in_service_date ?: $asset->acquisition_date);
            $months = (int) $asset->useful_life_months;

            $cost = BigDecimal::of((string) $asset->acquisition_cost);
            $salvage = BigDecimal::of((string) $asset->salvage_value);
            $depreciable = $cost->minus($salvage);

            $perPeriod = $depreciable->dividedBy($months, self::SCALE, RoundingMode::HALF_UP);
            $running = $cost;
            $accumulated = BigDecimal::zero();
            $postedAmount = BigDecimal::zero();

            // Offset for already-posted rows so we schedule remaining from there.
            $postedCount = DepreciationSchedule::where('asset_id', $asset->id)
                ->where('is_posted', true)
                ->count();

            foreach (DepreciationSchedule::where('asset_id', $asset->id)->where('is_posted', true)->get() as $already) {
                $postedAmount = $postedAmount->plus((string) $already->amount);
            }
            $running = $cost->minus($postedAmount);
            $accumulated = $postedAmount;

            for ($i = $postedCount; $i < $months; $i++) {
                $scheduled = $start->copy()->addMonthsNoOverflow($i)->endOfMonth()->startOfDay();
                $remaining = $depreciable->minus($accumulated);

                $amount = ($i === $months - 1) ? $remaining : $perPeriod;
                if ($amount->isGreaterThan($remaining)) {
                    $amount = $remaining;
                }
                $amount = $amount->toScale(self::SCALE, RoundingMode::HALF_UP);
                if ($amount->isNegativeOrZero()) {
                    break;
                }

                $accumulated = $accumulated->plus($amount);
                $bookValueAfter = $cost->minus($accumulated);

                DepreciationSchedule::create([
                    'asset_id' => $asset->id,
                    'scheduled_date' => $scheduled->toDateString(),
                    'amount' => (string) $amount,
                    'book_value_after' => (string) $bookValueAfter->toScale(self::SCALE, RoundingMode::HALF_UP),
                    'is_posted' => false,
                ]);
            }
        });
    }

    /**
     * Post all schedule rows up to and including $asOf into journal entries.
     * Returns the number of schedules posted.
     */
    public function postDue(FixedAsset $asset, CarbonInterface $asOf, ?User $by = null): int
    {
        $asset->refresh();
        $company = $asset->company;

        $category = $asset->category_id ? FixedAssetCategory::find($asset->category_id) : null;
        $assetAccount = $this->resolveAccount($company, $category?->asset_account_id, '1510');
        $accumulated = $this->resolveAccount($company, $category?->accumulated_depreciation_account_id, '1520');
        $expense = $this->resolveAccount($company, $category?->depreciation_expense_account_id, '6800');

        if (! $assetAccount || ! $accumulated || ! $expense) {
            throw new \RuntimeException('Depreciation posting requires asset, accumulated depreciation, and expense accounts.');
        }

        $schedules = DepreciationSchedule::where('asset_id', $asset->id)
            ->where('is_posted', false)
            ->whereDate('scheduled_date', '<=', $asOf->toDateString())
            ->orderBy('scheduled_date')
            ->get();

        if ($schedules->isEmpty()) {
            return 0;
        }

        $count = 0;
        DB::transaction(function () use ($schedules, $expense, $accumulated, $company, $asset, $by, &$count) {
            foreach ($schedules as $schedule) {
                $amount = (string) $schedule->amount;
                $entry = $this->posting->post(
                    company: $company,
                    entryDate: CarbonImmutable::parse($schedule->scheduled_date),
                    currencyId: $company->base_currency_id,
                    exchangeRate: '1',
                    lines: [
                        new JournalLineDraft(accountId: $expense->id, debit: $amount, memo: "Depreciation — {$asset->code}"),
                        new JournalLineDraft(accountId: $accumulated->id, credit: $amount, memo: "Accum. depreciation — {$asset->code}"),
                    ],
                    memo: "Depreciation {$asset->code} {$schedule->scheduled_date->format('M Y')}",
                    sourceType: 'DepreciationSchedule',
                    sourceId: $schedule->id,
                    createdBy: $by,
                );

                $schedule->journal_entry_id = $entry->id;
                $schedule->is_posted = true;
                $schedule->posted_at = now();
                $schedule->save();

                $asset->accumulated_depreciation = (string) BigDecimal::of((string) $asset->accumulated_depreciation)->plus($amount);
                $asset->current_book_value = (string) BigDecimal::of((string) $asset->acquisition_cost)->minus((string) $asset->accumulated_depreciation);
                $asset->save();

                $count++;
            }
        });

        return $count;
    }

    public function dispose(FixedAsset $asset, CarbonInterface $date, string $proceeds, ?User $by = null): FixedAsset
    {
        if ($asset->disposed_at) {
            throw new \RuntimeException('Asset already disposed.');
        }

        $company = $asset->company;
        $category = $asset->category_id ? FixedAssetCategory::find($asset->category_id) : null;
        $assetAccount = $this->resolveAccount($company, $category?->asset_account_id, '1510');
        $accumulated = $this->resolveAccount($company, $category?->accumulated_depreciation_account_id, '1520');
        $cash = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('code', '1120')->firstOrFail();
        $gainAccount = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('code', '4900')->firstOrFail();
        $lossAccount = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('code', '7900')->firstOrFail();

        $bookValue = BigDecimal::of((string) $asset->current_book_value);
        $proceedsAmount = BigDecimal::of($proceeds);
        $gainOrLoss = $proceedsAmount->minus($bookValue);

        $lines = [
            new JournalLineDraft(accountId: $cash->id, debit: (string) $proceedsAmount->abs(), memo: "Disposal proceeds {$asset->code}"),
            new JournalLineDraft(accountId: $accumulated->id, debit: (string) $asset->accumulated_depreciation, memo: "Reverse accum. dep {$asset->code}"),
            new JournalLineDraft(accountId: $assetAccount->id, credit: (string) $asset->acquisition_cost, memo: "Remove asset {$asset->code}"),
        ];

        if ($gainOrLoss->isPositive()) {
            $lines[] = new JournalLineDraft(accountId: $gainAccount->id, credit: (string) $gainOrLoss, memo: 'Gain on disposal');
        } elseif ($gainOrLoss->isNegative()) {
            $lines[] = new JournalLineDraft(accountId: $lossAccount->id, debit: (string) $gainOrLoss->abs(), memo: 'Loss on disposal');
        }

        $entry = $this->posting->post(
            company: $company,
            entryDate: CarbonImmutable::parse($date),
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: $lines,
            memo: "Disposal of {$asset->code}",
            sourceType: 'AssetDisposal',
            sourceId: $asset->id,
            createdBy: $by,
        );

        $asset->disposed_at = now();
        $asset->disposal_proceeds = (string) $proceedsAmount;
        $asset->disposal_journal_entry_id = $entry->id;
        $asset->current_book_value = '0';
        $asset->save();

        return $asset;
    }

    private function resolveAccount(Company $company, ?int $preferredId, string $fallbackCode)
    {
        if ($preferredId) {
            return Account::withoutGlobalScope('company')->find($preferredId);
        }

        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('code', $fallbackCode)->first();
    }
}
