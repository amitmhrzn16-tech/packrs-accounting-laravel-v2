import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Trash2, ArrowDownUp, Search, Eye, History } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate, formatDateBS } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { FiscalYearSelect } from '@/components/dashboard/FiscalYearSelect';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import CommentThread from '@/components/CommentThread';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  category_id: number;
  amount: number;
  type: 'income' | 'expense';
  payment_method: string;
  status: string;
  reference?: string;
  is_reconciled?: boolean;
}

function categoryName(c: Transaction['category']): string {
  if (!c) return '';
  if (typeof c === 'string') return c;
  return c.name ?? '';
}

interface Category {
  id: number;
  name: string;
  type?: 'income' | 'expense';
}

interface EntryLog {
  id: string | number;
  action: string;
  performed_by_name?: string | null;
  field_changes?: Record<string, unknown> | null;
  created_at: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  type: 'income' as 'income' | 'expense',
  amount: '',
  date: today(),
  category_id: '',
  particulars: '',
  payment_method: 'cash',
  reference: '',
};

export default function TransactionsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [filters, setFilters] = useState({
    type: 'all',
    category: 'all',
    paymentMethod: 'all',
    search: '',
    start_date: '',
    end_date: '',
  });
  const [viewTx, setViewTx] = useState<Transaction | null>(null);
  const [historyTx, setHistoryTx] = useState<Transaction | null>(null);
  const [historyLogs, setHistoryLogs] = useState<EntryLog[]>([]);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [debouncedSearch, setDebouncedSearch] = useState('');

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(filters.search), 350);
    return () => clearTimeout(t);
  }, [filters.search]);

  useEffect(() => {
    loadData();
  }, [
    companyId,
    filters.type,
    filters.category,
    filters.paymentMethod,
    filters.start_date,
    filters.end_date,
    debouncedSearch,
  ]);

  useEffect(() => {
    setPage(1);
  }, [
    filters.type,
    filters.category,
    filters.paymentMethod,
    filters.start_date,
    filters.end_date,
    debouncedSearch,
    perPage,
  ]);

  const pageRows = useMemo(
    () => transactions.slice((page - 1) * perPage, page * perPage),
    [transactions, page, perPage],
  );

  // Totals over the whole filtered set (not just the current page).
  const totals = useMemo(() => {
    let income = 0;
    let expense = 0;
    for (const t of transactions) {
      const amt = Number(t.amount ?? 0);
      if (t.type === 'income') income += amt;
      else if (t.type === 'expense') expense += amt;
    }
    return { income, expense, net: income - expense, count: transactions.length };
  }, [transactions]);

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (filters.type !== 'all') params.type = filters.type;
      if (filters.category !== 'all') params.category_id = filters.category;
      if (filters.paymentMethod !== 'all') params.payment_method = filters.paymentMethod;
      if (debouncedSearch) params.search = debouncedSearch;
      if (filters.start_date) params.start_date = filters.start_date;
      if (filters.end_date) params.end_date = filters.end_date;

      const [txRows, catRows, dailyCashRows] = await Promise.all([
        fetchAllPages<Transaction>(`/companies/${companyId}/transactions`, params),
        fetchAllPages<Category>(`/companies/${companyId}/categories`),
        // Daily cash entries are COD collection — they don't get
        // Transaction rows of their own, so we pull them separately and
        // surface each leg here so the listing reflects them.
        fetchAllPages<any>(`/companies/${companyId}/daily-cash`).catch(() => [] as any[]),
      ]);

      const dcAsTx: Transaction[] = (dailyCashRows ?? []).flatMap((dc: any) => {
        // dc.date can be full ISO; compare only the YYYY-MM-DD portion
        const day = String(dc.date ?? '').slice(0, 10);
        const inDateRange =
          (!filters.start_date || day >= filters.start_date) &&
          (!filters.end_date || day <= filters.end_date);
        if (!inDateRange) return [];
        const lines: any[] = Array.isArray(dc.lines) && dc.lines.length > 0
          ? dc.lines
          : [{ payment_method: dc.payment_method, amount: dc.amount, description: dc.description }];
        return lines
          .filter((l) => Number(l.amount ?? 0) > 0)
          .filter((l) =>
            filters.paymentMethod === 'all' || (l.payment_method ?? '') === filters.paymentMethod,
          )
          .map((l, idx) => ({
            id: ('dc:' + dc.id + ':' + idx) as any,
            date: dc.date,
            particulars: 'COD collection' + (dc.staff_name ? ` — ${dc.staff_name}` : '') + (l.description ? ` (${l.description})` : ''),
            category: 'COD collection',
            category_id: 0 as any,
            amount: Number(l.amount ?? 0),
            type: 'income' as const,
            payment_method: l.payment_method ?? 'cash',
            status: dc.status ?? 'approved',
          }));
      });

      const merged = filters.type === 'all' || filters.type === 'income'
        ? [...txRows, ...dcAsTx]
        : txRows;
      merged.sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));

      setTransactions(merged);
      setCategories(catRows);
    } catch {
      toast.error('Failed to load transactions');
    } finally {
      setIsLoading(false);
    }
  }

  async function openHistory(t: Transaction) {
    setHistoryTx(t);
    setHistoryLogs([]);
    setHistoryLoading(true);
    try {
      const res = await api.get(`/companies/${companyId}/entry-logs`, {
        params: { module: 'transactions', entry_id: t.id },
      });
      const rows = res.data?.data ?? res.data;
      setHistoryLogs(Array.isArray(rows) ? rows : []);
    } catch {
      toast.error('Failed to load history');
    } finally {
      setHistoryLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.amount || !form.category_id) {
      toast.error('Amount and category are required');
      return;
    }
    try {
      setSaving(true);
      const payload = { ...form, amount: parseFloat(form.amount) };
      if (editingId) {
        await api.put(`/companies/${companyId}/transactions/${editingId}`, payload);
        toast.success('Transaction updated');
      } else {
        await api.post(`/companies/${companyId}/transactions`, payload);
        toast.success('Transaction created');
        setPage(1);
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save transaction');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/transactions/${id}`, { data: { reason } });
      toast.success('Transaction deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  });

  const filteredCategories = categories.filter((c) => !c.type || c.type === form.type);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Transactions</h1>
          <p className="text-sm text-muted-foreground">Record income and expenses</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Transaction
        </Button>
      </div>

      {/* Filters */}
      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
            <div className="space-y-2">
              <Label>Type</Label>
              <Select value={filters.type} onValueChange={(v) => setFilters({ ...filters, type: v })}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All types</SelectItem>
                  <SelectItem value="income">Income</SelectItem>
                  <SelectItem value="expense">Expense</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Category</Label>
              <Select
                value={filters.category}
                onValueChange={(v) => setFilters({ ...filters, category: v })}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All categories</SelectItem>
                  {categories.map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Payment Method</Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={filters.paymentMethod}
                onChange={(v) => setFilters({ ...filters, paymentMethod: v })}
                includeAll
              />
            </div>
            <div className="space-y-2">
              <Label>Search</Label>
              <div className="relative">
                <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
                <Input
                  className="pl-9"
                  placeholder="Search particulars..."
                  value={filters.search}
                  onChange={(e) => setFilters({ ...filters, search: e.target.value })}
                />
              </div>
            </div>
          </div>
          <div className="mt-3 grid grid-cols-1 md:grid-cols-4 gap-3">
            <div className="space-y-2">
              <Label>Fiscal year</Label>
              {/* Shrawan–Ashad, converted from BS. It fills the two dates
                  beside it rather than filtering separately, so there is one
                  range and the pair can never disagree. */}
              <FiscalYearSelect
                startDate={filters.start_date}
                endDate={filters.end_date}
                onSelect={(start_date, end_date) => setFilters({ ...filters, start_date, end_date })}
              />
            </div>
            <div className="space-y-2">
              <Label>Date From</Label>
              <Input
                type="date"
                value={filters.start_date}
                onChange={(e) => setFilters({ ...filters, start_date: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Date To</Label>
              <Input
                type="date"
                value={filters.end_date}
                onChange={(e) => setFilters({ ...filters, end_date: e.target.value })}
              />
            </div>
            <div className="flex items-end">
              <Button
                variant="outline"
                className="w-full"
                onClick={() =>
                  setFilters({
                    type: 'all',
                    category: 'all',
                    paymentMethod: 'all',
                    search: '',
                    start_date: '',
                    end_date: '',
                  })
                }
              >
                Clear Filters
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* Totals bar (whole filtered set) */}
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div className="rounded-lg border bg-card p-3">
          <p className="text-xs text-muted-foreground">Total Income</p>
          <p className="mt-1 text-lg font-bold tabular-nums text-emerald-600">
            {formatCurrency(totals.income)}
          </p>
        </div>
        <div className="rounded-lg border bg-card p-3">
          <p className="text-xs text-muted-foreground">Total Expenses</p>
          <p className="mt-1 text-lg font-bold tabular-nums text-red-600">
            {formatCurrency(totals.expense)}
          </p>
        </div>
        <div className="rounded-lg border bg-card p-3">
          <p className="text-xs text-muted-foreground">Net</p>
          <p
            className={`mt-1 text-lg font-bold tabular-nums ${
              totals.net >= 0 ? 'text-emerald-600' : 'text-red-600'
            }`}
          >
            {formatCurrency(totals.net)}
          </p>
        </div>
        <div className="rounded-lg border bg-card p-3">
          <p className="text-xs text-muted-foreground">Entries</p>
          <p className="mt-1 text-lg font-bold tabular-nums">{totals.count}</p>
        </div>
      </div>

      {/* List */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ArrowDownUp className="h-4 w-4" /> All Transactions
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3, 4].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : transactions.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <ArrowDownUp className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No transactions yet</p>
            </div>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-center font-semibold text-muted-foreground">Reconciled</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((t) => (
                    <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">
                        <div>{formatDate(t.date)}</div>
                        <div className="text-[11px] text-muted-foreground/70">{formatDateBS(t.date)} BS</div>
                      </td>
                      <td className="py-3 px-3 font-medium">{t.particulars}</td>
                      <td className="py-3 px-3 text-muted-foreground">{categoryName(t.category)}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{t.payment_method}</td>
                      <td className="py-3 px-3">
                        <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>
                          {t.type}
                        </Badge>
                      </td>
                      <td
                        className={`py-3 px-3 text-right font-semibold ${
                          t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(Number(t.amount))}
                      </td>
                      <td className="py-3 px-3 text-center">
                        {t.is_reconciled ? (
                          <span className="text-emerald-600">✓</span>
                        ) : (
                          <span className="text-muted-foreground">—</span>
                        )}
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <CommentThread transactionId={t.id} />
                          <Button size="sm" variant="ghost" onClick={() => setViewTx(t)} title="View details">
                            <Eye className="h-3.5 w-3.5" />
                          </Button>
                          <Button size="sm" variant="ghost" onClick={() => openHistory(t)} title="Change log">
                            <History className="h-3.5 w-3.5" />
                          </Button>
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => confirmDelete({ id: t.id, label: `${t.particulars || 'Transaction'} — ${formatCurrency(Number(t.amount))}` })}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((t) => (
                <div key={t.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{t.particulars}</p>
                      <p className="text-xs text-muted-foreground">
                        {formatDate(t.date)} · {formatDateBS(t.date)} BS
                      </p>
                    </div>
                    <p
                      className={`shrink-0 text-right font-semibold tabular-nums ${
                        t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                      }`}
                    >
                      {formatCurrency(Number(t.amount))}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Category: {categoryName(t.category) || '—'}</span>
                    <span className="capitalize">Method: {t.payment_method}</span>
                    <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>
                      {t.type}
                    </Badge>
                    <span>
                      Reconciled:{' '}
                      {t.is_reconciled ? (
                        <span className="text-emerald-600">✓</span>
                      ) : (
                        <span className="text-muted-foreground">—</span>
                      )}
                    </span>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <CommentThread transactionId={t.id} />
                    <Button size="sm" variant="ghost" onClick={() => setViewTx(t)} title="View details">
                      <Eye className="h-3.5 w-3.5" />
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => openHistory(t)} title="Change log">
                      <History className="h-3.5 w-3.5" />
                    </Button>
                    <Button aria-label="Delete"
                      size="sm"
                      variant="ghost"
                      className="text-red-600 hover:text-red-700"
                      onClick={() => confirmDelete({ id: t.id, label: `${t.particulars || 'Transaction'} — ${formatCurrency(Number(t.amount))}` })}
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </Button>
                  </div>
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={transactions.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Transaction' : 'New Transaction'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Type</Label>
                <Select
                  value={form.type}
                  onValueChange={(v) =>
                    setForm({ ...form, type: v as 'income' | 'expense', category_id: '' })
                  }
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="income">Income</SelectItem>
                    <SelectItem value="expense">Expense</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.amount}
                  onChange={(e) => setForm({ ...form, amount: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Payment Method</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={form.payment_method}
                  onChange={(v) => setForm({ ...form, payment_method: v })}
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Category</Label>
              <Select
                value={form.category_id}
                onValueChange={(v) => setForm({ ...form, category_id: v })}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Select category" />
                </SelectTrigger>
                <SelectContent>
                  {filteredCategories.map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Particulars</Label>
              <Textarea
                value={form.particulars}
                onChange={(e) => setForm({ ...form, particulars: e.target.value })}
                placeholder="Description of the transaction"
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Reference (optional)</Label>
              <Input
                value={form.reference}
                onChange={(e) => setForm({ ...form, reference: e.target.value })}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setModalOpen(false)}
                disabled={saving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={viewTx !== null} onOpenChange={(v) => !v && setViewTx(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Transaction Details</DialogTitle>
          </DialogHeader>
          {viewTx && (
            <div className="space-y-2 text-sm">
              <DetailRow label="Date" value={`${formatDate(viewTx.date)} · ${formatDateBS(viewTx.date)} BS`} />
              <DetailRow label="Type" value={<Badge variant={viewTx.type === 'income' ? 'default' : 'destructive'}>{viewTx.type}</Badge>} />
              <DetailRow label="Particulars" value={viewTx.particulars || '—'} />
              <DetailRow label="Category" value={categoryName(viewTx.category) || '—'} />
              <DetailRow label="Amount" value={formatCurrency(Number(viewTx.amount))} />
              <DetailRow label="Payment Method" value={viewTx.payment_method} />
              <DetailRow label="Reference" value={viewTx.reference || '—'} />
              <DetailRow label="Status" value={viewTx.status} />
              <DetailRow label="Reconciled" value={viewTx.is_reconciled ? 'Yes' : 'No'} />
            </div>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={historyTx !== null} onOpenChange={(v) => !v && setHistoryTx(null)}>
        <DialogContent className="max-w-xl">
          <DialogHeader>
            <DialogTitle>Change Log — {historyTx?.particulars || 'Transaction'}</DialogTitle>
          </DialogHeader>
          {historyLoading ? (
            <LoadingRows />
          ) : historyLogs.length === 0 ? (
            <div className="py-6 text-center text-sm text-muted-foreground">No history entries.</div>
          ) : (
            <div className="space-y-3 max-h-[60vh] overflow-y-auto">
              {historyLogs.map((log) => (
                <div key={String(log.id)} className="rounded-md border p-3 text-xs">
                  <div className="flex items-center justify-between mb-1">
                    <Badge variant="outline" className="capitalize">{log.action}</Badge>
                    <span className="text-muted-foreground">
                      {new Date(log.created_at).toLocaleString()}
                    </span>
                  </div>
                  <div className="text-muted-foreground">
                    by {log.performed_by_name || 'system'}
                  </div>
                  {log.field_changes && Object.keys(log.field_changes).length > 0 && (
                    <div className="mt-2 rounded bg-muted/40 p-2 font-mono text-[11px]">
                      {Object.entries(log.field_changes).map(([k, v]) => (
                        <div key={k} className="break-all">
                          <span className="text-foreground">{k}:</span>{' '}
                          <span className="text-muted-foreground">{JSON.stringify(v)}</span>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}

function DetailRow({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4 border-b py-1.5 last:border-0">
      <span className="text-muted-foreground">{label}</span>
      <span className="font-medium text-right">{value}</span>
    </div>
  );
}
