import { useEffect, useState } from 'react';
import { Plus, Pencil, Trash2, Landmark } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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

export interface BankAccount {
  id: string | number;
  bank_name?: string;
  account_name?: string;
  account_number?: string;
  branch?: string | null;
  account_type?: string;
  opening_balance?: number | string;
}

interface Props {
  companyId: string | undefined;
  onChange?: (accounts: BankAccount[]) => void;
}

const ACCOUNT_TYPES = [
  { value: 'savings', label: 'Savings' },
  { value: 'current', label: 'Current' },
  { value: 'fixed', label: 'Fixed deposit' },
  { value: 'other', label: 'Other' },
];

const emptyForm = {
  account_name: '',
  bank_name: '',
  account_number: '',
  branch: '',
  account_type: 'savings',
  opening_balance: '0',
};

export function BankAccountsManager({ companyId, onChange }: Props) {
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canView = can('bank_recon', 'view');
  const canAdd = can('bank_recon', 'add');
  const canEdit = can('bank_recon', 'edit');
  const canDelete = can('bank_recon', 'delete');

  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [loading, setLoading] = useState(true);
  const [open, setOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    if (!canView) {
      setLoading(false);
      return;
    }
    load();
  }, [companyId, featuresLoading, canView]);

  async function load() {
    try {
      setLoading(true);
      const rows = await fetchAllPages<BankAccount>(`/companies/${companyId}/bank-accounts`);
      setAccounts(rows);
      onChange?.(rows);
    } catch {
      toast.error('Failed to load bank accounts');
    } finally {
      setLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm });
    setOpen(true);
  }

  function openEdit(a: BankAccount) {
    setEditingId(a.id);
    setForm({
      account_name: a.account_name ?? '',
      bank_name: a.bank_name ?? '',
      account_number: a.account_number ?? '',
      branch: a.branch ?? '',
      account_type: a.account_type ?? 'savings',
      opening_balance: String(a.opening_balance ?? '0'),
    });
    setOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.account_name || !form.bank_name || !form.account_number || !form.account_type) {
      toast.error('Account name, bank name, account number, and type are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        account_name: form.account_name,
        bank_name: form.bank_name,
        account_number: form.account_number,
        branch: form.branch || null,
        account_type: form.account_type,
        opening_balance: parseFloat(form.opening_balance) || 0,
      };
      if (editingId !== null) {
        await api.put(`/companies/${companyId}/bank-accounts/${editingId}`, payload);
        toast.success('Bank account updated');
      } else {
        await api.post(`/companies/${companyId}/bank-accounts`, payload);
        toast.success('Bank account created');
      }
      setOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(a: BankAccount) {
    if (!confirm(`Delete bank account "${a.bank_name || a.account_name}"? This cannot be undone.`)) return;
    try {
      await api.delete(`/companies/${companyId}/bank-accounts/${a.id}`);
      toast.success('Deleted');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  }

  return (
    <Card>
      <CardHeader>
        <div className="flex items-center justify-between">
          <CardTitle className="flex items-center gap-2 text-base">
            <Landmark className="h-4 w-4" /> Bank Accounts
          </CardTitle>
          {canAdd && (
            <Button onClick={openCreate} size="sm">
              <Plus className="mr-2 h-4 w-4" /> New Account
            </Button>
          )}
        </div>
      </CardHeader>
      <CardContent>
        {loading ? (
          <div className="space-y-2">
            {[1, 2].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
          </div>
        ) : accounts.length === 0 ? (
          <div className="flex flex-col items-center gap-3 py-10 text-center">
            <Landmark className="h-8 w-8 text-muted-foreground/40" />
            <p className="text-sm text-muted-foreground">
              No bank accounts yet.
            </p>
            {canAdd && (
              <Button onClick={openCreate} variant="outline" size="sm">
                <Plus className="mr-2 h-4 w-4" /> Add your first bank account
              </Button>
            )}
          </div>
        ) : (
          <div className="overflow-x-auto hidden sm:block">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b">
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Bank</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Account Name</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Number</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Branch</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Opening</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                </tr>
              </thead>
              <tbody>
                {accounts.map((a) => (
                  <tr key={String(a.id)} className="border-b last:border-0">
                    <td className="py-2 px-3 font-medium">{a.bank_name || '—'}</td>
                    <td className="py-2 px-3">{a.account_name || '—'}</td>
                    <td className="py-2 px-3 font-mono text-xs">{a.account_number || '—'}</td>
                    <td className="py-2 px-3 text-muted-foreground">{a.branch || '—'}</td>
                    <td className="py-2 px-3 capitalize">{a.account_type || '—'}</td>
                    <td className="py-2 px-3 text-right tabular-nums">
                      {formatCurrency(Number(a.opening_balance ?? 0))}
                    </td>
                    <td className="py-2 px-3 text-right">
                      <div className="flex justify-end gap-1">
                        {canEdit && (
                          <Button size="sm" variant="ghost" onClick={() => openEdit(a)} title="Edit">
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                        )}
                        {canDelete && (
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(a)}
                            title="Delete"
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {!loading && accounts.length > 0 && (
          <div className="space-y-3 sm:hidden">
            {accounts.map((a) => (
              <div key={String(a.id)} className="rounded-lg border bg-card p-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="break-words font-medium">{a.bank_name || '—'}</p>
                    <p className="text-xs text-muted-foreground">{a.account_name || '—'}</p>
                  </div>
                  <p className="shrink-0 text-right font-semibold tabular-nums">
                    {formatCurrency(Number(a.opening_balance ?? 0))}
                  </p>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                  <span>Number: <span className="font-mono">{a.account_number || '—'}</span></span>
                  <span>Branch: {a.branch || '—'}</span>
                  <span className="capitalize">Type: {a.account_type || '—'}</span>
                </div>
                {(canEdit || canDelete) && (
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    {canEdit && (
                      <Button size="sm" variant="ghost" onClick={() => openEdit(a)} title="Edit">
                        <Pencil className="h-3.5 w-3.5" />
                      </Button>
                    )}
                    {canDelete && (
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-red-600 hover:text-red-700"
                        onClick={() => handleDelete(a)}
                        title="Delete"
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    )}
                  </div>
                )}
              </div>
            ))}
          </div>
        )}
      </CardContent>

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingId !== null ? 'Edit Bank Account' : 'New Bank Account'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Bank Name</Label>
                <Input
                  value={form.bank_name}
                  onChange={(e) => setForm({ ...form, bank_name: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Account Name</Label>
                <Input
                  value={form.account_name}
                  onChange={(e) => setForm({ ...form, account_name: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Number</Label>
                <Input
                  value={form.account_number}
                  onChange={(e) => setForm({ ...form, account_number: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Branch (optional)</Label>
                <Input
                  value={form.branch}
                  onChange={(e) => setForm({ ...form, branch: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Type</Label>
                <Select
                  value={form.account_type}
                  onValueChange={(v) => setForm({ ...form, account_type: v })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    {ACCOUNT_TYPES.map((t) => (
                      <SelectItem key={t.value} value={t.value}>{t.label}</SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Opening Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.opening_balance}
                  onChange={(e) => setForm({ ...form, opening_balance: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId !== null ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
