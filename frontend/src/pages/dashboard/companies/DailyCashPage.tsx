import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Coins } from 'lucide-react';
import AttachmentManager from '@/components/AttachmentManager';
import EntryLogDialog from '@/components/EntryLogDialog';
import { useCanApprove } from '@/contexts/AuthContext';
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
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface DailyCash {
  id: number;
  staff_id: number;
  staff_name: string;
  date: string;
  category: string;
  amount: number;
  description: string;
  status: 'pending' | 'approved' | 'rejected';
}

interface Staff {
  id: number;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  staff_id: '',
  date: today(),
  category: 'fuel',
  amount: '',
  description: '',
};

export default function DailyCashPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const canApprove = useCanApprove();
  const [entries, setEntries] = useState<DailyCash[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [filters, setFilters] = useState({
    date: '',
    start_date: '',
    end_date: '',
    staff_id: 'all',
    status: 'all',
  });
  const [rangeMode, setRangeMode] = useState(false);

  useEffect(() => {
    loadData();
  }, [companyId, filters]);

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (!rangeMode && filters.date) params.date = filters.date;
      if (rangeMode && filters.start_date) params.start_date = filters.start_date;
      if (rangeMode && filters.end_date) params.end_date = filters.end_date;
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id;
      if (filters.status !== 'all') params.status = filters.status;
      const [cashRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/daily-cash`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ]);
      const c = cashRes.data?.data ?? cashRes.data;
      const s = staffRes.data?.data ?? staffRes.data;
      setEntries(Array.isArray(c) ? c : []);
      setStaffList(Array.isArray(s) ? s : []);
    } catch {
      toast.error('Failed to load daily cash entries');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(d: DailyCash) {
    setEditingId(d.id);
    setForm({
      staff_id: String(d.staff_id),
      date: d.date?.split('T')[0] ?? today(),
      category: d.category,
      amount: String(d.amount),
      description: d.description || '',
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
        staff_id: form.staff_id,
        date: form.date,
        category: form.category,
        amount: parseFloat(form.amount),
        description: form.description,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/daily-cash/${editingId}`, payload);
        toast.success('Entry updated');
      } else {
        await api.post(`/companies/${companyId}/daily-cash`, payload);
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

  async function handleDelete(id: number) {
    if (!confirm('Delete this entry?')) return;
    try {
      await api.delete(`/companies/${companyId}/daily-cash/${id}`);
      toast.success('Entry deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleStatusChange(id: number, status: 'approved' | 'rejected') {
    try {
      if (status === 'approved') {
        await api.post(`/companies/${companyId}/daily-cash/${id}/approve`);
      } else {
        await api.put(`/companies/${companyId}/daily-cash/${id}`, { status });
      }
      toast.success(`Entry ${status}`);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update status');
    }
  }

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
                  onChange={(e) => setFilters({ ...filters, date: e.target.value })}
                />
              </div>
            ) : (
              <>
                <div className="space-y-2">
                  <Label>From</Label>
                  <Input
                    type="date"
                    value={filters.start_date}
                    onChange={(e) => setFilters({ ...filters, start_date: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>To</Label>
                  <Input
                    type="date"
                    value={filters.end_date}
                    onChange={(e) => setFilters({ ...filters, end_date: e.target.value })}
                  />
                </div>
              </>
            )}
            <div className="space-y-2">
              <Label>Staff</Label>
              <Select value={filters.staff_id} onValueChange={(v) => setFilters({ ...filters, staff_id: v })}>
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
          ) : entries.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No entries</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Description</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {entries.map((d) => (
                    <tr key={d.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(d.date)}</td>
                      <td className="py-3 px-3 font-medium">{d.staff_name}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{d.category}</td>
                      <td className="py-3 px-3 text-muted-foreground">{d.description}</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(d.amount))}</td>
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
                          <AttachmentManager entityType="daily_cash" entityId={d.id} compact />
                          <EntryLogDialog
                            module="daily_cash"
                            entryId={d.id}
                            companyId={companyId}
                          />
                          {d.status === 'pending' && canApprove && (
                            <>
                              <Button size="sm" variant="ghost" className="text-emerald-600" onClick={() => handleStatusChange(d.id, 'approved')}>
                                Approve
                              </Button>
                              <Button size="sm" variant="ghost" className="text-red-600" onClick={() => handleStatusChange(d.id, 'rejected')}>
                                Reject
                              </Button>
                            </>
                          )}
                          <Button size="sm" variant="ghost" onClick={() => openEdit(d)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => handleDelete(d.id)}>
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
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Category</Label>
                <Select value={form.category} onValueChange={(v) => setForm({ ...form, category: v })}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="fuel">Fuel</SelectItem>
                    <SelectItem value="food">Food</SelectItem>
                    <SelectItem value="maintenance">Maintenance</SelectItem>
                    <SelectItem value="supplies">Supplies</SelectItem>
                    <SelectItem value="other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>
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
            </div>
            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
              />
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
