import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Truck, AlertCircle, CheckCircle2 } from 'lucide-react';
import AttachmentManager from '@/components/AttachmentManager';
import EntryLogDialog from '@/components/EntryLogDialog';
import { useCanApprove } from '@/contexts/AuthContext';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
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
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface CodCashout {
  id: string;
  vendor_name: string;
  date: string;
  total_cod_payment: number;
  inside_valley_charges: number;
  outside_valley_charges: number;
  banking_charges: number;
  cancellation_charges: number;
  additional_charges: number;
  additional_charges_label?: string;
  cashout_amount: number;
  payment_method?: string;
  reference_no?: string;
  description?: string;
  status?: 'pending' | 'completed';
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  vendor_name: '',
  date: today(),
  total_cod_payment: '',
  inside_valley_charges: '0',
  outside_valley_charges: '0',
  banking_charges: '0',
  cancellation_charges: '0',
  additional_charges: '0',
  additional_charges_label: '',
  payment_method: 'bank',
  reference_no: '',
  description: '',
};

export default function CodCashoutPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const canApprove = useCanApprove();
  const [cashouts, setCashouts] = useState<CodCashout[]>([]);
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
      const res = await api.get(`/companies/${companyId}/cod-cashouts`);
      const payload = res.data?.data ?? res.data;
      setCashouts(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load COD cashouts');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(c: CodCashout) {
    setEditingId(c.id);
    setForm({
      vendor_name: c.vendor_name,
      date: c.date?.split('T')[0] ?? today(),
      total_cod_payment: String(c.total_cod_payment),
      inside_valley_charges: String(c.inside_valley_charges ?? 0),
      outside_valley_charges: String(c.outside_valley_charges ?? 0),
      banking_charges: String(c.banking_charges ?? 0),
      cancellation_charges: String(c.cancellation_charges ?? 0),
      additional_charges: String(c.additional_charges ?? 0),
      additional_charges_label: c.additional_charges_label || '',
      payment_method: c.payment_method || 'bank',
      reference_no: c.reference_no || '',
      description: c.description || '',
    });
    setModalOpen(true);
  }

  const num = (s: string) => parseFloat(s) || 0;
  const totalCharges =
    num(form.inside_valley_charges) +
    num(form.outside_valley_charges) +
    num(form.banking_charges) +
    num(form.cancellation_charges) +
    num(form.additional_charges);
  const netCashout = num(form.total_cod_payment) - totalCharges;

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.vendor_name || !form.total_cod_payment) {
      toast.error('Vendor name and COD payment amount are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        vendor_name: form.vendor_name,
        date: form.date,
        collection_amount: num(form.total_cod_payment),
        total_cod_payment: num(form.total_cod_payment),
        inside_valley_charges: num(form.inside_valley_charges),
        outside_valley_charges: num(form.outside_valley_charges),
        banking_charges: num(form.banking_charges),
        cancellation_charges: num(form.cancellation_charges),
        additional_charges: num(form.additional_charges),
        additional_charges_label: form.additional_charges_label || null,
        cashout_amount: netCashout,
        payment_method: form.payment_method,
        reference_no: form.reference_no || null,
        description: form.description || null,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/cod-cashouts/${editingId}`, payload);
        toast.success('Cashout updated');
      } else {
        await api.post(`/companies/${companyId}/cod-cashouts`, payload);
        toast.success('Cashout created');
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this cashout?')) return;
    try {
      await api.delete(`/companies/${companyId}/cod-cashouts/${id}`);
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleApprove(id: string) {
    try {
      await api.post(`/companies/${companyId}/cod-cashouts/${id}/approve`);
      toast.success('Approved');
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to approve');
    }
  }

  const totals = cashouts.reduce(
    (acc, c) => ({
      cod: acc.cod + Number(c.total_cod_payment ?? 0),
      cashout: acc.cashout + Number(c.cashout_amount ?? 0),
      charges:
        acc.charges +
        Number(c.inside_valley_charges ?? 0) +
        Number(c.outside_valley_charges ?? 0) +
        Number(c.banking_charges ?? 0) +
        Number(c.cancellation_charges ?? 0) +
        Number(c.additional_charges ?? 0),
    }),
    { cod: 0, cashout: 0, charges: 0 }
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">COD Cashout</h1>
          <p className="text-sm text-muted-foreground">
            Track COD payments released to vendors with detailed charge breakdown
          </p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Cashout
        </Button>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Total COD Payment" value={formatCurrency(totals.cod)} icon={<Truck className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Total Cashout" value={formatCurrency(totals.cashout)} icon={<Truck className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Total Charges" value={formatCurrency(totals.charges)} icon={<Truck className="h-4 w-4 text-orange-500" />} />
        <StatCard title="Total Entries" value={String(cashouts.length)} icon={<Truck className="h-4 w-4 text-purple-500" />} />
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Truck className="h-4 w-4" /> COD Cashout Entries
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : cashouts.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <Truck className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No COD cashouts recorded yet</p>
              <Button className="mt-4" onClick={openCreate}>
                <Plus className="mr-2 h-4 w-4" /> Record First Cashout
              </Button>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Vendor</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD Payment</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Charges</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net Cashout</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {cashouts.map((c) => {
                    const charges =
                      Number(c.inside_valley_charges ?? 0) +
                      Number(c.outside_valley_charges ?? 0) +
                      Number(c.banking_charges ?? 0) +
                      Number(c.cancellation_charges ?? 0) +
                      Number(c.additional_charges ?? 0);
                    return (
                      <tr key={c.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">{c.vendor_name}</td>
                        <td className="py-3 px-3 text-muted-foreground">{formatDate(c.date)}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(c.total_cod_payment))}</td>
                        <td className="py-3 px-3 text-right text-orange-600">{formatCurrency(charges)}</td>
                        <td className="py-3 px-3 text-right font-semibold">
                          {formatCurrency(Number(c.cashout_amount))}
                        </td>
                        <td className="py-3 px-3">
                          <Badge variant="outline" className="capitalize">
                            {c.payment_method || '—'}
                          </Badge>
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end items-center gap-1">
                            <AttachmentManager entityType="cod_cashout" entityId={c.id} compact />
                            <EntryLogDialog
                              module="cod_cashouts"
                              entryId={c.id}
                              companyId={companyId}
                            />
                            {c.status !== 'completed' && canApprove && (
                              <Button
                                size="sm"
                                variant="ghost"
                                className="text-emerald-600"
                                onClick={() => handleApprove(c.id)}
                                title="Approve"
                              >
                                <CheckCircle2 className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            <Button size="sm" variant="ghost" onClick={() => openEdit(c)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(c.id)}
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
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Cashout' : 'Record COD Cashout'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Vendor / Client Name</Label>
                <Input
                  value={form.vendor_name}
                  onChange={(e) => setForm({ ...form, vendor_name: e.target.value })}
                  placeholder="e.g. Daraz, Sastodeal"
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
              <Label>Total COD Payment</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={form.total_cod_payment}
                onChange={(e) => setForm({ ...form, total_cod_payment: e.target.value })}
                required
              />
            </div>

            <div className="rounded-md border border-orange-200 bg-orange-50 p-3 space-y-3">
              <div className="flex items-center gap-2 text-sm font-semibold text-orange-800">
                <AlertCircle className="h-4 w-4" />
                Deductions / Charges
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1">
                  <Label className="text-xs">Inside Valley Delivery</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.inside_valley_charges}
                    onChange={(e) => setForm({ ...form, inside_valley_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Outside Valley Delivery</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.outside_valley_charges}
                    onChange={(e) => setForm({ ...form, outside_valley_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Banking Charges</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.banking_charges}
                    onChange={(e) => setForm({ ...form, banking_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Cancellation Charges</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.cancellation_charges}
                    onChange={(e) => setForm({ ...form, cancellation_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Additional Charges</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.additional_charges}
                    onChange={(e) => setForm({ ...form, additional_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Additional Charges Label</Label>
                  <Input
                    value={form.additional_charges_label}
                    onChange={(e) => setForm({ ...form, additional_charges_label: e.target.value })}
                    placeholder="e.g. Packaging fee"
                  />
                </div>
              </div>
            </div>

            <div className="rounded-md border bg-muted/30 p-3 space-y-1 text-sm">
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Total COD Payment</span>
                <span>{formatCurrency(num(form.total_cod_payment))}</span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Total Charges</span>
                <span className="text-red-600">-{formatCurrency(totalCharges)}</span>
              </div>
              <div className="flex items-center justify-between border-t pt-1">
                <span className="font-bold">Net Cashout to Vendor</span>
                <span className="font-bold text-emerald-600">{formatCurrency(netCashout)}</span>
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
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
                    <SelectItem value="bank">Bank Transfer</SelectItem>
                    <SelectItem value="cash">Cash</SelectItem>
                    <SelectItem value="esewa">Esewa</SelectItem>
                    <SelectItem value="fonepay">Fonepay</SelectItem>
                    <SelectItem value="cheque">Cheque</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Reference No.</Label>
                <Input
                  value={form.reference_no}
                  onChange={(e) => setForm({ ...form, reference_no: e.target.value })}
                  placeholder="Bank ref, cheque no."
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                placeholder="Optional notes"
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
    </div>
  );
}
