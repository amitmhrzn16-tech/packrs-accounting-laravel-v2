import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Repeat, ArrowRight, TrendingDown, TrendingUp, Landmark, X } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import AccountBalancesCard from '@/components/dashboard/AccountBalancesCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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

interface BankAccount {
  id: string;
  bank_name?: string;
  account_name?: string;
  account_number?: string;
}

interface ContraEntry {
  id: string;
  date: string;
  reference?: string;
  from_method?: string;
  to_method?: string;
  from_account_id: string | null;
  to_account_id: string | null;
  amount: number;
  notes?: string;
  from_account?: BankAccount;
  to_account?: BankAccount;
}

interface PaymentMethodOption {
  key: string;
  label: string;
}

const today = () => new Date().toISOString().split('T')[0];

const DEFAULT_METHODS: PaymentMethodOption[] = [
  { key: 'cash', label: 'Cash' },
  { key: 'bank', label: 'Bank' },
  { key: 'esewa', label: 'Esewa' },
  { key: 'cheque', label: 'Cheque' },
];

const emptyForm = {
  date: today(),
  reference: '',
  from_method: 'cash',
  to_method: 'esewa',
  from_account_id: '',
  to_account_id: '',
  amount: '',
  notes: '',
};

const emptyBankForm = {
  account_name: '',
  bank_name: '',
  account_number: '',
  branch: '',
  account_type: 'savings',
  opening_balance: '0',
};

function accountLabel(a?: BankAccount) {
  if (!a) return '—';
  return a.bank_name || a.account_name || a.account_number || `Account ${a.id}`;
}

function endpointLabel(
  method: string | undefined,
  account: BankAccount | undefined,
  methods: PaymentMethodOption[],
): string {
  if (!method) return '—';
  if (method === 'bank') return account ? `Bank · ${accountLabel(account)}` : 'Bank';
  if (method === 'rider_collection') return 'Rider collection';
  if (method === 'vendor_cashout') return 'Vendor (COD cashout)';
  const found =
    methods.find((m) => m.key === method) ?? DEFAULT_METHODS.find((m) => m.key === method);
  return found?.label ?? method.charAt(0).toUpperCase() + method.slice(1);
}

