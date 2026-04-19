import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Repeat, ArrowRight, TrendingDown, TrendingUp } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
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
  from_account_id: string;
  to_account_id: string;
  amount: number;
  notes?: string;
  from_account?: BankAccount;
  to_account?: BankAccount;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  date: today(),
  reference: '',
  from_account_id: '',
  to_account_id: '',
  amount: '',
  notes: '',
};

function accountLabel(a?: BankAccount) {
  if (!a) return '—';
  return a.bank_name || a.account_name || a.account_number || `Account ${a.id}`;
}

export default function ContraEntriesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [entries, setEntries] = useState<ContraEntry[]>([]);
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);

  useEffect(() => {
    loadData();
  }, [companyId]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [entryRes, accRes] = await Promise.all([
        api.get(`/companies/${companyId}/contra-entries`),
        api.get(`/companies/${companyId}/bank-accounts`),
      ]);
      const entryPayload = entryRes.data?.data ?? entryRes.data;
      const accPayload = accRes.data?.data ?? accRes.data;
      setEntries(Array.isArray(entryPayload) ? entryPayload : []);
      setAccounts(Array.isArray(accPayload) ? accPayload : []);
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
      from_account_id: e.from_account_id,
      to_account_id: e.to_account_id,
      amount: String(e.amount),
      notes: e.notes || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.from_account_id || !form.to_account_id || !form.amount) {
      toast.error('From, To, and Amount are required');
      return;
    }
    if (form.from_account_id === form.to_account_id) {
      toast.error('From and To accounts must be different');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        date: form.date,
        reference: form.reference || null,
        from_account_id: form.from_account_id,
        to_account_id: form.to_account_id,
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
            Transfers between your bank accounts
          </p>
        </div>
        <Button onClick={openCreate} disabled={accounts.length < 2}>
          <Plus className="mr-2 h-4 w-4" /> New Entry
        </Button>
      </div>

      {accounts.length < 2 && !isLoading && (
        <div className="rounded-md border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-800">
          You need at least two bank accounts to record contra entries.
        </div>
      )}

      {(() => {
        const movement = new Map<string, { label: string; inflow: number; outflow: number }>();
        for (const e of entries) {
          const from = accountLabel(e.from_account);
          const to = accountLabel(e.to_account);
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
                  {entries.map((entry) => (
                    <tr key={entry.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(entry.date)}</td>
                      <td className="py-3 px-3 font-medium">{entry.reference || '—'}</td>
                      <td className="py-3 px-3">
                        <div className="flex items-center gap-2 text-xs">
                          <span className="rounded bg-red-50 px-2 py-1 text-red-700">
                            {accountLabel(entry.from_account)}
                          </span>
                          <ArrowRight className="h-3 w-3 text-muted-foreground" />
                          <span className="rounded bg-emerald-50 px-2 py-1 text-emerald-700">
                            {accountLabel(entry.to_account)}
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
            <div className="space-y-2">
              <Label>From Account</Label>
              <Select
                value={form.from_account_id}
                onValueChange={(v) => setForm({ ...form, from_account_id: v })}
              >
                <SelectTrigger><SelectValue placeholder="Select source account" /></SelectTrigger>
                <SelectContent>
                  {accounts.map((a) => (
                    <SelectItem key={a.id} value={a.id}>{accountLabel(a)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>To Account</Label>
              <Select
                value={form.to_account_id}
                onValueChange={(v) => setForm({ ...form, to_account_id: v })}
              >
                <SelectTrigger><SelectValue placeholder="Select destination account" /></SelectTrigger>
                <SelectContent>
                  {accounts.filter((a) => a.id !== form.from_account_id).map((a) => (
                    <SelectItem key={a.id} value={a.id}>{accountLabel(a)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Amount</Label>
              <Input
                type="number"
                step="0.01"
                min="0.01"
                value={form.amount}
                onChange={(e) => setForm({ ...form, amount: e.target.value })}
                required
              />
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
