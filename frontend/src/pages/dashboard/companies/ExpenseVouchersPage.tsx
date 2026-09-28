import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Plus,
  Trash2,
  Printer,
  Check,
  X,
  ReceiptText,
  Clock,
  CircleCheck,
  CircleX,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogDescription,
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
import AttachmentManager from '@/components/AttachmentManager';
import ExpenseVoucherPrint, { type PrintableVoucher } from '@/components/ExpenseVoucherPrint';
import {
  ParticularsEditor,
  type ParticularLine,
  type VoucherPreset,
} from '@/components/VoucherParticularsEditor';

interface Voucher extends PrintableVoucher {
  staff_id?: string | null;
  category_id?: string | null;
  transaction_id?: string | null;
}

interface Staff {
  id: string;
  name: string;
  is_active?: boolean;
}

interface Category {
  id: string;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  staff_id: '',
  date: today(),
  payment_method: '',
  category_id: '',
  notes: '',
};

const STATUS_STYLES: Record<string, string> = {
  pending: 'bg-amber-100 text-amber-800 border-amber-200',
  approved: 'bg-emerald-100 text-emerald-800 border-emerald-200',
  rejected: 'bg-red-100 text-red-800 border-red-200',
};

export default function ExpenseVouchersPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canAdd = can('expense_vouchers', 'add');
  const canDelete = can('expense_vouchers', 'delete');
  const canApprove = can('expense_vouchers', 'approve');

  const [vouchers, setVouchers] = useState<Voucher[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [presets, setPresets] = useState<VoucherPreset[]>([]);
  const [companyName, setCompanyName] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);

  const [modalOpen, setModalOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [lines, setLines] = useState<ParticularLine[]>([{ label: '', amount: '' }]);

  const [decideFor, setDecideFor] = useState<Voucher | null>(null);
  const [decision, setDecision] = useState({ category_id: '', payment_method: '', reason: '' });
  const [printing, setPrinting] = useState<Voucher | null>(null);

  const [filterStatus, setFilterStatus] = useState('all');
  const [filterStaff, setFilterStaff] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    loadData();
  }, [companyId]);

  useEffect(() => {
    setPage(1);
  }, [filterStatus, filterStaff, perPage]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [voucherRows, staffRows, categoryRows, companyRes] = await Promise.all([
        fetchAllPages<Voucher>(`/companies/${companyId}/expense-vouchers`),
        fetchAllPages<Staff>(`/companies/${companyId}/staff/options`),
        fetchAllPages<Category>(`/companies/${companyId}/categories`, { type: 'expense' }),
        api.get(`/companies/${companyId}`),
      ]);
      setVouchers(voucherRows);
      setStaffList(staffRows);
      setCategories(categoryRows);
      const company = companyRes.data?.data ?? companyRes.data ?? {};
      setCompanyName(company.name ?? null);
      setPresets(Array.isArray(company.voucher_particulars) ? company.voucher_particulars : []);
    } catch {
      toast.error('Failed to load expense vouchers');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setForm({ ...emptyForm, date: today() });
    setLines([{ label: '', amount: '' }]);
    setModalOpen(true);
  }

  const total = useMemo(
    () => lines.reduce((sum, l) => sum + (parseFloat(l.amount) || 0), 0),
    [lines],
  );

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    const particulars = lines
      .filter((l) => l.label.trim() && (parseFloat(l.amount) || 0) > 0)
      .map((l) => ({ label: l.label.trim(), amount: parseFloat(l.amount) }));

    if (particulars.length === 0) {
      toast.error('Add at least one particular with an amount');
      return;
    }

    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/expense-vouchers`, {
        staff_id: form.staff_id || null,
        date: form.date,
        particulars,
        category_id: form.category_id || null,
        payment_method: form.payment_method || null,
        notes: form.notes || null,
      });
      toast.success('Voucher raised');
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to raise voucher');
    } finally {
      setSaving(false);
    }
  }

  function openDecision(voucher: Voucher) {
    setDecision({
      category_id: voucher.category_id || '',
      payment_method: voucher.payment_method || '',
      reason: '',
    });
    setDecideFor(voucher);
  }

  async function approve() {
    if (!decideFor) return;
    if (!decision.category_id) {
      toast.error('Choose the expense category');
      return;
    }
    if (!decision.payment_method) {
      toast.error('Choose which payment method pays this');
      return;
    }
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/expense-vouchers/${decideFor.id}/approve`, {
        category_id: decision.category_id,
        payment_method: decision.payment_method,
      });
      toast.success('Approved — expense posted');
      setDecideFor(null);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to approve');
    } finally {
      setSaving(false);
    }
  }

  async function reject() {
    if (!decideFor) return;
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/expense-vouchers/${decideFor.id}/reject`, {
        reason: decision.reason || null,
      });
      toast.success('Voucher rejected');
      setDecideFor(null);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to reject');
    } finally {
      setSaving(false);
    }
  }

  async function remove(voucher: Voucher) {
    if (!window.confirm(`Delete voucher ${voucher.voucher_no ?? ''}?`)) return;
    try {
      await api.delete(`/companies/${companyId}/expense-vouchers/${voucher.id}`);
      toast.success('Voucher deleted');
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  }

  const filtered = vouchers.filter((v) => {
    if (filterStatus !== 'all' && v.status !== filterStatus) return false;
    if (filterStaff !== 'all' && String(v.staff_id ?? '') !== filterStaff) return false;
    return true;
  });

  const pageRows = useMemo(
    () => filtered.slice((page - 1) * perPage, page * perPage),
    [filtered, page, perPage],
  );

  const pendingRows = vouchers.filter((v) => v.status === 'pending');
  const approvedRows = vouchers.filter((v) => v.status === 'approved');

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Expense Vouchers</h1>
          <p className="text-sm text-muted-foreground">
            Riders request money from their portal; approving one posts the expense
          </p>
        </div>
        {canAdd && (
          <Button onClick={openCreate}>
            <Plus className="mr-2 h-4 w-4" /> Raise Voucher
          </Button>
        )}
      </div>

      <div className="grid gap-4 sm:grid-cols-3">
        <StatCard
          title="Awaiting approval"
          value={formatCurrency(pendingRows.reduce((s, v) => s + Number(v.amount), 0))}
          icon={<Clock className="h-4 w-4 text-amber-500" />}
          subtitle={`${pendingRows.length} voucher${pendingRows.length === 1 ? '' : 's'}`}
        />
        <StatCard
          title="Approved"
          value={formatCurrency(approvedRows.reduce((s, v) => s + Number(v.amount), 0))}
          icon={<CircleCheck className="h-4 w-4 text-emerald-500" />}
          subtitle={`${approvedRows.length} posted as expenses`}
        />
        <StatCard
          title="Rejected"
          value={String(vouchers.filter((v) => v.status === 'rejected').length)}
          icon={<CircleX className="h-4 w-4 text-red-500" />}
          subtitle="No money moved"
        />
      </div>

      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <CardTitle className="flex items-center gap-2 text-base">
            <ReceiptText className="h-4 w-4" /> Vouchers
          </CardTitle>
          <div className="flex flex-wrap gap-2">
            <Select value={filterStatus} onValueChange={setFilterStatus}>
              <SelectTrigger className="w-[150px]">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All status</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="approved">Approved</SelectItem>
                <SelectItem value="rejected">Rejected</SelectItem>
              </SelectContent>
            </Select>
            <Select value={filterStaff} onValueChange={setFilterStaff}>
              <SelectTrigger className="w-[180px]">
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
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-14 animate-pulse rounded-md bg-muted" />
              ))}
            </div>
          ) : filtered.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No vouchers yet. Riders raise these from their portal.
            </p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                      <th className="px-2 py-2">Voucher</th>
                      <th className="px-2 py-2">Date</th>
                      <th className="px-2 py-2">Staff</th>
                      <th className="px-2 py-2">Particulars</th>
                      <th className="px-2 py-2 text-right">Amount</th>
                      <th className="px-2 py-2">Status</th>
                      <th className="px-2 py-2 text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pageRows.map((v) => (
                      <tr key={v.id} className="border-b last:border-0">
                        <td className="px-2 py-2 font-mono text-xs">{v.voucher_no || '—'}</td>
                        <td className="px-2 py-2 whitespace-nowrap">{v.date ? formatDate(v.date) : '—'}</td>
                        <td className="px-2 py-2">{v.staff_name ?? v.staff?.name ?? '—'}</td>
                        <td className="max-w-[240px] px-2 py-2">
                          <span className="block truncate">
                            {(v.particulars ?? []).map((l) => l.label).join(', ') || '—'}
                          </span>
                          {v.category_name && (
                            <span className="text-xs text-muted-foreground">{v.category_name}</span>
                          )}
                        </td>
                        <td className="px-2 py-2 text-right font-medium tabular-nums">
                          {formatCurrency(Number(v.amount))}
                        </td>
                        <td className="px-2 py-2">
                          <Badge variant="outline" className={STATUS_STYLES[v.status] ?? ''}>
                            {v.status}
                          </Badge>
                        </td>
                        <td className="px-2 py-2">
                          <div className="flex items-center justify-end gap-1">
                            <AttachmentManager entityType="expense_vouchers" entityId={v.id} compact />
                            <Button
                              variant="ghost"
                              size="sm"
                              title="Print voucher"
                              onClick={() => setPrinting(v)}
                            >
                              <Printer className="h-4 w-4" />
                            </Button>
                            {canApprove && v.status === 'pending' && (
                              <Button variant="ghost" size="sm" onClick={() => openDecision(v)}>
                                Decide
                              </Button>
                            )}
                            {canDelete && v.status !== 'approved' && (
                              <Button
                                variant="ghost"
                                size="sm"
                                title="Delete"
                                onClick={() => remove(v)}
                              >
                                <Trash2 className="h-4 w-4 text-red-600" />
                              </Button>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination
                page={page}
                perPage={perPage}
                total={filtered.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>

      {/* Raise a voucher on a rider's behalf. */}
      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Raise Expense Voucher</DialogTitle>
            <DialogDescription>
              It lands as a pending request — approving it is what posts the expense.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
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

            <ParticularsEditor
              lines={lines}
              presets={presets}
              onChange={setLines}
              onPresetCategory={(categoryId) =>
                setForm((f) => (f.category_id ? f : { ...f, category_id: categoryId }))
              }
            />

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-2">
                <Label>Category</Label>
                <Select
                  value={form.category_id}
                  onValueChange={(v) => setForm({ ...form, category_id: v })}
                >
                  <SelectTrigger>
                    <SelectValue placeholder="Set at approval if left blank" />
                  </SelectTrigger>
                  <SelectContent>
                    {categories.map((c) => (
                      <SelectItem key={c.id} value={String(c.id)}>
                        {c.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Payment method</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={form.payment_method}
                  onChange={(v) => setForm({ ...form, payment_method: v })}
                  placeholder="Set at approval if left blank"
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label>Note</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                placeholder="Anything the approver should know"
              />
            </div>

            <div className="flex items-center justify-between border-t pt-3">
              <span className="text-sm text-muted-foreground">
                Total <strong className="text-foreground">{formatCurrency(total)}</strong>
              </span>
              <div className="flex gap-2">
                <Button type="button" variant="outline" onClick={() => setModalOpen(false)}>
                  Cancel
                </Button>
                <Button type="submit" disabled={saving}>
                  {saving ? 'Saving...' : 'Raise Voucher'}
                </Button>
              </div>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* Approve (posts the expense) or reject. */}
      <Dialog open={!!decideFor} onOpenChange={(open) => !open && setDecideFor(null)}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>Decide {decideFor?.voucher_no}</DialogTitle>
            <DialogDescription>
              Approving posts an expense of {formatCurrency(Number(decideFor?.amount ?? 0))} against
              the method you choose, and checks it has the funds.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <div className="rounded-md border bg-muted/40 p-3 text-sm">
              <div className="font-medium">{decideFor?.staff_name ?? decideFor?.staff?.name}</div>
              <ul className="mt-1 space-y-0.5 text-xs text-muted-foreground">
                {(decideFor?.particulars ?? []).map((l, i) => (
                  <li key={i} className="flex justify-between gap-4">
                    <span>{l.label}</span>
                    <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                  </li>
                ))}
              </ul>
              {decideFor?.notes && <p className="mt-2 text-xs italic">{decideFor.notes}</p>}
            </div>

            <div className="space-y-2">
              <Label>Category</Label>
              <Select
                value={decision.category_id}
                onValueChange={(v) => setDecision({ ...decision, category_id: v })}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Which expense category?" />
                </SelectTrigger>
                <SelectContent>
                  {categories.map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-2">
              <Label>Paid by</Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={decision.payment_method}
                onChange={(v) => setDecision({ ...decision, payment_method: v })}
              />
            </div>

            <div className="space-y-2">
              <Label>Reason (only if rejecting)</Label>
              <Input
                value={decision.reason}
                onChange={(e) => setDecision({ ...decision, reason: e.target.value })}
                placeholder="Why this is refused"
              />
            </div>

            <div className="flex justify-end gap-2 border-t pt-3">
              <Button variant="outline" onClick={() => setDecideFor(null)}>
                Cancel
              </Button>
              <Button variant="outline" disabled={saving} onClick={reject}>
                <X className="mr-1 h-4 w-4" /> Reject
              </Button>
              <Button disabled={saving} onClick={approve}>
                <Check className="mr-1 h-4 w-4" /> Approve &amp; post expense
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      {printing && (
        <ExpenseVoucherPrint
          voucher={printing}
          companyName={companyName}
          onClose={() => setPrinting(null)}
        />
      )}
    </div>
  );
}
