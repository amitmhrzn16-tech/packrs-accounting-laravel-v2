import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Wallet } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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

interface CashReconciliation {
  id: string;
  date: string;
  physical_count: number;
  book_balance: number;
  difference: number;
  notes?: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  date: today(),
  physical_count: '',
  book_balance: '',
  notes: '',
};

export default function CashReconciliationPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [recons, setRecons] = useState<CashReconciliation[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/cash-reconciliations`);
      const payload = res.data?.data ?? res.data;
      setRecons(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load cash reconciliations');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(r: CashReconciliation) {
    setEditingId(r.id);
    setForm({
      date: r.date?.split('T')[0] ?? today(),
      physical_count: String(r.physical_count),
      book_balance: String(r.book_balance),
      notes: r.notes || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.physical_count || !form.book_balance) {
      toast.error('Physical count and book balance are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        date: form.date,
        physical_count: parseFloat(form.physical_count),
        book_balance: parseFloat(form.book_balance),
        notes: form.notes || null,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/cash-reconciliations/${editingId}`, payload);
        toast.success('Reconciliation updated');
      } else {
        await api.post(`/companies/${companyId}/cash-reconciliations`, payload);
        toast.success('Reconciliation created');
      }
      setModalOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this reconciliation?')) return;
    try {
      await api.delete(`/companies/${companyId}/cash-reconciliations/${id}`);
      toast.success('Deleted');
      await load();
    } catch {
      toast.error('Failed to delete');
    }
  }

  const diff = form.physical_count && form.book_balance
    ? parseFloat(form.physical_count) - parseFloat(form.book_balance)
    : 0;

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Cash Reconciliation</h1>
          <p className="text-sm text-muted-foreground">
            Compare physical cash on hand against book balance
          </p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Reconciliation
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Wallet className="h-4 w-4" /> Reconciliations
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : recons.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No reconciliations yet</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Physical Count</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Book Balance</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Difference</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Notes</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {recons.map((r) => {
                    const d = Number(r.difference);
                    return (
                      <tr key={r.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(r.physical_count))}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(r.book_balance))}</td>
                        <td
                          className={`py-3 px-3 text-right font-semibold ${
                            d === 0 ? 'text-muted-foreground' : d > 0 ? 'text-emerald-600' : 'text-red-600'
                          }`}
                        >
                          {d > 0 ? '+' : ''}{formatCurrency(d)}
                        </td>
                        <td className="py-3 px-3">
                          {d === 0 ? (
                            <Badge variant="default">Balanced</Badge>
                          ) : d > 0 ? (
                            <Badge variant="secondary">Surplus</Badge>
                          ) : (
                            <Badge variant="destructive">Shortage</Badge>
                          )}
                        </td>
                        <td className="py-3 px-3 text-muted-foreground text-xs">{r.notes || '—'}</td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button size="sm" variant="ghost" onClick={() => openEdit(r)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(r.id)}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Reconciliation' : 'New Reconciliation'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Date</Label>
              <Input
                type="date"
                value={form.date}
                onChange={(e) => setForm({ ...form, date: e.target.value })}
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Physical Count</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.physical_count}
                  onChange={(e) => setForm({ ...form, physical_count: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Book Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  value={form.book_balance}
                  onChange={(e) => setForm({ ...form, book_balance: e.target.value })}
                  required
                />
              </div>
            </div>
            {(form.physical_count && form.book_balance) ? (
              <div
                className={`rounded-md border px-3 py-2 text-sm ${
                  diff === 0
                    ? 'border-gray-200 bg-gray-50 text-gray-700'
                    : diff > 0
                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                    : 'border-red-200 bg-red-50 text-red-800'
                }`}
              >
                Difference: <strong>{diff > 0 ? '+' : ''}{formatCurrency(diff)}</strong>
                {diff === 0 && ' (balanced)'}
                {diff > 0 && ' (surplus)'}
                {diff < 0 && ' (shortage)'}
              </div>
            ) : null}
            <div className="space-y-2">
              <Label>Notes (optional)</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                placeholder="Any discrepancies or observations"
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
