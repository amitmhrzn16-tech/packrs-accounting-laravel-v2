import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Banknote, Check } from 'lucide-react';
import AttachmentManager from '@/components/AttachmentManager';
import EntryLogDialog from '@/components/EntryLogDialog';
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

interface Salary {
  id: number;
  staff_id: number;
  staff_name: string;
  month: string;
  base_salary: number;
  bonus: number;
  deductions: number;
  net_salary: number;
  status: 'pending' | 'paid';
}

interface Staff {
  id: number;
  name: string;
  salary: number;
}

function currentMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

const emptyForm = {
  staff_id: '',
  month: currentMonth(),
  base_salary: '',
  bonus: '0',
  deductions: '0',
};

export default function SalaryPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [salaries, setSalaries] = useState<Salary[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [filters, setFilters] = useState({ month: currentMonth(), staff_id: 'all' });

  useEffect(() => {
    loadData();
  }, [companyId, filters]);

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (filters.month) params.month = filters.month;
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id;

      const [salaryRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/salary-payments`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ]);
      const sal = salaryRes.data?.data ?? salaryRes.data;
      const st = staffRes.data?.data ?? staffRes.data;
      setSalaries(Array.isArray(sal) ? sal : []);
      setStaffList(Array.isArray(st) ? st : []);
    } catch {
      toast.error('Failed to load salary data');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, month: filters.month });
    setModalOpen(true);
  }

  function openEdit(s: Salary) {
    setEditingId(s.id);
    setForm({
      staff_id: String(s.staff_id),
      month: s.month,
      base_salary: String(s.base_salary),
      bonus: String(s.bonus),
      deductions: String(s.deductions),
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.staff_id || !form.base_salary) {
      toast.error('Staff and base salary are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        staff_id: parseInt(form.staff_id),
        month: form.month,
        base_salary: parseFloat(form.base_salary),
        bonus: parseFloat(form.bonus) || 0,
        deductions: parseFloat(form.deductions) || 0,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/salary-payments/${editingId}`, payload);
        toast.success('Salary updated');
      } else {
        await api.post(`/companies/${companyId}/salary-payments`, payload);
        toast.success('Salary created');
      }
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save salary');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this salary record?')) return;
    try {
      await api.delete(`/companies/${companyId}/salary-payments/${id}`);
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleMarkPaid(id: number) {
    try {
      await api.put(`/companies/${companyId}/salary-payments/${id}`, { status: 'paid' });
      toast.success('Marked as paid');
      await loadData();
    } catch {
      toast.error('Failed to mark paid');
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Salary Payments</h1>
          <p className="text-sm text-muted-foreground">Track monthly staff compensation</p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Salary
        </Button>
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div className="space-y-2">
              <Label>Month</Label>
              <Input
                type="month"
                value={filters.month}
                onChange={(e) => setFilters({ ...filters, month: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Staff</Label>
              <Select
                value={filters.staff_id}
                onValueChange={(v) => setFilters({ ...filters, staff_id: v })}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All staff</SelectItem>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Banknote className="h-4 w-4" /> Salary Records
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : salaries.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No salary records</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Month</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Base</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Bonus</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Deductions</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {salaries.map((s) => (
                    <tr key={s.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{s.staff_name}</td>
                      <td className="py-3 px-3 text-muted-foreground">{s.month}</td>
                      <td className="py-3 px-3 text-right">{formatCurrency(Number(s.base_salary))}</td>
                      <td className="py-3 px-3 text-right text-emerald-600">{formatCurrency(Number(s.bonus))}</td>
                      <td className="py-3 px-3 text-right text-red-600">{formatCurrency(Number(s.deductions))}</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(Number(s.net_salary))}</td>
                      <td className="py-3 px-3">
                        <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <AttachmentManager entityType="salary_payment" entityId={s.id} compact />
                          <EntryLogDialog
                            module="salary_payments"
                            entryId={s.id}
                            companyId={companyId}
                          />
                          {s.status === 'pending' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => handleMarkPaid(s.id)}
                              title="Mark as paid"
                            >
                              <Check className="h-3.5 w-3.5" />
                            </Button>
                          )}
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
            <DialogTitle>{editingId ? 'Edit Salary' : 'New Salary'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Staff</Label>
                <Select
                  value={form.staff_id}
                  onValueChange={(v) => {
                    const s = staffList.find((x) => x.id === Number(v));
                    setForm({
                      ...form,
                      staff_id: v,
                      base_salary: s ? String(s.salary) : form.base_salary,
                    });
                  }}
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
              <div className="space-y-2">
                <Label>Month</Label>
                <Input
                  type="month"
                  value={form.month}
                  onChange={(e) => setForm({ ...form, month: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-3 gap-3">
              <div className="space-y-2">
                <Label>Base Salary</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.base_salary}
                  onChange={(e) => setForm({ ...form, base_salary: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Bonus</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.bonus}
                  onChange={(e) => setForm({ ...form, bonus: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Deductions</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.deductions}
                  onChange={(e) => setForm({ ...form, deductions: e.target.value })}
                />
              </div>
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
