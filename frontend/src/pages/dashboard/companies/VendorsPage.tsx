import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Store, Search, Truck, CalendarClock } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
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

interface Vendor {
  id: number;
  name: string;
  vendor_type?: string;
  contact_person?: string;
  phone: string;
  email?: string;
  address?: string;
  pan_vat?: string;
  notes?: string;
  is_active?: boolean;
  status?: 'active' | 'inactive';
}

const emptyForm = {
  name: '',
  vendor_type: 'vendor',
  contact_person: '',
  phone: '',
  email: '',
  address: '',
  pan_vat: '',
  notes: '',
};

const emptyScheduleForm = {
  amount: '',
  frequency: 'monthly' as 'one_time' | 'weekly' | 'monthly' | 'quarterly' | 'yearly',
  start_date: new Date().toISOString().split('T')[0],
  end_date: '',
  payment_method: 'bank',
  description: '',
};

export default function VendorsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [vendors, setVendors] = useState<Vendor[]>([]);
  const [codTotal, setCodTotal] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [search, setSearch] = useState('');
  const [typeFilter, setTypeFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');

  // Scheduled payment state
  const [scheduleOpen, setScheduleOpen] = useState(false);
  const [scheduleVendor, setScheduleVendor] = useState<Vendor | null>(null);
  const [scheduleSaving, setScheduleSaving] = useState(false);
  const [scheduleForm, setScheduleForm] = useState(emptyScheduleForm);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      const [venRes, codRes] = await Promise.all([
        api.get(`/companies/${companyId}/vendors`),
        api.get(`/companies/${companyId}/cod-cashouts`).catch(() => null),
      ]);
      const p = venRes.data?.data ?? venRes.data;
      setVendors(Array.isArray(p) ? p : []);
      if (codRes) {
        const c = codRes.data?.data ?? codRes.data;
        const list: any[] = Array.isArray(c) ? c : [];
        setCodTotal(list.reduce((s, x) => s + Number(x.cashout_amount ?? 0), 0));
      }
    } catch {
      toast.error('Failed to load vendors');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm(emptyForm);
    setModalOpen(true);
  }

  function openEdit(v: Vendor) {
    setEditingId(v.id);
    setForm({
      name: v.name,
      vendor_type: v.vendor_type || 'vendor',
      contact_person: v.contact_person || '',
      phone: v.phone,
      email: v.email || '',
      address: v.address || '',
      pan_vat: v.pan_vat || '',
      notes: v.notes || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      if (editingId) {
        await api.put(`/companies/${companyId}/vendors/${editingId}`, form);
        toast.success('Vendor updated');
      } else {
        await api.post(`/companies/${companyId}/vendors`, form);
        toast.success('Vendor created');
      }
      setModalOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save vendor');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this vendor?')) return;
    try {
      await api.delete(`/companies/${companyId}/vendors/${id}`);
      toast.success('Vendor deleted');
      await load();
    } catch {
      toast.error('Failed to delete vendor');
    }
  }

  function openSchedule(v: Vendor) {
    setScheduleVendor(v);
    setScheduleForm({ ...emptyScheduleForm, start_date: new Date().toISOString().split('T')[0] });
    setScheduleOpen(true);
  }

  async function handleSchedule(e: React.FormEvent) {
    e.preventDefault();
    if (!scheduleVendor) return;
    try {
      setScheduleSaving(true);
      await api.post(`/companies/${companyId}/scheduled-payments`, {
        vendor_id: scheduleVendor.id,
        amount: parseFloat(scheduleForm.amount),
        frequency: scheduleForm.frequency,
        start_date: scheduleForm.start_date,
        end_date: scheduleForm.end_date || null,
        payment_method: scheduleForm.payment_method,
        description: scheduleForm.description || null,
      });
      toast.success('Payment scheduled');
      setScheduleOpen(false);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to schedule payment');
    } finally {
      setScheduleSaving(false);
    }
  }

  const filtered = useMemo(() => {
    return vendors.filter((v) => {
      const active = (v.is_active ?? v.status === 'active') !== false;
      if (statusFilter === 'active' && !active) return false;
      if (statusFilter === 'inactive' && active) return false;
      if (typeFilter !== 'all' && (v.vendor_type ?? '').toLowerCase() !== typeFilter) return false;
      if (search) {
        const q = search.toLowerCase();
        if (
          !v.name.toLowerCase().includes(q) &&
          !(v.contact_person ?? '').toLowerCase().includes(q) &&
          !(v.email ?? '').toLowerCase().includes(q)
        )
          return false;
      }
      return true;
    });
  }, [vendors, search, typeFilter, statusFilter]);

  const activeCount = vendors.filter((v) => (v.is_active ?? v.status === 'active') !== false).length;

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Vendors / Clients</h1>
          <p className="text-sm text-muted-foreground">
            Manage vendors and clients for COD deliveries and cashouts
          </p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> Add Vendor
        </Button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard title="Total Vendors" value={String(vendors.length)} icon={<Store className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Active Vendors" value={String(activeCount)} icon={<Store className="h-4 w-4 text-emerald-500" />} />
        <StatCard
          title="Total COD Cashout"
          value={formatCurrency(codTotal)}
          icon={<Truck className="h-4 w-4 text-orange-500" />}
        />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div className="relative">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Search by name, contact, email..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Select value={typeFilter} onValueChange={setTypeFilter}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All Types</SelectItem>
                <SelectItem value="vendor">Vendor</SelectItem>
                <SelectItem value="client">Client</SelectItem>
                <SelectItem value="both">Both</SelectItem>
              </SelectContent>
            </Select>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All Status</SelectItem>
                <SelectItem value="active">Active</SelectItem>
                <SelectItem value="inactive">Inactive</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Store className="h-4 w-4" /> Vendors &amp; Clients
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <Store className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">
                {vendors.length === 0 ? 'No vendors found' : 'No matches'}
              </p>
              {vendors.length === 0 && (
                <Button className="mt-4" onClick={openCreate}>
                  <Plus className="mr-2 h-4 w-4" /> Add First Vendor
                </Button>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Contact</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Phone</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Email</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filtered.map((v) => {
                    const active = (v.is_active ?? v.status === 'active') !== false;
                    return (
                      <tr key={v.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">{v.name}</td>
                        <td className="py-3 px-3 capitalize text-muted-foreground">{v.vendor_type || '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.contact_person || '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.phone}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.email || '—'}</td>
                        <td className="py-3 px-3">
                          <Badge variant={active ? 'default' : 'secondary'}>
                            {active ? 'active' : 'inactive'}
                          </Badge>
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => openSchedule(v)}
                              title="Schedule payment"
                            >
                              <CalendarClock className="h-3.5 w-3.5" />
                            </Button>
                            <Button size="sm" variant="ghost" onClick={() => openEdit(v)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(v.id)}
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

      <Dialog open={scheduleOpen} onOpenChange={setScheduleOpen}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>
              Schedule Payment {scheduleVendor ? `— ${scheduleVendor.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSchedule} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={scheduleForm.amount}
                  onChange={(e) => setScheduleForm({ ...scheduleForm, amount: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Frequency</Label>
                <Select
                  value={scheduleForm.frequency}
                  onValueChange={(v) =>
                    setScheduleForm({
                      ...scheduleForm,
                      frequency: v as typeof scheduleForm.frequency,
                    })
                  }
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="one_time">One-time</SelectItem>
                    <SelectItem value="weekly">Weekly</SelectItem>
                    <SelectItem value="monthly">Monthly</SelectItem>
                    <SelectItem value="quarterly">Quarterly</SelectItem>
                    <SelectItem value="yearly">Yearly</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Start Date</Label>
                <Input
                  type="date"
                  value={scheduleForm.start_date}
                  onChange={(e) =>
                    setScheduleForm({ ...scheduleForm, start_date: e.target.value })
                  }
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>End Date (optional)</Label>
                <Input
                  type="date"
                  value={scheduleForm.end_date}
                  onChange={(e) =>
                    setScheduleForm({ ...scheduleForm, end_date: e.target.value })
                  }
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Payment Method</Label>
              <Select
                value={scheduleForm.payment_method}
                onValueChange={(v) => setScheduleForm({ ...scheduleForm, payment_method: v })}
              >
                <SelectTrigger><SelectValue /></SelectTrigger>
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
              <Label>Description</Label>
              <Textarea
                value={scheduleForm.description}
                onChange={(e) =>
                  setScheduleForm({ ...scheduleForm, description: e.target.value })
                }
                rows={2}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setScheduleOpen(false)}
                disabled={scheduleSaving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={scheduleSaving}>
                {scheduleSaving ? 'Scheduling...' : 'Schedule'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Vendor' : 'Add New Vendor'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Vendor / Client Name</Label>
              <Input
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                placeholder="e.g. ABC Logistics"
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Type</Label>
                <Select
                  value={form.vendor_type}
                  onValueChange={(v) => setForm({ ...form, vendor_type: v })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="vendor">Vendor</SelectItem>
                    <SelectItem value="client">Client</SelectItem>
                    <SelectItem value="both">Both</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Contact Person</Label>
                <Input
                  value={form.contact_person}
                  onChange={(e) => setForm({ ...form, contact_person: e.target.value })}
                  placeholder="Full name"
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Phone</Label>
                <Input
                  value={form.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Email</Label>
                <Input
                  type="email"
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Address</Label>
              <Input
                value={form.address}
                onChange={(e) => setForm({ ...form, address: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>PAN / VAT No</Label>
              <Input
                value={form.pan_vat}
                onChange={(e) => setForm({ ...form, pan_vat: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Notes (internal)</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                rows={2}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Add Vendor'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
