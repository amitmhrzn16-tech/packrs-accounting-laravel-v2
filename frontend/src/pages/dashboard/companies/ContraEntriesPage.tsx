import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Repeat, ArrowRight, TrendingDown, TrendingUp } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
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
  { key: 'fonepay', label: 'Fonepay' },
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

function accountLabel(a?: BankAccount) {
  if (!a) return '—';
  return a.bank_name || a.account_name || a.account_number || `Account ${a.id}`;
}

function endpointLabel(method: string | undefined, account?: BankAccount): string {
  if (!method) return '—';
  if (method === 'bank') return account ? `Bank · ${accountLabel(account)}` : 'Bank';
  if (method === 'rider_collection') return 'Rider collection';
  if (method === 'vendor_cashout') return 'Vendor (COD cashout)';
  const found = DEFAULT_METHODS.find((m) => m.key === method);
  return found?.label ?? method.charAt(0).toUpperCase() + method.slice(1);
}

export default function ContraEntriesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [entries, setEntries] = useState<ContraEntry[]>([]);
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [methods, setMethods] = useState<PaymentMethodOption[]>(DEFAULT_METHODS);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [balances, setBalances] = useState<Record<string, { label: string; balance: number }>>({});

  useEffect(() => {
    loadData();
  }, [companyId]);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/payment-methods/balances`);
        const rows: any[] = res.data?.data ?? res.data ?? [];
        if (cancelled) return;
        const map: Record<string, { label: string; balance: number }> = {};
        for (const r of rows) map[String(r.key)] = { label: String(r.label ?? r.key), balance: Number(r.balance ?? 0) };
        setBalances(map);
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
  }, [perPage]);

  const pageRows = useMemo(
    () => entries.slice((page - 1) * perPage, page * perPage),
    [entries, page, perPage],
  );

  async function loadData() {
    try {
      setIsLoading(true);
      const [entryRows, accRows, methodsRes, dailyCashRows, codRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/contra-entries`),
        fetchAllPages<any>(`/companies/${companyId}/bank-accounts`),
        api.get(`/companies/${companyId}/payment-methods`).catch(() => null),
        // Daily cash entries are COD collection — surfaced here as
        // synthetic transfers from "cod_collection" → the bucket the
        // cash landed in, so the contra view shows the held cash.
        fetchAllPages<any>(`/companies/${companyId}/daily-cash`).catch(() => [] as any[]),
        // COD cashouts pay vendors back from a method bucket — also a
        // movement for this view.
        fetchAllPages<any>(`/companies/${companyId}/cod-cashouts`).catch(() => [] as any[]),
      ]);

      const dcAsContra: ContraEntry[] = (dailyCashRows ?? []).flatMap((dc: any) => {
        const lines: any[] = Array.isArray(dc.lines) && dc.lines.length > 0
          ? dc.lines
          : [{ payment_method: dc.payment_method, amount: dc.amount, description: dc.description }];
        return lines
          .filter((l) => Number(l.amount ?? 0) > 0)
          .map((l, idx) => ({
            id: `dc:${dc.id}:${idx}`,
            date: dc.date,
            reference: '',
            from_method: 'rider_collection',
            to_method: l.payment_method ?? 'cash',
            from_account_id: null,
            to_account_id: null,
            amount: Number(l.amount ?? 0),
            notes: 'Rider collection' + (dc.staff_name ? ` — ${dc.staff_name}` : '') + (l.description ? ` (${l.description})` : ''),
          }));
      });

      const codAsContra: ContraEntry[] = (codRows ?? []).flatMap((c: any) => {
        const amount = Number(c.cashout_amount ?? 0);
        if (amount <= 0) return [];
        return [{
          id: `cod:${c.id}`,
          date: c.date,
          reference: c.reference_no ?? '',
          from_method: c.payment_method ?? 'cash',
          to_method: 'vendor_cashout',
          from_account_id: null,
          to_account_id: null,
          amount,
          notes: `COD cashout — ${c.vendor_name ?? ''}`,
        }];
      });

      const merged = [...entryRows, ...dcAsContra, ...codAsContra];
      merged.sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));
      setEntries(merged);
      setAccounts(accRows);
      if (methodsRes) {
        const raw = methodsRes.data?.data ?? methodsRes.data;
        const list: PaymentMethodOption[] = Array.isArray(raw)
          ? raw
              .filter((m: any) => m?.is_active !== false)
              .map((m: any) => ({ key: String(m.key), label: String(m.label ?? m.key) }))
          : [];
        const merged = [...DEFAULT_METHODS];
        for (const m of list) {
          if (!merged.find((x) => x.key === m.key)) merged.push(m);
        }
        setMethods(merged);
      }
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
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save entry');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this contra entry?')) return;
    try {
      await api.delete(`/companies/${companyId}/contra-entries/${id}`);
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Contra Entries</h1>
          <p className="text-sm text-muted-foreground">
            Transfers between payment methods (cash, bank, esewa, fonepay, cheque)
          </p>
        </div>
        <Button onClick={openCreate} disabled={methods.length < 2}>
          <Plus className="mr-2 h-4 w-4" /> New Entry
        </Button>
      </div>

      {Object.keys(balances).length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Available to Transfer</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3">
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
                </div>
              ))}
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              Balance = opening + income − expenses − COD cashouts − advances − salaries (per method).
            </p>
          </CardContent>
        </Card>
      )}

      {(() => {
        const movement = new Map<string, { label: string; inflow: number; outflow: number }>();
        for (const e of entries) {
          const from = endpointLabel(e.from_method, e.from_account);
          const to = endpointLabel(e.to_method, e.to_account);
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
          ) : entries.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No contra entries yet</p>
          ) : (
            <div className="overflow-x-auto">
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
                            {endpointLabel(entry.from_method, entry.from_account)}
                          </span>
                          <ArrowRight className="h-3 w-3 text-muted-foreground" />
                          <span className="rounded bg-emerald-50 px-2 py-1 text-emerald-700">
                            {endpointLabel(entry.to_method, entry.to_account)}
                          </span>
                        </div>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground text-xs">{entry.notes || '—'}</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(entry.amount))}</td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end gap-1">
                          <Button size="sm" variant="ghost" onClick={() => openEdit(entry)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(entry.id)}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <Pagination
                page={page}
                perPage={perPage}
                total={entries.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </div>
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
                <Label>Reference (optional)</Label>
                <Input
                  value={form.reference}
                  onChange={(e) => setForm({ ...form, reference: e.target.value })}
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
                  <Label>From Bank Account</Label>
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
                  <Label>To Bank Account</Label>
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
    </div>
  );
}
