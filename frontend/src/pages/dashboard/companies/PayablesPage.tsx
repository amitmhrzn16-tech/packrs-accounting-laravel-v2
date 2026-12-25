import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { ClipboardCheck, Trash2, X } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';

type PayableSource =
  | 'transaction'
  | 'bill'
  | 'scheduled_payment'
  | 'advance_payment'
  | 'salary_payment'
  | 'liability'
  | 'cod_cashout';

interface PayableRow {
  id: string;
  source: PayableSource;
  sourceLabel: string;
  date: string;
  description: string;
  vendor: string;
  category: string;
  paymentMethod: string;
  amount: number;
  /** Amount already repaid (liabilities only) — outstanding = amount − paidAmount. */
  paidAmount?: number;
  /** A loan or payable already paid back: listed only on request, and never part of the totals. */
  settled?: boolean;
  status: string;
  createdBy: string;
  module: string;
  approveUrl?: string;
  rejectUrl?: string;
}

const SOURCE_LABELS: Record<PayableSource, string> = {
  transaction: 'Transaction',
  bill: 'Bill',
  scheduled_payment: 'Scheduled',
  advance_payment: 'Advance',
  salary_payment: 'Salary',
  liability: 'Loan / Payable',
  cod_cashout: 'COD cashout',
};

const SOURCE_TONES: Record<PayableSource, string> = {
  transaction: 'bg-amber-100 text-amber-900 border-amber-200',
  bill: 'bg-blue-100 text-blue-900 border-blue-200',
  scheduled_payment: 'bg-purple-100 text-purple-900 border-purple-200',
  advance_payment: 'bg-pink-100 text-pink-900 border-pink-200',
  salary_payment: 'bg-emerald-100 text-emerald-900 border-emerald-200',
  liability: 'bg-rose-100 text-rose-900 border-rose-200',
  cod_cashout: 'bg-cyan-100 text-cyan-900 border-cyan-200',
};

// Bills + scheduled payments don't use the pending/approved/rejected
// vocabulary, so list every status the system uses to mean "still owed"
// and exclude paid/cancelled/rejected before display.
const BILL_OPEN_STATUSES = new Set(['draft', 'open', 'partial', 'overdue']);
const SCHEDULED_OPEN_STATUSES = new Set(['active', 'paused']);

