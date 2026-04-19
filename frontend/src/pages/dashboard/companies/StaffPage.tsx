import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, UserCheck, Power } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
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

interface Staff {
  id: number;
  name: string;
  phone: string;
  position: string;
  salary: number;
  status: 'active' | 'inactive';
}

const emptyForm = {
  name: '',
  phone: '',
  email: '',
  position: 'Rider',
  salary: '',
  join_date: '',
};

export default function StaffPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [staff, setStaff] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);

  useEffect(() => {
    loadStaff();
  }, [companyId]);

  async function loadStaff() {
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/staff`);
      const payload = res.data?.data ?? res.data;
      setStaff(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load staff');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm(emptyForm);
    setModalOpen(true);
  }

  function openEdit(s: Staff) {
    setEditingId(s.id);
    setForm({
      name: s.name,
      phone: s.phone,
      email: (s as any).email || '',
      position: s.position || 'Rider',
      salary: String(s.salary),
      join_date: (s as any).join_date
        ? String((s as any).join_date).split('T')[0]
        : '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      const payload: Record<string, unknown> = {
        name: form.name,
        phone: form.phone,
        email: form.email || null,
        position: form.position,
        salary: parseFloat(form.salary) || 0,
      };
      if (form.join_date) payload.join_date = form.join_date;
      if (editingId) {
        await api.put(`/companies/${companyId}/staff/${editingId}`, payload);
        toast.success('Staff updated');
      } else {
        await api.post(`/companies/${companyId}/staff`, payload);
        toast.success('Staff created');
      }
      setModalOpen(false);
      await loadStaff();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save staff');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this staff member?')) return;
    try {
      await api.delete(`/companies/${companyId}/staff/${id}`);
      toast.success('Staff deleted');
      await loadStaff();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleToggleStatus(s: Staff) {
    const next = s.status === 'active' ? 'inactive' : 'active';
    try {
      await api.put(`/companies/${companyId}/staff/${s.id}`, { status: next });
      toast.success(`Staff ${next}`);
      await loadStaff();
    } catch {
      toast.error('Failed to update status');
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Staff &amp; Riders</h1>
          <p className="text-sm text-muted-foreground">Manage staff members</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Staff
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <UserCheck className="h-4 w-4" /> Staff Directory
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : staff.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <UserCheck className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No staff yet</p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Phone</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Position</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Salary</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {staff.map((s) => (
                    <tr key={s.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{s.name}</td>
                      <td className="py-3 px-3 text-muted-foreground">{s.phone}</td>
                      <td className="py-3 px-3 text-muted-foreground">{s.position}</td>
                      <td className="py-3 px-3 text-right">{formatCurrency(Number(s.salary))}</td>
                      <td className="py-3 px-3">
                        <Badge variant={s.status === 'active' ? 'default' : 'secondary'}>
                          {s.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end gap-1">
                          <Button size="sm" variant="ghost" onClick={() => handleToggleStatus(s)} title="Toggle status">
                            <Power className="h-3.5 w-3.5" />
                          </Button>
                          <Button size="sm" variant="ghost" onClick={() => openEdit(s)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(s.id)}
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
            <DialogTitle>{editingId ? 'Edit Staff' : 'New Staff'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Name</Label>
                <Input
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Role / Position</Label>
                <Select
                  value={form.position}
                  onValueChange={(v) => setForm({ ...form, position: v })}
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="Rider">🚴 Rider</SelectItem>
                    <SelectItem value="Driver">🚗 Driver</SelectItem>
                    <SelectItem value="Office">🏢 Office Staff</SelectItem>
                    <SelectItem value="Manager">👔 Manager</SelectItem>
                    <SelectItem value="Accountant">📒 Accountant</SelectItem>
                    <SelectItem value="Other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Phone</Label>
                <Input
                  value={form.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                  placeholder="98XXXXXXXX"
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Email</Label>
                <Input
                  type="email"
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                  placeholder="Optional"
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Monthly Salary</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.salary}
                  onChange={(e) => setForm({ ...form, salary: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Join Date</Label>
                <Input
                  type="date"
                  value={form.join_date}
                  onChange={(e) => setForm({ ...form, join_date: e.target.value })}
                />
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setModalOpen(false)}
                disabled={saving}
              >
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
