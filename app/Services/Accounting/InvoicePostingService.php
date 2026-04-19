<?php

namespace App\Services\Accounting;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\TaxRate;
use App\Models\TaxTransaction;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Creates invoices + lines, computes totals, and (when posted) writes the
 * balanced journal entry: DR AR (total) / CR Revenue (per line) / CR VAT
 * Output (if applicable).
 */
class InvoicePostingService
{
    public const SCALE = 4;

    public function __construct(
        private readonly PostingService $posting,
        private readonly EntryNumberGenerator $entryNumbers,
    ) {}

    /**
     * @param array<int, array{description:string, qty:string, unit_price:string,
     *   discount_percent?:string, tax_rate_id?:int|null, revenue_account_id:int,
     *   item_id?:int|null}> $lines
     */
    public function createInvoice(
        Company $company,
        Customer $customer,
        CarbonInterface $issueDate,
        array $lines,
        int $currencyId,
        string $exchangeRate = '1',
        ?CarbonInterface $dueDate = null,
        ?string $invoiceType = null,
        ?string $memo = null,
        ?string $terms = null,
        bool $post = false,
        ?User $by = null,
    ): Invoice {
        if (count($lines) === 0) {
            throw new \InvalidArgumentException('Invoice must have at least one line.');
        }

        $invoiceType ??= match ($customer->tax_treatment) {
            'vat' => 'vat',
            'exempt' => 'non_vat',
            default => 'non_vat',
        };

        return DB::transaction(function () use ($company, $customer, $issueDate, $lines, $currencyId, $exchangeRate, $dueDate, $invoiceType, $memo, $terms, $post, $by) {
            $invoiceNo = $this->nextInvoiceNo($company, $issueDate);
            $dueDate ??= $issueDate->copy()->addDays((int) $customer->payment_terms_days);

            $invoice = Invoice::create([
                'company_id' => $company->id,
                'customer_id' => $customer->id,
                'invoice_no' => $invoiceNo,
                'issue_date' => $issueDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'status' => 'draft',
                'invoice_type' => $invoiceType,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'pan_of_customer' => $customer->pan,
                'pan_of_company' => $company->pan ?? $company->vat_number,
                'memo' => $memo,
                'terms' => $terms,
                'created_by' => $by?->id ?? $customer->created_at, // fallback; controller should pass user
            ]);

            // Controller always passes a user; fallback above protects service-only calls.
            if (! $invoice->created_by) {
                $invoice->created_by = $by?->id;
                $invoice->save();
            }

            $totals = $this->persistLines($invoice, $lines);
            $invoice->subtotal = (string) $totals['subtotal'];
            $invoice->discount_total = (string) $totals['discount'];
            $invoice->tax_total = (string) $totals['tax'];
            $invoice->total = (string) $totals['total'];
            $invoice->balance = (string) $totals['total'];
            $invoice->save();

            if ($post) {
                $this->post($invoice, $by);
            }

            return $invoice->fresh(['lines', 'customer']);
        });
    }

    /**
     * Post a draft invoice: create balanced JE, attach source link, flip
     * status to `sent`.
     */
    public function post(Invoice $invoice, ?User $by = null): Invoice
    {
        if ($invoice->journal_entry_id) {
            return $invoice;
        }

        $invoice->load('lines', 'company', 'customer');
        $company = $invoice->company;

        $arAccount = $invoice->customer->default_ar_account_id
            ? Account::withoutGlobalScope('company')->find($invoice->customer->default_ar_account_id)
            : Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)->where('code', '1130')->firstOrFail();

        $total = BigDecimal::of((string) $invoice->total);
        $taxTotal = BigDecimal::of((string) $invoice->tax_total);

        $jeLines = [];

        // DR AR for total.
        $jeLines[] = new JournalLineDraft(accountId: $arAccount->id, debit: (string) $total, memo: "Invoice {$invoice->invoice_no}");

        // CR revenue per line (net of tax).
        foreach ($invoice->lines as $line) {
            $revenueAmount = BigDecimal::of((string) $line->line_subtotal);
            if ($revenueAmount->isZero()) {
                continue;
            }
            $jeLines[] = new JournalLineDraft(
                accountId: $line->revenue_account_id,
                credit: (string) $revenueAmount,
                memo: $line->description,
            );
        }

