import { useEffect, useMemo, useRef, useState } from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { Plus, Trash2, Coins, AlertTriangle } from 'lucide-react';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { linkDays, readDailyCash, type DailyCashLink } from '@/lib/dailyCashLink';
import { pendingNetParams } from '@/lib/pendingNet';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { RiderCollectionsBanner } from '@/components/dashboard/RiderCollectionsBanner';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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

interface CashLine {
  payment_method: string;
  category: string;
  description: string;
  amount: string;
}

interface DailyCash {
  id: number;
  staff_id: number;
  staff_name: string;
  date: string;
  category: string;
  payment_method?: string;
  amount: number;
  description: string;
  lines?: Array<{ payment_method?: string; category?: string; description?: string; amount: number }>;
  status: 'pending' | 'approved' | 'rejected';
  daily_collection_id?: string | null;
}

interface Staff {
  id: number;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

// Daily Cash records money flowing INTO the company on behalf of a
// rider (rider's own collection) or on behalf of a vendor (COD held
// for cashout). Expenses (fuel, office, etc.) belong in the Expenses
// module — entering them here books them as outflows on the wrong
// ledger and pulls Contra Entries balances negative. See
// PaymentBalanceService::isInflowCategory; the values must match.
const INFLOW_CATEGORIES: { value: string; label: string }[] = [
  { value: 'COD collection', label: 'COD collection (rider → vendor)' },
  { value: 'rider_collection', label: 'Rider collection (rider → company)' },
];
const DEFAULT_CATEGORY = 'COD collection';
const isInflowCategory = (c: string | null | undefined) =>
  !!c && INFLOW_CATEGORIES.some((o) => o.value === c);

const emptyLine = (): CashLine => ({
  payment_method: '',
  category: DEFAULT_CATEGORY,
  description: '',
  amount: '',
});

const emptyForm = {
  staff_id: '',
  date: today(),
  lines: [emptyLine()] as CashLine[],
};

/** How far back this screen opens on. Widen with the date filter. */
const DEFAULT_WINDOW_DAYS = 90;

function daysAgo(n: number): string {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toISOString().split('T')[0];
}

/** What the page opens on: the rider and days of a Money Check line, or the usual window. */
const opening = (link: DailyCashLink | null) => ({
  date: '',
  start_date: link?.from ?? daysAgo(DEFAULT_WINDOW_DAYS),
  end_date: link?.to ?? '',
  staff_id: link?.staff_id ?? 'all',
  status: 'all',
  /** Still showing what the link asked for. */
  linked: link !== null,
});

export default function DailyCashPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [address, setAddress] = useSearchParams();
  const { methods: paymentMethods } = usePaymentMethods(companyId);
  const methodLabels = useMemo(
    () => Object.fromEntries(paymentMethods.map((m) => [m.key, m.label])),
    [paymentMethods],
  );
  const [entries, setEntries] = useState<DailyCash[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  /*
   * Opens on a window rather than every collection ever recorded — see the note
   * in loadData. Range mode by default because that is what a window is, and
   * because a single day would hide yesterday's unapproved cash, which is the
   * thing this screen exists to catch.
   */
  const [filters, setFilters] = useState(() => opening(readDailyCash(address)));
  const [rangeMode, setRangeMode] = useState(true);
  // Category is filtered client-side (entries can carry per-line categories, so
  // there's no single server column to filter on) — kept out of `filters` so it
  // doesn't trigger a refetch.
  const [categoryFilter, setCategoryFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  // A new address while the page is open: Show all, or Daily Cash in the menu.
  const opened = useRef(address.toString());
  useEffect(() => {
    if (opened.current === address.toString()) return;
    opened.current = address.toString();
    setRangeMode(true);
    setCategoryFilter('all');
    setFilters(opening(readDailyCash(address)));
  }, [address]);

  useEffect(() => {
    loadData();
  }, [companyId, filters]);

  useEffect(() => {
    setPage(1);
  }, [filters, categoryFilter, perPage]);

  // Every category present in the loaded entries (row-level or per-line).
  function rowCategories(d: DailyCash): string[] {
    if (Array.isArray(d.lines) && d.lines.length > 0) {
      return d.lines.map((l) => String(l.category ?? d.category ?? 'uncategorised'));
    }
    return [String(d.category ?? 'uncategorised')];
  }

  const categoryOptions = useMemo(() => {
    const set = new Set<string>();
    for (const d of entries) rowCategories(d).forEach((c) => set.add(c));
    return Array.from(set).sort();
  }, [entries]);

  const visibleEntries = useMemo(() => {
    if (categoryFilter === 'all') return entries;
    return entries.filter((d) => rowCategories(d).includes(categoryFilter));
  }, [entries, categoryFilter]);

  const pageRows = useMemo(
    () => visibleEntries.slice((page - 1) * perPage, page * perPage),
    [visibleEntries, page, perPage],
  );

  // Per-row breakdown by payment method (derived from line items, falling
  // back to the row's top-level payment_method when no lines are stored).
  function rowMethodTotals(d: DailyCash): Record<string, number> {
    const totals: Record<string, number> = {};
    if (Array.isArray(d.lines) && d.lines.length > 0) {
      for (const l of d.lines) {
        const m = String(l.payment_method ?? 'other');
        totals[m] = (totals[m] ?? 0) + Number(l.amount ?? 0);
      }
    } else {
      const m = String(d.payment_method ?? 'other');
      totals[m] = Number(d.amount ?? 0);
    }
    return totals;
  }

  // Columns shown follow the methods that actually appear in the data.
  const methodColumns = useMemo(() => {
    const set = new Set<string>();
    for (const d of visibleEntries) Object.keys(rowMethodTotals(d)).forEach((m) => set.add(m));
    return Array.from(set).sort();
  }, [visibleEntries]);

  const totalsByMethod = useMemo(() => {
    const totals: Record<string, number> = {};
    for (const d of visibleEntries) {
      const t = rowMethodTotals(d);
      for (const [m, v] of Object.entries(t)) totals[m] = (totals[m] ?? 0) + v;
    }
    return totals;
  }, [visibleEntries]);

  // The line on top says what is shown for as long as the rider and days are the link's.
  const link = useMemo<DailyCashLink | null>(
    () => (filters.linked ? { staff_id: filters.staff_id, from: filters.start_date, to: filters.end_date } : null),
    [filters.linked, filters.staff_id, filters.start_date, filters.end_date],
  );
  const linkedName = filters.staff_id === 'all'
    ? 'all staff'
    : staffList.find((s) => String(s.id) === filters.staff_id)?.name ?? entries[0]?.staff_name ?? 'this rider';

  function methodLabel(key: string): string {
    // Prefer the live label configured in Settings → Payment Methods; fall
    // back to a title-cased key for legacy/unknown values.
    return methodLabels[key] ?? key.charAt(0).toUpperCase() + key.slice(1).replace(/_/g, ' ');
  }

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (!rangeMode && filters.date) params.date = filters.date;
      if (rangeMode && filters.start_date) params.start_date = filters.start_date;
      if (rangeMode && filters.end_date) params.end_date = filters.end_date;
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id;
      if (filters.status !== 'all') params.status = filters.status;

      // Every filter except the dates, for the pending net below. Passing only
      // { status } merged pending rows back in past the staff filter, so
      // filtering to one rider still showed everybody else's unapproved cash.
      const pendingParams = pendingNetParams(params);
      const [cashRows, staffRows, pendingAnyDate] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/daily-cash`, params),
        fetchAllPages<any>(`/companies/${companyId}/staff/options`),
        // Collections still awaiting approval, whatever their date.
        //
        // The window above is what makes this page open quickly; this is what
        // makes the window safe. Narrowing the view must never hide money
        // somebody still has to approve, and cash sitting unapproved from three
        // months ago is precisely what a date filter would bury.
        //
        // A Money Check line asks about one rider's days, says so on top and has
        // Show all beside it, so nothing is added to it.
        filters.status === 'all' && !filters.linked
          ? fetchAllPages<any>(`/companies/${companyId}/daily-cash`, pendingParams)
              .catch(() => [] as any[])
          : Promise.resolve([] as any[]),
      ]);

      const seen = new Set(cashRows.map((r: any) => String(r.id)));
      setEntries([
        ...cashRows,
        ...pendingAnyDate.filter((r: any) => !seen.has(String(r.id))),
      ]);
      setStaffList(staffRows);
    } catch {
      toast.error('Failed to load daily cash entries');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ staff_id: '', date: today(), lines: [emptyLine()] });
    setPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(d: DailyCash) {
    setEditingId(d.id);
    const lines: CashLine[] = Array.isArray(d.lines) && d.lines.length > 0
      ? d.lines.map((l) => ({
          payment_method: l.payment_method ?? d.payment_method ?? 'cash',
          // Legacy rows may carry expense categories like 'fuel' that the
          // form now rejects. Preserve the raw value so admins can see /
          // override it; the Save handler validates before submission.
          category: l.category ?? d.category ?? DEFAULT_CATEGORY,
          description: l.description ?? '',
          amount: String(l.amount ?? 0),
        }))
      : [{
          payment_method: d.payment_method ?? 'cash',
          category: d.category ?? DEFAULT_CATEGORY,
          description: d.description ?? '',
          amount: String(d.amount ?? ''),
        }];
    setForm({
      staff_id: String(d.staff_id),
      date: d.date?.split('T')[0] ?? today(),
      lines,
    });
    setPendingFiles([]);
    setModalOpen(true);
  }

  const linesTotal = form.lines.reduce((s, l) => s + (parseFloat(l.amount) || 0), 0);

  function updateLine(idx: number, patch: Partial<CashLine>) {
    const next = form.lines.map((l, i) => (i === idx ? { ...l, ...patch } : l));
    setForm({ ...form, lines: next });
  }
  function addLine() {
    setForm({ ...form, lines: [...form.lines, emptyLine()] });
  }
  function removeLine(idx: number) {
    if (form.lines.length <= 1) return;
    setForm({ ...form, lines: form.lines.filter((_, i) => i !== idx) });
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.staff_id) {
      toast.error('Staff is required');
      return;
    }
    const cleanLines = form.lines
      .filter((l) => parseFloat(l.amount) > 0)
      .map((l) => ({
        payment_method: l.payment_method,
        category: l.category,
        description: l.description || null,
        amount: parseFloat(l.amount),
      }));
    if (cleanLines.length === 0) {
      toast.error('Add at least one line with an amount');
      return;
    }
    const offender = cleanLines.find((l) => !isInflowCategory(l.category));
    if (offender) {
      toast.error(
        `Daily Cash only records money coming IN (rider/COD collection). "${offender.category}" looks like an expense — use the Expenses module instead.`,
      );
      return;
    }
    try {
      setSaving(true);
      const first = cleanLines[0];
      const payload: Record<string, unknown> = {
        staff_id: form.staff_id,
        date: form.date,
        category: first.category,
        payment_method: first.payment_method,
        description: cleanLines.length === 1 ? first.description : null,
        amount: cleanLines.reduce((s, l) => s + l.amount, 0),
        lines: cleanLines,
        status: 'pending',
      };
      let savedId: number | string;
      if (editingId) {
        await api.put(`/companies/${companyId}/daily-cash/${editingId}`, payload);
        savedId = editingId;
        toast.success('Entry updated');
      } else {
        const res = await api.post(`/companies/${companyId}/daily-cash`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        toast.success('Entry created');
        setPage(1);
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('daily_cash', savedId, pendingFiles);
        } catch {
          toast.error('Entry saved but some attachments failed to upload');
        }
      }
      setPendingFiles([]);
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save entry');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/daily-cash/${id}`, { data: { reason } });
      toast.success('Entry deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  });

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Daily Cash</h1>
          <p className="text-sm text-muted-foreground">Daily cash expense entries</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Entry
        </Button>
      </div>

      {link && (
        <Card>
          <CardContent className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3 sm:py-3">
            <p role="status" className="min-w-0 break-words text-sm">
              From Money Check: only <span className="font-medium capitalize">{linkedName}</span>, {linkDays(link)}.
            </p>
            <Button size="sm" variant="outline" onClick={() => setAddress({}, { replace: true })}>Show all</Button>
          </CardContent>
        </Card>
      )}

      <RiderCollectionsBanner companyId={companyId} only={link} onChanged={loadData} />

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div className="md:col-span-3 flex items-center gap-2">
              <Button
                type="button"
                size="sm"
                variant={!rangeMode ? 'default' : 'outline'}
                onClick={() => setRangeMode(false)}
              >
                Single Day
              </Button>
              <Button
                type="button"
                size="sm"
                variant={rangeMode ? 'default' : 'outline'}
                onClick={() => setRangeMode(true)}
              >
                Range
              </Button>
            </div>
            {!rangeMode ? (
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={filters.date}
                  onChange={(e) => setFilters({ ...filters, date: e.target.value, linked: false })}
                />
              </div>
            ) : (
              <>
                <div className="space-y-2">
                  <Label>From</Label>
                  <Input
                    type="date"
                    value={filters.start_date}
                    onChange={(e) => setFilters({ ...filters, start_date: e.target.value, linked: false })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>To</Label>
                  <Input
                    type="date"
                    value={filters.end_date}
                    onChange={(e) => setFilters({ ...filters, end_date: e.target.value, linked: false })}
                  />
                </div>
              </>
            )}
            <div className="space-y-2">
              <Label>Staff</Label>
              <Select value={filters.staff_id} onValueChange={(v) => setFilters({ ...filters, staff_id: v, linked: false })}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All staff</SelectItem>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Status</Label>
              <Select value={filters.status} onValueChange={(v) => setFilters({ ...filters, status: v })}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All statuses</SelectItem>
                  <SelectItem value="pending">Pending</SelectItem>
                  <SelectItem value="approved">Approved</SelectItem>
                  <SelectItem value="rejected">Rejected</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Category</Label>
              <Select value={categoryFilter} onValueChange={setCategoryFilter}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All categories</SelectItem>
                  {categoryOptions.map((c) => (
                    <SelectItem key={c} value={c}>{methodLabel(c)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Coins className="h-4 w-4" /> Entries
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : visibleEntries.length === 0 ? (
            <EmptyState title="No entries for these filters">
              {link ? 'An entry that still needs approval is above. If there is none, try a wider date range.' : 'Try a wider date range, or another staff member.'}
            </EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    {methodColumns.map((m) => (
                      <th
                        key={m}
                        className="py-2 px-3 text-right font-semibold text-muted-foreground"
                      >
                        {methodLabel(m)}
                      </th>
                    ))}
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((d) => {
                    const row = rowMethodTotals(d);
                    const rowTotal = Object.values(row).reduce((s, v) => s + v, 0);
                    return (
                    <tr key={d.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(d.date)}</td>
                      <td className="py-3 px-3 font-medium">{d.staff_name}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{d.category}</td>
                      {methodColumns.map((m) => (
                        <td key={m} className="py-3 px-3 text-right tabular-nums text-muted-foreground">
                          {row[m] ? formatCurrency(row[m]) : '—'}
                        </td>
                      ))}
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(rowTotal)}</td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            d.status === 'approved' ? 'default' : d.status === 'rejected' ? 'destructive' : 'secondary'
                          }
                        >
                          {d.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <EntryActionsSheet
                            title={`Daily Cash — ${d.staff_name} (${formatDate(d.date)})`}
                            entryId={d.id}
                            companyId={companyId}
                            module="daily_cash"
                            status={d.status}
                            approveUrl={`/companies/${companyId}/daily-cash/${d.id}/approve`}
                            rejectUrl={`/companies/${companyId}/daily-cash/${d.id}/reject`}
                            onChanged={loadData}
                            onEdit={() => openEdit(d)}
                            details={[
                              { label: 'Date', value: formatDate(d.date) },
                              { label: 'Staff', value: d.staff_name },
                              { label: 'Category', value: d.category },
                              { label: 'Amount', value: formatCurrency(Number(d.amount)) },
                              { label: 'Description', value: d.description || '—' },
                            ]}
                            extraAttachments={
                              d.daily_collection_id
                                ? [
                                    {
                                      label: "Rider's submission attachments",
                                      entityType: 'daily_collections',
                                      entityId: d.daily_collection_id,
                                      emptyText: 'Rider submitted no attachments.',
                                    },
                                  ]
                                : undefined
                            }
                          />
                          <Button aria-label="Delete" size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => confirmDelete({ id: d.id, label: `${d.staff_name ?? 'Daily cash'} — ${formatCurrency(Number(d.amount))}` })}>
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                    );
                  })}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 bg-muted/40 font-semibold">
                    <td className="py-3 px-3" colSpan={3}>
                      Total — {visibleEntries.length} {visibleEntries.length === 1 ? 'entry' : 'entries'}
                    </td>
                    {methodColumns.map((m) => (
                      <td key={m} className="py-3 px-3 text-right tabular-nums">
                        {totalsByMethod[m] ? formatCurrency(totalsByMethod[m]) : '—'}
                      </td>
                    ))}
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(visibleEntries.reduce((s, d) => s + Number(d.amount ?? 0), 0))}
                    </td>
                    <td className="py-3 px-3" colSpan={2} />
                  </tr>
                </tfoot>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((d) => {
                const row = rowMethodTotals(d);
                const rowTotal = Object.values(row).reduce((s, v) => s + v, 0);
                return (
                  <div key={d.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{d.staff_name}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(d.date)}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(rowTotal)}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="capitalize">Category: {d.category}</span>
                      {methodColumns.map((m) => (
                        <span key={m}>
                          {methodLabel(m)}: {row[m] ? formatCurrency(row[m]) : '—'}
                        </span>
                      ))}
                      <Badge
                        variant={
                          d.status === 'approved' ? 'default' : d.status === 'rejected' ? 'destructive' : 'secondary'
                        }
                      >
                        {d.status}
                      </Badge>
                    </div>
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <EntryActionsSheet
                        title={`Daily Cash — ${d.staff_name} (${formatDate(d.date)})`}
                        entryId={d.id}
                        companyId={companyId}
                        module="daily_cash"
                        status={d.status}
                        approveUrl={`/companies/${companyId}/daily-cash/${d.id}/approve`}
                        rejectUrl={`/companies/${companyId}/daily-cash/${d.id}/reject`}
                        onChanged={loadData}
                        onEdit={() => openEdit(d)}
                        details={[
                          { label: 'Date', value: formatDate(d.date) },
                          { label: 'Staff', value: d.staff_name },
                          { label: 'Category', value: d.category },
                          { label: 'Amount', value: formatCurrency(Number(d.amount)) },
                          { label: 'Description', value: d.description || '—' },
                        ]}
                        extraAttachments={
                          d.daily_collection_id
                            ? [
                                {
                                  label: "Rider's submission attachments",
                                  entityType: 'daily_collections',
                                  entityId: d.daily_collection_id,
                                  emptyText: 'Rider submitted no attachments.',
                                },
                              ]
                            : undefined
                        }
                      />
                      <Button aria-label="Delete" size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => confirmDelete({ id: d.id, label: `${d.staff_name ?? 'Daily cash'} — ${formatCurrency(Number(d.amount))}` })}>
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    </div>
                  </div>
                );
              })}
              <div className="rounded-lg border-t-2 bg-muted/40 p-3 text-sm font-semibold">
                <div className="flex items-start justify-between gap-3">
                  <span>
                    Total — {visibleEntries.length} {visibleEntries.length === 1 ? 'entry' : 'entries'}
                  </span>
                  <span className="shrink-0 text-right tabular-nums">
                    {formatCurrency(visibleEntries.reduce((s, d) => s + Number(d.amount ?? 0), 0))}
                  </span>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                  {methodColumns.map((m) => (
                    <span key={m}>
                      {methodLabel(m)}: {totalsByMethod[m] ? formatCurrency(totalsByMethod[m]) : '—'}
                    </span>
                  ))}
                </div>
              </div>
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={visibleEntries.length}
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
            <DialogTitle>{editingId ? 'Edit Entry' : 'New Entry'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Staff</Label>
                <Select value={form.staff_id} onValueChange={(v) => setForm({ ...form, staff_id: v })}>
                  <SelectTrigger><SelectValue placeholder="Select staff" /></SelectTrigger>
                  <SelectContent>
                    {staffList.map((s) => (
                      <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Date</Label>
                <Input type="date" value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} required />
              </div>
            </div>
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <Label>Lines</Label>
                <Button type="button" size="sm" variant="outline" onClick={addLine}>
                  <Plus className="mr-1 h-3.5 w-3.5" /> Add line
                </Button>
              </div>
              <div className="space-y-2 rounded-md border bg-muted/20 p-2">
                {form.lines.map((line, i) => (
                  <div key={i} className="rounded border bg-background p-2 space-y-2">
                    <div className="grid grid-cols-[1fr_1fr_140px_auto] gap-2">
                      <div className="space-y-1">
                        <Label className="text-[11px] text-muted-foreground">Payment method</Label>
                        <PaymentMethodSelect
                          companyId={companyId}
                          value={line.payment_method}
                          onChange={(v) => updateLine(i, { payment_method: v })}
                          className="h-8"
                        />
                      </div>
                      <div className="space-y-1">
                        <Label className="text-[11px] text-muted-foreground">Category</Label>
                        <Select
                          value={isInflowCategory(line.category) ? line.category : ''}
                          onValueChange={(v) => updateLine(i, { category: v })}
                        >
                          <SelectTrigger className="h-10 sm:h-8">
                            <SelectValue placeholder="Select…" />
                          </SelectTrigger>
                          <SelectContent>
                            {INFLOW_CATEGORIES.map((opt) => (
                              <SelectItem key={opt.value} value={opt.value}>
                                {opt.label}
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                        {line.category && !isInflowCategory(line.category) && (
                          <p className="flex items-start gap-1 text-[11px] text-amber-600">
                            <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0" />
                            <span>
                              Legacy category &quot;{line.category}&quot; — pick an inflow
                              option above or move this row to Expenses.
                            </span>
                          </p>
                        )}
                      </div>
                      <div className="space-y-1">
                        <Label className="text-[11px] text-muted-foreground">Amount</Label>
                        <Input
                          className="h-8 text-right"
                          type="number"
                          step="0.01"
                          min="0"
                          value={line.amount}
                          onChange={(e) => updateLine(i, { amount: e.target.value })}
                        />
                      </div>
                      <Button aria-label="Delete"
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="self-end text-red-600"
                        disabled={form.lines.length <= 1}
                        onClick={() => removeLine(i)}
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    </div>
                    <div className="space-y-1">
                      <Label className="text-[11px] text-muted-foreground">Description</Label>
                      <Input
                        className="h-8"
                        placeholder="Optional note for this line"
                        value={line.description}
                        onChange={(e) => updateLine(i, { description: e.target.value })}
                      />
                    </div>
                  </div>
                ))}
                <div className="flex items-center justify-between rounded border-t bg-muted/40 px-2 py-1.5 text-sm">
                  <span className="font-medium">Total</span>
                  <span className="font-bold">{formatCurrency(linesTotal)}</span>
                </div>
              </div>
            </div>
            <AttachmentsInput
              entityType="daily_cash"
              entityId={editingId}
              pendingFiles={pendingFiles}
              onPendingChange={setPendingFiles}
            />
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>Cancel</Button>
              <Button type="submit" disabled={saving}>{saving ? 'Saving...' : editingId ? 'Update' : 'Create'}</Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}