export default function ContraEntriesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canViewBankRecon = can('bank_recon', 'view');
  const [entries, setEntries] = useState<ContraEntry[]>([]);
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  // Payment methods come from the shared Settings → Payment Methods source
  // (same as every other module) so Contra stays in sync with what's added
  // there. `methods` = active (shown in the selects); `allMethods` also
  // includes deactivated ones so historical entries still render a label.
  const { active: hookMethods, methods: allMethodsRaw } = usePaymentMethods(companyId);
  const methods: PaymentMethodOption[] = hookMethods.length
    ? hookMethods.map((m) => ({ key: m.key, label: m.label }))
    : DEFAULT_METHODS;
  const allMethods: PaymentMethodOption[] = allMethodsRaw.length
    ? allMethodsRaw.map((m) => ({ key: m.key, label: m.label }))
    : DEFAULT_METHODS;
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [balances, setBalances] = useState<Record<string, { label: string; balance: number; approved_balance: number; pending_out: number }>>({});
  const [companyKind, setCompanyKind] = useState<string | null>(null);
  const [bankModalOpen, setBankModalOpen] = useState(false);
  const [bankSaving, setBankSaving] = useState(false);
  const [bankForm, setBankForm] = useState(emptyBankForm);
  const [bankSide, setBankSide] = useState<'from' | 'to' | null>(null);
  const [startDate, setStartDate] = useState<string>('');
  const [endDate, setEndDate] = useState<string>('');
  const [fromMethodFilter, setFromMethodFilter] = useState<string>('all');
  const [toMethodFilter, setToMethodFilter] = useState<string>('all');

  useEffect(() => {
    if (featuresLoading) return;
    loadData();
  }, [companyId, featuresLoading, canViewBankRecon, startDate, endDate]);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/payment-methods/balances`);
        const rows: any[] = res.data?.data ?? res.data ?? [];
        if (cancelled) return;
        const map: Record<string, { label: string; balance: number; approved_balance: number; pending_out: number }> = {};
        for (const r of rows) {
          map[String(r.key)] = {
            label: String(r.label ?? r.key),
            balance: Number(r.balance ?? 0),
            approved_balance: Number(r.approved_balance ?? r.balance ?? 0),
            pending_out: Number(r.pending_out ?? 0),
          };
        }
        setBalances(map);
        setCompanyKind(res.data?.company_kind ?? null);
      } catch {
        if (!cancelled) setBalances({});
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, modalOpen, entries.length]);

  useEffect(() => {
    setPage(1);
  }, [perPage, fromMethodFilter, toMethodFilter]);

  const filteredEntries = useMemo(() => {
    return entries.filter((e) => {
      if (fromMethodFilter !== 'all' && (e.from_method ?? '') !== fromMethodFilter) return false;
      if (toMethodFilter !== 'all' && (e.to_method ?? '') !== toMethodFilter) return false;
      return true;
    });
  }, [entries, fromMethodFilter, toMethodFilter]);

  const pageRows = useMemo(
    () => filteredEntries.slice((page - 1) * perPage, page * perPage),
    [filteredEntries, page, perPage],
  );

  async function loadData() {
    try {
      setIsLoading(true);
      const skipArr = Promise.resolve([] as any[]);
      const dateParams: Record<string, string> = {};
      if (startDate) dateParams.start_date = startDate;
      if (endDate) dateParams.end_date = endDate;
      // This page lists only true inter-method transfers from contra_entries.
      // Other movements (rider collections, COD cashouts) belong to their own
      // ledgers — surfacing them here as synthetic rows created phantom
      // pools ("Rider collection", "Vendor (COD cashout)") that have no real
      // balance and confused the Account Movement Summary.
      const [entryRows, accRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/contra-entries`, dateParams),
        canViewBankRecon
          ? fetchAllPages<any>(`/companies/${companyId}/bank-accounts`)
          : skipArr,
      ]);

      const merged: ContraEntry[] = [...entryRows];
      merged.sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));
      setEntries(merged);
      setAccounts(accRows);
    } catch {
      toast.error('Failed to load contra entries');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(e: ContraEntry) {
    setEditingId(e.id);
    setForm({
      date: e.date?.split('T')[0] ?? today(),
      reference: e.reference || '',
      from_method: e.from_method || (e.from_account_id ? 'bank' : 'cash'),
      to_method: e.to_method || (e.to_account_id ? 'bank' : 'cash'),
      from_account_id: e.from_account_id || '',
      to_account_id: e.to_account_id || '',
      amount: String(e.amount),
      notes: e.notes || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.from_method || !form.to_method || !form.amount) {
      toast.error('From method, To method, and Amount are required');
      return;
    }
    if (form.from_method === 'bank' && !form.from_account_id) {
      toast.error('Select a bank account for the From side');
      return;
    }
    if (form.to_method === 'bank' && !form.to_account_id) {
      toast.error('Select a bank account for the To side');
      return;
    }
    const fromKey = `${form.from_method}:${form.from_account_id}`;
    const toKey = `${form.to_method}:${form.to_account_id}`;
    if (fromKey === toKey) {
      toast.error('From and To must be different');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        date: form.date,
        reference: form.reference || null,
        from_method: form.from_method,
        to_method: form.to_method,
        from_account_id: form.from_method === 'bank' ? form.from_account_id : null,
        to_account_id: form.to_method === 'bank' ? form.to_account_id : null,
        amount: parseFloat(form.amount),
        notes: form.notes || null,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/contra-entries/${editingId}`, payload);
        toast.success('Entry updated');
      } else {
        await api.post(`/companies/${companyId}/contra-entries`, payload);
        toast.success('Entry created');
        setPage(1);
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save entry');
    } finally {
      setSaving(false);
    }
  }

  function openCreateBank(side: 'from' | 'to') {
    setBankSide(side);
    setBankForm(emptyBankForm);
    setBankModalOpen(true);
  }

  async function handleCreateBank(e: React.FormEvent) {
    e.preventDefault();
    if (!bankForm.account_name || !bankForm.bank_name || !bankForm.account_number || !bankForm.account_type) {
      toast.error('Account name, bank name, account number, and account type are required');
      return;
    }
    try {
      setBankSaving(true);
      const payload = {
        account_name: bankForm.account_name,
        bank_name: bankForm.bank_name,
        account_number: bankForm.account_number,
        branch: bankForm.branch || null,
        account_type: bankForm.account_type,
        opening_balance: parseFloat(bankForm.opening_balance) || 0,
      };
      const res = await api.post(`/companies/${companyId}/bank-accounts`, payload);
      const created: BankAccount = res.data?.data ?? res.data;
      setAccounts((prev) => [created, ...prev]);
      if (bankSide === 'from') {
        setForm((f) => ({ ...f, from_method: 'bank', from_account_id: String(created.id) }));
      } else if (bankSide === 'to') {
        setForm((f) => ({ ...f, to_method: 'bank', to_account_id: String(created.id) }));
      }
      toast.success('Bank account created');
      setBankModalOpen(false);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to create bank account');
    } finally {
      setBankSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/contra-entries/${id}`, { data: { reason } });
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  });

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold">Contra Entries</h1>
          <p className="text-sm text-muted-foreground">
            Transfers between payment methods (cash, bank, esewa, fonepay QR, cheque)
          </p>
        </div>
        <Button onClick={openCreate} disabled={methods.length < 2}>
          <Plus className="mr-2 h-4 w-4" /> New Entry
        </Button>
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From date</Label>
            <Input
              type="date"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
              className="w-44"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To date</Label>
            <Input
              type="date"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
              className="w-44"
            />
          </div>
          <div className="flex items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const t = today();
                setStartDate(t);
                setEndDate(t);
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
                const start = new Date(now);
                start.setDate(now.getDate() - 6);
                setStartDate(start.toISOString().split('T')[0]);
                setEndDate(now.toISOString().split('T')[0]);
              }}
            >
              Last 7 days
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const now = new Date();
                setStartDate(new Date(now.getFullYear(), now.getMonth(), 1).toISOString().split('T')[0]);
                setEndDate(now.toISOString().split('T')[0]);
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
                <X className="mr-1 h-3.5 w-3.5" /> Clear
              </Button>
            )}
          </div>
          <div className="ml-auto text-xs text-muted-foreground">
            {startDate || endDate
              ? `Showing ${startDate || '…'} → ${endDate || '…'}`
              : 'Showing all dates'}
          </div>
          <div className="flex w-full flex-wrap items-end gap-3 border-t pt-3">
            <div className="space-y-1">
              <Label className="text-xs text-muted-foreground">From channel</Label>
              <Select value={fromMethodFilter} onValueChange={setFromMethodFilter}>
                <SelectTrigger className="w-44"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All channels</SelectItem>
                  {methods.map((m) => (
                    <SelectItem key={m.key} value={m.key}>{m.label}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1">
              <Label className="text-xs text-muted-foreground">To channel</Label>
              <Select value={toMethodFilter} onValueChange={setToMethodFilter}>
                <SelectTrigger className="w-44"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All channels</SelectItem>
                  {methods.map((m) => (
                    <SelectItem key={m.key} value={m.key}>{m.label}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {(fromMethodFilter !== 'all' || toMethodFilter !== 'all') && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => {
                  setFromMethodFilter('all');
                  setToMethodFilter('all');
                }}
              >
                <X className="mr-1 h-3.5 w-3.5" /> Clear channels
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {/* A person has no COD to hold back, so their accounts are shown plainly. */}
      {companyKind === 'personal' && companyId && (
        <AccountBalancesCard companyId={companyId} changed={entries} />
      )}

      {companyKind !== 'personal' && Object.keys(balances).length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Available to Transfer</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
              {Object.entries(balances).map(([key, b]) => (
                <div key={key} className="rounded-lg border p-3">
                  <p className="text-sm font-medium truncate">{b.label}</p>
                  <p
                    className={`mt-1 text-lg font-bold tabular-nums ${
                      b.balance < 0 ? 'text-red-600' : 'text-emerald-600'
                    }`}
                  >
                    {formatCurrency(b.balance)}
                  </p>
                  <div className="mt-2 space-y-1 border-t pt-2 text-xs">
                    <div className="flex items-center justify-between">
                      <span className="text-muted-foreground">Approved</span>
                      <span className="font-medium tabular-nums">{formatCurrency(b.approved_balance)}</span>
                    </div>
                    <div className="flex items-center justify-between">
                      <span className="text-muted-foreground">Pending out (COD)</span>
                      <span
                        className={`font-medium tabular-nums ${
                          b.pending_out > 0 ? 'text-amber-600' : 'text-muted-foreground'
                        }`}
                      >
                        −{formatCurrency(b.pending_out)}
                      </span>
                    </div>
                  </div>
                </div>
              ))}
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              Available to transfer = approved balance − pending COD cashouts. Money earmarked for pending cashouts can't be transferred until those are approved or rejected.
            </p>
          </CardContent>
        </Card>
      )}

      {(() => {
        const movement = new Map<string, { label: string; inflow: number; outflow: number }>();
        for (const e of filteredEntries) {
          const from = endpointLabel(e.from_method, e.from_account, allMethods);
          const to = endpointLabel(e.to_method, e.to_account, allMethods);
          if (from && from !== '—') {
            const cur = movement.get(from) ?? { label: from, inflow: 0, outflow: 0 };
            cur.outflow += Number(e.amount);
            movement.set(from, cur);
          }
          if (to && to !== '—') {
            const cur = movement.get(to) ?? { label: to, inflow: 0, outflow: 0 };
            cur.inflow += Number(e.amount);
            movement.set(to, cur);
          }
        }
        const rows = Array.from(movement.values());
        if (rows.length === 0) return null;
        return (
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Account Movement Summary</CardTitle>
            </CardHeader>
            <CardContent>
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                {rows.map((r) => {
                  const net = r.inflow - r.outflow;
                  return (
                    <div key={r.label} className="rounded-lg border p-3">
                      <p className="text-sm font-medium truncate">{r.label}</p>
                      <div className="mt-2 flex items-center justify-between text-xs text-muted-foreground">
                        <span className="flex items-center gap-1 text-emerald-600">
                          <TrendingUp className="h-3 w-3" /> In
                        </span>
                        <span className="font-medium text-emerald-600">
                          +{formatCurrency(r.inflow)}
                        </span>
                      </div>
                      <div className="mt-1 flex items-center justify-between text-xs text-muted-foreground">
                        <span className="flex items-center gap-1 text-red-600">
                          <TrendingDown className="h-3 w-3" /> Out
                        </span>
                        <span className="font-medium text-red-600">
                          -{formatCurrency(r.outflow)}
                        </span>
                      </div>
                      <div className="mt-2 flex items-center justify-between border-t pt-2 text-sm">
                        <span className="text-muted-foreground">Net</span>
                        <span className={`font-semibold ${net >= 0 ? 'text-emerald-600' : 'text-red-600'}`}>
                          {net >= 0 ? '+' : ''}{formatCurrency(net)}
                        </span>
                      </div>
                    </div>
                  );
                })}
              </div>
            </CardContent>
          </Card>
        );
      })()}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Repeat className="h-4 w-4" /> Contra Entries
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filteredEntries.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {entries.length === 0 ? 'No contra entries yet' : 'No entries match the selected filters'}
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reference</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Transfer</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Notes</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((entry) => (
                    <tr key={entry.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(entry.date)}</td>
                      <td className="py-3 px-3 font-medium">{entry.reference || '—'}</td>
                      <td className="py-3 px-3">
                        <div className="flex items-center gap-2 text-xs">
                          <span className="rounded bg-red-50 px-2 py-1 text-red-700">
                            {endpointLabel(entry.from_method, entry.from_account, allMethods)}
                          </span>
                          <ArrowRight className="h-3 w-3 text-muted-foreground" />
                          <span className="rounded bg-emerald-50 px-2 py-1 text-emerald-700">
                            {endpointLabel(entry.to_method, entry.to_account, allMethods)}
                          </span>
                        </div>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground text-xs">{entry.notes || '—'}</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(entry.amount))}</td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end gap-1">
                          <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(entry)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => confirmDelete({ id: entry.id, label: `${formatDate(entry.date)} — ${formatCurrency(Number(entry.amount))}` })}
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
              {pageRows.map((entry) => (
                <div key={entry.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{entry.reference || '—'}</p>
                      <p className="text-xs text-muted-foreground">{formatDate(entry.date)}</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(entry.amount))}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                    <span className="rounded bg-red-50 px-2 py-1 text-red-700">
                      {endpointLabel(entry.from_method, entry.from_account, allMethods)}
                    </span>
                    <ArrowRight className="h-3 w-3 text-muted-foreground" />
                    <span className="rounded bg-emerald-50 px-2 py-1 text-emerald-700">
                      {endpointLabel(entry.to_method, entry.to_account, allMethods)}
                    </span>
                  </div>
                  {entry.notes && (
                    <div className="mt-2 text-xs text-muted-foreground">
                      <span>Notes: {entry.notes}</span>
                    </div>
                  )}
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(entry)}>
                      <Pencil className="h-3.5 w-3.5" />
                    </Button>
                    <Button aria-label="Delete"
                      size="sm"
                      variant="ghost"
                      className="text-red-600 hover:text-red-700"
                      onClick={() => confirmDelete({ id: entry.id, label: `${formatDate(entry.date)} — ${formatCurrency(Number(entry.amount))}` })}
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
              total={filteredEntries.length}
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
            <DialogTitle>{editingId ? 'Edit Contra Entry' : 'New Contra Entry'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>
                  Reference <span className="text-red-500">*</span>
                </Label>
                <Input
                  value={form.reference}
                  onChange={(e) => setForm({ ...form, reference: e.target.value })}
                  placeholder="Bank ref / cheque no."
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>From Method</Label>
                <Select
                  value={form.from_method}
                  onValueChange={(v) =>
                    setForm({ ...form, from_method: v, from_account_id: v === 'bank' ? form.from_account_id : '' })
                  }
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {methods.map((m) => (
                      <SelectItem key={m.key} value={m.key}>{m.label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              {form.from_method === 'bank' && (
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <Label>From Bank Account</Label>
                    <button
                      type="button"
                      onClick={() => openCreateBank('from')}
                      className="tap-text text-xs font-medium text-primary hover:underline"
                    >
                      + New
                    </button>
                  </div>
                  {accounts.length === 0 ? (
                    <Button
                      type="button"
                      variant="outline"
                      className="w-full justify-start"
                      onClick={() => openCreateBank('from')}
                    >
                      <Landmark className="mr-2 h-4 w-4" /> Add a bank account
                    </Button>
                  ) : (
                    <Select
                      value={form.from_account_id}
                      onValueChange={(v) => setForm({ ...form, from_account_id: v })}
                    >
                      <SelectTrigger><SelectValue placeholder="Select account" /></SelectTrigger>
                      <SelectContent>
                        {accounts.map((a) => (
                          <SelectItem key={a.id} value={a.id}>{accountLabel(a)}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  )}
                </div>
              )}
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>To Method</Label>
                <Select
                  value={form.to_method}
                  onValueChange={(v) =>
                    setForm({ ...form, to_method: v, to_account_id: v === 'bank' ? form.to_account_id : '' })
                  }
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {methods.map((m) => (
                      <SelectItem key={m.key} value={m.key}>{m.label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              {form.to_method === 'bank' && (
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <Label>To Bank Account</Label>
                    <button
                      type="button"
                      onClick={() => openCreateBank('to')}
                      className="tap-text text-xs font-medium text-primary hover:underline"
                    >
                      + New
                    </button>
                  </div>
                  {accounts.length === 0 ? (
                    <Button
                      type="button"
                      variant="outline"
                      className="w-full justify-start"
                      onClick={() => openCreateBank('to')}
                    >
                      <Landmark className="mr-2 h-4 w-4" /> Add a bank account
                    </Button>
                  ) : (
                    <Select
                      value={form.to_account_id}
                      onValueChange={(v) => setForm({ ...form, to_account_id: v })}
                    >
                      <SelectTrigger><SelectValue placeholder="Select account" /></SelectTrigger>
                      <SelectContent>
                        {accounts
                          .filter((a) => !(form.from_method === 'bank' && a.id === form.from_account_id))
                          .map((a) => (
                            <SelectItem key={a.id} value={a.id}>{accountLabel(a)}</SelectItem>
                          ))}
                      </SelectContent>
                    </Select>
                  )}
                </div>
              )}
            </div>
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <Label>Amount</Label>
                {balances[form.from_method] && (
                  <span className="text-xs text-muted-foreground">
                    Available in {balances[form.from_method].label}:{' '}
                    <span
                      className={`font-semibold ${
                        balances[form.from_method].balance < 0 ? 'text-red-600' : 'text-emerald-600'
                      }`}
                    >
                      {formatCurrency(balances[form.from_method].balance)}
                    </span>
                    {balances[form.from_method].pending_out > 0 && (
                      <span className="ml-1 text-amber-600">
                        ({formatCurrency(balances[form.from_method].pending_out)} earmarked for pending COD)
                      </span>
                    )}
                  </span>
                )}
              </div>
              <Input
                type="number"
                step="0.01"
                min="0.01"
                value={form.amount}
                onChange={(e) => setForm({ ...form, amount: e.target.value })}
                required
              />
              {balances[form.from_method] &&
                Number(form.amount) > balances[form.from_method].balance && (
                  <p className="text-xs text-red-600">
                    Exceeds available balance — only{' '}
                    {formatCurrency(balances[form.from_method].balance)} can be transferred from{' '}
                    {balances[form.from_method].label}.
                  </p>
                )}
            </div>
            <div className="space-y-2">
              <Label>Notes (optional)</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={bankModalOpen} onOpenChange={setBankModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Bank Account</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleCreateBank} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Bank Name</Label>
                <Input
                  value={bankForm.bank_name}
                  onChange={(e) => setBankForm({ ...bankForm, bank_name: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Account Name</Label>
                <Input
                  value={bankForm.account_name}
                  onChange={(e) => setBankForm({ ...bankForm, account_name: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Number</Label>
                <Input
                  value={bankForm.account_number}
                  onChange={(e) => setBankForm({ ...bankForm, account_number: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Branch (optional)</Label>
                <Input
                  value={bankForm.branch}
                  onChange={(e) => setBankForm({ ...bankForm, branch: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Type</Label>
                <Select
                  value={bankForm.account_type}
                  onValueChange={(v) => setBankForm({ ...bankForm, account_type: v })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="savings">Savings</SelectItem>
                    <SelectItem value="current">Current</SelectItem>
                    <SelectItem value="fixed">Fixed deposit</SelectItem>
                    <SelectItem value="other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Opening Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={bankForm.opening_balance}
                  onChange={(e) => setBankForm({ ...bankForm, opening_balance: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setBankModalOpen(false)} disabled={bankSaving}>
                Cancel
              </Button>
              <Button type="submit" disabled={bankSaving}>
                {bankSaving ? 'Saving...' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}
