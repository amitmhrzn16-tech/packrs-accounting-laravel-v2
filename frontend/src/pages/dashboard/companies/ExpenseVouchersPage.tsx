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
  History,
  ShieldCheck,
  TrendingUp,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { actorLabel } from '@/lib/entryLogActor';
import { formatCurrency, formatDate } from '@/lib/utils';
import { aboveUsualText, type UsualCheck } from '@/lib/riderUsual';
import { wantsDeliveries } from '@/lib/riderDeliveries';
import { approvalBlock, blockedSummary, BULK_APPROVE_LIMIT } from '@/lib/voucherApproval';
import { useAuth } from '@/contexts/AuthContext';
import { StatCard } from '@/components/dashboard/StatCard';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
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
import RiderClaimDeliveries from '@/components/RiderClaimDeliveries';
import RiderUsualAnalysis from '@/components/RiderUsualAnalysis';
import AttachmentManager from '@/components/AttachmentManager';
import ExpenseVoucherPrint, { type PrintableVoucher } from '@/components/ExpenseVoucherPrint';
import {
  ParticularsEditor,
  type ParticularLine,
  type VoucherPreset,
} from '@/components/VoucherParticularsEditor';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Voucher extends PrintableVoucher {
  staff_id?: string | null;
  category_id?: string | null;
  transaction_id?: string | null;
  verified_by?: string | null;
  usual_check?: UsualCheck | null;
  /** What the rider wrote when the claim was over their limit for the day. */
  above_usual_reason?: string | null;
}

/** One voucher the server would not approve in a bulk approval, and why. */
interface BulkProblem {
  id: string;
  voucher_no?: string | null;
  message: string;
}

/** One line of the voucher's history, as the entry log records it. */
interface LogRow {
  id: string;
  action: string;
  performed_by_name?: string | null;
  performed_by_type?: string | null;
  via?: string | null;
  via_name?: string | null;
  notes?: string | null;
  created_at: string;
}

const VERIFICATION_STYLES: Record<string, string> = {
  pending: 'border-transparent bg-secondary text-secondary-foreground',
  verified: '',
  failed: 'border-transparent bg-red-100 text-red-800',
};

const VERIFICATION_LABELS: Record<string, string> = {
  pending: 'Not checked',
  verified: 'Verified',
  failed: 'Check failed',
};

/** What each log action is called where somebody has to read it. */
const LOG_LABELS: Record<string, string> = {
  created: 'Raised',
  submitted: 'Requested from the rider portal',
  updated: 'Edited',
  verified: 'Verified',
  verification_failed: 'Verification failed',
  verification_reset: 'Sent back for checking',
  approved: 'Approved — expense posted',
  rejected: 'Rejected',
  deleted: 'Deleted',
};

/** Shown to whoever checks or decides a voucher above the rider's usual, or reads its history. */
function AboveUsualNotice({ voucher, companyId }: { voucher: Voucher | null; companyId?: string }) {
  const text = aboveUsualText(voucher?.usual_check);
  return (
    <>
      {text && (
        <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          Above what this rider usually claims: {text}.
          {voucher?.status === 'pending' ? ' An admin has to approve it.' : ''}
        </div>
      )}
      {voucher && wantsDeliveries(voucher) && (
        <RiderClaimDeliveries
          companyId={companyId}
          voucherId={voucher.id}
          reason={voucher.above_usual_reason}
        />
      )}
    </>
  );
}

