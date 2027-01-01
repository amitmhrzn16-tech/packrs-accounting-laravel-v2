<?php

namespace App\Services\Dms;

use App\Models\Company;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\JournalEntry;
use App\Services\Accounting\CodClearingAccounts;
use App\Services\Accounting\JournalLineDraft;
use App\Services\Accounting\PostingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One row per rider per day: COD the DMS says they delivered, against what they
 * handed in, and, when the company has switched it on, a draft journal entry.
 *
 * ─── THE ENTRY ──────────────────────────────────────────────────────────────
 * For the COD a rider delivered that day:
 *
 *     DR  COD Held by Riders      (the rider holds the customer's cash)
 *     CR  COD Payable to Vendors  (the money is owed onward to the vendor)
 *
 * The rider handing the cash in is the other half, posted from the approved
 * daily cash row ({@see \App\Services\Accounting\BackfillService}): cash or
 * Fonepay up, COD Held by Riders down. What is left on COD Held by Riders for a
 * rider is cash still with that rider.
 *
 * ─── WHAT THE SYNC MAY AND MAY NOT CHANGE ──────────────────────────────────
 *  - Entries are created as drafts. A draft changes no balance until a person
 *    with general-ledger approval posts it from the journal page.
 *  - A draft whose amount the DMS has since changed is redrafted.
 *  - A posted entry is never changed or deleted. If the DMS later says a
 *    different amount, the settlement is marked `needs_review` with the new
 *    figure, for a person to correct with a new entry.
 * ────────────────────────────────────────────────────────────────────────────
 */
class RiderSettlementService
{
    /** Amounts within this count as equal. */
    private const TOLERANCE = 0.01;

    public const SOURCE_TYPE = 'DmsRiderSettlement';

    public function __construct(
        private readonly PostingService $posting,
        private readonly CodClearingAccounts $accounts,
    ) {}

    /** Rebuild every rider's settlement for one day. Returns rows written. */
    public function rebuild(DmsSyncConfig $config, string $date): int
    {
        // A vendor shop's connection has no riders of its own to settle.
        if ($config->isVendorSide()) {
            return 0;
        }

        $matcher = RiderStaffMatcher::forCompany($config->company_id);

        // Each DMS name resolved to a staff member now, not when its parcels
        // were stored: a link set since, or a staff record renamed, applies to
        // every day it is rebuilt for. The parcels are brought up to date too.
        // The rider's cash only. Cancelled, Online Pay and the parcels still
        // out (Postponed and the rest) are shown on the page apart, and are
        // not money the rider owes. Rows from before the groups read null and
        // were delivered parcels.
        $assignments = DmsRiderAssignment::where('company_id', $config->company_id)
            ->whereDateOn('assigned_date', $date)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', RiderCodGroup::CASH))
            ->get();

        foreach ($assignments->groupBy('rider_key') as $rows) {
            $staffId = $matcher->staffIdFor($rows->first()->rider_name);
            $stale = $rows->filter(fn ($a) => $a->staff_id !== $staffId);
            if ($stale->isNotEmpty()) {
                DmsRiderAssignment::whereIn('id', $stale->pluck('id'))->update(['staff_id' => $staffId]);
                $stale->each(fn ($a) => $a->staff_id = $staffId);
            }
        }

        // One settlement per person. Two DMS spellings that are the same staff
        // member are one day's work and one handover; counting the handover
        // against each would show the money twice. Keyed by the first DMS
        // spelling, so the page can still find the parcels.
        $groups = $assignments
            ->groupBy(fn ($a) => $a->staff_id ? 'staff:'.$a->staff_id : 'name:'.$a->rider_key)
            ->map(fn ($rows) => $rows->sortBy('rider_key')->values());

        $existing = DmsRiderSettlement::where('company_id', $config->company_id)
            ->whereDateOn('date', $date)
            ->get()
            ->keyBy('rider_key');

        $written = 0;
        $keysWritten = [];
        $staffCovered = [];

        foreach ($groups as $rows) {
            $key = (string) $rows->first()->rider_key;
            $staffId = $rows->first()->staff_id;

            $this->write($config, $date, $key, $rows->all(), $existing->get($key), null, $staffId, true);
            $keysWritten[] = $key;
            if ($staffId) {
                $staffCovered[] = (string) $staffId;
            }
            $written++;
        }

        // A settlement for the day with no parcels behind it any more.
        foreach ($existing as $key => $settlement) {
            if (in_array((string) $key, $keysWritten, true)) {
                continue;
            }

            // Its person is already settled under another spelling: a row
            // left over from before the names were matched. Removed when
            // nothing was posted from it, so the handover is not shown twice.
            if ($settlement->staff_id && in_array((string) $settlement->staff_id, $staffCovered, true)) {
                if ($settlement->journal_entry_id === null) {
                    $settlement->delete();
                    continue;
                }
            }

            // Otherwise rebuilt to zero, not deleted, so a posted entry stays
            // traceable, and a cash-only day stays visible.
            $this->write($config, $date, (string) $key, [], $settlement);
            if ($settlement->staff_id) {
                $staffCovered[] = (string) $settlement->staff_id;
            }
            $written++;
        }

        // A rider who handed money in and has no parcel from the DMS that day
        // is a difference too, and the most telling one: cash with no
        // delivery behind it, or deliveries the DMS put against another name.
        $collections = DailyCollection::where('company_id', $config->company_id)
            ->whereDateOn('date', $date)
            ->where('status', '!=', 'rejected')
            ->with('staff:id,name')
            ->get();

        foreach ($collections->groupBy('staff_id') as $staffId => $rows) {
            $name = $rows->first()->staff?->name;
            if ($name === null || in_array((string) $staffId, $staffCovered, true)) {
                continue;
            }

            $key = DmsRiderAssignmentSyncService::riderKey($name);
            if ($key === '' || $existing->has($key) || in_array($key, $keysWritten, true)) {
                continue;
            }

            $this->write($config, $date, $key, [], null, $name, (string) $staffId);
            $staffCovered[] = (string) $staffId;
            $written++;
        }

        return $written;
    }

    /** @param DmsRiderAssignment[] $rows */
    private function write(
        DmsSyncConfig $config,
        string $date,
        string $key,
        array $rows,
        ?DmsRiderSettlement $settlement,
        ?string $fallbackName = null,
        ?string $fallbackStaffId = null,
        bool $staffResolved = false,
    ): void {
        $first = $rows[0] ?? null;
        $riderName = $first?->rider_name ?? $settlement?->rider_name ?? $fallbackName ?? $key;
        // When the caller resolved the person, its answer stands, null
        // included: an old staff id on the settlement must not outlive a
        // name that no longer matches anyone.
        $staffId = $staffResolved
            ? $fallbackStaffId
            : ($first?->staff_id ?? $settlement?->staff_id ?? $fallbackStaffId);

        $delivered = array_values(array_filter(
            $rows,
            fn (DmsRiderAssignment $a) => $a->is_delivered
                && $a->delivery_date !== null
                && $a->delivery_date->toDateString() === $date,
        ));

        $deliveredCod = round(array_sum(array_map(fn ($a) => (float) $a->cod_amount, $delivered)), 2);

        [$collectionId, $cash, $fonepay] = $this->handedIn($config->company_id, $staffId, $date);
        $handed = round($cash + $fonepay, 2);
        $difference = round($handed - $deliveredCod, 2);

        $status = match (true) {
            $staffId === null => DmsRiderSettlement::STATUS_UNKNOWN_RIDER,
            $collectionId === null && $deliveredCod > 0 => DmsRiderSettlement::STATUS_NOT_HANDED_IN,
            abs($difference) < self::TOLERANCE => DmsRiderSettlement::STATUS_MATCHED,
            $difference < 0 => DmsRiderSettlement::STATUS_SHORT,
            default => DmsRiderSettlement::STATUS_OVER,
        };

        DB::transaction(function () use ($config, $date, $key, $riderName, $staffId, $rows, $delivered, $deliveredCod, $collectionId, $cash, $fonepay, $handed, $difference, $status, $settlement) {
            $settlement ??= new DmsRiderSettlement([
                'company_id' => $config->company_id,
                'date' => $date,
                'rider_key' => $key,
            ]);

            $settlement->fill([
                'rider_name' => $riderName,
                'staff_id' => $staffId,
                'assigned_count' => count($rows),
                'delivered_count' => count($delivered),
                'delivered_cod' => $deliveredCod,
                'daily_collection_id' => $collectionId,
                'handed_cash' => round($cash, 2),
                'handed_fonepay' => round($fonepay, 2),
                'handed_total' => $handed,
                'difference' => $difference,
                'status' => $status,
            ]);
            $settlement->save();

            $this->post($config, $settlement);
        });
    }

    /**
     * What the rider handed in that day, from their daily collection.
     *
     * A rejected collection is not money handed in. A pending one is counted,
     * because the rider has already given the cash to the office.
     *
     * @return array{0: ?string, 1: float, 2: float}
     */
    private function handedIn(string $companyId, ?string $staffId, string $date): array
    {
        if ($staffId === null) {
            return [null, 0.0, 0.0];
        }

        $collections = DailyCollection::where('company_id', $companyId)
            ->where('staff_id', $staffId)
            ->whereDateOn('date', $date)
            ->where('status', '!=', 'rejected')
            ->get();

        if ($collections->isEmpty()) {
            return [null, 0.0, 0.0];
        }

        return [
            $collections->first()->id,
            (float) $collections->sum(fn ($c) => (float) $c->cash_in),
            (float) $collections->sum(fn ($c) => (float) $c->fonepay_in),
        ];
    }

    // ── The ledger ──────────────────────────────────────────────────────────

    private function post(DmsSyncConfig $config, DmsRiderSettlement $settlement): void
    {
        $entry = $settlement->journal_entry_id
            ? JournalEntry::withoutGlobalScope('company')->find($settlement->journal_entry_id)
            : null;

        $amount = (float) $settlement->delivered_cod;

        // A posted entry belongs to the person who posted it.
        if ($entry && ($entry->is_posted || $entry->is_reversed)) {
            $posted = (float) $settlement->posted_amount;
            $changed = $entry->is_reversed || abs($posted - $amount) >= self::TOLERANCE;

            $settlement->forceFill([
                'posting_status' => $changed
                    ? DmsRiderSettlement::POSTING_NEEDS_REVIEW
                    : DmsRiderSettlement::POSTING_POSTED,
                'posting_note' => $changed
                    ? sprintf(
                        'Entry %s was posted for Rs %s. The DMS now shows Rs %s delivered. Correct it with a new entry; the sync does not change a posted one.',
                        $entry->entry_no,
                        number_format($posted, 2),
                        number_format($amount, 2),
                    )
                    : null,
            ])->save();

            return;
        }

        $onlyLooked = $config->riders_counted_from !== null && $settlement->date->lt($config->riders_counted_from);
        if (! $config->post_rider_settlements || $onlyLooked) {
            // Switched off, or a past day read only to be looked at. A draft made while it was on is left for a person
            // to post or delete; nothing new is drafted.
            if (! $entry) {
                $settlement->forceFill([
                    'posting_status' => DmsRiderSettlement::POSTING_OFF,
                    'journal_entry_id' => null,
                ])->save();
            }

            return;
        }

        // Same amount as the waiting draft: nothing to do.
        if ($entry && abs((float) $settlement->posted_amount - $amount) < self::TOLERANCE) {
            $settlement->forceFill(['posting_status' => DmsRiderSettlement::POSTING_DRAFT])->save();

            return;
        }

        // The draft is out of date, or there is none. Drafts are not in the
        // ledger, so replacing one changes no balance.
        // Soft-deleted, so the replaced draft stays traceable.
        if ($entry) {
            $entry->delete();
        }

        if ($amount < self::TOLERANCE) {
            $settlement->forceFill([
                'journal_entry_id' => null,
                'posted_amount' => null,
                'posting_status' => DmsRiderSettlement::POSTING_OFF,
                'posting_note' => null,
            ])->save();

            return;
        }

        $company = Company::find($config->company_id);

        try {
            $memo = sprintf(
                'COD with %s — %d parcel(s) delivered on %s',
                $settlement->rider_name,
                $settlement->delivered_count,
                $settlement->date->toDateString(),
            );

            $draft = $this->posting->draft(
                company: $company,
                entryDate: CarbonImmutable::parse($settlement->date->toDateString()),
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: [
                    new JournalLineDraft(
                        accountId: $this->accounts->heldByRiders($company)->id,
                        debit: number_format($amount, 2, '.', ''),
                        memo: $memo,
                        analyticTags: ['rider' => $settlement->rider_name, 'staff_id' => $settlement->staff_id],
                    ),
                    new JournalLineDraft(
                        accountId: $this->accounts->payableToVendors($company)->id,
                        credit: number_format($amount, 2, '.', ''),
                        memo: $memo,
                    ),
                ],
                memo: $memo,
                sourceType: self::SOURCE_TYPE,
                sourceId: self::sourceId($settlement->id),
                createdBy: $company->creator,
            );

            $settlement->forceFill([
                'journal_entry_id' => $draft->id,
                'posted_amount' => $amount,
                'posting_status' => DmsRiderSettlement::POSTING_DRAFT,
                'posting_note' => null,
            ])->save();
        } catch (\Throwable $e) {
            $settlement->forceFill([
                'journal_entry_id' => null,
                'posted_amount' => null,
                'posting_status' => DmsRiderSettlement::POSTING_ERROR,
                'posting_note' => 'Could not draft the entry: '.$e->getMessage(),
            ])->save();
        }
    }

    /**
     * journal_entries.source_id is a number and settlements are keyed by UUID,
     * so the link is a stable number derived from the UUID, as BackfillService
     * does for its rows.
     */
    public static function sourceId(string $uuid): int
    {
        return (int) hexdec(substr(hash('sha256', $uuid), 0, 15));
    }
}
