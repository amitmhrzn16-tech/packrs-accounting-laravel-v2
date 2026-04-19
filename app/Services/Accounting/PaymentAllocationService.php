<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Models\Vendor;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Records a customer payment, allocates it across invoices, and posts a
 * balanced JE (DR Cash/Bank / CR AR). Mirrors for vendor payments against
 * bills (kept here since the table is shared; AP controller reuses).
 */
class PaymentAllocationService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly PaymentMethodAccountMapper $paymentMapper,
    ) {}

    /**
     * @param array<int, array{invoice_id?:int, bill_id?:int, amount:string}> $allocations
     */
    public function recordCustomerPayment(
        Company $company,
        Customer $customer,
        CarbonInterface $paymentDate,
        string $method,
        string $amount,
        int $currencyId,
        string $exchangeRate = '1',
        array $allocations = [],
        ?int $bankAccountId = null,
        ?string $referenceNo = null,
        ?string $memo = null,
        ?User $by = null,
    ): Payment {
        return DB::transaction(function () use ($company, $customer, $paymentDate, $method, $amount, $currencyId, $exchangeRate, $allocations, $bankAccountId, $referenceNo, $memo, $by) {
            $paymentNo = $this->nextPaymentNo($company, $paymentDate);
            $payment = Payment::create([
                'company_id' => $company->id,
                'payment_no' => $paymentNo,
                'payment_date' => $paymentDate->toDateString(),
                'party_type' => 'customer',
                'party_id' => $customer->id,
                'method' => $method,
                'amount' => $amount,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'bank_account_id' => $bankAccountId,
                'reference_no' => $referenceNo,
                'memo' => $memo,
                'created_by' => $by?->id,
            ]);

            $allocated = $this->allocateToInvoices($payment, $customer, $allocations);

            $arAccount = $customer->default_ar_account_id
                ? Account::withoutGlobalScope('company')->find($customer->default_ar_account_id)
                : Account::withoutGlobalScope('company')
                    ->where('company_id', $company->id)->where('code', '1130')->firstOrFail();

            $cashAccount = $this->paymentMapper->forPayment($company, $method, $bankAccountId ? (string) $bankAccountId : null);

            $entry = $this->posting->post(
                company: $company,
                entryDate: $paymentDate,
                currencyId: $currencyId,
                exchangeRate: $exchangeRate,
                lines: [
                    new JournalLineDraft(accountId: $cashAccount->id, debit: $amount, memo: "Payment {$paymentNo}"),
                    new JournalLineDraft(accountId: $arAccount->id, credit: $amount, memo: "Receipt from {$customer->name}"),
                ],
                memo: "Payment {$paymentNo} from {$customer->name}",
                sourceType: 'Payment',
                sourceId: $payment->id,
                createdBy: $by,
            );

            $payment->journal_entry_id = $entry->id;
            $payment->save();

            return $payment->fresh(['allocations']);
        });
    }

    /** @param array<int, array{invoice_id?:int, amount:string}> $allocations */
    private function allocateToInvoices(Payment $payment, Customer $customer, array $allocations): BigDecimal
    {
        $totalAllocated = BigDecimal::zero();

        foreach ($allocations as $alloc) {
            $invoiceId = (int) ($alloc['invoice_id'] ?? 0);
            $amount = BigDecimal::of((string) $alloc['amount']);
            if ($invoiceId === 0 || $amount->isZero()) {
                continue;
            }

            $invoice = Invoice::withoutGlobalScope('company')
                ->where('id', $invoiceId)
                ->where('customer_id', $customer->id)
                ->firstOrFail();

            $balance = BigDecimal::of((string) $invoice->balance);
            if ($amount->isGreaterThan($balance)) {
                throw new \RuntimeException("Allocation of {$amount} to invoice {$invoice->invoice_no} exceeds balance {$balance}.");
            }

            PaymentAllocation::create([
                'payment_id' => $payment->id,
                'allocatable_type' => Invoice::class,
                'allocatable_id' => $invoice->id,
                'amount_applied' => (string) $amount,
            ]);

            $invoice->paid_total = (string) BigDecimal::of((string) $invoice->paid_total)->plus($amount);
            $invoice->balance = (string) BigDecimal::of((string) $invoice->balance)->minus($amount);
            $invoice->status = $invoice->balance <= 0.0001
                ? 'paid'
                : 'partial';
            $invoice->save();

            $totalAllocated = $totalAllocated->plus($amount);
        }

        if ($totalAllocated->isGreaterThan($payment->amount)) {
            throw new \RuntimeException('Allocations exceed payment amount.');
        }

        return $totalAllocated;
    }

    /**
     * Record a vendor payment and allocate it across bills.
     * Posts DR Accounts Payable / CR Cash/Bank.
     *
     * @param array<int, array{bill_id?:int, amount:string}> $allocations
     */
    public function recordVendorPayment(
        Company $company,
        Vendor $vendor,
        CarbonInterface $paymentDate,
        string $method,
        string $amount,
        int $currencyId,
        string $exchangeRate = '1',
        array $allocations = [],
        ?int $bankAccountId = null,
        ?string $referenceNo = null,
        ?string $memo = null,
        ?User $by = null,
    ): Payment {
        return DB::transaction(function () use ($company, $vendor, $paymentDate, $method, $amount, $currencyId, $exchangeRate, $allocations, $bankAccountId, $referenceNo, $memo, $by) {
            $paymentNo = $this->nextPaymentNo($company, $paymentDate);
            $payment = Payment::create([
                'company_id' => $company->id,
                'payment_no' => $paymentNo,
                'payment_date' => $paymentDate->toDateString(),
                'party_type' => 'vendor',
                'party_id' => $vendor->id,
                'method' => $method,
                'amount' => $amount,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'bank_account_id' => $bankAccountId,
                'reference_no' => $referenceNo,
                'memo' => $memo,
                'created_by' => $by?->id,
            ]);

            $this->allocateToBills($payment, $vendor, $allocations);

            $apAccount = Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)->where('code', '2110')->firstOrFail();
            $cashAccount = $this->paymentMapper->forPayment($company, $method, $bankAccountId ? (string) $bankAccountId : null);

            $entry = $this->posting->post(
                company: $company,
                entryDate: $paymentDate,
                currencyId: $currencyId,
                exchangeRate: $exchangeRate,
                lines: [
                    new JournalLineDraft(accountId: $apAccount->id, debit: $amount, memo: "Payment {$paymentNo}"),
                    new JournalLineDraft(accountId: $cashAccount->id, credit: $amount, memo: "Paid to {$vendor->name}"),
                ],
                memo: "Payment {$paymentNo} to {$vendor->name}",
                sourceType: 'Payment',
                sourceId: $payment->id,
                createdBy: $by,
            );

            $payment->journal_entry_id = $entry->id;
            $payment->save();

            return $payment->fresh(['allocations']);
        });
    }

    /** @param array<int, array{bill_id?:int, amount:string}> $allocations */
    private function allocateToBills(Payment $payment, Vendor $vendor, array $allocations): BigDecimal
    {
        $totalAllocated = BigDecimal::zero();

        foreach ($allocations as $alloc) {
            $billId = (int) ($alloc['bill_id'] ?? 0);
            $amount = BigDecimal::of((string) $alloc['amount']);
            if ($billId === 0 || $amount->isZero()) {
                continue;
            }

            $bill = Bill::withoutGlobalScope('company')
                ->where('id', $billId)
                ->where('vendor_id', $vendor->id)
                ->firstOrFail();

            $balance = BigDecimal::of((string) $bill->balance);
            if ($amount->isGreaterThan($balance)) {
                throw new \RuntimeException("Allocation of {$amount} to bill {$bill->bill_no} exceeds balance {$balance}.");
            }

            PaymentAllocation::create([
                'payment_id' => $payment->id,
                'allocatable_type' => Bill::class,
                'allocatable_id' => $bill->id,
                'amount_applied' => (string) $amount,
            ]);

            $bill->paid_total = (string) BigDecimal::of((string) $bill->paid_total)->plus($amount);
            $bill->balance = (string) BigDecimal::of((string) $bill->balance)->minus($amount);
            $bill->status = $bill->balance <= 0.0001 ? 'paid' : 'partial';
            $bill->save();

            $totalAllocated = $totalAllocated->plus($amount);
        }

        if ($totalAllocated->isGreaterThan($payment->amount)) {
            throw new \RuntimeException('Allocations exceed payment amount.');
        }

        return $totalAllocated;
    }

    private function nextPaymentNo(Company $company, CarbonInterface $date): string
    {
        $year = CarbonImmutable::parse($date)->year;
        $pattern = "PMT-{$year}-%";
        $latest = Payment::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('payment_no', 'like', $pattern)
            ->orderByDesc('id')
            ->value('payment_no');
        $next = 1;
        if ($latest) {
            $parts = explode('-', $latest);
            $next = ((int) end($parts)) + 1;
        }
        return sprintf('PMT-%s-%05d', $year, $next);
    }
}
