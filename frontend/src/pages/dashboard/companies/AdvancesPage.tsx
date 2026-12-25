import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, HandCoins, RefreshCcw, TrendingDown, TrendingUp, FileText } from 'lucide-react';
import { StatCard } from '@/components/dashboard/StatCard';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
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
import { AlertTriangle } from 'lucide-react';
import AttachmentManager from '@/components/AttachmentManager';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import EntryLogDialog from '@/components/EntryLogDialog';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { CheckCircle2 } from 'lucide-react';

interface Advance {
  id: number;
  staff_id: number;
  staff_name: string;
  amount: number;
  date: string;
  recovered: number;
  remaining: number;
  status: 'pending' | 'partial' | 'recovered';
  interest_rate?: number;
  approved_at?: string | null;
  approved_by?: string | null;
  recovery_deadline?: string | null;
}

function totalWithInterest(a: Advance): number {
  const rate = Number(a.interest_rate ?? 0) / 100;
  return Number(a.amount ?? 0) * (1 + rate);
}

function approvalStatus(a: Advance): 'approved' | 'rejected' | 'pending' {
  const s = (a as any).status;
  if (s === 'rejected' || s === 'cancelled') return 'rejected';
  if (a.approved_at) return 'approved';
  return 'pending';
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
  recovery_deadline: '',
  interest_rate: '0',
  monthly_deduction: '',
  notes: '',
};

// What a company gets before anyone edits the setting — mirrors
// Company::DEFAULT_ADVANCE_LIMIT. The live figure comes from the company
// record below; this is only the fallback while it loads or if the field is
// missing. The server is the one that decides, either way: this draws the
// banner and blocks the button early.
const DEFAULT_ADVANCE_LIMIT = 7000;