        // CR VAT output for each taxed line, aggregated by tax_rate's payable account.
        $taxByAccount = [];
        $taxDetails = [];
        foreach ($invoice->lines as $line) {
            if (! $line->tax_rate_id || BigDecimal::of((string) $line->tax_amount)->isZero()) {
                continue;
            }
            $rate = TaxRate::withoutGlobalScope('company')->find($line->tax_rate_id);
            if (! $rate || ! $rate->payable_account_id) {
                continue;
            }
            $acc = $rate->payable_account_id;
            $taxByAccount[$acc] = ($taxByAccount[$acc] ?? BigDecimal::zero())->plus((string) $line->tax_amount);
            $taxDetails[] = [
                'rate' => $rate,
                'line' => $line,
                'tax_amount' => $line->tax_amount,
                'base_amount' => $line->line_subtotal,
            ];
        }
        foreach ($taxByAccount as $accountId => $taxAmt) {
            $jeLines[] = new JournalLineDraft(
                accountId: $accountId,
                credit: (string) $taxAmt,
                memo: 'VAT output',
            );
        }

        $entry = $this->posting->post(
            company: $company,
            entryDate: CarbonImmutable::parse($invoice->issue_date),
            currencyId: $invoice->currency_id,
            exchangeRate: (string) $invoice->exchange_rate,
            lines: $jeLines,
            memo: "Invoice {$invoice->invoice_no} — {$invoice->customer->name}",
            sourceType: 'Invoice',
            sourceId: $invoice->id,
            createdBy: $by,
        );

        foreach ($taxDetails as $td) {
            TaxTransaction::create([
                'company_id' => $company->id,
                'journal_entry_id' => $entry->id,
                'tax_rate_id' => $td['rate']->id,
                'direction' => 'output',
                'base_amount' => (string) $td['base_amount'],
                'tax_amount' => (string) $td['tax_amount'],
                'tax_date' => $invoice->issue_date,
                'source_type' => 'Invoice',
                'source_id' => $invoice->id,
            ]);
        }

        $invoice->journal_entry_id = $entry->id;
        $invoice->status = 'sent';
        $invoice->save();

        return $invoice;
    }

    public function void(Invoice $invoice, string $reason, ?User $by = null): Invoice
    {
        if ($invoice->status === 'void') {
            return $invoice;
        }
        if ((float) $invoice->paid_total > 0) {
            throw new PostingException('Cannot void an invoice with payments applied.');
        }

        DB::transaction(function () use ($invoice, $reason, $by) {
            if ($invoice->journal_entry_id) {
                $entry = $invoice->entry;
                if ($entry && $entry->is_posted && ! $entry->is_reversed) {
                    $this->posting->reverse($entry, CarbonImmutable::now(), 'Invoice void: ' . $reason, $by);
                }
            }
            $invoice->status = 'void';
            $invoice->voided_at = now();
            $invoice->void_reason = $reason;
            $invoice->save();
        });

        return $invoice;
    }

    /**
     * @param array $lines
     * @return array{subtotal: BigDecimal, discount: BigDecimal, tax: BigDecimal, total: BigDecimal}
     */
    private function persistLines(Invoice $invoice, array $lines): array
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

            InvoiceLine::create([
                'invoice_id' => $invoice->id,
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
                'revenue_account_id' => (int) $line['revenue_account_id'],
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

    private function nextInvoiceNo(Company $company, CarbonInterface $issueDate): string
    {
        $fyName = CarbonImmutable::parse($issueDate)->year;

        $pattern = "INV-{$fyName}-%";
        $latest = Invoice::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('invoice_no', 'like', $pattern)
            ->orderByDesc('id')
            ->value('invoice_no');

        $next = 1;
        if ($latest) {
            $parts = explode('-', $latest);
            $next = ((int) end($parts)) + 1;
        }

        return sprintf('INV-%s-%05d', $fyName, $next);
    }
}
