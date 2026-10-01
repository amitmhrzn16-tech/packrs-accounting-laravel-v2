import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Trash2, TrendingUp, TrendingDown, Search, CheckCircle2 } from 'lucide-react';
import CommentThread from '@/components/CommentThread';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { pendingNetParams } from '@/lib/pendingNet';
import { useAuth } from '@/contexts/AuthContext';
import { formatCurrency, formatDate, formatDateBS } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { Combobox } from '@/components/ui/combobox';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { StatCard } from '@/components/dashboard/StatCard';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { FiscalYearSelect } from '@/components/dashboard/FiscalYearSelect';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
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

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  category_id: number;
  amount: number;
  type: 'income' | 'expense';
  payment_method: string;
  reference?: string;
  status?: 'pending' | 'approved' | 'rejected';
  staff_id?: string | number | null;
  staff?: { id: string | number; name: string } | null;
  vendor_id?: string | null;
  vendor?: { id: string; name: string } | null;
  vehicle_id?: number | null;
  vehicle?: { id: number; name: string; code?: string } | null;
}

interface StaffOption {
  id: string | number;
  name: string;
}

interface VehicleOption {
  id: number;
  name: string;
  code?: string;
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

interface Props {
  type: 'income' | 'expense';
}

const today = () => new Date().toISOString().split('T')[0];

/** How far back these ledgers open on. Widen with the date filter. */
const DEFAULT_WINDOW_DAYS = 90;

function daysAgo(n: number): string {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toISOString().split('T')[0];
}

export default function TypedTransactionsPage({ type }: Props) {
  const { companyId } = useParams<{ companyId: string }>();
  const moduleKey = type === 'income' ? 'income' : 'expenses';
  const { labelFor: pmLabel } = usePaymentMethods(companyId);
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canAdd = can(moduleKey, 'add');
  const canEdit = can(moduleKey, 'edit');
  const canDelete = can(moduleKey, 'delete');
  const { user } = useAuth();
  const isSuperAdmin = user?.role === 'super_admin';
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [staffList, setStaffList] = useState<StaffOption[]>([]);
  const [vendorList, setVendorList] = useState<Array<{ id: string; name: string }>>([]);
  const [vehicleList, setVehicleList] = useState<VehicleOption[]>([]);
  const [staffFilter, setStaffFilter] = useState<string>('all');
  const [categoryFilter, setCategoryFilter] = useState<string>('all');
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bulkDeleting, setBulkDeleting] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [search, setSearch] = useState('');
  // Debounced copy of `search` — the input updates instantly, but we only
  // refetch/reset pagination after the user pauses typing (avoids a full
  // refetch + page reset on every keystroke, and the request races it caused).
  const [debouncedSearch, setDebouncedSearch] = useState('');
  /*
   * Opens on a window, not the whole ledger. Without one this asked for every
   * transaction of its type the company has ever recorded, a hundred rows per
   * request in sequence, and repeated it after every save.
   *
   * Anything still pending approval is fetched regardless of date (see
   * loadData), so narrowing the view cannot hide something awaiting a decision.
   */
  const [startDate, setStartDate] = useState(daysAgo(DEFAULT_WINDOW_DAYS));
  const [endDate, setEndDate] = useState('');
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search), 350);
    return () => clearTimeout(t);
  }, [search]);

  useEffect(() => {
    setSelectedIds(new Set());
  }, [companyId, type]);

  useEffect(() => {
    setPage(1);
  }, [companyId, type, debouncedSearch, perPage, startDate, endDate]);

  const pageRows = useMemo(
    () => transactions.slice((page - 1) * perPage, page * perPage),
    [transactions, page, perPage],
  );

  const visibleIds = useMemo(() => pageRows.map((t) => t.id), [pageRows]);
  const allVisibleSelected = visibleIds.length > 0 && visibleIds.every((id) => selectedIds.has(id));
  const someVisibleSelected = visibleIds.some((id) => selectedIds.has(id));

  function toggleOne(id: number) {
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }

  function toggleAllVisible() {
    setSelectedIds((prev) => {
      if (allVisibleSelected) {
        const next = new Set(prev);
        visibleIds.forEach((id) => next.delete(id));
        return next;
      }
      const next = new Set(prev);
      visibleIds.forEach((id) => next.add(id));
      return next;
    });
  }

  const emptyForm = {
    amount: '',
    date: today(),
    category_id: '',
    particulars: '',
    payment_method: 'cash',
    reference: '',
    staff_id: '',
    vehicle_id: '',
    vendor_id: '',
  };
  const [form, setForm] = useState(emptyForm);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);

  // "Settle a loan/payable" mode — expense-only. When on, the entry is
  // recorded as a repayment against an outstanding liability (reducing its
  // balance and drawing down the chosen payment method) instead of a P&L
  // expense, so cash isn't deducted twice.
  const canSettleLoan = type === 'expense';
  const [settleLoan, setSettleLoan] = useState(false);
  const [loans, setLoans] = useState<any[]>([]);
  const [settleLoanId, setSettleLoanId] = useState('');
  const selectedLoan = loans.find((l) => String(l.id) === settleLoanId);
  const loanOutstanding = selectedLoan
    ? Number(selectedLoan.amount) - Number(selectedLoan.paid_amount ?? 0)
    : 0;

  async function loadLoans() {
    try {
      const rows = await fetchAllPages<any>(`/companies/${companyId}/liabilities`, {
        status: 'outstanding',
        per_page: '100',
      });
      setLoans(rows);
    } catch {
      setLoans([]);
    }
  }

  function onSelectLoan(id: string) {
    setSettleLoanId(id);
    const l = loans.find((x) => String(x.id) === id);
    if (l) {
      const outstanding = Number(l.amount) - Number(l.paid_amount ?? 0);
      setForm((f) => ({ ...f, amount: outstanding > 0 ? String(outstanding) : '' }));
    }
  }

  useEffect(() => {
    // Wait for /my-features. can() answers false while it is still loading, so
    // running this first made the feature-guarded fetches below skip
    // permanently — the staff picker came up empty on companies that have
    // sixty riders, and then claimed none existed.
    if (featuresLoading) return;
    loadData();
  }, [companyId, type, debouncedSearch, staffFilter, categoryFilter, startDate, endDate, featuresLoading]);

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = { type };
      if (debouncedSearch) params.search = debouncedSearch;
      if (staffFilter !== 'all') params.staff_id = staffFilter;
      if (categoryFilter !== 'all') params.category_id = categoryFilter;
      if (startDate) params.start_date = startDate;
      if (endDate) params.end_date = endDate;

      // Every filter except the dates. Passing only { type, status } merged
      // pending rows back in past the search, staff and category filters, so
      // narrowing the list did not narrow it. The date window is a default
      // this page chose; the rest are questions somebody asked.
      const pendingParams = pendingNetParams(params);
      const [txRows, catRows, staffRows, assetRows, vendorRows, pendingAnyDate] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/transactions`, params),
        fetchAllPages<any>(`/companies/${companyId}/categories`, { type }),
        // Staff sits behind the payroll module; requesting it for a company
        // that has it off is a guaranteed 404 the browser logs regardless of
        // the catch. Skip rather than fire-and-swallow.
        can('staff', 'view')
          ? fetchAllPages<any>(`/companies/${companyId}/staff/options`).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        // Vehicle tagging is expense-only, and fixed_assets is opt-in — with it
        // off the call 404s, which the browser logs whether or not the catch
        // swallows it. Guarded like staff above rather than fired and ignored.
        type === 'expense' && can('fixed_assets', 'view')
          ? fetchAllPages<any>(`/companies/${companyId}/fixed-assets`).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        // Suppliers are an expense-side idea, and vendors is its own module —
        // guarded like the two above so a company with it off doesn't eat a
        // 404 on every load.
        type === 'expense' && can('vendors', 'view')
          ? fetchAllPages<any>(`/companies/${companyId}/vendors`).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        // Anything of this type still awaiting approval, whatever its date —
        // what makes the window safe. Skipped when a status filter is already
        // asking a narrower question.
        fetchAllPages<any>(`/companies/${companyId}/transactions`, pendingParams)
          .catch(() => [] as any[]),
      ]);
      // Merge on id so a pending row already inside the window is not doubled.
      const seen = new Set(txRows.map((t: any) => String(t.id)));
      setTransactions([
        ...txRows,
        ...pendingAnyDate.filter((t: any) => !seen.has(String(t.id))),
      ]);
      setCategories(catRows);
      setStaffList(staffRows.map((s: any) => ({ id: s.id, name: s.name })));
      setVehicleList(
        assetRows
          .filter((a: any) => !a.disposed_at)
          .map((a: any) => ({ id: a.id, name: a.name, code: a.code })),
      );
      // Inactive suppliers stay out of the picker but keep resolving on old
      // entries, which read the name off the loaded relation.
      setVendorList(
        vendorRows
          .filter((v: any) => v.is_active !== false)
          .map((v: any) => ({ id: v.id, name: v.name })),
      );
    } catch {
      toast.error(`Failed to load ${type} transactions`);
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setPendingFiles([]);
    setSettleLoan(false);
    setSettleLoanId('');
    setModalOpen(true);
    if (canSettleLoan) loadLoans();
  }

  function openEdit(t: Transaction) {
    setEditingId(t.id);
    setSettleLoan(false);
    setSettleLoanId('');
    setForm({
      amount: String(t.amount),
      date: t.date?.split('T')[0] ?? today(),
      category_id: String(t.category_id || ''),
      particulars: t.particulars,
      payment_method: t.payment_method,
      reference: t.reference || '',
      staff_id: t.staff_id ? String(t.staff_id) : '',
      vehicle_id: t.vehicle_id ? String(t.vehicle_id) : '',
      vendor_id: t.vendor_id ? String(t.vendor_id) : '',
    });
    setPendingFiles([]);
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();

    // Loan/payable settlement path: record a repayment, not an expense.
    if (settleLoan) {
      const amt = parseFloat(form.amount);
      if (!settleLoanId) {
        toast.error('Select a loan or payable to settle');
        return;
      }
      if (!amt || amt <= 0) {
        toast.error('Enter an amount to pay');
        return;
      }
      if (amt > loanOutstanding + 0.001) {
        toast.error(`Amount exceeds the ${formatCurrency(loanOutstanding)} still outstanding`);
        return;
      }
      try {
        setSaving(true);
        await api.post(`/companies/${companyId}/liabilities/${settleLoanId}/repay`, {
          paid_amount: amt,
          paid_date: form.date,
          paid_payment_method: form.payment_method,
        });
        toast.success('Loan payment recorded');
        setModalOpen(false);
        await Promise.all([loadData(), loadLoans()]);
      } catch (err: any) {
        toast.error(err?.response?.data?.message || 'Failed to record payment');
      } finally {
        setSaving(false);
      }
      return;
    }

    if (!form.amount || !form.category_id) {
      toast.error('Amount and category are required');
      return;
    }
    try {
      setSaving(true);
      const payload: Record<string, unknown> = {
        ...form,
        type,
        amount: parseFloat(form.amount),
        staff_id: form.staff_id || null,
        vehicle_id: form.vehicle_id ? Number(form.vehicle_id) : null,
        vendor_id: form.vendor_id || null,
      };
      let savedId: number | string;
      if (editingId) {
        await api.put(`/companies/${companyId}/transactions/${editingId}`, payload);
        savedId = editingId;
        toast.success('Updated');
      } else {
        const res = await api.post(`/companies/${companyId}/transactions`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        toast.success('Created');
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('transactions', savedId, pendingFiles);
        } catch {
          toast.error('Entry saved but some attachments failed to upload');
        }
      }
      setPendingFiles([]);
      setModalOpen(false);
      // Jump back to the first page so a newly-created entry is actually visible
      // (it sorts to the top); editing leaves the current page untouched.
      if (!editingId) setPage(1);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/transactions/${id}`, { data: { reason } });
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  });

  async function handleBulkDelete() {
    if (!isSuperAdmin) return;
    const ids = Array.from(selectedIds);
    if (ids.length === 0) return;
    if (!confirm(`Permanently delete ${ids.length} ${type} ${ids.length === 1 ? 'entry' : 'entries'}? This cannot be undone.`)) {
      return;
    }
    try {
      setBulkDeleting(true);
      const res = await api.post(`/companies/${companyId}/transactions/batch-delete`, { ids });
      toast.success(res.data?.message || `${ids.length} entries deleted`);
      setSelectedIds(new Set());
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to bulk delete');
    } finally {
      setBulkDeleting(false);
    }
  }

  async function handleApprove(id: number) {
    try {
      await api.put(`/companies/${companyId}/transactions/${id}`, { status: 'approved' });
      toast.success('Approved');
      await loadData();
    } catch {
      toast.error('Failed to approve');
    }
  }

  async function handleBulkApprove() {
    const pending = transactions.filter((t) => (t.status ?? 'pending') === 'pending');
    if (pending.length === 0) {
      toast.info('No pending entries');
      return;
    }
    if (!confirm(`Approve all ${pending.length} pending ${type} ${pending.length === 1 ? 'entry' : 'entries'}?`)) {
      return;
    }
    try {
      // One request, not one per entry. Firing a PUT per row through
      // Promise.all sent hundreds of concurrent writes at a 60/min limit, so
      // most came back 429 and the books were left half-approved — the worst
      // outcome for an approval, because nobody chose the resulting state.
      const res = await api.post(`/companies/${companyId}/transactions/batch-approve`, {
        ids: pending.map((t) => t.id),
      });
      const approved = res.data?.approved ?? pending.length;
      toast.success(`${approved} ${approved === 1 ? 'entry' : 'entries'} approved`);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Approval failed — nothing was changed');
      await loadData();
    }
  }

  const isIncome = type === 'income';
  const total = transactions.reduce((sum, t) => sum + Number(t.amount), 0);
  const count = transactions.length;
  const approvedCount = transactions.filter((t) => t.status === 'approved').length;
  const pendingCount = transactions.filter((t) => (t.status ?? 'pending') === 'pending').length;

  // Breakdown of the currently-loaded (filtered) entries by category, largest
  // first — resolves the name from the embedded category, falling back to the
  // loaded categories list by id.
  const byCategory = useMemo(() => {
    const catById = new Map(categories.map((c) => [String(c.id), c.name]));
    const map = new Map<string, { name: string; amount: number; count: number }>();
    for (const t of transactions) {
      const name = categoryName(t.category) || catById.get(String(t.category_id)) || 'Uncategorised';
      const slot = map.get(name) ?? { name, amount: 0, count: 0 };
      slot.amount += Number(t.amount ?? 0);
      slot.count += 1;
      map.set(name, slot);
    }
    return Array.from(map.values()).sort((a, b) => b.amount - a.amount);
  }, [transactions, categories]);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">{isIncome ? 'Income' : 'Expenses'}</h1>
          <p className="text-sm text-muted-foreground">
            {isIncome ? 'Track revenue and money coming in' : 'Track expenses and money going out'}
          </p>
        </div>
        <div className="flex items-center gap-2">
          {isSuperAdmin && selectedIds.size > 0 && (
            <Button
              variant="destructive"
              onClick={handleBulkDelete}
              disabled={bulkDeleting}
            >
              <Trash2 className="mr-2 h-4 w-4" />
              {bulkDeleting ? 'Deleting…' : `Delete ${selectedIds.size} selected`}
            </Button>
          )}
          {pendingCount > 0 && (
            <Button variant="outline" onClick={handleBulkApprove}>
              <CheckCircle2 className="mr-2 h-4 w-4 text-emerald-600" />
              Verify {pendingCount} Pending
            </Button>
          )}
          {canAdd && (
            <Button onClick={openCreate}>
              <Plus className="mr-2 h-4 w-4" /> New {isIncome ? 'Income' : 'Expense'}
            </Button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard
          title={`Total ${isIncome ? 'Income' : 'Expenses'}`}
          value={formatCurrency(total)}
          icon={
            isIncome ? (
              <TrendingUp className="h-4 w-4 text-emerald-500" />
            ) : (
              <TrendingDown className="h-4 w-4 text-red-500" />
            )
          }
        />
        <StatCard title="Total Entries" value={String(count)} icon={<TrendingUp className="h-4 w-4 text-blue-500" />} />
        <StatCard
          title="Approved"
          value={String(approvedCount)}
          icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Pending"
          value={String(pendingCount)}
          icon={<CheckCircle2 className={`h-4 w-4 ${pendingCount > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
        />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
            <div className="relative md:col-span-2">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Search particulars..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Combobox
              value={staffFilter}
              onChange={setStaffFilter}
              placeholder="Staff..."
              options={[
                { value: 'all', label: 'All Staff / Riders' },
                ...staffList.map((s) => ({ value: String(s.id), label: s.name })),
              ]}
            />
            <Combobox
              value={categoryFilter}
              onChange={setCategoryFilter}
              placeholder="Category..."
              options={[
                { value: 'all', label: 'All Categories' },
                ...categories.map((c) => ({ value: String(c.id), label: c.name })),
              ]}
            />
          </div>

          {/* Date range filter */}
          <div className="mt-3 flex flex-wrap items-center gap-2">
            <span className="text-sm font-medium text-muted-foreground">Date</span>
            {/* Shrawan–Ashad, converted from BS. Sets the same two dates the
                inputs beside it do, so the range stays the single source. */}
            <FiscalYearSelect
              startDate={startDate}
              endDate={endDate}
              onSelect={(s, e) => {
                setStartDate(s);
                setEndDate(e);
              }}
            />
            <Input
              type="date"
              className="h-9 w-auto"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
            />
            <span className="text-sm text-muted-foreground">to</span>
            <Input
              type="date"
              className="h-9 w-auto"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
            />
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const d = today();
                setStartDate(d);
                setEndDate(d);
              }}
            >
              Today
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const now = new Date();
                const fmt = (x: Date) =>
                  `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`;
                setStartDate(fmt(new Date(now.getFullYear(), now.getMonth(), 1)));
                setEndDate(fmt(new Date(now.getFullYear(), now.getMonth() + 1, 0)));
              }}
            >
              This month
            </Button>
            {(startDate || endDate) && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => {
                  setStartDate('');
                  setEndDate('');
                }}
              >
                Clear
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {!isLoading && byCategory.length > 0 && (
        <Card>
          <CardHeader className="pb-3">
            <CardTitle className="text-base">By category</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="space-y-2">
              {byCategory.map((c) => {
                const share = total > 0 ? c.amount / total : 0;
                return (
                  <div key={c.name} className="space-y-1">
                    <div className="flex items-center justify-between gap-3 text-sm">
                      <span className="min-w-0 truncate font-medium capitalize">{c.name}</span>
                      <span className="shrink-0 tabular-nums">
                        {formatCurrency(c.amount)}
                        <span className="ml-2 text-xs text-muted-foreground">
                          {(share * 100).toFixed(1)}% · {c.count}
                        </span>
                      </span>
                    </div>
                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                      <div
                        className={`h-full rounded-full ${isIncome ? 'bg-emerald-500' : 'bg-red-500'}`}
                        style={{ width: `${Math.max(share * 100, 1)}%` }}
                      />
                    </div>
                  </div>
                );
              })}
              <div className="flex items-center justify-between border-t pt-2 text-sm font-semibold">
                <span>Total</span>
                <span className="tabular-nums">{formatCurrency(total)}</span>
              </div>
            </div>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="flex flex-wrap items-center gap-2 text-base">
            {isIncome ? (
              <TrendingUp className="h-4 w-4 text-emerald-500" />
            ) : (
              <TrendingDown className="h-4 w-4 text-red-500" />
            )}
            {isIncome ? 'Income' : 'Expense'} Entries
            {(startDate || endDate) && (
              <span className="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary">
                {startDate || '…'} → {endDate || '…'}
              </span>
            )}
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : transactions.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {startDate || endDate
                ? `No ${type} entries for the selected date range`
                : `No ${type} entries yet`}
            </p>
          ) : (
            <>
            {/* Desktop: full table */}
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    {isSuperAdmin && (
                      <th className="py-2 px-3 w-10">
                        <input
                          type="checkbox"
                          aria-label="Select all visible entries"
                          className="h-4 w-4 cursor-pointer rounded border-input align-middle"
                          checked={allVisibleSelected}
                          ref={(el) => {
                            if (el) el.indeterminate = !allVisibleSelected && someVisibleSelected;
                          }}
                          onChange={toggleAllVisible}
                        />
                      </th>
                    )}
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((t) => (
                    <tr
                      key={t.id}
                      className={`border-b last:border-0 hover:bg-muted/40 ${
                        selectedIds.has(t.id)
                          ? 'bg-red-50/60'
                          : (t.status ?? 'pending') === 'pending'
                          ? 'bg-amber-50/40'
                          : ''
                      }`}
                    >
                      {isSuperAdmin && (
                        <td className="py-3 px-3 w-10">
                          <input
                            type="checkbox"
                            aria-label={`Select entry ${t.particulars}`}
                            className="h-4 w-4 cursor-pointer rounded border-input align-middle"
                            checked={selectedIds.has(t.id)}
                            onChange={() => toggleOne(t.id)}
                          />
                        </td>
                      )}
                      <td className="py-3 px-3 text-muted-foreground">
                        <div>{formatDate(t.date)}</div>
                        <div className="text-[11px] text-muted-foreground/70">{formatDateBS(t.date)} BS</div>
                      </td>
                      <td className="py-3 px-3 font-medium">
                        <div>{t.particulars}</div>
                        {/* Under the particulars rather than in a column of its
                            own: the table is already wide, and the supplier
                            reads as part of what the entry was for. */}
                        {type === 'expense' && t.vendor?.name && (
                          <div className="text-[11px] font-normal text-muted-foreground">
                            {t.vendor.name}
                          </div>
                        )}
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">{categoryName(t.category)}</td>
                      <td className="py-3 px-3 text-muted-foreground">{t.staff?.name ?? '—'}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">
                        <Badge variant="outline" className="capitalize">{pmLabel(t.payment_method)}</Badge>
                      </td>
                      <td className={`py-3 px-3 text-right font-semibold ${isIncome ? 'text-emerald-600' : 'text-red-600'}`}>
                        {formatCurrency(Number(t.amount))}
                      </td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            t.status === 'approved'
                              ? 'default'
                              : t.status === 'rejected'
                              ? 'destructive'
                              : 'secondary'
                          }
                        >
                          {t.status ?? 'pending'}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <CommentThread transactionId={t.id} />
                          <EntryActionsSheet
                            title={`${isIncome ? 'Income' : 'Expense'} — ${t.particulars}`}
                            entryId={t.id}
                            companyId={companyId}
                            module="transactions"
                            status={t.status}
                            approveUrl={`/companies/${companyId}/transactions/${t.id}/approve`}
                            rejectUrl={`/companies/${companyId}/transactions/${t.id}/reject`}
                            onChanged={loadData}
                            onEdit={() => openEdit(t)}
                            details={[
                              { label: 'Date', value: `${formatDate(t.date)} · ${formatDateBS(t.date)} BS` },
                              { label: 'Amount', value: formatCurrency(Number(t.amount)) },
                              { label: 'Category', value: categoryName(t.category) || '—' },
                              { label: 'Method', value: pmLabel(t.payment_method) },
                              { label: 'Reference', value: t.reference || '—' },
                            ]}
                          />
                          {canDelete && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => confirmDelete({ id: t.id, label: `${t.particulars || type} — ${formatCurrency(Number(t.amount))}` })}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 bg-muted/40 font-semibold">
                    <td className="py-3 px-3" colSpan={isSuperAdmin ? 5 : 4}>
                      Total — {transactions.length} {transactions.length === 1 ? 'entry' : 'entries'}
                    </td>
                    <td className="py-3 px-3" />
                    <td className={`py-3 px-3 text-right ${isIncome ? 'text-emerald-700' : 'text-red-700'}`}>
                      {formatCurrency(total)}
                    </td>
                    <td className="py-3 px-3" colSpan={2} />
                  </tr>
                </tfoot>
              </table>
            </div>

            {/* Mobile: stacked cards so every field is visible without horizontal scroll */}
            <div className="space-y-3 sm:hidden">
              {pageRows.map((t) => {
                const selected = selectedIds.has(t.id);
                const isPending = (t.status ?? 'pending') === 'pending';
                return (
                  <div
                    key={t.id}
                    className={`rounded-lg border p-3 ${
                      selected ? 'bg-red-50/60' : isPending ? 'bg-amber-50/40' : 'bg-card'
                    }`}
                  >
                    <div className="flex items-start justify-between gap-3">
                      <div className="flex min-w-0 items-start gap-2">
                        {isSuperAdmin && (
                          <input
                            type="checkbox"
                            aria-label={`Select entry ${t.particulars}`}
                            className="mt-1 h-4 w-4 shrink-0 cursor-pointer rounded border-input"
                            checked={selected}
                            onChange={() => toggleOne(t.id)}
                          />
                        )}
                        <div className="min-w-0">
                          <p className="break-words font-medium">{t.particulars}</p>
                          <p className="text-xs text-muted-foreground">
                            {formatDate(t.date)} · {formatDateBS(t.date)} BS
                          </p>
                        </div>
                      </div>
                      <p
                        className={`shrink-0 text-right font-semibold tabular-nums ${
                          isIncome ? 'text-emerald-600' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(Number(t.amount))}
                      </p>
                    </div>

                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Category: {categoryName(t.category) || '—'}</span>
                      <span>Staff: {t.staff?.name ?? '—'}</span>
                      {type === 'expense' && t.vendor?.name && <span>Supplier: {t.vendor.name}</span>}
                      <Badge variant="outline" className="capitalize">
                        {pmLabel(t.payment_method)}
                      </Badge>
                      <Badge
                        variant={
                          t.status === 'approved'
                            ? 'default'
                            : t.status === 'rejected'
                            ? 'destructive'
                            : 'secondary'
                        }
                      >
                        {t.status ?? 'pending'}
                      </Badge>
                    </div>

                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <CommentThread transactionId={t.id} />
                      <EntryActionsSheet
                        title={`${isIncome ? 'Income' : 'Expense'} — ${t.particulars}`}
                        entryId={t.id}
                        companyId={companyId}
                        module="transactions"
                        status={t.status}
                        approveUrl={`/companies/${companyId}/transactions/${t.id}/approve`}
                        rejectUrl={`/companies/${companyId}/transactions/${t.id}/reject`}
                        onChanged={loadData}
                        onEdit={() => openEdit(t)}
                        details={[
                          { label: 'Date', value: formatDate(t.date) },
                          { label: 'Amount', value: formatCurrency(Number(t.amount)) },
                          { label: 'Category', value: categoryName(t.category) || '—' },
                          { label: 'Method', value: pmLabel(t.payment_method) },
                          { label: 'Reference', value: t.reference || '—' },
                        ]}
                      />
                      {canDelete && (
                        <Button
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() =>
                            confirmDelete({
                              id: t.id,
                              label: `${t.particulars || type} — ${formatCurrency(Number(t.amount))}`,
                            })
                          }
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                    </div>
                  </div>
                );
              })}
              <div className="flex items-center justify-between rounded-lg border-2 bg-muted/40 px-3 py-2 text-sm font-semibold">
                <span>
                  Total — {transactions.length} {transactions.length === 1 ? 'entry' : 'entries'}
                </span>
                <span className={`tabular-nums ${isIncome ? 'text-emerald-700' : 'text-red-700'}`}>
                  {formatCurrency(total)}
                </span>
              </div>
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
            <DialogTitle>
              {editingId ? `Edit ${isIncome ? 'Income' : 'Expense'}` : `New ${isIncome ? 'Income' : 'Expense'}`}
            </DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            {canSettleLoan && !editingId && (
              <div className="rounded-md border border-dashed p-3 space-y-3">
                <label className="flex items-center gap-2 text-sm font-medium cursor-pointer">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-input"
                    checked={settleLoan}
                    onChange={(e) => {
                      setSettleLoan(e.target.checked);
                      if (!e.target.checked) setSettleLoanId('');
                    }}
                  />
                  Settle a loan / payable instead
                </label>
                {settleLoan && (
                  <div className="space-y-2">
                    <Label>Loan / payable to settle</Label>
                    <Select value={settleLoanId} onValueChange={onSelectLoan}>
                      <SelectTrigger>
                        <SelectValue placeholder={loans.length ? 'Select an outstanding entry' : 'No outstanding loans/payables'} />
                      </SelectTrigger>
                      <SelectContent>
                        {loans.map((l) => {
                          const out = Number(l.amount) - Number(l.paid_amount ?? 0);
                          return (
                            <SelectItem key={l.id} value={String(l.id)}>
                              {l.counterparty} — {formatCurrency(out)} outstanding
                              {l.type === 'loan_borrowed' ? ' (loan)' : ' (payable)'}
                            </SelectItem>
                          );
                        })}
                      </SelectContent>
                    </Select>
                    {selectedLoan && (
                      <p className="text-xs text-muted-foreground">
                        {formatCurrency(loanOutstanding)} still outstanding. The amount below is
                        paid from the selected method and reduces this balance — it is not
                        counted as an expense.
                      </p>
                    )}
                  </div>
                )}
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
                {form.date && (
                  <p className="text-xs text-muted-foreground">{formatDateBS(form.date)} BS</p>
                )}
              </div>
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
            </div>
            {!settleLoan && (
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
                    {categories.map((c) => (
                      <SelectItem key={c.id} value={String(c.id)}>
                        {c.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            <div className="space-y-2">
              <Label>{settleLoan ? 'Paid from' : 'Payment Method'}</Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={form.payment_method}
                onChange={(v) => setForm({ ...form, payment_method: v })}
              />
            </div>
            {!settleLoan && (
            <>
            <div className="space-y-2">
              <Label>Particulars</Label>
              <Textarea
                value={form.particulars}
                onChange={(e) => setForm({ ...form, particulars: e.target.value })}
                placeholder="Description"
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
            <div className="space-y-2">
              <Label>Staff / Rider (optional)</Label>
              <Combobox
                value={form.staff_id || 'none'}
                onChange={(v) => setForm({ ...form, staff_id: v === 'none' ? '' : v })}
                placeholder="None"
                options={[
                  { value: 'none', label: '— Not tied to a staff member —' },
                  ...staffList.map((s) => ({ value: String(s.id), label: s.name })),
                ]}
              />
              {/* An empty picker with no explanation reads as a broken field.
                  The two reasons are different problems with different fixes,
                  so they say so rather than both showing an empty list. */}
              {staffList.length > 0 ? (
                <p className="text-xs text-muted-foreground">
                  Tag this entry to a rider so it shows up on their activity in Staff &amp; Riders.
                </p>
              ) : can('staff', 'view') ? (
                <p className="text-xs text-muted-foreground">
                  No staff or riders on this company yet — add them under Staff &amp; Riders first.
                </p>
              ) : (
                <p className="text-xs text-amber-600">
                  Staff &amp; Riders is switched off for this company, so there is nobody to tag.
                  Turn it on in Settings → Modules.
                </p>
              )}
            </div>
            {type === 'expense' && (
              <div className="space-y-2">
                <Label>Supplier (optional)</Label>
                <Combobox
                  value={form.vendor_id || 'none'}
                  onChange={(v) => setForm({ ...form, vendor_id: v === 'none' ? '' : v })}
                  placeholder="None"
                  emptyText="No supplier found"
                  options={[
                    { value: 'none', label: '— No supplier —' },
                    ...vendorList.map((v) => ({ value: v.id, label: v.name })),
                  ]}
                />
                {/* Rendered even with an empty list, unlike the vehicle field:
                    "there is no supplier option" was the actual complaint, and
                    a field that vanishes silently is indistinguishable from one
                    that was never built. Each empty case names its own fix. */}
                {vendorList.length > 0 ? (
                  <p className="text-xs text-muted-foreground">
                    Tag the supplier this was paid to, so spend per supplier is answerable
                    without reading every particulars line.
                  </p>
                ) : can('vendors', 'view') ? (
                  <p className="text-xs text-muted-foreground">
                    No suppliers on this company yet — add them under Vendors first.
                  </p>
                ) : (
                  <p className="text-xs text-amber-600">
                    Vendors is switched off for this company, so there are no suppliers to
                    pick. Turn it on in Settings → Modules.
                  </p>
                )}
              </div>
            )}
            {type === 'expense' && vehicleList.length > 0 && (
              <div className="space-y-2">
                <Label>Vehicle (optional)</Label>
                <Combobox
                  value={form.vehicle_id || 'none'}
                  onChange={(v) => setForm({ ...form, vehicle_id: v === 'none' ? '' : v })}
                  placeholder="None"
                  options={[
                    { value: 'none', label: '— Not tied to a vehicle —' },
                    ...vehicleList.map((a) => ({
                      value: String(a.id),
                      label: a.code ? `${a.name} (${a.code})` : a.name,
                    })),
                  ]}
                />
                <p className="text-xs text-muted-foreground">
                  Tag fuel, maintenance, or repair costs to a vehicle from Assets to see
                  per-vehicle running costs in Logistics Reports.
                </p>
              </div>
            )}
            <AttachmentsInput
              entityType="transactions"
              entityId={editingId}
              pendingFiles={pendingFiles}
              onPendingChange={setPendingFiles}
            />
            </>
            )}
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
                {saving ? 'Saving...' : settleLoan ? 'Record payment' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}
