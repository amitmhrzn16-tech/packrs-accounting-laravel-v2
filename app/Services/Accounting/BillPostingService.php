<?php

namespace App\Services\Accounting;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Company;
use App\Models\TaxRate;
use App\Models\TaxTransaction;
use App\Models\User;
use App\Models\Vendor;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Creates + posts vendor bills. Posting rule:
 *   DR Expense (per line) + VAT Input (if taxed)
 *   CR Accounts Payable (gross total)
 */
class BillPostingService
{
    public const SCALE = 4;

    public function __construct(private readonly PostingService $posting) {}

    /**
     * @param array<int, array{description:string, qty:string, unit_price:string,
     *   discount_percent?:string, tax_rate_id?:int|null, expense_account_id:int,
     *   item_id?:int|null}> $lines
     */
    public function createBill(
        Company $company,
        Vendor $vendor,
        CarbonInterface $billDate,
        array $lines,
        int $currencyId,
        string $exchangeRate = '1',
        ?CarbonInterface $dueDate = null,
        ?string $vendorBillNo = null,
        ?string $memo = null,
        bool $post = false,
        ?User $by = null,
    ): Bill {
        if (count($lines) === 0) {
            throw new \InvalidArgumentException('Bill must have at least one line.');
        }

        return DB::transaction(function () use ($company, $vendor, $billDate, $lines, $currencyId, $exchangeRate, $dueDate, $vendorBillNo, $memo, $post, $by) {
            $billNo = $this->nextBillNo($company, $billDate);

            $bill = Bill::create([
                'company_id' => $company->id,
                'vendor_id' => $vendor->id,
                'bill_no' => $billNo,
                'vendor_bill_no' => $vendorBillNo,
                'bill_date' => $billDate->toDateString(),
                'due_date' => $dueDate?->toDateString(),
                'status' => 'draft',
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'pan_of_vendor' => $vendor->pan_vat,
                'memo' => $memo,
                'created_by' => $by?->id,
            ]);

            $totals = $this->persistLines($bill, $lines);
            $bill->subtotal = (string) $totals['subtotal'];
            $bill->discount_total = (string) $totals['discount'];
            $bill->tax_total = (string) $totals['tax'];
            $bill->total = (string) $totals['total'];
            $bill->balance = (string) $totals['total'];
            $bill->save();

            if ($post) {
                $this->post($bill, $by);
            }

            return $bill->fresh(['lines', 'vendor']);
        });
    }

    public function post(Bill $bill, ?User $by = null): Bill
    {
        if ($bill->journal_entry_id) {
            return $bill;
        }

        $bill->load('lines', 'company', 'vendor');
        $company = $bill->company;

        $apAccount = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)->where('code', '2110')->firstOrFail();

        $total = BigDecimal::of((string) $bill->total);

        $jeLines = [];

        // DR expense per line (net of tax).
        foreach ($bill->lines as $line) {
            $amount = BigDecimal::of((string) $line->line_subtotal);
            if ($amount->isZero()) {
                continue;
            }
            $jeLines[] = new JournalLineDraft(
                accountId: $line->expense_account_id,
                debit: (string) $amount,
                memo: $line->description,
            );
        }

        // DR VAT input (grouped by receivable account).
        $taxByAccount = [];
        $taxDetails = [];
        foreach ($bill->lines as $line) {
            if (! $line->tax_rate_id || BigDecimal::of((string) $line->tax_amount)->isZero()) {
                continue;
            }
            $rate = TaxRate::withoutGlobalScope('company')->find($line->tax_rate_id);
            if (! $rate || ! $rate->receivable_account_id) {
                continue;
            }
            $acc = $rate->receivable_account_id;
            $taxByAccount[$acc] = ($taxByAccount[$acc] ?? BigDecimal::zero())->plus((string) $line->tax_amount);
            $taxDetails[] = [
                'rate' => $rate, 'line' => $line,
                'tax_amount' => $line->tax_amount, 'base_amount' => $line->line_subtotal,
            ];
        }
        foreach ($taxByAccount as $accountId => $taxAmt) {
            $jeLines[] = new JournalLineDraft(accountId: $accountId, debit: (string) $taxAmt, memo: 'VAT input');
        }

        // CR AP for total.
        $jeLines[] = new JournalLineDraft(accountId: $apAccount->id, credit: (string) $total, memo: "Bill {$bill->bill_no}");

        $entry = $this->posting->post(
            company: $company,
            entryDate: CarbonImmutable::parse($bill->bill_date),
            currencyId: $bill->currency_id,
            exchangeRate: (string) $bill->exchange_rate,
            lines: $jeLines,
            memo: "Bill {$bill->bill_no} — {$bill->vendor->name}",
            sourceType: 'Bill',
            sourceId: $bill->id,
            createdBy: $by,
        );

