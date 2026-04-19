import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Truck } from 'lucide-react';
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

interface CodCashout {
  id: number;
  vendor_id: number;
  vendor_name: string;
  date: string;
  collection: number;
  shipping_charges: number;
  commission: number;
  processing_fee: number;
  net_cashout: number;
  status: 'pending' | 'completed';
}

interface Vendor {
  id: number;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  vendor_id: '',
  date: today(),
  collection: '',
  shipping_charges: '0',
  commission: '0',
  processing_fee: '0',
};

export default function CodCashoutPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [cashouts, setCashouts] = useState<CodCashout[]>([]);
  const [vendors, setVendors] = useState<Vendor[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [filters, setFilters] = useState({ status: 'all' });

  useEffect(() => {
    loadData();
  }, [companyId, filters]);

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (filters.status !== 'all') params.status = filters.status;
      const [cashRes, vendorRes] = await Promise.all([
        api.get(`/companies/${companyId}/cod-cashouts`, { params }),
        api.get(`/companies/${companyId}/vendors`),
      ]);
      const c = cashRes.data?.data ?? cashRes.data;
      const v = vendorRes.data?.data ?? vendorRes.data;
      setCashouts(Array.isArray(c) ? c : []);
      setVendors(Array.isArray(v) ? v : []);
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
      vendor_id: String(c.vendor_id),
      date: c.date?.split('T')[0] ?? today(),
      collection: String(c.collection),
      shipping_charges: String(c.shipping_charges),
      commission: String(c.commission),
      processing_fee: String(c.processing_fee),
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.vendor_id || !form.collection) {
      toast.error('Vendor and collection amount are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        vendor_id: parseInt(form.vendor_id),
        date: form.date,
        collection: parseFloat(form.collection),
        shipping_charges: parseFloat(form.shipping_charges) || 0,
        commission: parseFloat(form.commission) || 0,
        processing_fee: parseFloat(form.processing_fee) || 0,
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
      toast.error(err?.response?.data?.message || 'Failed to save cashout');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this cashout?')) return;
    try {
      await api.delete(`/companies/${companyId}/cod-cashouts/${id}`);
      toast.success('Cashout deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">COD Cashout</h1>
          <p className="text-sm text-muted-foreground">Cash-on-delivery vendor settlements</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Cashout
        </Button>
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="space-y-2 max-w-xs">
            <Label>Status</Label>
            <Select value={filters.status} onValueChange={(v) => setFilters({ status: v })}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="completed">Completed</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Truck className="h-4 w-4" /> Cashouts
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : cashouts.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No cashouts</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Vendor</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Collection</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Charges</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {cashouts.map((c) => {
                    const charges = Number(c.shipping_charges) + Number(c.commission) + Number(c.processing_fee);
                    return (
                      <tr key={c.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">{c.vendor_name}</td>
                        <td className="py-3 px-3 text-muted-foreground">{formatDate(c.date)}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(c.collection))}</td>
                        <td className="py-3 px-3 text-right text-orange-600">{formatCurrency(charges)}</td>
                        <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(c.net_cashout))}</td>
                        <td className="py-3 px-3">
                          <Badge variant={c.status === 'completed' ? 'default' : 'secondary'}>{c.status}</Badge>
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button size="sm" variant="ghost" onClick={() => openEdit(c)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => handleDelete(c.id)}>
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
            <DialogTitle>{editingId ? 'Edit Cashout' : 'New Cashout'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Vendor</Label>
                <Select value={form.vendor_id} onValueChange={(v) => setForm({ ...form, vendor_id: v })}>
                  <SelectTrigger><SelectValue placeholder="Select vendor" /></SelectTrigger>
                  <SelectContent>
                    {vendors.map((v) => (
                      <SelectItem key={v.id} value={String(v.id)}>{v.name}</SelectItem>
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
              <Label>Collection Amount</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={form.collection}
                onChange={(e) => setForm({ ...form, collection: e.target.value })}
                required
              />
            </div>
            <div className="grid grid-cols-3 gap-3">
              <div className="space-y-2">
                <Label>Shipping</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.shipping_charges}
                  onChange={(e) => setForm({ ...form, shipping_charges: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Commission</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.commission}
                  onChange={(e) => setForm({ ...form, commission: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Processing Fee</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.processing_fee}
                  onChange={(e) => setForm({ ...form, processing_fee: e.target.value })}
                />
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>Cancel</Button>
              <Button type="submit" disabled={saving}>{saving ? 'Saving...' : editingId ? 'Update' : 'Create'}</Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