export default function PayablesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canViewBills = can('expenses', 'view') || can('transactions', 'view');
  const canViewCod = can('cod_cashout', 'view');
  const canViewSalary = can('salary', 'view');
  const canViewAdvances = can('advances', 'view');

  const [rows, setRows] = useState<PayableRow[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [startDate, setStartDate] = useState<string>('');
  const [endDate, setEndDate] = useState<string>('');
  const [sourceFilter, setSourceFilter] = useState<'all' | PayableSource>('all');
  const [paymentMethodFilter, setPaymentMethodFilter] = useState<string>('all');
  const [showSettled, setShowSettled] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const canManageLiabilities = can('payables', 'add');
  const canDeleteLiabilities = can('payables', 'delete');
  const [addOpen, setAddOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const emptyLiability = {
    type: 'payable' as 'loan_borrowed' | 'payable',
    counterparty: '',
    payment_method: 'cash',
    amount: '',
    date: new Date().toISOString().slice(0, 10),
    due_date: '',
    interest_rate: '',
    description: '',
  };
  const [form, setForm] = useState(emptyLiability);

  async function saveLiability() {
    if (!form.counterparty || !form.amount) {
      toast.error('Counterparty and amount are required');
      return;
    }
    setSaving(true);
    try {
      await api.post(`/companies/${companyId}/liabilities`, {
        type: form.type,
        counterparty: form.counterparty,
        payment_method: form.type === 'loan_borrowed' ? form.payment_method : null,
        amount: Number(form.amount),
        date: form.date,
        due_date: form.due_date || null,
        interest_rate: form.type === 'loan_borrowed' && form.interest_rate ? Number(form.interest_rate) : null,
        description: form.description || null,
      });
      toast.success(form.type === 'loan_borrowed' ? 'Loan recorded' : 'Payable added');
      setAddOpen(false);
      setForm(emptyLiability);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  const [repayFor, setRepayFor] = useState<{ id: string; label: string; outstanding: number } | null>(null);
  const [repayForm, setRepayForm] = useState({
    paid_amount: '',
    paid_date: new Date().toISOString().slice(0, 10),
    paid_payment_method: 'cash',
  });

  function openRepay(row: PayableRow) {
    const outstanding = Math.max(0, row.amount - (row.paidAmount ?? 0));
    setRepayForm({
      paid_amount: String(outstanding),
      paid_date: new Date().toISOString().slice(0, 10),
      paid_payment_method: 'cash',
    });
    setRepayFor({ id: row.id.split(':')[1], label: `${row.sourceLabel} — ${row.vendor}`, outstanding });
  }

  async function settleLiability() {
    if (!repayFor) return;
    setSaving(true);
    try {
      await api.post(`/companies/${companyId}/liabilities/${repayFor.id}/repay`, {
        paid_amount: Number(repayForm.paid_amount),
        paid_date: repayForm.paid_date,
        paid_payment_method: repayForm.paid_payment_method,
      });
      toast.success('Settled');
      setRepayFor(null);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to settle');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/liabilities/${id}`, { data: { reason } });
      toast.success('Deleted');
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  });

  function liabilityActions(r: PayableRow) {
    if (!canManageLiabilities && !canDeleteLiabilities) {
      return <span className="text-xs text-muted-foreground">Review on source page</span>;
    }
    return (
      <div className="flex items-center justify-end gap-1">
        {canManageLiabilities && !r.settled && (
          <Button size="sm" variant="outline" onClick={() => openRepay(r)}>
            Settle
          </Button>
        )}
        {canDeleteLiabilities && (
          <Button
            size="sm"
            variant="ghost"
            className="text-destructive hover:text-destructive"
            aria-label={`Delete ${r.sourceLabel} ${r.vendor}`}
            onClick={() =>
              confirmDelete({
                id: r.id.split(':')[1],
                label: `${r.vendor} — ${formatCurrency(r.amount)}`,
                description: r.settled
                  ? 'Its effect on your account balances goes too, repayments included.'
                  : 'Its effect on your account balances goes too, repayments included. Use Settle instead if it was paid back.',
              })
            }
          >
            <Trash2 className="h-4 w-4" />
          </Button>
        )}
      </div>
    );
  }

  /**
   * Wait for the grants before fetching, and fetch again if they change.
   *
   * Four of the seven sources are asked for only when `can(...)` says so, and
   * `can` answers false until the features payload lands. Loading on mount
   * alone therefore raced it: the permission check ran before the permissions
   * arrived, those four were skipped, and nothing brought them back because
   * the flags were not dependencies. It failed as a quietly short list rather
   * than as an error, which is why a whole source could go missing without
   * anybody seeing a broken page.
   */
  useEffect(() => {
    if (!companyId || featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [
    companyId,
    startDate,
    endDate,
    showSettled,
    featuresLoading,
    canViewBills,
    canViewAdvances,
    canViewSalary,
    canViewCod,
  ]);

  useEffect(() => {
    setPage(1);
  }, [sourceFilter, paymentMethodFilter, startDate, endDate, showSettled, perPage]);

  async function loadData() {
    if (!companyId) return;
    setIsLoading(true);
    try {
      const dateParams: Record<string, string> = {};
      if (startDate) dateParams.start_date = startDate;
      if (endDate) dateParams.end_date = endDate;

      const [txns, bills, scheduled, advances, salaries, liabilities, settled, codCashouts] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/transactions`, {
          ...dateParams,
          type: 'expense',
          status: 'pending',
        }).catch(() => [] as any[]),
        canViewBills
          ? fetchAllPages<any>(`/companies/${companyId}/bills`).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        fetchAllPages<any>(`/companies/${companyId}/scheduled-payments`).catch(
          () => [] as any[],
        ),
        canViewAdvances
          ? fetchAllPages<any>(`/companies/${companyId}/advance-payments`, {
              status: 'pending',
            }).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        canViewSalary
          ? fetchAllPages<any>(`/companies/${companyId}/salary-payments`, {
              status: 'pending',
            }).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        fetchAllPages<any>(`/companies/${companyId}/liabilities`, {
          ...dateParams,
          status: 'outstanding',
        }).catch(() => [] as any[]),
        showSettled
          ? fetchAllPages<any>(`/companies/${companyId}/liabilities`, {
              ...dateParams,
              status: 'paid',
            }).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        // COD collected for a vendor and not yet paid out to them. Asked for
        // by status rather than filtered here, so approving a cashout — which
        // moves it to `completed` — takes it out of payables by itself. There
        // is nothing to sync and nothing that can drift: the cashout is the
        // only record, and this reads it.
        canViewCod
          ? fetchAllPages<any>(`/companies/${companyId}/cod-cashouts`, {
              ...dateParams,
              status: 'pending',
            }).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
      ]);

      const merged: PayableRow[] = [];

      for (const li of [...liabilities, ...settled]) {
        const isSettled = li.status === 'paid';
        merged.push({
          id: `liability:${li.id}`,
          source: 'liability',
          sourceLabel: li.type === 'loan_borrowed' ? 'Loan borrowed' : 'Payable',
          date: li.date,
          description: li.description || (li.type === 'loan_borrowed' ? 'Loan borrowed' : 'Payable'),
          vendor: li.counterparty || '—',
          category: li.type === 'loan_borrowed' ? 'Loan' : 'Payable',
          paymentMethod: '—',
          amount: Number(li.amount ?? 0),
          paidAmount: Number(li.paid_amount ?? 0),
          settled: isSettled,
          status: isSettled
            ? 'paid'
            : li.due_date
              ? `due ${formatDate(li.due_date)}`
              : 'outstanding',
          createdBy: li.created_by_user?.name ?? '',
          module: 'payables',
        });
      }

      for (const c of codCashouts) {
        merged.push({
          id: `cod:${c.id}`,
          source: 'cod_cashout',
          sourceLabel: 'COD cashout',
          date: c.date,
          // The net payout, not the COD collected: the courier keeps its
          // commission and charges, so what it owes the vendor is what is left
          // after them — the same figure the cashout screen calls the payout.
          description: c.description || `COD settlement ${c.invoice_no ?? ''}`.trim(),
          vendor: c.vendor_name || '—',
          category: 'COD payable',
          paymentMethod: c.payment_method || '—',
          // net_payable, not cashout_amount. A settlement drafted by the DMS
          // sync never has cashout_amount — that path writes the collection and
          // commission and leaves it at 0 — so reading the column directly
          // showed every drafted COD payable as nothing owed. The server
          // derives it now, so this and the COD screen cannot disagree.
          amount: Number(c.net_payable ?? c.cashout_amount ?? 0),
          status: 'awaiting payout',
          createdBy: c.created_by_user?.name ?? '',
          module: 'cod_cashout',
        });
      }

      for (const t of txns) {
        merged.push({
          id: `txn:${t.id}`,
          source: 'transaction',
          sourceLabel: SOURCE_LABELS.transaction,
          date: t.date,
          description: t.particulars || '—',
          vendor: t.staff?.name || '—',
          category: t.category?.name || '—',
          paymentMethod: t.payment_method || '',
          amount: Number(t.amount ?? 0),
          status: t.status || 'pending',
          createdBy: t.creator?.name || '—',
          module: 'transactions',
          approveUrl: `/companies/${companyId}/transactions/${t.id}/approve`,
          rejectUrl: `/companies/${companyId}/transactions/${t.id}/reject`,
        });
      }

      for (const b of bills) {
        if (!BILL_OPEN_STATUSES.has(String(b.status))) continue;
        const date = b.bill_date ?? b.date;
        if (startDate && date && String(date).slice(0, 10) < startDate) continue;
        if (endDate && date && String(date).slice(0, 10) > endDate) continue;
        merged.push({
          id: `bill:${b.id}`,
          source: 'bill',
          sourceLabel: SOURCE_LABELS.bill,
          date: date,
          description: b.memo || b.bill_number || 'Bill',
          vendor: b.vendor?.name || '—',
          category: '—',
          paymentMethod: '',
          amount: Number(b.total ?? b.balance ?? 0),
          status: b.status || 'open',
          createdBy: b.creator?.name || b.created_by_name || '—',
          module: 'bills',
        });
      }

      for (const s of scheduled) {
        if (!SCHEDULED_OPEN_STATUSES.has(String(s.status))) continue;
        const date = s.next_run_date ?? s.start_date ?? s.date;
        if (startDate && date && String(date).slice(0, 10) < startDate) continue;
        if (endDate && date && String(date).slice(0, 10) > endDate) continue;
        merged.push({
          id: `sched:${s.id}`,
          source: 'scheduled_payment',
          sourceLabel: SOURCE_LABELS.scheduled_payment,
          date,
          description: s.description || 'Scheduled payment',
          vendor: s.vendor?.name || '—',
          category: '—',
          paymentMethod: s.payment_method || '',
          amount: Number(s.amount ?? 0),
          status: s.status || 'active',
          createdBy: s.creator?.name || '—',
          module: 'scheduled_payments',
        });
      }

      for (const a of advances) {
        const date = a.date;
        if (startDate && date && String(date).slice(0, 10) < startDate) continue;
        if (endDate && date && String(date).slice(0, 10) > endDate) continue;
        merged.push({
          id: `adv:${a.id}`,
          source: 'advance_payment',
          sourceLabel: SOURCE_LABELS.advance_payment,
          date,
          description: a.reason || 'Advance to staff',
          vendor: a.staff?.name || '—',
          category: '—',
          paymentMethod: a.payment_method || '',
          amount: Number(a.amount ?? 0),
          status: a.status || 'pending',
          createdBy: a.creator?.name || '—',
          module: 'advance_payments',
          approveUrl: `/companies/${companyId}/advance-payments/${a.id}/approve`,
          rejectUrl: `/companies/${companyId}/advance-payments/${a.id}/reject`,
        });
      }

      for (const s of salaries) {
        const date = s.paid_date ?? s.month ?? s.date;
        if (startDate && date && String(date).slice(0, 10) < startDate) continue;
        if (endDate && date && String(date).slice(0, 10) > endDate) continue;
        merged.push({
          id: `sal:${s.id}`,
          source: 'salary_payment',
          sourceLabel: SOURCE_LABELS.salary_payment,
          date,
          description: `Salary — ${s.staff?.name ?? 'staff'}${s.month ? ` (${s.month})` : ''}`,
          vendor: s.staff?.name || '—',
          category: '—',
          paymentMethod: s.payment_method || '',
          amount: Number(s.net_amount ?? s.amount ?? 0),
          status: s.status || 'pending',
          createdBy: s.creator?.name || '—',
          module: 'salary_payments',
          approveUrl: `/companies/${companyId}/salary-payments/${s.id}/approve`,
          rejectUrl: `/companies/${companyId}/salary-payments/${s.id}/reject`,
        });
      }

      merged.sort((a, b) => String(b.date ?? '').localeCompare(String(a.date ?? '')));
      setRows(merged);
    } catch {
      toast.error('Failed to load payables');
    } finally {
      setIsLoading(false);
    }
  }

  const filteredRows = useMemo(() => {
    return rows.filter((r) => {
      if (sourceFilter !== 'all' && r.source !== sourceFilter) return false;
      if (paymentMethodFilter !== 'all' && (r.paymentMethod || '') !== paymentMethodFilter) return false;
      return true;
    });
  }, [rows, sourceFilter, paymentMethodFilter]);

  const totals = useMemo(() => {
    const bySource: Record<string, { count: number; amount: number }> = {};
    let grandAmount = 0;
    let count = 0;
    for (const r of filteredRows) {
      if (r.settled) continue;
      const cur = bySource[r.source] ?? { count: 0, amount: 0 };
      cur.count += 1;
      cur.amount += r.amount;
      bySource[r.source] = cur;
      grandAmount += r.amount;
      count += 1;
    }
    return { bySource, grandAmount, count };
  }, [filteredRows]);

  const pageRows = useMemo(
    () => filteredRows.slice((page - 1) * perPage, page * perPage),
    [filteredRows, page, perPage],
  );

  const filtersActive =
    sourceFilter !== 'all' || paymentMethodFilter !== 'all' || !!startDate || !!endDate;

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Payables</h1>
          <p className="text-sm text-muted-foreground">
            Money the company owes — pending expenses, open bills, scheduled payments, advances,
            salaries, plus loans borrowed and payables you add here.
          </p>
        </div>
        {canManageLiabilities && (
          <Button
            onClick={() => {
              setForm({ ...emptyLiability, date: new Date().toISOString().slice(0, 10) });
              setAddOpen(true);
            }}
          >
            + Add loan / payable
          </Button>
        )}
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-6">
            <div className="rounded-lg border p-3">
              <p className="text-xs text-muted-foreground">Total payable</p>
              <p className="mt-1 text-lg font-bold tabular-nums">
                {formatCurrency(totals.grandAmount)}
              </p>
              <p className="mt-0.5 text-xs text-muted-foreground">
                {totals.count} {totals.count === 1 ? 'entry' : 'entries'}
              </p>
            </div>
            {(Object.keys(SOURCE_LABELS) as PayableSource[]).map((src) => {
              const cur = totals.bySource[src];
              if (!cur || cur.count === 0) return null;
              return (
                <div key={src} className="rounded-lg border p-3">
                  <p className="text-xs text-muted-foreground">{SOURCE_LABELS[src]}</p>
                  <p className="mt-1 text-base font-semibold tabular-nums">
                    {formatCurrency(cur.amount)}
                  </p>
                  <p className="mt-0.5 text-xs text-muted-foreground">
                    {cur.count} {cur.count === 1 ? 'entry' : 'entries'}
                  </p>
                </div>
              );
            })}
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Source</Label>
            <Select value={sourceFilter} onValueChange={(v) => setSourceFilter(v as 'all' | PayableSource)}>
              <SelectTrigger className="w-44"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All sources</SelectItem>
                {(Object.keys(SOURCE_LABELS) as PayableSource[]).map((src) => (
                  <SelectItem key={src} value={src}>{SOURCE_LABELS[src]}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Payment method</Label>
            <PaymentMethodSelect
              companyId={companyId}
              value={paymentMethodFilter}
              onChange={setPaymentMethodFilter}
              includeAll
              allLabel="All methods"
              className="w-44"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From date</Label>
            <Input
              type="date"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
              className="w-40"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To date</Label>
            <Input
              type="date"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
              className="w-40"
            />
          </div>
          <Button
            type="button"
            variant={showSettled ? 'secondary' : 'outline'}
            aria-pressed={showSettled}
            onClick={() => setShowSettled((on) => !on)}
          >
            {showSettled ? 'Hide paid loans' : 'Show paid loans'}
          </Button>
          {filtersActive && (
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => {
                setSourceFilter('all');
                setPaymentMethodFilter('all');
                setStartDate('');
                setEndDate('');
              }}
            >
              <X className="mr-1 h-3.5 w-3.5" /> Clear
            </Button>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ClipboardCheck className="h-4 w-4" /> Payable entries
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filteredRows.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {rows.length === 0 ? 'No payable entries pending approval' : 'No entries match the selected filters'}
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Source</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Description / Vendor</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Created by</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3">
                        <Badge className={`border ${SOURCE_TONES[r.source]} text-xs font-medium`} variant="outline">
                          {r.sourceLabel}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">{r.date ? formatDate(r.date) : '—'}</td>
                      <td className="py-3 px-3">
                        <div className="font-medium">{r.description}</div>
                        {r.vendor && r.vendor !== '—' && (
                          <div className="text-xs text-muted-foreground">{r.vendor}</div>
                        )}
                      </td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{r.category}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{r.paymentMethod || '—'}</td>
                      <td className="py-3 px-3 text-right font-semibold tabular-nums">
                        {formatCurrency(r.amount)}
                      </td>
                      <td className="py-3 px-3">
                        <Badge variant="secondary" className="text-xs capitalize">{r.status}</Badge>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">{r.createdBy}</td>
                      <td className="py-3 px-3 text-right">
                        {r.approveUrl ? (
                          <EntryActionsSheet
                            title={`${r.sourceLabel} — ${r.description}`}
                            entryId={r.id.split(':')[1]}
                            companyId={companyId}
                            module={r.module}
                            status={r.status}
                            approveUrl={r.approveUrl}
                            rejectUrl={r.rejectUrl}
                            onChanged={loadData}
                            details={[
                              { label: 'Date', value: r.date ? formatDate(r.date) : '—' },
                              { label: 'Description', value: r.description },
                              { label: 'Vendor / Staff', value: r.vendor },
                              { label: 'Category', value: r.category },
                              { label: 'Payment method', value: r.paymentMethod || '—' },
                              { label: 'Amount', value: formatCurrency(r.amount) },
                              { label: 'Created by', value: r.createdBy },
                            ]}
                          />
                        ) : r.source === 'liability' ? (
                          liabilityActions(r)
                        ) : (
                          <span className="text-xs text-muted-foreground">Review on source page</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((r) => (
                <div key={r.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{r.description}</p>
                      {r.vendor && r.vendor !== '—' && (
                        <p className="text-xs text-muted-foreground break-words">{r.vendor}</p>
                      )}
                      <p className="text-xs text-muted-foreground">
                        {r.date ? formatDate(r.date) : '—'}
                      </p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">
                      {formatCurrency(r.amount)}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <Badge className={`border ${SOURCE_TONES[r.source]} text-xs font-medium`} variant="outline">
                      {r.sourceLabel}
                    </Badge>
                    <Badge variant="secondary" className="text-xs capitalize">{r.status}</Badge>
                    <span className="capitalize">Category: {r.category}</span>
                    <span className="capitalize">Method: {r.paymentMethod || '—'}</span>
                    <span>Created by: {r.createdBy}</span>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    {r.approveUrl ? (
                      <EntryActionsSheet
                        title={`${r.sourceLabel} — ${r.description}`}
                        entryId={r.id.split(':')[1]}
                        companyId={companyId}
                        module={r.module}
                        status={r.status}
                        approveUrl={r.approveUrl}
                        rejectUrl={r.rejectUrl}
                        onChanged={loadData}
                        details={[
                          { label: 'Date', value: r.date ? formatDate(r.date) : '—' },
                          { label: 'Description', value: r.description },
                          { label: 'Vendor / Staff', value: r.vendor },
                          { label: 'Category', value: r.category },
                          { label: 'Payment method', value: r.paymentMethod || '—' },
                          { label: 'Amount', value: formatCurrency(r.amount) },
                          { label: 'Created by', value: r.createdBy },
                        ]}
                      />
                    ) : r.source === 'liability' ? (
                      liabilityActions(r)
                    ) : (
                      <span className="text-xs text-muted-foreground">Review on source page</span>
                    )}
                  </div>
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={filteredRows.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={addOpen} onOpenChange={setAddOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add loan borrowed / payable</DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label>Type</Label>
                <Select
                  value={form.type}
                  onValueChange={(v) => setForm({ ...form, type: v as 'loan_borrowed' | 'payable' })}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="payable">Payable (money owed)</SelectItem>
                    <SelectItem value="loan_borrowed">Loan borrowed</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-1">
                <Label>{form.type === 'loan_borrowed' ? 'Lender' : 'Owed to'}</Label>
                <Input
                  value={form.counterparty}
                  onChange={(e) => setForm({ ...form, counterparty: e.target.value })}
                  placeholder={form.type === 'loan_borrowed' ? 'e.g. Nabil Bank' : 'e.g. Landlord'}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label>Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.amount}
                  onChange={(e) => setForm({ ...form, amount: e.target.value })}
                />
              </div>
              <div className="space-y-1">
                <Label>{form.type === 'loan_borrowed' ? 'Borrowed on' : 'Date'}</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label>Due date (optional)</Label>
                <Input
                  type="date"
                  value={form.due_date}
                  onChange={(e) => setForm({ ...form, due_date: e.target.value })}
                />
              </div>
              {form.type === 'loan_borrowed' && (
                <div className="space-y-1">
                  <Label>Interest rate % (optional)</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.interest_rate}
                    onChange={(e) => setForm({ ...form, interest_rate: e.target.value })}
                  />
                </div>
              )}
            </div>
            {form.type === 'loan_borrowed' && (
              <div className="space-y-1">
                <Label>Received into</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={form.payment_method}
                  onChange={(v) => setForm({ ...form, payment_method: v })}
                />
                <p className="text-xs text-muted-foreground">
                  The bank/cash the loan lands in — its balance goes up, and the loan posts to the
                  ledger (Dr Bank / Cr Loans Payable).
                </p>
              </div>
            )}
            <div className="space-y-1">
              <Label>Description (optional)</Label>
              <Textarea
                rows={2}
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                placeholder="Notes"
              />
            </div>
            <p className="text-xs text-muted-foreground">
              This records the obligation on Payables. It does not post a cash movement to the
              ledger — record the actual cash in/out separately.
            </p>
            <div className="flex justify-end gap-2 pt-1">
              <Button variant="outline" onClick={() => setAddOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button onClick={saveLiability} disabled={saving}>
                {saving ? 'Saving…' : 'Save'}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      <Dialog open={!!repayFor} onOpenChange={(o) => !o && setRepayFor(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Settle — {repayFor?.label}</DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            {repayFor && (
              <p className="text-sm text-muted-foreground">
                {formatCurrency(repayFor.outstanding)} outstanding. Pay part or all — the balance
                stays open until fully settled.
              </p>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label>Amount paid</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  max={repayFor?.outstanding}
                  value={repayForm.paid_amount}
                  onChange={(e) => setRepayForm({ ...repayForm, paid_amount: e.target.value })}
                />
              </div>
              <div className="space-y-1">
                <Label>Paid on</Label>
                <Input
                  type="date"
                  value={repayForm.paid_date}
                  onChange={(e) => setRepayForm({ ...repayForm, paid_date: e.target.value })}
                />
              </div>
            </div>
            <div className="space-y-1">
              <Label>Paid from</Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={repayForm.paid_payment_method}
                onChange={(v) => setRepayForm({ ...repayForm, paid_payment_method: v })}
              />
              <p className="text-xs text-muted-foreground">
                Reduces this bank/cash balance. Loans also post a reversing ledger entry (Dr Loans
                Payable / Cr Bank).
              </p>
            </div>
            <div className="flex justify-end gap-2 pt-1">
              <Button variant="outline" onClick={() => setRepayFor(null)} disabled={saving}>
                Cancel
              </Button>
              <Button onClick={settleLiability} disabled={saving}>
                {saving ? 'Saving…' : 'Settle'}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      {deleteDialog}
    </div>
  );
}