        foreach ($taxDetails as $td) {
            TaxTransaction::create([
                'company_id' => $company->id,
                'journal_entry_id' => $entry->id,
                'tax_rate_id' => $td['rate']->id,
                'direction' => 'input',
                'base_amount' => (string) $td['base_amount'],
                'tax_amount' => (string) $td['tax_amount'],
                'tax_date' => $bill->bill_date,
                'source_type' => 'Bill',
                'source_id' => $bill->id,
            ]);
        }

        $bill->journal_entry_id = $entry->id;
        $bill->status = 'open';
        $bill->save();

        return $bill;
    }

    public function void(Bill $bill, string $reason, ?User $by = null): Bill
    {
        if ($bill->status === 'void') {
            return $bill;
        }
        if ((float) $bill->paid_total > 0) {
            throw new PostingException('Cannot void a bill with payments applied.');
        }

        DB::transaction(function () use ($bill, $reason, $by) {
            if ($bill->journal_entry_id) {
                $entry = $bill->entry;
                if ($entry && $entry->is_posted && ! $entry->is_reversed) {
                    $this->posting->reverse($entry, CarbonImmutable::now(), 'Bill void: ' . $reason, $by);
                }
            }
            $bill->status = 'void';
            $bill->voided_at = now();
            $bill->void_reason = $reason;
            $bill->save();
        });

        return $bill;
    }

    /**
     * @return array{subtotal: BigDecimal, discount: BigDecimal, tax: BigDecimal, total: BigDecimal}
     */
    private function persistLines(Bill $bill, array $lines): array
    {
        $subtotal = BigDecimal::zero();
        $discount = BigDecimal::zero();
        $tax = BigDecimal::zero();
        $total = BigDecimal::zero();

        $rateCache = [];

        foreach ($lines as $i => $line) {
            $qty = BigDecimal::of((string) ($line['qty'] ?? '1'));
            $price = BigDecimal::of((string) ($line['unit_price'] ?? '0'));
            $discountPct = BigDecimal::of((string) ($line['discount_percent'] ?? '0'));

            $gross = $qty->multipliedBy($price);
            $discountAmount = $gross->multipliedBy($discountPct)->dividedBy(100, self::SCALE, RoundingMode::HALF_UP);
            $net = $gross->minus($discountAmount)->toScale(self::SCALE, RoundingMode::HALF_UP);

            $taxAmount = BigDecimal::zero();
            $taxRateId = $line['tax_rate_id'] ?? null;
            if ($taxRateId) {
                $rate = $rateCache[$taxRateId] ??= TaxRate::withoutGlobalScope('company')->find($taxRateId);
                if ($rate && ! BigDecimal::of((string) $rate->rate)->isZero()) {
                    $taxAmount = $net->multipliedBy((string) $rate->rate)->dividedBy(100, self::SCALE, RoundingMode::HALF_UP);
                }
            }

            $lineTotal = $net->plus($taxAmount)->toScale(self::SCALE, RoundingMode::HALF_UP);

            BillLine::create([
                'bill_id' => $bill->id,
                'line_no' => $i + 1,
                'item_id' => $line['item_id'] ?? null,
                'description' => (string) $line['description'],
                'qty' => (string) $qty,
                'unit_price' => (string) $price,
                'discount_percent' => (string) $discountPct,
                'discount_amount' => (string) $discountAmount,
                'tax_rate_id' => $taxRateId,
                'tax_amount' => (string) $taxAmount,
                'line_subtotal' => (string) $net,
                'line_total' => (string) $lineTotal,
                'expense_account_id' => (int) $line['expense_account_id'],
            ]);

            $subtotal = $subtotal->plus($net);
            $discount = $discount->plus($discountAmount);
            $tax = $tax->plus($taxAmount);
            $total = $total->plus($lineTotal);
        }

        return [
            'subtotal' => $subtotal->toScale(self::SCALE, RoundingMode::HALF_UP),
            'discount' => $discount->toScale(self::SCALE, RoundingMode::HALF_UP),
            'tax' => $tax->toScale(self::SCALE, RoundingMode::HALF_UP),
            'total' => $total->toScale(self::SCALE, RoundingMode::HALF_UP),
        ];
    }

    private function nextBillNo(Company $company, CarbonInterface $billDate): string
    {
        $year = CarbonImmutable::parse($billDate)->year;
        $pattern = "BILL-{$year}-%";
        $latest = Bill::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('bill_no', 'like', $pattern)
            ->orderByDesc('id')
            ->value('bill_no');
        $next = 1;
        if ($latest) {
            $parts = explode('-', $latest);
            $next = ((int) end($parts)) + 1;
        }
        return sprintf('BILL-%s-%05d', $year, $next);
    }
}