export default function AdvancesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  // The role in this company, not the global one — same reason as every other
  // approval gate.
  const { canApproveAdvancesHere } = useCompanyFeatures(companyId);
  const roleCanApprove = canApproveAdvancesHere();
  const { can } = useCompanyFeatures(companyId);
  const canAdd = can('advances', 'add');
  const canEdit = can('advances', 'edit');
  const canDelete = can('advances', 'delete');
  const canApprove = roleCanApprove && can('advances', 'approve');
  const [advances, setAdvances] = useState<Advance[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [form, setForm] = useState(emptyForm);
  const [recoveryOpen, setRecoveryOpen] = useState(false);
  const [recoveryId, setRecoveryId] = useState<number | null>(null);
  const [recoveryAmount, setRecoveryAmount] = useState('');
  const [overrideApproved, setOverrideApproved] = useState(false);
  // null once loaded means the company has the limit switched off, so nothing
  // needs an override however large.
  const [cap, setCap] = useState<number | null>(DEFAULT_ADVANCE_LIMIT);

  useEffect(() => {
    loadData();
  }, [companyId]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [advRows, staffRows, companyRes] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/advance-payments`),
        fetchAllPages<any>(`/companies/${companyId}/staff/options`),
        api.get(`/companies/${companyId}`),
      ]);
      setAdvances(advRows);
      setStaffList(staffRows);
      const companyData = companyRes.data?.data ?? companyRes.data ?? {};
      setCap(
        companyData.advance_limit_enabled === false
          ? null
          : Number(companyData.advance_limit_amount ?? DEFAULT_ADVANCE_LIMIT),
      );
    } catch {
      toast.error('Failed to load advances');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setPendingFiles([]);
    setOverrideApproved(false);
    setModalOpen(true);
  }

  function openEdit(a: Advance) {
    setEditingId(a.id);
    setPendingFiles([]);
    setOverrideApproved(false);
    setForm({
      staff_id: String(a.staff_id),
      amount: String(a.amount),
      date: a.date?.split('T')[0] ?? today(),
      payment_method: (a as any).payment_method || 'cash',
      reason: (a as any).reason || '',
      recovery_deadline: (a as any).recovery_deadline
        ? String((a as any).recovery_deadline).split('T')[0]
        : '',
      interest_rate: String((a as any).interest_rate ?? 0),
      monthly_deduction: (a as any).monthly_deduction
        ? String((a as any).monthly_deduction)
        : '',
      notes: (a as any).notes || '',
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
      const payload: Record<string, unknown> = {
        staff_id: form.staff_id,
        amount: parseFloat(form.amount),
        date: form.date,
        payment_method: form.payment_method,
        reason: form.reason || null,
        interest_rate: parseFloat(form.interest_rate) || 0,
        notes: form.notes || null,
      };
      if (form.recovery_deadline) payload.recovery_deadline = form.recovery_deadline;
      if (form.monthly_deduction) payload.monthly_deduction = parseFloat(form.monthly_deduction);
      if (overrideApproved) payload.override_approved = true;
      let savedId: number | string | null = editingId;
      if (editingId) {
        await api.put(`/companies/${companyId}/advance-payments/${editingId}`, payload);
        toast.success('Advance updated');
      } else {
        const res = await api.post(`/companies/${companyId}/advance-payments`, payload);
        savedId = res.data?.id ?? res.data?.data?.id ?? null;
        toast.success('Advance created');
        setPage(1);
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('advance_payments', savedId, pendingFiles);
        } catch {
          toast.error('Saved but some attachments failed to upload');
        }
      }
      setPendingFiles([]);
      setModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save advance');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/advance-payments/${id}`, { data: { reason } });
      toast.success('Advance deleted');
      await loadData();
    } catch {
      toast.error('Failed to delete');
    }
  });

  async function handleApprove(id: number) {
    try {
      await api.post(`/companies/${companyId}/advance-payments/${id}/approve`);
      toast.success('Approved');
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to approve');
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

  const totalGiven = advances.reduce((s, a) => s + Number(a.amount), 0);
  const totalRecovered = advances.reduce((s, a) => s + Number((a as any).recovered ?? 0), 0);
  const outstanding = advances.reduce((s, a) => s + Number((a as any).remaining ?? 0), 0);

  const [filterStaff, setFilterStaff] = useState('all');
  const [filterStatus, setFilterStatus] = useState('all');

  const staffOutstanding = advances
    .filter((a) => String(a.staff_id) === form.staff_id && a.id !== editingId && (a as any).status !== 'cancelled')
    .reduce((s, a) => s + Number(a.remaining ?? 0), 0);
  const projectedOutstanding = staffOutstanding + (parseFloat(form.amount) || 0);
  const overCap =
    cap !== null && !editingId && form.staff_id !== '' && projectedOutstanding > cap;
  const submitBlocked = overCap && !(canApprove && overrideApproved);

  const filteredAdvances = advances.filter((a) => {
    if (filterStaff !== 'all' && String(a.staff_id) !== filterStaff) return false;
    if (filterStatus !== 'all' && a.status !== filterStatus) return false;
    return true;
  });

  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    setPage(1);
  }, [filterStaff, filterStatus, perPage]);

  const pageRows = useMemo(
    () => filteredAdvances.slice((page - 1) * perPage, page * perPage),
    [filteredAdvances, page, perPage],
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Advance Payments</h1>
          <p className="text-sm text-muted-foreground">
            Track advances given to staff — auto-set as due (receivable)
          </p>
        </div>
        {canAdd && (
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> Give Advance
        </Button>
        )}
      </div>

      <UnpaidAdvancesAlert advances={advances} />

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Total Given" value={formatCurrency(totalGiven)} icon={<HandCoins className="h-4 w-4 text-blue-500" />} />
        <StatCard
          title="Outstanding"
          value={formatCurrency(outstanding)}
          icon={<TrendingDown className={`h-4 w-4 ${outstanding > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
        />
        <StatCard title="Recovered" value={formatCurrency(totalRecovered)} icon={<TrendingUp className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Total Advances" value={String(advances.length)} icon={<FileText className="h-4 w-4 text-purple-500" />} />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div className="space-y-2">
              <Label>Staff</Label>
              <Select value={filterStaff} onValueChange={setFilterStaff}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All Staff</SelectItem>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>{s.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Status</Label>
              <Select value={filterStatus} onValueChange={setFilterStatus}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All Status</SelectItem>
                  <SelectItem value="pending">Pending</SelectItem>
                  <SelectItem value="partial">Partial</SelectItem>
                  <SelectItem value="recovered">Recovered</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>
        </CardContent>
      </Card>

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
          ) : filteredAdvances.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {advances.length === 0 ? 'No advance payments found.' : 'No matches for current filters.'}
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Interest Rate</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total with Interest</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Approval</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((a) => (
                    <tr key={a.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3">
                        <div className="font-medium">{a.staff_name}</div>
                        <div className="text-xs text-muted-foreground">{formatDate(a.date)}</div>
                      </td>
                      <td className="py-3 px-3 text-right">{formatCurrency(Number(a.amount))}</td>
                      <td className="py-3 px-3 text-right text-muted-foreground">{Number(a.interest_rate ?? 0)}%</td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(totalWithInterest(a))}</td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            a.status === 'recovered' ? 'default' : a.status === 'partial' ? 'secondary' : 'destructive'
                          }
                        >
                          {a.status === 'pending' ? 'due' : a.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3">
                        {(() => {
                          const ap = approvalStatus(a);
                          return (
                            <Badge
                              variant={ap === 'approved' ? 'default' : ap === 'rejected' ? 'destructive' : 'secondary'}
                            >
                              {ap}
                            </Badge>
                          );
                        })()}
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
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
                          <EntryActionsSheet
                            title={`Advance — ${a.staff_name} (${formatDate(a.date)})`}
                            entryId={a.id}
                            companyId={companyId}
                            module="advance_payments"
                            status={approvalStatus(a)}
                            approveUrl={canApprove ? `/companies/${companyId}/advance-payments/${a.id}/approve` : undefined}
                            rejectUrl={canApprove ? `/companies/${companyId}/advance-payments/${a.id}/reject` : undefined}
                            onChanged={loadData}
                            onEdit={canEdit ? () => openEdit(a) : undefined}
                            details={[
                              { label: 'Staff', value: a.staff_name },
                              { label: 'Date', value: formatDate(a.date) },
                              { label: 'Amount', value: formatCurrency(Number(a.amount)) },
                              { label: 'Interest Rate', value: `${Number(a.interest_rate ?? 0)}%` },
                              { label: 'Total with Interest', value: formatCurrency(totalWithInterest(a)) },
                              { label: 'Recovered', value: formatCurrency(Number(a.recovered ?? 0)) },
                              { label: 'Remaining', value: formatCurrency(Number(a.remaining ?? 0)) },
                              { label: 'Recovery Deadline', value: a.recovery_deadline ? formatDate(a.recovery_deadline) : '—' },
                            ]}
                          />
                          {canDelete && (
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => confirmDelete({ id: a.id, label: `${a.staff_name ?? 'Advance'} — ${formatCurrency(Number(a.amount))}` })}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 bg-muted/40 font-semibold">
                    <td className="py-3 px-3">
                      Total — {filteredAdvances.length} {filteredAdvances.length === 1 ? 'entry' : 'entries'}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(filteredAdvances.reduce((s, a) => s + Number(a.amount), 0))}
                    </td>
                    <td />
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(filteredAdvances.reduce((s, a) => s + totalWithInterest(a), 0))}
                    </td>
                    <td className="py-3 px-3" colSpan={3} />
                  </tr>
                </tfoot>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((a) => {
                const ap = approvalStatus(a);
                return (
                  <div key={a.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{a.staff_name}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(a.date)}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(a.amount))}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="tabular-nums">Interest Rate: {Number(a.interest_rate ?? 0)}%</span>
                      <span className="tabular-nums">Total with Interest: {formatCurrency(totalWithInterest(a))}</span>
                      <span className="flex items-center gap-1">
                        Status:
                        <Badge
                          variant={
                            a.status === 'recovered' ? 'default' : a.status === 'partial' ? 'secondary' : 'destructive'
                          }
                        >
                          {a.status === 'pending' ? 'due' : a.status}
                        </Badge>
                      </span>
                      <span className="flex items-center gap-1">
                        Approval:
                        <Badge
                          variant={ap === 'approved' ? 'default' : ap === 'rejected' ? 'destructive' : 'secondary'}
                        >
                          {ap}
                        </Badge>
                      </span>
                    </div>
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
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
                      <EntryActionsSheet
                        title={`Advance — ${a.staff_name} (${formatDate(a.date)})`}
                        entryId={a.id}
                        companyId={companyId}
                        module="advance_payments"
                        status={approvalStatus(a)}
                        approveUrl={canApprove ? `/companies/${companyId}/advance-payments/${a.id}/approve` : undefined}
                        rejectUrl={canApprove ? `/companies/${companyId}/advance-payments/${a.id}/reject` : undefined}
                        onChanged={loadData}
                        onEdit={canEdit ? () => openEdit(a) : undefined}
                        details={[
                          { label: 'Staff', value: a.staff_name },
                          { label: 'Date', value: formatDate(a.date) },
                          { label: 'Amount', value: formatCurrency(Number(a.amount)) },
                          { label: 'Interest Rate', value: `${Number(a.interest_rate ?? 0)}%` },
                          { label: 'Total with Interest', value: formatCurrency(totalWithInterest(a)) },
                          { label: 'Recovered', value: formatCurrency(Number(a.recovered ?? 0)) },
                          { label: 'Remaining', value: formatCurrency(Number(a.remaining ?? 0)) },
                          { label: 'Recovery Deadline', value: a.recovery_deadline ? formatDate(a.recovery_deadline) : '—' },
                        ]}
                      />
                      {canDelete && (
                        <Button aria-label="Delete"
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => confirmDelete({ id: a.id, label: `${a.staff_name ?? 'Advance'} — ${formatCurrency(Number(a.amount))}` })}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                    </div>
                  </div>
                );
              })}
              <div className="rounded-lg border-2 bg-muted/40 p-3 text-sm font-semibold">
                <div className="flex items-center justify-between">
                  <span>
                    Total — {filteredAdvances.length} {filteredAdvances.length === 1 ? 'entry' : 'entries'}
                  </span>
                  <span>{formatCurrency(filteredAdvances.reduce((s, a) => s + Number(a.amount), 0))}</span>
                </div>
                <div className="mt-1 flex items-center justify-between text-xs text-muted-foreground">
                  <span>Total with Interest</span>
                  <span>{formatCurrency(filteredAdvances.reduce((s, a) => s + totalWithInterest(a), 0))}</span>
                </div>
              </div>
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={filteredAdvances.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Advance' : 'New Advance'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="flex items-start gap-2 rounded-md border border-orange-200 bg-orange-50 p-3">
              <AlertTriangle className="h-4 w-4 text-orange-600 mt-0.5 shrink-0" />
              <p className="text-xs text-orange-800">
                The advance amount will automatically be set as <strong>DUE</strong> (receivable) to
                the staff member.{' '}
                {cap === null ? (
                  <>No outstanding cap is set for this company.</>
                ) : (
                  <>
                    Outstanding cap per staff: <strong>{formatCurrency(cap)}</strong>
                  </>
                )}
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

            <UnrecoveredAdvances
              advances={advances}
              staffId={form.staff_id}
              editingId={editingId}
              newAmount={parseFloat(form.amount) || 0}
              canApprove={canApprove}
              overrideApproved={overrideApproved}
              onOverrideChange={setOverrideApproved}
              cap={cap}
            />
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
              <PaymentMethodSelect
                companyId={companyId}
                value={form.payment_method}
                onChange={(v) => setForm({ ...form, payment_method: v })}
              />
            </div>
            <div className="space-y-2">
              <Label>Recovery Deadline</Label>
              <Input
                type="date"
                value={form.recovery_deadline}
                onChange={(e) => setForm({ ...form, recovery_deadline: e.target.value })}
              />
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
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Interest Rate (%)</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  max="100"
                  value={form.interest_rate}
                  onChange={(e) => setForm({ ...form, interest_rate: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Monthly Deduction</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.monthly_deduction}
                  onChange={(e) => setForm({ ...form, monthly_deduction: e.target.value })}
                  placeholder="Optional"
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Notes</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                rows={2}
              />
            </div>
            <AttachmentsInput
              entityType="advance_payments"
              entityId={editingId}
              pendingFiles={pendingFiles}
              onPendingChange={setPendingFiles}
            />
            {form.staff_id && !editingId && (
              <div className="rounded-md border-2 border-blue-300 bg-blue-50 p-3">
                <div className="text-xs font-semibold text-blue-900 mb-2">Review summary</div>
                <div className="grid grid-cols-2 gap-2 text-xs">
                  <div className="flex justify-between">
                    <span className="text-blue-800">Existing outstanding</span>
                    <span className="font-semibold">{formatCurrency(staffOutstanding)}</span>
                  </div>
                  <div className="flex justify-between">
                    <span className="text-blue-800">This advance</span>
                    <span className="font-semibold">+ {formatCurrency(parseFloat(form.amount) || 0)}</span>
                  </div>
                </div>
                <div className="mt-2 flex items-center justify-between border-t border-blue-200 pt-2 text-sm">
                  <span className="font-semibold text-blue-900">Total advances after confirm</span>
                  <span className={`text-base font-bold ${overCap ? 'text-red-700' : 'text-blue-900'}`}>
                    {formatCurrency(projectedOutstanding)}
                  </span>
                </div>
              </div>
            )}
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving || submitBlocked}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Review & Confirm'}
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
      {deleteDialog}
    </div>
  );
}

function UnpaidAdvancesAlert({ advances }: { advances: Advance[] }) {
  const due = advances.filter((a) => Number(a.remaining ?? 0) > 0);
  if (due.length === 0) return null;

  const byStaff = new Map<string, { name: string; rows: Advance[]; total: number }>();
  for (const a of due) {
    const key = String(a.staff_id);
    const entry = byStaff.get(key) ?? { name: a.staff_name, rows: [], total: 0 };
    entry.rows.push(a);
    const rate = Number(a.interest_rate ?? 0) / 100;
    entry.total += Number(a.remaining ?? 0) * (1 + rate);
    byStaff.set(key, entry);
  }

  const totalDue = Array.from(byStaff.values()).reduce((s, g) => s + g.total, 0);

  return (
    <div className="rounded-md border border-red-300 bg-red-50 p-4">
      <div className="flex items-center gap-2 border-b border-red-200 pb-2 mb-3">
        <AlertTriangle className="h-4 w-4 text-red-600" />
        <span className="text-sm font-semibold text-red-900">
          Unpaid advances — {byStaff.size} {byStaff.size === 1 ? 'staff member' : 'staff members'},{' '}
          {formatCurrency(totalDue)} due
        </span>
      </div>
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
        {Array.from(byStaff.entries()).map(([staffId, g]) => (
          <div key={staffId} className="rounded border border-red-200 bg-white p-3 shadow-sm">
            <div className="flex items-start justify-between gap-2">
              <span className="font-semibold text-sm">{g.name}</span>
              <Badge variant="destructive" className="text-[10px]">
                due
              </Badge>
            </div>
            <div className="mt-1 space-y-0.5 text-xs text-muted-foreground">
              {g.rows.map((a) => (
                <div key={a.id} className="flex items-center justify-between">
                  <span>
                    {formatDate(a.date)} · {formatCurrency(Number(a.amount))}
                    {Number(a.interest_rate ?? 0) > 0 ? ` @ ${a.interest_rate}%` : ''}
                  </span>
                  <span>{formatCurrency(Number(a.remaining ?? 0))}</span>
                </div>
              ))}
            </div>
            <div className="mt-2 flex items-center justify-between border-t border-red-100 pt-1.5 text-xs font-semibold">
              <span>Due (with interest)</span>
              <span className="text-red-700">{formatCurrency(g.total)}</span>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}

function UnrecoveredAdvances({
  advances,
  staffId,
  editingId,
  newAmount,
  canApprove,
  overrideApproved,
  onOverrideChange,
  cap,
}: {
  advances: Advance[];
  staffId: string;
  editingId: number | null;
  newAmount: number;
  canApprove: boolean;
  overrideApproved: boolean;
  onOverrideChange: (v: boolean) => void;
  /** null when this company has the advance limit switched off. */
  cap: number | null;
}) {
  if (!staffId) return null;

  const unrecovered = advances.filter(
    (a) =>
      String(a.staff_id) === staffId &&
      a.id !== editingId &&
      Number(a.remaining ?? 0) > 0
  );

  const totalGiven = unrecovered.reduce((s, a) => s + Number(a.amount ?? 0), 0);
  const totalRecovered = unrecovered.reduce((s, a) => s + Number(a.recovered ?? 0), 0);
  const totalOutstanding = unrecovered.reduce((s, a) => s + Number(a.remaining ?? 0), 0);
  const projectedOutstanding = totalOutstanding + newAmount;
  const overCap = cap !== null && !editingId && projectedOutstanding > cap;

  const capBanner = overCap ? (
    <div className="rounded-md border border-red-300 bg-red-50 p-3 text-xs text-red-900 space-y-2">
      <div className="flex items-start gap-2">
        <AlertTriangle className="h-4 w-4 text-red-600 mt-0.5 shrink-0" />
        <div>
          <div className="font-semibold">
            Outstanding cap of {formatCurrency(cap ?? 0)} exceeded
          </div>
          <div className="text-red-800">
            After this advance the staff would owe <strong>{formatCurrency(projectedOutstanding)}</strong>.
            {canApprove
              ? ' Approve an override to proceed.'
              : ' Admin approval is required to exceed the cap.'}
          </div>
        </div>
      </div>
      {canApprove && (
        <label className="flex items-center gap-2 rounded border border-red-200 bg-white px-2 py-1.5">
          <input
            type="checkbox"
            checked={overrideApproved}
            onChange={(e) => onOverrideChange(e.target.checked)}
          />
          <span className="font-medium">I approve exceeding the {formatCurrency(cap ?? 0)} cap for this advance.</span>
        </label>
      )}
    </div>
  ) : null;

  if (unrecovered.length === 0) {
    return (
      <>
        {capBanner}
        <div className="rounded-md border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800">
          No unrecovered advances for this staff member.
        </div>
      </>
    );
  }

  return (
    <>
      {capBanner}
    <div className="rounded-md border border-amber-200 bg-amber-50/40">
      <div className="flex items-center gap-2 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">
        <AlertTriangle className="h-3.5 w-3.5" />
        Unrecovered advances ({unrecovered.length})
      </div>
      <div className="overflow-x-auto hidden sm:block">
        <table className="w-full text-xs">
          <thead>
            <tr className="border-b text-left text-muted-foreground">
              <th className="py-1.5 px-3 font-semibold">Date</th>
              <th className="py-1.5 px-3 text-right font-semibold">Given</th>
              <th className="py-1.5 px-3 text-right font-semibold">Recovered</th>
              <th className="py-1.5 px-3 text-right font-semibold">Remaining</th>
              <th className="py-1.5 px-3 font-semibold">Status</th>
            </tr>
          </thead>
          <tbody>
            {unrecovered.map((a) => (
              <tr key={a.id} className="border-b last:border-0">
                <td className="py-1.5 px-3">{formatDate(a.date)}</td>
                <td className="py-1.5 px-3 text-right">{formatCurrency(Number(a.amount))}</td>
                <td className="py-1.5 px-3 text-right text-emerald-700">
                  {formatCurrency(Number(a.recovered ?? 0))}
                </td>
                <td className="py-1.5 px-3 text-right font-semibold">
                  {formatCurrency(Number(a.remaining ?? 0))}
                </td>
                <td className="py-1.5 px-3 capitalize">
                  <Badge variant="outline" className="text-[10px]">
                    {a.status}
                  </Badge>
                </td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr className="bg-amber-100/50 font-semibold">
              <td className="py-2 px-3">Existing total</td>
              <td className="py-2 px-3 text-right">{formatCurrency(totalGiven)}</td>
              <td className="py-2 px-3 text-right text-emerald-800">
                {formatCurrency(totalRecovered)}
              </td>
              <td className="py-2 px-3 text-right">{formatCurrency(totalOutstanding)}</td>
              <td />
            </tr>
          </tfoot>
        </table>
      </div>

      <div className="space-y-2 p-3 sm:hidden">
        {unrecovered.map((a) => (
          <div key={a.id} className="rounded-lg border bg-card p-3">
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="break-words font-medium">{formatDate(a.date)}</p>
                <p className="text-xs text-muted-foreground tabular-nums">Given: {formatCurrency(Number(a.amount))}</p>
              </div>
              <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(a.remaining ?? 0))}</p>
            </div>
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
              <span className="text-emerald-700 tabular-nums">Recovered: {formatCurrency(Number(a.recovered ?? 0))}</span>
              <span className="tabular-nums">Remaining: {formatCurrency(Number(a.remaining ?? 0))}</span>
              <span className="flex items-center gap-1 capitalize">
                Status:
                <Badge variant="outline" className="text-[10px]">
                  {a.status}
                </Badge>
              </span>
            </div>
          </div>
        ))}
        <div className="rounded-lg border-2 bg-amber-100/50 p-3 text-xs font-semibold">
          <div className="flex items-center justify-between">
            <span>Existing total (given)</span>
            <span>{formatCurrency(totalGiven)}</span>
          </div>
          <div className="mt-1 flex items-center justify-between text-emerald-800">
            <span>Recovered</span>
            <span>{formatCurrency(totalRecovered)}</span>
          </div>
          <div className="mt-1 flex items-center justify-between">
            <span>Outstanding</span>
            <span>{formatCurrency(totalOutstanding)}</span>
          </div>
        </div>
      </div>
      {newAmount > 0 && (
        <div className="border-t border-amber-200 bg-amber-100/70 px-3 py-2 text-xs text-amber-900">
          <div className="flex items-center justify-between">
            <span>This new advance</span>
            <span className="font-semibold">+ {formatCurrency(newAmount)}</span>
          </div>
          <div className="mt-1 flex items-center justify-between border-t border-amber-200 pt-1">
            <span className="font-semibold">Outstanding after save</span>
            <span className="font-bold">{formatCurrency(projectedOutstanding)}</span>
          </div>
        </div>
      )}
    </div>
    </>
  );
}
