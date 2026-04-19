import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, HandCoins, RefreshCcw } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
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
import { Textarea } from '@/components/ui/textarea';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import AttachmentManager from '@/components/AttachmentManager';
import EntryLogDialog from '@/components/EntryLogDialog';

interface Advance {
  id: number;
  staff_id: number;
  staff_name: string;
  amount: number;
  date: string;
  recovered: number;
  remaining: number;
  status: 'pending' | 'partial' | 'recovered';
}

interface Staff {
  id: number;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  staff_id: '',
  amount: '',
  date: today(),
  payment_method: 'cash',
  reason: '',
};

const MONTHLY_LIMIT_PER_STAFF = 3000;

export default function AdvancesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [advances, setAdvances] = useState<Advance[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [recoveryOpen, setRecoveryOpen] = useState(false);
  const [recoveryId, setRecoveryId] = useState<number | null>(null);
  const [recoveryAmount, setRecoveryAmount] = useState('');

  useEffect(() => {
    loadData();
  }, [companyId]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [advRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/advance-payments`),
        api.get(`/companies/${companyId}/staff`),
      ]);
      const adv = advRes.data?.data ?? advRes.data;
      const st = staffRes.data?.data ?? staffRes.data;
      setAdvances(Array.isArray(adv) ? adv : []);
      setStaffList(Array.isArray(st) ? st : []);
    } catch {
      toast.error('Failed to load advances');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(a: Advance) {
    setEditingId(a.id);
    setForm({
      staff_id: String(a.staff_id),
      amount: String(a.amount),
      date: a.date?.split('T')[0] ?? today(),
      payment_method: (a as any).payment_method || 'cash',
      reason: (a as any).reason || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.staff_id || !form.amount) {
      toast.error('Staff and amount are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        staff_id: parseInt(form.staff_id),
        amount: parseFloat(form.amount),
        date: form.date,
        payment_method: form.payment_method,
        reason: form.reason || null,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/advance-payments/${editingId}`, payload);
        toast.success('Advance updated');
      } else {
        await api.post(`/companies/${companyId}/advance-payments`, payload);
        toast.success('Advance created');
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save advance');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this advance?')) return;
    try {
      await api.delete(`/companies/${companyId}/advance-payments/${id}`);
      toast.success('Advance deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleApprove(id: number) {
    try {
      await api.put(`/companies/${companyId}/advance-payments/${id}`, { status: 'approved' });
      toast.success('Approved');
      await loadData();
    } catch {
      toast.error('Failed to approve');
    }
  }

  function openRecovery(id: number) {
    setRecoveryId(id);
    setRecoveryAmount('');
    setRecoveryOpen(true);
  }

  async function handleRecord(e: React.FormEvent) {
    e.preventDefault();
    if (!recoveryId || !recoveryAmount) return;
    try {
      await api.post(`/companies/${companyId}/advance-payments/${recoveryId}/recover`, {
        amount: parseFloat(recoveryAmount),
      });
      toast.success('Recovery recorded');
      setRecoveryOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to record recovery');
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Advances</h1>
          <p className="text-sm text-muted-foreground">Track advance payments and recoveries</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Advance
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <HandCoins className="h-4 w-4" /> Advances
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : advances.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No advances yet</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Recovered</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Remaining</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {advances.map((a) => (
                    <tr key={a.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{a.staff_name}</td>
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(a.date)}</td>
                      <td className="py-3 px-3 text-right">{formatCurrency(Number(a.amount))}</td>
                      <td className="py-3 px-3 text-right text-emerald-600">{formatCurrency(Number(a.recovered))}</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(a.remaining))}</td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            a.status === 'recovered' ? 'default' : a.status === 'partial' ? 'secondary' : 'outline'
                          }
                        >
                          {a.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <AttachmentManager entityType="advance_payment" entityId={a.id} compact />
                          <EntryLogDialog
                            module="advance_payments"
                            entryId={a.id}
                            companyId={companyId}
                          />
                          {(a as any).status !== 'approved' && (a as any).status !== 'recovered' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => handleApprove(a.id)}
                              title="Approve"
                            >
                              <CheckCircle2 className="h-3.5 w-3.5" />
                            </Button>
                          )}
                          {a.status !== 'recovered' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => openRecovery(a.id)}
                              title="Record recovery"
                            >
                              <RefreshCcw className="h-3.5 w-3.5" />
                            </Button>
                          )}
                          <Button size="sm" variant="ghost" onClick={() => openEdit(a)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(a.id)}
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
            <DialogTitle>{editingId ? 'Edit Advance' : 'New Advance'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="flex items-start gap-2 rounded-md border border-orange-200 bg-orange-50 p-3">
              <AlertTriangle className="h-4 w-4 text-orange-600 mt-0.5 shrink-0" />
              <p className="text-xs text-orange-800">
                The advance amount will automatically be set as <strong>DUE</strong> (receivable) to
                the staff member. Monthly limit per staff:{' '}
                <strong>{formatCurrency(MONTHLY_LIMIT_PER_STAFF)}</strong>
              </p>
            </div>
            <div className="space-y-2">
              <Label>Staff</Label>
              <Select
                value={form.staff_id}
                onValueChange={(v) => setForm({ ...form, staff_id: v })}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Select staff" />
                </SelectTrigger>
                <SelectContent>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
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
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Payment Method</Label>
              <Select
                value={form.payment_method}
                onValueChange={(v) => setForm({ ...form, payment_method: v })}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="cash">Cash</SelectItem>
                  <SelectItem value="bank">Bank</SelectItem>
                  <SelectItem value="esewa">Esewa</SelectItem>
                  <SelectItem value="fonepay">Fonepay</SelectItem>
                  <SelectItem value="cheque">Cheque</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Reason</Label>
              <Textarea
                value={form.reason}
                onChange={(e) => setForm({ ...form, reason: e.target.value })}
                placeholder="Medical emergency, personal need..."
                rows={2}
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

      <Dialog open={recoveryOpen} onOpenChange={setRecoveryOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Record Recovery</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleRecord} className="space-y-4">
            <div className="space-y-2">
              <Label>Recovery Amount</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={recoveryAmount}
                onChange={(e) => setRecoveryAmount(e.target.value)}
                required
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setRecoveryOpen(false)}>
                Cancel
              </Button>
              <Button type="submit">Record</Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
