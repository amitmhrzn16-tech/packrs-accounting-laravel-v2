<?php

namespace App\Services\Accounting;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Applies a stock movement (signed qty) to an item, updates weighted-average
 * cost, and optionally posts a matching journal entry.
 *
 * Weighted-avg rule:
 *   newCost = (prevQty * prevCost + inboundQty * inboundCost) / (prevQty + inboundQty)
 *   — only updated on INBOUND movements.
 */
class StockMovementService
{
    public const SCALE = 4;

    public function __construct(private readonly PostingService $posting) {}

    /**
     * Inbound movement (purchase, initial stock, positive adjustment).
     */
    public function inbound(
        Company $company,
        Item $item,
        string $qty,
        string $unitCost,
        CarbonInterface $date,
        ?Warehouse $warehouse = null,
        ?string $memo = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?User $by = null,
        bool $postJournal = false,
    ): StockMovement {
        $q = BigDecimal::of($qty);
        if ($q->isNegativeOrZero()) {
            throw new \InvalidArgumentException('Inbound qty must be positive.');
        }
        return $this->apply($company, $item, $q, BigDecimal::of($unitCost), $date, $warehouse, $memo, $sourceType, $sourceId, $by, $postJournal);
    }

    /**
     * Outbound movement (sale, negative adjustment, shrinkage).
     * Unit cost is forced to the current weighted average.
     */
    public function outbound(
        Company $company,
        Item $item,
        string $qty,
        CarbonInterface $date,
        ?Warehouse $warehouse = null,
        ?string $memo = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?User $by = null,
        bool $postJournal = false,
    ): StockMovement {
        $q = BigDecimal::of($qty);
        if ($q->isNegativeOrZero()) {
            throw new \InvalidArgumentException('Outbound qty must be positive (pass absolute value).');
        }
        $item->refresh();
        $avg = BigDecimal::of((string) $item->current_avg_cost);
        return $this->apply($company, $item, $q->negated(), $avg, $date, $warehouse, $memo, $sourceType, $sourceId, $by, $postJournal);
    }

    private function apply(
        Company $company,
        Item $item,
        BigDecimal $qtyDelta,
        BigDecimal $unitCost,
        CarbonInterface $date,
        ?Warehouse $warehouse,
        ?string $memo,
        ?string $sourceType,
        ?int $sourceId,
        ?User $by,
        bool $postJournal,
    ): StockMovement {
        return DB::transaction(function () use ($company, $item, $qtyDelta, $unitCost, $date, $warehouse, $memo, $sourceType, $sourceId, $by, $postJournal) {
            // Lock the item row for the duration of the transaction to serialise movements.
            $locked = Item::withoutGlobalScope('company')->where('id', $item->id)->lockForUpdate()->firstOrFail();
            $prevQty = BigDecimal::of((string) $locked->current_stock);
            $prevAvg = BigDecimal::of((string) $locked->current_avg_cost);

            $newQty = $prevQty->plus($qtyDelta);

            if ($qtyDelta->isPositive()) {
                if ($prevQty->plus($qtyDelta)->isZero()) {
                    $newAvg = BigDecimal::zero();
                } else {
                    $newAvg = $prevQty->multipliedBy($prevAvg)
                        ->plus($qtyDelta->multipliedBy($unitCost))
                        ->dividedBy($prevQty->plus($qtyDelta), self::SCALE, RoundingMode::HALF_UP);
                }
            } else {
                // Outbound doesn't change unit cost.
                $newAvg = $prevAvg;
                if ($newQty->isNegative()) {
                    throw new PostingException('Insufficient stock: on-hand ' . $prevQty . ', requested ' . $qtyDelta->abs() . '.');
                }
            }

            $lineValue = $qtyDelta->multipliedBy($unitCost)->toScale(self::SCALE, RoundingMode::HALF_UP);

            $movement = StockMovement::create([
                'company_id' => $company->id,
                'item_id' => $locked->id,
                'warehouse_id' => $warehouse?->id,
                'movement_date' => $date->toDateString(),
                'qty' => (string) $qtyDelta,
                'unit_cost' => (string) $unitCost,
                'line_value' => (string) $lineValue,
                'running_qty' => (string) $newQty,
                'running_avg_cost' => (string) $newAvg,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'memo' => $memo,
                'created_by' => $by?->id,
            ]);

            $locked->current_stock = (string) $newQty;
            $locked->current_avg_cost = (string) $newAvg;
            $locked->save();

            if ($postJournal && $locked->isInventory()) {
                // null when there's nothing to post (no inventory account
                // configured, or a zero-value movement) — assigning it blindly
                // used to write journal_entry_id = 0 and trip the FK.
                $entryId = $this->postStockJournal($company, $locked, $movement, $qtyDelta, $unitCost, $date, $by);
                if ($entryId !== null) {
                    $movement->journal_entry_id = $entryId;
                    $movement->save();
                }
            }

            return $movement;
        });
    }

    /**
     * Inventory asset journal posting.
     *  Inbound : DR Inventory / CR ... (caller handles the credit side through a bill)
     *     When called from stand-alone adjustment: DR Inventory / CR Adjustment Expense
     *  Outbound: DR COGS / CR Inventory
     */
    private function postStockJournal(
        Company $company,
        Item $item,
        StockMovement $movement,
        BigDecimal $qtyDelta,
        BigDecimal $unitCost,
        CarbonInterface $date,
        ?User $by,
    ): ?int {
        $inventory = $item->inventory_account_id
            ? Account::withoutGlobalScope('company')->find($item->inventory_account_id)
            : Account::withoutGlobalScope('company')->where('company_id', $company->id)->where('code', '1170')->first();

        if (! $inventory) {
            return null; // no inventory account configured; skip JE
        }

        $cogs = $item->cogs_account_id
            ? Account::withoutGlobalScope('company')->find($item->cogs_account_id)
            : Account::withoutGlobalScope('company')->where('company_id', $company->id)->where('code', '5000')->first();

        $misc = Account::withoutGlobalScope('company')->where('company_id', $company->id)->where('code', '6900')->first();

        $amount = $qtyDelta->multipliedBy($unitCost)->abs()->toScale(self::SCALE, RoundingMode::HALF_UP);
        if ($amount->isZero()) {
            return null;
        }

        $entry = $qtyDelta->isPositive()
            ? $this->posting->post(
                company: $company,
                entryDate: $date,
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: [
                    new JournalLineDraft(accountId: $inventory->id, debit: (string) $amount, memo: "Stock inbound: {$item->code}"),
                    new JournalLineDraft(accountId: ($misc?->id ?? $inventory->id), credit: (string) $amount, memo: 'Stock adjustment'),
                ],
                memo: "Stock inbound for {$item->code}",
                sourceType: 'StockMovement',
                sourceId: $movement->id,
                createdBy: $by,
            )
            : $this->posting->post(
                company: $company,
                entryDate: $date,
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: [
                    new JournalLineDraft(accountId: ($cogs?->id ?? $inventory->id), debit: (string) $amount, memo: "COGS: {$item->code}"),
                    new JournalLineDraft(accountId: $inventory->id, credit: (string) $amount, memo: "Stock outbound: {$item->code}"),
                ],
                memo: "Stock outbound / COGS for {$item->code}",
                sourceType: 'StockMovement',
                sourceId: $movement->id,
                createdBy: $by,
            );

        return $entry->id;
    }
}