function logStamp(value: string) {
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return value;
  return d.toLocaleString(undefined, {
    year: 'numeric', month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit',
  });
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

/** Somebody who has raised, checked or approved a voucher here. */
interface Person {
  id: string;
  name: string;
  email?: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  staff_id: '',
  date: today(),
  payment_method: '',
  category_id: '',
  notes: '',
};

export default function ExpenseVouchersPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { user } = useAuth();
  const { can, isSuperAdmin, companyRole } = useCompanyFeatures(companyId);
  const canAdd = can('expense_vouchers', 'add');
  const canDelete = can('expense_vouchers', 'delete');
  const canApprove = can('expense_vouchers', 'approve');
  const canVerify = can('expense_vouchers', 'verify');

  const [vouchers, setVouchers] = useState<Voucher[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [presets, setPresets] = useState<VoucherPreset[]>([]);
  const [companyName, setCompanyName] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);

  const [verifyFor, setVerifyFor] = useState<Voucher | null>(null);
  const [verifyNote, setVerifyNote] = useState('');
  const [logFor, setLogFor] = useState<Voucher | null>(null);
  const [logRows, setLogRows] = useState<LogRow[] | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [lines, setLines] = useState<ParticularLine[]>([{ label: '', amount: '' }]);

  const [decideFor, setDecideFor] = useState<Voucher | null>(null);
  const [decision, setDecision] = useState({ category_id: '', payment_method: '', reason: '' });
  const [selectedIds, setSelectedIds] = useState<Set<string>>(new Set());
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulk, setBulk] = useState({ category_id: '', payment_method: '' });
  const [bulkProblems, setBulkProblems] = useState<BulkProblem[]>([]);
  const [printing, setPrinting] = useState<Voucher | null>(null);

  const [filterStatus, setFilterStatus] = useState('all');
  const [filterStaff, setFilterStaff] = useState('all');
  const [filterUser, setFilterUser] = useState('all');
  const [fromDate, setFromDate] = useState('');
  const [toDate, setToDate] = useState('');
  const [people, setPeople] = useState<Person[]>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [showAnalysis, setShowAnalysis] = useState(false);

  // The date range is applied by the server, so changing it changes what is
  // fetched rather than what is hidden — the point of a date filter on a list
  // that grows forever.
  useEffect(() => {
    loadData();
  }, [companyId, filterUser, fromDate, toDate]);

  useEffect(() => {
    setPage(1);
  }, [filterStatus, filterStaff, filterUser, fromDate, toDate, perPage]);

  async function loadData() {
    try {
      setIsLoading(true);
      const voucherParams: Record<string, string> = {};
      if (filterUser !== 'all') voucherParams.user_id = filterUser;
      if (fromDate) voucherParams.from_date = fromDate;
      if (toDate) voucherParams.to_date = toDate;

      const [voucherRows, staffRows, categoryRows, peopleRes, companyRes] = await Promise.all([
        fetchAllPages<Voucher>(`/companies/${companyId}/expense-vouchers`, voucherParams),
        fetchAllPages<Staff>(`/companies/${companyId}/staff/options`),
        fetchAllPages<Category>(`/companies/${companyId}/categories`, { type: 'expense' }),
        // Its own call, and never the company's member list: that is a
        // super-admin endpoint, and a 403 from it would take this page down
        // for an ordinary admin.
        //
        // Caught here rather than allowed to reject: this fills a filter, and
        // a filter that cannot be populated is a missing convenience, not a
        // reason to show somebody an empty page instead of their vouchers.
        api.get(`/companies/${companyId}/expense-vouchers/people`).catch(() => null),
        api.get(`/companies/${companyId}`),
      ]);
      setVouchers(voucherRows);
      setStaffList(staffRows);
      setCategories(categoryRows);
      setPeople(peopleRes?.data?.data ?? []);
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

  async function verify(voucher: Voucher, note: string) {
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/expense-vouchers/${voucher.id}/verify`, {
        note: note || null,
      });
      toast.success('Verified — it can now be approved by someone else');
      setVerifyFor(null);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to verify');
    } finally {
      setSaving(false);
    }
  }

  async function failVerification(voucher: Voucher, reason: string) {
    if (!reason.trim()) {
      toast.error('Say why the check failed — whoever raised it has to act on this');
      return;
    }
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/expense-vouchers/${voucher.id}/fail-verification`, {
        reason,
      });
      toast.success('Marked as failed — it cannot be approved until it is put right');
      setVerifyFor(null);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to record that');
    } finally {
      setSaving(false);
    }
  }

  async function openLog(voucher: Voucher) {
    setLogFor(voucher);
    setLogRows(null);
    try {
      const res = await api.get(`/companies/${companyId}/expense-vouchers/${voucher.id}/log`);
      setLogRows(res.data?.data ?? []);
    } catch {
      setLogRows([]);
    }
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

  const viewer = { id: user?.id, isAdmin: isSuperAdmin || companyRole === 'company_admin' };

  const filtered = vouchers.filter((v) => {
    if (filterStatus === 'above_usual') {
      if (v.status !== 'pending' || !v.usual_check?.above_usual) return false;
    } else if (filterStatus === 'ready') {
      if (approvalBlock(v, viewer)) return false;
    } else if (filterStatus !== 'all' && v.status !== filterStatus) return false;
    if (filterStaff !== 'all' && String(v.staff_id ?? '') !== filterStaff) return false;
    return true;
  });

  const pageRows = useMemo(
    () => filtered.slice((page - 1) * perPage, page * perPage),
    [filtered, page, perPage],
  );

  // Ticks count only while the voucher is on the list and can be approved, so
  // one hidden by a filter, or decided by somebody else, is never sent.
  const approvable = canApprove ? filtered.filter((v) => !approvalBlock(v, viewer)) : [];
  const approvableIds = new Set(approvable.map((v) => v.id));
  const approvableOnPage = pageRows.filter((v) => approvableIds.has(v.id));
  const selected = approvable.filter((v) => selectedIds.has(v.id));
  const selectedTotal = selected.reduce((s, v) => s + Number(v.amount), 0);
  const selectedOnPage = approvableOnPage.filter((v) => selectedIds.has(v.id)).length;
  const wholePageSelected = approvableOnPage.length > 0 && selectedOnPage === approvableOnPage.length;
  // The newest vouchers are usually unchecked, so the first pages can be all grey
  // boxes. Say why on the page: a title shows on hover only, never on a phone.
  const pendingOnPage = pageRows.filter((v) => v.status === 'pending');
  const nothingToTick = canApprove && pendingOnPage.length > 0 && approvableOnPage.length === 0;
  const readyCount = nothingToTick
    ? vouchers.filter(
        (v) =>
          (filterStaff === 'all' || String(v.staff_id ?? '') === filterStaff)
          && !approvalBlock(v, viewer),
      ).length
    : 0;
  const withoutCategory = selected.filter((v) => !v.category_id).length;
  const withoutMethod = selected.filter((v) => !v.payment_method).length;

  function setTicked(ids: string[], ticked: boolean) {
    setSelectedIds((current) => {
      const next = new Set(current);
      ids.forEach((id) => (ticked ? next.add(id) : next.delete(id)));
      return next;
    });
  }

  function openBulk() {
    setBulk({ category_id: '', payment_method: '' });
    setBulkProblems([]);
    setBulkOpen(true);
  }

  async function approveSelected() {
    if (selected.length === 0) return;
    if (withoutCategory > 0 && !bulk.category_id) {
      toast.error('Choose the expense category');
      return;
    }
    if (withoutMethod > 0 && !bulk.payment_method) {
      toast.error('Choose which payment method pays these');
      return;
    }
    try {
      setSaving(true);
      setBulkProblems([]);
      const res = await api.post(`/companies/${companyId}/expense-vouchers/batch-approve`, {
        ids: selected.map((v) => v.id),
        category_id: bulk.category_id || null,
        payment_method: bulk.payment_method || null,
      });
      const count = res.data?.approved ?? selected.length;
      toast.success(`${count} voucher${count === 1 ? '' : 's'} approved — expenses posted`);
      setBulkOpen(false);
      setSelectedIds(new Set());
      await loadData();
    } catch (err: any) {
      const problems = err?.response?.data?.problems;
      setBulkProblems(Array.isArray(problems) ? problems : []);
      // No answer is not a refusal: the approval may have gone through.
      toast.error(
        err?.response?.data?.message
          || 'No answer from the server. Check the list before approving again.',
      );
      await loadData();
    } finally {
      setSaving(false);
    }
  }

  const pendingRows = vouchers.filter((v) => v.status === 'pending');
  const approvedRows = vouchers.filter((v) => v.status === 'approved');

  /** Drawn in the table, and in the phone list under it. */
  const stateBadges = (v: Voucher) => (
    <div className="flex flex-wrap items-start gap-1 sm:flex-col">
      <Badge variant="outline">
        {v.status}
      </Badge>
      {/* Only meaningful while it is still a request: once
          approved, the chain is history and the slip and
          the log carry it. */}
      {v.status === 'pending' && (
        <Badge
          variant="outline"
          className={VERIFICATION_STYLES[v.verification_status ?? 'pending'] ?? ''}
          title={v.verification_note ?? undefined}
        >
          {VERIFICATION_LABELS[v.verification_status ?? 'pending']}
        </Badge>
      )}
      {v.status === 'pending' && v.usual_check?.above_usual && (
        <Badge
          variant="outline"
          className="border-transparent bg-orange-100 text-orange-800"
          title={aboveUsualText(v.usual_check) ?? undefined}
        >
          Above usual: needs an admin
        </Badge>
      )}
    </div>
  );

  const rowActions = (v: Voucher) => (
    <div className="flex flex-wrap items-center justify-end gap-1 sm:flex-nowrap">
      <AttachmentManager entityType="expense_vouchers" entityId={v.id} compact />
      <Button
        variant="ghost"
        size="sm"
        title="Print voucher"
        onClick={() => setPrinting(v)}
      >
        <Printer className="h-4 w-4" />
      </Button>
      <Button
        variant="ghost"
        size="sm"
        title="History"
        onClick={() => openLog(v)}
      >
        <History className="h-4 w-4" />
      </Button>
      {canVerify && v.status === 'pending' && v.verification_status !== 'verified' && (
        <Button
          variant="ghost"
          size="sm"
          onClick={() => {
            setVerifyNote('');
            setVerifyFor(v);
          }}
        >
          Check
        </Button>
      )}
      {canApprove && v.status === 'pending' && (
        <Button
          variant="ghost"
          size="sm"
          disabled={v.verification_status !== 'verified'}
          title={
            v.verification_status === 'failed'
              ? `Failed verification: ${v.verification_note ?? 'no reason given'}`
              : v.verification_status !== 'verified'
                ? 'This has to be verified by someone else first'
                : undefined
          }
          onClick={() => openDecision(v)}
        >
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
  );

  const tickBox = (v: Voucher) => (
    <input
      type="checkbox"
      className="h-5 w-5 align-middle sm:h-4 sm:w-4"
      aria-label={`Select ${v.voucher_no ?? 'voucher'}`}
      title={approvalBlock(v, viewer) ?? undefined}
      disabled={!approvableIds.has(v.id)}
      checked={approvableIds.has(v.id) && selectedIds.has(v.id)}
      onChange={(e) => setTicked([v.id], e.target.checked)}
    />
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Expense Vouchers</h1>
          <p className="text-sm text-muted-foreground">
            Riders request money from their portal; approving one posts the expense
          </p>
        </div>
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="outline" onClick={() => setShowAnalysis((shown) => !shown)}>
            <TrendingUp className="mr-2 h-4 w-4" />
            {showAnalysis ? 'Hide rider analysis' : 'Rider analysis'}
          </Button>
          {canAdd && (
            <Button onClick={openCreate}>
              <Plus className="mr-2 h-4 w-4" /> Raise Voucher
            </Button>
          )}
        </div>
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

      {showAnalysis && (
        <RiderUsualAnalysis
          companyId={companyId}
          fromDate={fromDate}
          toDate={toDate}
          staffId={filterStaff}
        />
      )}

      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <CardTitle className="flex items-center gap-2 text-base">
            <ReceiptText className="h-4 w-4" /> Vouchers
          </CardTitle>
          <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
            <Select value={filterStatus} onValueChange={setFilterStatus}>
              <SelectTrigger className="sm:w-[175px]">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All status</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                {canApprove && <SelectItem value="ready">Ready to approve</SelectItem>}
                <SelectItem value="above_usual">Above usual</SelectItem>
                <SelectItem value="approved">Approved</SelectItem>
                <SelectItem value="rejected">Rejected</SelectItem>
              </SelectContent>
            </Select>
            <Select value={filterStaff} onValueChange={setFilterStaff}>
              <SelectTrigger className="sm:w-[180px]">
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
            {/* The staff filter above is who the money is for; this is who
                handled the paperwork — raised, checked or released it. */}
            <Select value={filterUser} onValueChange={setFilterUser}>
              <SelectTrigger className="col-span-2 sm:w-[190px]" title="Raised, verified or approved by">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Anyone who handled it</SelectItem>
                {people.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {p.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <div className="col-span-2 flex items-center gap-1">
              <Input
                type="date"
                value={fromDate}
                max={toDate || undefined}
                onChange={(e) => setFromDate(e.target.value)}
                className="min-w-0 sm:w-[150px]"
                aria-label="From date"
              />
              <span className="text-xs text-muted-foreground">to</span>
              <Input
                type="date"
                value={toDate}
                min={fromDate || undefined}
                onChange={(e) => setToDate(e.target.value)}
                className="min-w-0 sm:w-[150px]"
                aria-label="To date"
              />
              {(fromDate || toDate || filterUser !== 'all' || filterStatus !== 'all'
                || filterStaff !== 'all') && (
                <Button
                  variant="ghost"
                  size="sm"
                  title="Clear filters"
                  onClick={() => {
                    setFilterStatus('all');
                    setFilterStaff('all');
                    setFilterUser('all');
                    setFromDate('');
                    setToDate('');
                  }}
                >
                  <X className="h-4 w-4" />
                </Button>
              )}
            </div>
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
            filterStatus !== 'all' || filterStaff !== 'all' || filterUser !== 'all' || fromDate || toDate ? (
              <EmptyState title="No vouchers match these filters." />
            ) : (
              <EmptyState title="No vouchers yet.">Riders raise these from their portal.</EmptyState>
            )
          ) : (
            <>
              {selected.length > 0 && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                  <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span>
                      <strong>{selected.length} selected</strong> · {formatCurrency(selectedTotal)}
                    </span>
                    {selected.length < approvable.length && (
                      <button
                        type="button"
                        className="tap-text text-primary underline-offset-2 hover:underline"
                        onClick={() => setTicked(approvable.map((v) => v.id), true)}
                      >
                        Select all {approvable.length} that can be approved
                      </button>
                    )}
                    <button
                      type="button"
                      className="tap-text text-muted-foreground underline-offset-2 hover:underline"
                      onClick={() => setSelectedIds(new Set())}
                    >
                      Clear
                    </button>
                  </div>
                  <div className="flex items-center gap-2">
                    {selected.length > BULK_APPROVE_LIMIT && (
                      <span className="text-xs text-red-700">
                        At most {BULK_APPROVE_LIMIT} at a time
                      </span>
                    )}
                    <Button size="sm" disabled={selected.length > BULK_APPROVE_LIMIT} onClick={openBulk}>
                      <Check className="mr-1 h-4 w-4" /> Approve selected
                    </Button>
                  </div>
                </div>
              )}
              {nothingToTick && selected.length === 0 && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                  <span>
                    Nothing on this page can be ticked yet: {blockedSummary(pendingOnPage, viewer)}.
                  </span>
                  {readyCount > 0 ? (
                    <Button size="sm" variant="outline" onClick={() => setFilterStatus('ready')}>
                      Show the {readyCount} ready to approve
                    </Button>
                  ) : (
                    <span className="text-xs">None are ready to approve in this list.</span>
                  )}
                </div>
              )}
              <div className="hidden overflow-x-auto sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b text-left text-xs text-muted-foreground">
                      {canApprove && (
                        <th className="w-8 px-2 py-2">
                          <input
                            type="checkbox"
                            className="h-4 w-4 align-middle"
                            aria-label="Select all on this page"
                            title={
                              approvableOnPage.length === 0
                                ? 'Nothing on this page can be approved by you'
                                : 'Select all on this page'
                            }
                            disabled={approvableOnPage.length === 0}
                            checked={wholePageSelected}
                            ref={(el) => {
                              if (el) el.indeterminate = selectedOnPage > 0 && !wholePageSelected;
                            }}
                            onChange={(e) =>
                              setTicked(approvableOnPage.map((v) => v.id), e.target.checked)
                            }
                          />
                        </th>
                      )}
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
                        {canApprove && (
                          <td className="px-2 py-2">
                            {v.status === 'pending' && tickBox(v)}
                          </td>
                        )}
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
                          {stateBadges(v)}
                        </td>
                        <td className="px-2 py-2">
                          {rowActions(v)}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {/* On a phone: a row for each voucher, with its buttons in reach. */}
              <div className="space-y-3 sm:hidden">
                {pageRows.map((v) => (
                  <div key={v.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start gap-3">
                      {canApprove && v.status === 'pending' && tickBox(v)}
                      <div className="min-w-0 flex-1">
                        <p className="break-words font-medium">{v.staff_name ?? v.staff?.name ?? '—'}</p>
                        <p className="text-sm text-muted-foreground">
                          {(v.particulars ?? []).map((l) => l.label).join(', ') || '—'}
                          {v.category_name && ` · ${v.category_name}`}
                        </p>
                        <p className="text-xs text-muted-foreground">
                          {v.voucher_no || '—'} · {v.date ? formatDate(v.date) : '—'}
                        </p>
                      </div>
                      <p className="shrink-0 font-semibold tabular-nums">{formatCurrency(Number(v.amount))}</p>
                    </div>
                    <div className="mt-2">{stateBadges(v)}</div>
                    <div className="mt-1">{rowActions(v)}</div>
                  </div>
                ))}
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
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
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

            <AboveUsualNotice voucher={decideFor} companyId={companyId} />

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

      {/* Approve everything ticked: all of it, or none of it. */}
      <Dialog open={bulkOpen} onOpenChange={(open) => !saving && setBulkOpen(open)}>
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
          <DialogHeader>
            <DialogTitle>
              Approve {selected.length} voucher{selected.length === 1 ? '' : 's'}
            </DialogTitle>
            <DialogDescription>
              Posts {formatCurrency(selectedTotal)} in expenses, one for each voucher. If any
              cannot be approved, none are.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            {bulkProblems.length > 0 && (
              <div className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-900">
                <p className="font-medium">Nothing was approved.</p>
                <ul className="mt-1 max-h-32 space-y-1 overflow-y-auto text-xs">
                  {bulkProblems.map((p) => (
                    <li key={p.id}>
                      {p.voucher_no ? `${p.voucher_no}: ` : ''}
                      {p.message}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            <ul className="max-h-56 divide-y overflow-y-auto rounded-md border text-sm">
              {selected.map((v) => (
                <li key={v.id} className="flex items-start justify-between gap-3 px-3 py-2">
                  <div className="min-w-0">
                    <div className="truncate">
                      <span className="font-mono text-xs">{v.voucher_no}</span>{' '}
                      {v.staff_name ?? v.staff?.name ?? ''}
                    </div>
                    <div className="truncate text-xs text-muted-foreground">
                      {(v.particulars ?? []).map((l) => l.label).join(', ')}
                      {v.category_name ? ` · ${v.category_name}` : ''}
                      {v.payment_method ? ` · ${v.payment_method}` : ''}
                    </div>
                    {v.usual_check?.above_usual && (
                      <div className="text-xs text-orange-800">
                        Above usual: {aboveUsualText(v.usual_check)}
                      </div>
                    )}
                    {v.above_usual_reason && (
                      <div className="break-words text-xs text-orange-800">
                        Reason: {v.above_usual_reason}
                      </div>
                    )}
                  </div>
                  <span className="shrink-0 font-medium tabular-nums">
                    {formatCurrency(Number(v.amount))}
                  </span>
                </li>
              ))}
            </ul>

            {withoutCategory > 0 && (
              <div className="space-y-2">
                <Label>Category for the {withoutCategory} without one</Label>
                <Select
                  value={bulk.category_id}
                  onValueChange={(v) => setBulk({ ...bulk, category_id: v })}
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
            )}

            {withoutMethod > 0 && (
              <div className="space-y-2">
                <Label>
                  {withoutMethod === selected.length
                    ? 'Paid by'
                    : `Paid by, for the ${withoutMethod} without a payment method`}
                </Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={bulk.payment_method}
                  onChange={(v) => setBulk({ ...bulk, payment_method: v })}
                />
              </div>
            )}

            <div className="flex justify-end gap-2 border-t pt-3">
              <Button variant="outline" disabled={saving} onClick={() => setBulkOpen(false)}>
                Cancel
              </Button>
              <Button disabled={saving || selected.length === 0} onClick={approveSelected}>
                <Check className="mr-1 h-4 w-4" />
                {saving ? 'Approving...' : `Approve ${selected.length} & post expenses`}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      {/* The check. Deliberately asks for a decision and nothing else — the
          category and the drawer belong to the approver, and putting them here
          would be an accounting question in front of somebody reading a
          receipt. */}
      <Dialog open={!!verifyFor} onOpenChange={(open) => !open && setVerifyFor(null)}>
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Check {verifyFor?.voucher_no}</DialogTitle>
            <DialogDescription>
              Is this claim genuine? Verifying moves no money — it lets somebody else approve it.
              You cannot approve a voucher you verified.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <div className="rounded-md border bg-muted/40 p-3 text-sm">
              <div className="font-medium">{verifyFor?.staff_name ?? verifyFor?.staff?.name}</div>
              <ul className="mt-1 space-y-0.5 text-xs text-muted-foreground">
                {(verifyFor?.particulars ?? []).map((l, i) => (
                  <li key={i} className="flex justify-between gap-4">
                    <span>{l.label}</span>
                    <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                  </li>
                ))}
              </ul>
              <div className="mt-2 flex justify-between border-t pt-1 text-sm font-medium">
                <span>Total</span>
                <span className="tabular-nums">{formatCurrency(Number(verifyFor?.amount ?? 0))}</span>
              </div>
              {verifyFor?.notes && <p className="mt-2 text-xs italic">{verifyFor.notes}</p>}
            </div>

            <AboveUsualNotice voucher={verifyFor} companyId={companyId} />

            {verifyFor && (
              <AttachmentManager entityType="expense_vouchers" entityId={verifyFor.id} />
            )}

            <div className="space-y-2">
              <Label>Note</Label>
              <Input
                value={verifyNote}
                onChange={(e) => setVerifyNote(e.target.value)}
                placeholder="What you checked, or why it fails"
              />
              <p className="text-xs text-muted-foreground">
                Required if the check fails — whoever raised it has to know what to put right.
              </p>
            </div>

            <div className="flex justify-end gap-2 border-t pt-3">
              <Button variant="outline" onClick={() => setVerifyFor(null)}>
                Cancel
              </Button>
              <Button
                variant="outline"
                disabled={saving}
                onClick={() => verifyFor && failVerification(verifyFor, verifyNote)}
              >
                <CircleX className="mr-1 h-4 w-4" /> Check failed
              </Button>
              <Button disabled={saving} onClick={() => verifyFor && verify(verifyFor, verifyNote)}>
                <ShieldCheck className="mr-1 h-4 w-4" /> Verify
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      {/* Who did what, and when. */}
      <Dialog open={!!logFor} onOpenChange={(open) => !open && setLogFor(null)}>
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
          <DialogHeader>
            <DialogTitle>History of {logFor?.voucher_no}</DialogTitle>
            <DialogDescription>
              Every step, in order, with the minute it happened. This log cannot be edited or
              deleted.
            </DialogDescription>
          </DialogHeader>

          <AboveUsualNotice voucher={logFor} companyId={companyId} />

          {logRows === null ? (
            <LoadingRows />
          ) : logRows.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">Nothing recorded yet.</p>
          ) : (
            <ol className="space-y-3">
              {logRows.map((row) => (
                <li key={row.id} className="border-l-2 pl-3">
                  <div className="text-sm font-medium">{LOG_LABELS[row.action] ?? row.action}</div>
                  <div className="text-xs text-muted-foreground">
                    {actorLabel(row)} · {logStamp(row.created_at)}
                  </div>
                  {row.notes && <p className="mt-0.5 text-xs italic">{row.notes}</p>}
                </li>
              ))}
            </ol>
          )}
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
