import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Plus,
  Pencil,
  Trash2,
  Banknote,
  TrendingDown,
  CheckCircle2,
  CalendarDays,
  Zap,
  AlertTriangle,
} from 'lucide-react';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { formatMinutes } from '@/lib/minutes';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { StatCard } from '@/components/dashboard/StatCard';
import {
  BarChart,
  Bar,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip as ChartTooltip,
  LabelList,
  ResponsiveContainer,
} from 'recharts';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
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

interface Salary {
  id: number;
  staff_id: number;
  staff_name: string;
  month: string;
  period_start?: string | null;
  period_end?: string | null;
  base_salary: number;
  bonus: number;
  deductions: number;
  advance_deduction?: number;
  net_amount?: number;
  net_salary?: number;
  payment_method?: string;
  reference_no?: string;
  paid_date?: string | null;
  status: 'pending' | 'paid' | 'rejected' | 'partial' | 'cancelled';
  notes?: string | null;
  bonus_lines?: Array<{ label: string; amount: number }> | null;
  deduction_lines?: Array<{ label: string; amount: number }> | null;
}

interface Staff {
  id: number;
  name: string;
  salary: number;
  /** Anchors the payout cycle: joined the 10th, paid the 10th. */
  join_date?: string | null;
  /** False once they have left. Only the filter list ever contains these. */
  is_active?: boolean;
}

interface OutstandingAdvance {
  id: string | number;
  staff_id: number | string;
  amount: number;
  recovered: number;
  remaining: number;
  date: string;
  interest_rate?: number;
  monthly_deduction?: number | null;
  status: string;
}

interface LineItem {
  label: string;
  amount: string;
}

function advanceWithInterest(a: OutstandingAdvance): number {
  const rate = Number(a.interest_rate ?? 0) / 100;
  return Number(a.remaining ?? 0) * (1 + rate);
}

function currentMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

const today = () => new Date().toISOString().split('T')[0];

function monthStart(month: string): string {
  return `${month}-01`;
}

function monthEnd(month: string): string {
  const [y, m] = month.split('-').map(Number);
  return new Date(Date.UTC(y, m, 0)).toISOString().split('T')[0];
}

/**
 * The payout cycle a staff member is actually on.
 *
 * Payroll here does not run on calendar months. Somebody who joined on the 10th
 * of April is paid on the 10th of May, for the 10th to the 9th — so the cycle
 * is anchored to their join date, and every staff member's differs.
 *
 * The form defaulted to the 1st–31st of whatever month was picked, which meant
 * retyping both dates for every person, every month, and getting the overlap
 * error when the retyping was wrong. The backend has always accepted an
 * arbitrary range; only the default was wrong.
 *
 * `month` selects which cycle: the one that STARTS in that month. Joined 10
 * April, month = April, gives 10 Apr → 9 May.
 *
 * A join day the month cannot hold is clamped to its last day — joined the 31st,
 * the February cycle starts on the 28th — because a cycle has to start on a day
 * that exists, and the alternative is rolling into March and skipping February
 * altogether.
 */
function cycleFromJoinDate(joinDate: string, month: string): { start: string; end: string } | null {
  const join = new Date(`${joinDate.slice(0, 10)}T00:00:00Z`);
  const [y, m] = month.split('-').map(Number);

  if (Number.isNaN(join.getTime()) || !y || !m) return null;

  const anchor = join.getUTCDate();
  const daysInMonth = new Date(Date.UTC(y, m, 0)).getUTCDate();
  const startDay = Math.min(anchor, daysInMonth);

  const start = new Date(Date.UTC(y, m - 1, startDay));
  // The day before the next cycle begins, which is the same clamping again.
  const nextDays = new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
  const next = new Date(Date.UTC(y, m, Math.min(anchor, nextDays)));
  const end = new Date(next.getTime() - 86400000);

  return {
    start: start.toISOString().split('T')[0],
    end: end.toISOString().split('T')[0],
  };
}

/**
 * The full cycle a date falls inside.
 *
 * `cycleFromJoinDate` answers "the cycle starting in this month"; this answers
 * "the cycle this day belongs to", which is the one before it when the day is
 * earlier than the anchor. Needed because pay is a fraction of the cycle a
 * period sits in, and a period starting on the 5th belongs to the cycle that
 * began on the 10th of the month before.
 */
function cycleContaining(joinDate: string, date: string): { start: string; end: string } | null {
  const month = date.slice(0, 7);
  const here = cycleFromJoinDate(joinDate, month);

  if (!here) return null;
  if (date >= here.start) return here;

  const [y, m] = month.split('-').map(Number);
  const prev = new Date(Date.UTC(y, m - 2, 1)).toISOString().slice(0, 7);

  return cycleFromJoinDate(joinDate, prev);
}

function daysBetween(start: string, end: string): number {
  if (!start || !end) return 0;
  const s = new Date(start).getTime();
  const e = new Date(end).getTime();
  if (Number.isNaN(s) || Number.isNaN(e) || e < s) return 0;
  return Math.round((e - s) / 86400000) + 1;
}

const DEFAULT_DEDUCTIONS: LineItem[] = [
  { label: 'Leave', amount: '0' },
  { label: 'SSF', amount: '0' },
  { label: 'TDS', amount: '0' },
];

const DEFAULT_BONUSES: LineItem[] = [
  { label: 'Lunch Allowance', amount: '0' },
  { label: 'Overtime', amount: '0' },
  { label: 'Vehicle Maintenance', amount: '0' },
];

function sumItems(items: LineItem[]): number {
  return items.reduce((s, x) => s + (parseFloat(x.amount) || 0), 0);
}

/**
 * Single categorical hue — each chart below plots one series, so identity is
 * carried by the title rather than by colour, and no legend is needed. Taken
 * from the validated categorical order rather than picked by eye.
 */
const SERIES_1 = '#2a78d6';

/** Axis and bar-end labels; full precision stays in the tooltip. */
function exactAmount(v: number): string {
  // Grouped and unrounded, without the currency symbol: an axis tick or a
  // bar-end label repeats dozens of times, and the symbol is already on every
  // figure the chart sits beside.
  //
  // This used to shorten to "58.4L". On a chart that is a readable scale; on
  // this one it was also the number people read off the bar, and 58.4L is any
  // value across a 50,000 range — so two bars differing by more than most
  // entries in the ledger drew the same label.
  return Math.round(v).toLocaleString('en-IN');
}

function netAmount(s: Salary): number {
  if (typeof s.net_amount === 'number') return Number(s.net_amount);
  if (typeof s.net_salary === 'number') return Number(s.net_salary);
  return (
    Number(s.base_salary ?? 0) +
    Number(s.bonus ?? 0) -
    Number(s.deductions ?? 0) -
    Number(s.advance_deduction ?? 0)
  );
}

export default function SalaryPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canAdd = can('salary', 'add');
  const canEdit = can('salary', 'edit');
  const canDelete = can('salary', 'delete');
  const canApprove = can('salary', 'approve');
  const [salaries, setSalaries] = useState<Salary[]>([]);
  // The table is scoped to one month; a trend needs the whole history, so it is
  // fetched separately rather than inferred from the filtered rows.
  const [salaryHistory, setSalaryHistory] = useState<Salary[]>([]);
  const [staffList, setStaffList] = useState<Staff[]>([]);
  /** Including people who have left — for the filter, never for paying. */
  const [allStaff, setAllStaff] = useState<Staff[]>([]);
  const [outstandingAdvances, setOutstandingAdvances] = useState<OutstandingAdvance[]>([]);
  const [advanceRecoveryPlan, setAdvanceRecoveryPlan] = useState<Record<string, number>>({});
  const [companyDefaults, setCompanyDefaults] = useState<{
    deductions: LineItem[];
    bonuses: LineItem[];
  }>({ deductions: [], bonuses: [] });
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [bulkSaving, setBulkSaving] = useState(false);
  const [bulkApproving, setBulkApproving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);

  const emptyForm = {
    staff_id: '',
    month: currentMonth(),
    period_start: monthStart(currentMonth()),
    period_end: monthEnd(currentMonth()),
    base_salary: '',
    payment_method: 'cash',
    reference_no: '',
    paid_date: today(),
    notes: '',
    status: 'pending' as Salary['status'],
  };
  const [form, setForm] = useState(emptyForm);
  const [deductions, setDeductionsState] = useState<LineItem[]>([...DEFAULT_DEDUCTIONS]);
  const [bonuses, setBonusesState] = useState<LineItem[]>([...DEFAULT_BONUSES]);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [filters, setFilters] = useState({ month: currentMonth(), staff_id: 'all' });

  /** The join date of whoever is selected, if we know it. */
  const selectedJoinDate =
    staffList.find((s) => String(s.id) === form.staff_id)?.join_date ?? null;

  /**
   * How many days the current period's cycle runs, for the hint beneath it.
   */
  const cycleBasis = (() => {
    const staff = staffList.find((x) => String(x.id) === form.staff_id);

    if (!staff || !form.period_start) return null;

    const cycle = staff.join_date
      ? cycleContaining(String(staff.join_date), form.period_start)
      : null;

    return cycle
      ? daysBetween(cycle.start, cycle.end)
      : daysBetween(
          monthStart(form.period_start.slice(0, 7)),
          monthEnd(form.period_start.slice(0, 7)),
        );
  })();

  /**
   * The gross for a period: the month's pay, in proportion to the cycle.
   *
   * Salary was the staff member's monthly figure typed in whole, whatever the
   * period covered — so a fortnight and a full month paid the same. Divided by
   * the length of the cycle the period sits in, a full cycle still pays exactly
   * the monthly salary whether it ran 28 days or 31, and only a part-period is
   * reduced. Which is the point: a cycle is a month's work, however many days
   * the calendar gave it.
   *
   * Prefilled, not enforced — the field stays editable for the month somebody
   * has to settle differently.
   */
  const grossFor = (staffId: string, from: string, to: string): string | null => {
    const staff = staffList.find((s) => String(s.id) === staffId);
    const monthly = Number(staff?.salary ?? 0);

    if (!staff || !monthly || !from || !to) return null;

    const worked = daysBetween(from, to);
    if (worked <= 0) return null;

    // Their cycle when we know it; the calendar month of the start when we do
    // not, which is the same rule applied to the only period they can have.
    const cycle = staff.join_date ? cycleContaining(String(staff.join_date), from) : null;
    const cycleDays = cycle
      ? daysBetween(cycle.start, cycle.end)
      : daysBetween(monthStart(from.slice(0, 7)), monthEnd(from.slice(0, 7)));

    if (cycleDays <= 0) return null;

    return (Math.round((monthly * worked) / cycleDays * 100) / 100).toFixed(2);
  };

  /**
   * The period to offer for a staff member in a given month.
   *
   * Their cycle when we know when they joined, the calendar month when we do
   * not — a staff member with no join date on file is no worse off than before.
   */
  const periodFor = (staffId: string, month: string): { start: string; end: string } => {
    const joined = staffList.find((s) => String(s.id) === staffId)?.join_date;
    const cycle = joined ? cycleFromJoinDate(String(joined), month) : null;

    return cycle ?? { start: monthStart(month), end: monthEnd(month) };
  };
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [attendanceInfo, setAttendanceInfo] = useState<{
    paid_days: number;
    days_off?: number;
    unpaid_days: number;
    per_day_rate: number;
    suggested_deduction: number;
    absent_days?: number;
    absence_fine?: number;
    overtime_approved_minutes?: number;
    overtime_pending_minutes?: number;
    counts: { present: number; absent: number; half_day: number; leave: number; holiday: number; weekend: number };
  } | null>(null);

  useEffect(() => {
    setAttendanceInfo(null);
    if (!companyId || !form.staff_id || !form.month) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/salary-payments/attendance-payable`, {
          params: { staff_id: form.staff_id, month: form.month },
        });
        if (!cancelled) setAttendanceInfo(res.data);
      } catch {
        // silent — attendance summary is optional
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, form.staff_id, form.month]);

  const attendanceTotal = (attendanceInfo?.suggested_deduction ?? 0) + (attendanceInfo?.absence_fine ?? 0);

  function applyAttendanceDeduction() {
    if (!attendanceInfo || attendanceTotal <= 0) return;
    // Two lines, so the fine can be changed or removed without touching the pay
    // for the days themselves.
    const lines = [
      {
        prefix: 'Attendance —',
        label: `Attendance — ${attendanceInfo.unpaid_days} unpaid day(s)`,
        value: attendanceInfo.suggested_deduction,
      },
      {
        prefix: 'Absence fine —',
        label: `Absence fine — ${attendanceInfo.absent_days ?? 0} day(s) without approved leave`,
        value: attendanceInfo.absence_fine ?? 0,
      },
    ];
    setDeductionsState((prev) => {
      let next = [...prev];
      for (const { prefix, label, value } of lines) {
        const idx = next.findIndex((l) => l.label.startsWith(prefix));
        if (value <= 0) next = next.filter((l) => !l.label.startsWith(prefix));
        else if (idx >= 0) next[idx] = { label, amount: String(value) };
        else next.push({ label, amount: String(value) });
      }
      return next;
    });
    toast.success('Attendance deduction applied');
  }

  useEffect(() => {
    loadData();
  }, [companyId, filters]);

  useEffect(() => {
    setPage(1);
  }, [filters, perPage]);

  const pageRows = useMemo(
    () => salaries.slice((page - 1) * perPage, page * perPage),
    [salaries, page, perPage],
  );

  async function loadData() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (filters.month) params.month = filters.month;
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id;

      const [salaryRows, historyRows, staffRows, companyRes, advanceRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/salary-payments`, params),
        // Unfiltered by month, so the trend covers the whole history rather than
        // the one month the table happens to be showing.
        fetchAllPages<any>(`/companies/${companyId}/salary-payments`).catch(() => [] as any[]),
        fetchAllPages<any>(`/companies/${companyId}/staff/options`),
        api.get(`/companies/${companyId}`).catch(() => null),
        fetchAllPages<OutstandingAdvance>(`/companies/${companyId}/advance-payments`).catch(() => [] as OutstandingAdvance[]),
      ]);
      setSalaries(salaryRows);
      setSalaryHistory(historyRows);
      // Current staff only. This list drives every form that pays somebody, so
      // a person who has left must not be in it — the server refuses them
      // anyway, and offering a name it will reject is just a slower no.
      setStaffList(staffRows);
      // Everyone who has ever been on the payroll, for the filter alone. Their
      // payments still appear in the list; without this there is no way to
      // narrow to them, which is the difference between a record being kept and
      // a record being findable.
      fetchAllPages<any>(`/companies/${companyId}/staff/options`, { include_inactive: 1 })
        .then((all) => setAllStaff(all))
        .catch(() => setAllStaff(staffRows));
      setOutstandingAdvances(
        advanceRows.filter((a) => Number(a.remaining ?? 0) > 0 && a.status !== 'cancelled')
      );
      if (companyRes) {
        const cd = companyRes.data?.data ?? companyRes.data;
        setCompanyDefaults({
          deductions: Array.isArray(cd?.payroll_default_deductions)
            ? cd.payroll_default_deductions.map((d: any) => ({ label: d.label ?? '', amount: String(d.amount ?? 0) }))
            : [],
          bonuses: Array.isArray(cd?.payroll_default_bonuses)
            ? cd.payroll_default_bonuses.map((b: any) => ({ label: b.label ?? '', amount: String(b.amount ?? 0) }))
            : [],
        });
      }
    } catch {
      toast.error('Failed to load salary data');
    } finally {
      setIsLoading(false);
    }
  }

  // Derived stats for the filtered month
  const paidStaffCount = useMemo(
    () => new Set(salaries.filter((s) => s.status === 'paid').map((s) => String(s.staff_id))).size,
    [salaries]
  );
  const totalPaid = useMemo(
    () => salaries.filter((s) => s.status === 'paid').reduce((sum, s) => sum + netAmount(s), 0),
    [salaries]
  );
  const totalDeductions = useMemo(
    () => salaries.reduce((sum, s) => sum + Number(s.deductions ?? 0), 0),
    [salaries]
  );
  const unpaidStaffCount = Math.max(0, staffList.length - paidStaffCount);

  /**
   * Every entry belonging to the filtered month, whoever it is for.
   *
   * Deliberately not `salaries`: that list narrows to one person when the staff
   * filter is set, and "who already has an entry this month" is then wrong for
   * everybody else — it offered to raise forty entries the server would refuse
   * one at a time. `salaryHistory` is fetched unfiltered for the charts, so it
   * is the honest answer to the question.
   */
  const monthEntries = useMemo(() => {
    const source = salaryHistory.length ? salaryHistory : salaries;
    return source.filter((s) => String(s.month) === filters.month);
  }, [salaryHistory, salaries, filters.month]);

  /**
   * Whoever is in view. Both bulk actions act on this and not on the whole
   * payroll: a screen narrowed to one rider must not have a button that pays
   * forty, least of all the one that moves the money.
   */
  const scopedStaff = useMemo(
    () =>
      filters.staff_id === 'all'
        ? staffList
        : staffList.filter((s) => String(s.id) === filters.staff_id),
    [staffList, filters.staff_id]
  );

  /** Staff in view with no entry at all for the filtered month. */
  const pendingStaff = useMemo(() => {
    // Coverage is read from the whole month, not from the scope: cancelled
    // entries count as covered because the server's overlap check counts them
    // too, and an entry belonging to somebody filtered out still exists.
    const covered = new Set(monthEntries.map((s) => String(s.staff_id)));
    return scopedStaff.filter((s) => !covered.has(String(s.id)));
  }, [monthEntries, scopedStaff]);

  /** Entries in view, raised for the month and not yet paid — what Pay All pays. */
  const payableEntries = useMemo(() => {
    const inScope = new Set(scopedStaff.map((s) => String(s.id)));
    return monthEntries.filter(
      (s) => s.status === 'pending' && (filters.staff_id === 'all' || inScope.has(String(s.staff_id)))
    );
  }, [monthEntries, scopedStaff, filters.staff_id]);
  const payableTotal = useMemo(
    () => payableEntries.reduce((sum, s) => sum + netAmount(s), 0),
    [payableEntries]
  );

  /**
   * Net payroll per month, oldest to newest, last 12 months.
   *
   * Only `paid` rows count: pending and rejected ones aren't money that left
   * the business, and including them would make the trend track intent rather
   * than spend.
   */
  const monthlyPayroll = useMemo(() => {
    const byMonth = new Map<string, number>();
    for (const s of salaryHistory) {
      if (s.status !== 'paid' || !s.month) continue;
      byMonth.set(s.month, (byMonth.get(s.month) ?? 0) + netAmount(s));
    }

    return [...byMonth.entries()]
      .sort((a, b) => a[0].localeCompare(b[0]))
      .slice(-12)
      .map(([month, net]) => ({ month, net: Number(net.toFixed(2)) }));
  }, [salaryHistory]);

  /** Highest-paid staff over the whole history, top 8. */
  const topEarners = useMemo(() => {
    const byStaff = new Map<string, number>();
    for (const s of salaryHistory) {
      if (s.status !== 'paid') continue;
      const name = s.staff_name || `Staff #${s.staff_id}`;
      byStaff.set(name, (byStaff.get(name) ?? 0) + netAmount(s));
    }

    return [...byStaff.entries()]
      .map(([name, net]) => ({ name, net: Number(net.toFixed(2)) }))
      .sort((a, b) => b.net - a.net)
      .slice(0, 8);
  }, [salaryHistory]);

  function buildRecoveryPlan(staffId: string): Record<string, number> {
    if (!staffId) return {};
    const plan: Record<string, number> = {};
    for (const a of outstandingAdvances) {
      if (String(a.staff_id) !== staffId) continue;
      const dueWithInterest = advanceWithInterest(a);
      if (dueWithInterest <= 0) continue;
      const cap = Number(a.monthly_deduction ?? 0);
      const amount = cap > 0 ? Math.min(dueWithInterest, cap) : dueWithInterest;
      if (amount > 0) plan[String(a.id)] = Number(amount.toFixed(2));
    }
    return plan;
  }

  function openCreate() {
    setEditingId(null);
    setForm({
      ...emptyForm,
      month: filters.month,
      period_start: monthStart(filters.month),
      period_end: monthEnd(filters.month),
      paid_date: today(),
    });
    setDeductionsState(
      companyDefaults.deductions.length ? [...companyDefaults.deductions] : [...DEFAULT_DEDUCTIONS]
    );
    setBonusesState(
      companyDefaults.bonuses.length ? [...companyDefaults.bonuses] : [...DEFAULT_BONUSES]
    );
    setAdvanceRecoveryPlan({});
    setPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(s: Salary) {
    setEditingId(s.id);
    const start = s.period_start ?? monthStart(s.month);
    const end = s.period_end ?? monthEnd(s.month);
    setForm({
      staff_id: String(s.staff_id),
      month: s.month,
      period_start: typeof start === 'string' ? start.slice(0, 10) : start,
      period_end: typeof end === 'string' ? end.slice(0, 10) : end,
      base_salary: String(s.base_salary),
      payment_method: s.payment_method ?? 'cash',
      reference_no: s.reference_no ?? '',
      paid_date: s.paid_date ?? today(),
      notes: (s as any).notes ?? '',
      status: s.status,
    });
    // Prefer the saved per-row breakdown so SSF / TDS / Leave each show
    // up individually; fall back to a single combined line for older rows
    // that pre-date the bonus_lines / deduction_lines columns.
    const savedDeductions = Array.isArray(s.deduction_lines) ? s.deduction_lines : [];
    const savedBonuses = Array.isArray(s.bonus_lines) ? s.bonus_lines : [];
    setDeductionsState(
      savedDeductions.length > 0
        ? savedDeductions.map((l) => ({ label: l.label, amount: String(l.amount) }))
        : [{ label: 'Deductions', amount: String(s.deductions ?? 0) }],
    );
    setBonusesState(
      savedBonuses.length > 0
        ? savedBonuses.map((l) => ({ label: l.label, amount: String(l.amount) }))
        : [{ label: 'Bonus', amount: String(s.bonus ?? 0) }],
    );
    setAdvanceRecoveryPlan({});
    setPendingFiles([]);
    setModalOpen(true);
  }

  const computedDeductions = sumItems(deductions);
  const computedBonus = sumItems(bonuses);
  const plannedAdvanceRecovery = Object.values(advanceRecoveryPlan).reduce(
    (s, v) => s + (Number(v) || 0),
    0
  );
  const liveNet =
    (parseFloat(form.base_salary) || 0) +
    computedBonus -
    computedDeductions -
    plannedAdvanceRecovery;

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.staff_id || !form.base_salary) {
      toast.error('Staff and gross amount are required');
      return;
    }
    try {
      setSaving(true);
      const recoveries = Object.entries(advanceRecoveryPlan)
        .map(([advance_id, amount]) => ({ advance_id, amount: Number(amount) || 0 }))
        .filter((r) => r.amount > 0);
      const cleanLines = (rows: LineItem[]) =>
        rows
          .map((r) => ({ label: r.label.trim(), amount: parseFloat(r.amount) || 0 }))
          .filter((r) => r.label !== '' && r.amount > 0);

      if (!form.period_start || !form.period_end) {
        toast.error('Please select a payout period (from and to dates)');
        setSaving(false);
        return;
      }
      if (form.period_end < form.period_start) {
        toast.error('"To" date must be on or after "From" date');
        setSaving(false);
        return;
      }

      const payload: Record<string, unknown> = {
        staff_id: form.staff_id,
        month: form.month,
        period_start: form.period_start,
        period_end: form.period_end,
        base_salary: parseFloat(form.base_salary),
        bonus: computedBonus,
        deductions: computedDeductions,
        bonus_lines: cleanLines(bonuses),
        deduction_lines: cleanLines(deductions),
        payment_method: form.payment_method || null,
        reference_no: form.reference_no || null,
        paid_date: form.paid_date || null,
        status: form.status || 'pending',
      };
      if (!editingId && recoveries.length > 0) {
        payload.advance_recoveries = recoveries;
        payload.advance_deduction = recoveries.reduce((s, r) => s + r.amount, 0);
      }
      let savedId: number | string;
      if (editingId) {
        await api.put(`/companies/${companyId}/salary-payments/${editingId}`, payload);
        savedId = editingId;
        toast.success('Salary updated');
      } else {
        const res = await api.post(`/companies/${companyId}/salary-payments`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        setPage(1);
        toast.success('Salary recorded');
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('salary_payments', savedId, pendingFiles);
        } catch {
          toast.error('Saved but some attachments failed to upload');
        }
      }
      setPendingFiles([]);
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

  /**
   * Raise a pending entry for everybody who has none for the month.
   *
   * This drafts the payroll; it does not pay it. Paying is handleBulkApprove
   * below, behind the approve grant, because raising a salary and releasing it
   * are two different permissions and always were.
   */
  async function handleBulkGenerate() {
    if (pendingStaff.length === 0) {
      toast.info('Every staff member already has a salary entry for this month.');
      return;
    }
    if (!confirm(`Raise pending salary entries for ${pendingStaff.length} staff member(s) for ${filters.month}?`)) {
      return;
    }
    try {
      setBulkSaving(true);
      let ok = 0;
      const skipped: string[] = [];
      const failed: string[] = [];
      for (const s of pendingStaff) {
        try {
          await api.post(`/companies/${companyId}/salary-payments`, {
            staff_id: String(s.id),
            month: filters.month,
            period_start: monthStart(filters.month),
            period_end: monthEnd(filters.month),
            base_salary: Number(s.salary ?? 0),
            bonus: 0,
            deductions: 0,
            payment_method: 'cash',
            status: 'pending',
          });
          ok += 1;
        } catch (err: any) {
          // Every failure is now accounted for. Previously only an overlap was
          // counted and everything else — a leaver refused, a rate limit, a
          // validation error — vanished, so the toast said "12/40 created" and
          // nothing at all about the other 28.
          const data = err?.response?.data;
          if (data?.error_code === 'SALARY_PERIOD_OVERLAP') {
            skipped.push(s.name);
          } else {
            failed.push(`${s.name}: ${data?.message ?? 'failed'}`);
          }
        }
      }
      if (ok > 0) {
        toast.success(`${ok} salary ${ok === 1 ? 'entry' : 'entries'} raised as pending.`);
      }
      if (skipped.length > 0) {
        toast.info(`${skipped.length} already had an entry for that period: ${skipped.slice(0, 5).join(', ')}${skipped.length > 5 ? '…' : ''}`);
      }
      if (failed.length > 0) {
        toast.error(`${failed.length} could not be raised — ${failed.slice(0, 3).join('; ')}${failed.length > 3 ? '; …' : ''}`);
      }
      await loadData();
    } finally {
      setBulkSaving(false);
    }
  }

  /** Pay every pending entry for the month in one request. */
  async function handleBulkApprove() {
    if (payableEntries.length === 0) {
      toast.info('No pending salary entries to pay for this month. Raise them first.');
      return;
    }
    const n = payableEntries.length;
    if (
      !confirm(
        `Pay all ${n} pending salary ${n === 1 ? 'entry' : 'entries'} for ${filters.month}` +
          `${filters.staff_id === 'all' ? '' : ' (filtered to the selected staff member)'}?\n\n` +
          `Net total: ${formatCurrency(payableTotal)}\n\nThis marks them paid and dated today.`
      )
    ) {
      return;
    }
    try {
      setBulkApproving(true);
      // One request, not one POST per entry: sixty riders against a 60/min
      // write limit leaves the month half-paid, which is the one state nobody
      // chose. The server pays all of them or none.
      const res = await api.post(`/companies/${companyId}/salary-payments/batch-approve`, {
        ids: payableEntries.map((s) => String(s.id)),
      });
      const approved = res.data?.approved ?? 0;
      const skipped = res.data?.skipped ?? 0;
      if (approved > 0) {
        toast.success(
          `${approved} salary ${approved === 1 ? 'payment' : 'payments'} paid` +
            (res.data?.net_total != null ? ` — ${formatCurrency(Number(res.data.net_total))}` : '')
        );
      } else {
        toast.info(res.data?.message ?? 'Nothing was pending to pay.');
      }
      if (skipped > 0 && approved > 0) {
        toast.info(`${skipped} skipped — already paid or cancelled.`);
      }
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Payment failed — nothing was changed');
      await loadData();
    } finally {
      setBulkApproving(false);
    }
  }

  function approvalBadge(s: Salary) {
    if (s.status === 'paid') return <Badge variant="default">Approved</Badge>;
    if (s.status === 'rejected' || s.status === 'cancelled')
      return <Badge variant="destructive">Rejected</Badge>;
    return <Badge variant="secondary">Pending</Badge>;
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Salary Payments</h1>
          <p className="text-sm text-muted-foreground">Track monthly staff compensation</p>
        </div>
        <div className="flex gap-2">
          {/* Named for what it does. It was "Bulk Pay All" and it paid nobody —
              it raised pending entries somebody then had to approve one at a
              time, which is a bad thing to be unsure about on a payroll screen. */}
          {canAdd && (
            <Button variant="outline" onClick={handleBulkGenerate} disabled={bulkSaving || pendingStaff.length === 0}>
              <Zap className="mr-2 h-4 w-4" />
              {bulkSaving ? 'Raising...' : `Generate Payroll${pendingStaff.length > 0 ? ` (${pendingStaff.length})` : ''}`}
            </Button>
          )}
          {canApprove && (
            <Button
              variant="outline"
              onClick={handleBulkApprove}
              disabled={bulkApproving || payableEntries.length === 0}
              className="border-emerald-300 text-emerald-700 hover:bg-emerald-50"
            >
              <Banknote className="mr-2 h-4 w-4" />
              {bulkApproving ? 'Paying...' : `Pay All${payableEntries.length > 0 ? ` (${payableEntries.length})` : ''}`}
            </Button>
          )}
          {canAdd && (
            <Button onClick={openCreate}>
              <Plus className="mr-2 h-4 w-4" /> Pay Salary
            </Button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard
          title={`Total Paid (${filters.month})`}
          value={formatCurrency(totalPaid)}
          icon={<Banknote className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Total Deductions"
          value={formatCurrency(totalDeductions)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard
          title="Paid Staff"
          value={`${paidStaffCount} / ${staffList.length}`}
          icon={<CheckCircle2 className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Unpaid Staff"
          value={String(unpaidStaffCount)}
          icon={<CalendarDays className="h-4 w-4 text-purple-500" />}
        />
      </div>

      {/* Payroll analytics — whole history, independent of the month filter
          on the table below, so the trend doesn't collapse to a single bar. */}
      {(monthlyPayroll.length > 1 || topEarners.length > 0) && (
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
          {monthlyPayroll.length > 1 && (
            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="text-base">Payroll by month</CardTitle>
                <p className="text-xs text-muted-foreground">
                  Net paid per month, last {monthlyPayroll.length}. Paid salaries only.
                </p>
              </CardHeader>
              <CardContent>
                <ResponsiveContainer width="100%" height={260}>
                  <BarChart data={monthlyPayroll} margin={{ top: 12, right: 8, bottom: 4, left: 8 }}>
                    <CartesianGrid
                      vertical={false}
                      stroke="currentColor"
                      className="text-muted-foreground/15"
                    />
                    <XAxis
                      dataKey="month"
                      tick={{ fontSize: 11 }}
                      stroke="currentColor"
                      className="text-muted-foreground"
                    />
                    <YAxis
                      tickFormatter={(v) => exactAmount(Number(v))}
                      tick={{ fontSize: 11 }}
                      width={52}
                      stroke="currentColor"
                      className="text-muted-foreground"
                    />
                    <ChartTooltip
                      cursor={{ fill: 'currentColor', className: 'text-muted-foreground/10' }}
                      formatter={(v) => [formatCurrency(Number(v)), 'Net paid']}
                    />
                    <Bar dataKey="net" fill={SERIES_1} radius={[4, 4, 0, 0]} maxBarSize={40} />
                  </BarChart>
                </ResponsiveContainer>
              </CardContent>
            </Card>
          )}

          {topEarners.length > 0 && (
            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="text-base">Highest paid staff</CardTitle>
                <p className="text-xs text-muted-foreground">
                  Total net paid across all months. Top {topEarners.length}.
                </p>
              </CardHeader>
              <CardContent>
                <ResponsiveContainer width="100%" height={Math.max(200, topEarners.length * 34)}>
                  <BarChart
                    data={topEarners}
                    layout="vertical"
                    margin={{ top: 4, right: 104, bottom: 4, left: 8 }}
                    barCategoryGap={6}
                  >
                    <CartesianGrid
                      horizontal={false}
                      stroke="currentColor"
                      className="text-muted-foreground/15"
                    />
                    <XAxis
                      type="number"
                      tickFormatter={(v) => exactAmount(Number(v))}
                      tick={{ fontSize: 11 }}
                      stroke="currentColor"
                      className="text-muted-foreground"
                    />
                    {/* Names on the axis, so they can never collide the way
                        inline slice labels do. */}
                    <YAxis
                      type="category"
                      dataKey="name"
                      width={130}
                      tick={{ fontSize: 11 }}
                      stroke="currentColor"
                      className="text-muted-foreground"
                    />
                    <ChartTooltip
                      cursor={{ fill: 'currentColor', className: 'text-muted-foreground/10' }}
                      formatter={(v) => [formatCurrency(Number(v)), 'Net paid']}
                    />
                    {/* LabelList, not <Bar label={{formatter}}> — the latter
                        silently renders nothing, which a build check won't catch. */}
                    <Bar dataKey="net" fill={SERIES_1} radius={[0, 4, 4, 0]} maxBarSize={20}>
                      <LabelList
                        dataKey="net"
                        position="right"
                        fontSize={11}
                        className="fill-muted-foreground"
                        formatter={(v: any) => exactAmount(Number(v))}
                      />
                    </Bar>
                  </BarChart>
                </ResponsiveContainer>
              </CardContent>
            </Card>
          )}
        </div>
      )}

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
                  {/* Past staff included here and nowhere else: their payments
                      are on the list and this is how you find them. */}
                  {(allStaff.length ? allStaff : staffList).map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name}
                      {s.is_active === false ? ' (left)' : ''}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
        </CardContent>
      </Card>

      {(() => {
        const pending = pendingStaff;
        if (pending.length === 0) return null;
        return (
          <Card className="border-amber-300 bg-amber-50/40">
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base text-amber-900">
                <CalendarDays className="h-4 w-4" /> Pending payroll for {filters.month}
                <Badge variant="secondary" className="ml-2">
                  {pending.length} staff
                </Badge>
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="overflow-x-auto rounded-md border bg-background hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Expected gross</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pending.map((s) => (
                      <tr key={s.id} className="border-b last:border-0">
                        <td className="py-2 px-3 font-medium">{s.name}</td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          {formatCurrency(Number(s.salary ?? 0))}
                        </td>
                        <td className="py-2 px-3 text-right">
                          {canAdd && (
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() => {
                                openCreate();
                                setForm((f) => ({
                                  ...f,
                                  staff_id: String(s.id),
                                  base_salary: String(s.salary ?? ''),
                                  month: filters.month,
                                }));
                                setAdvanceRecoveryPlan(buildRecoveryPlan(String(s.id)));
                              }}
                            >
                              Pay salary
                            </Button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              <div className="space-y-3 sm:hidden">
                {pending.map((s) => (
                  <div key={s.id} className="rounded-lg border bg-background p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{s.name}</p>
                        <p className="text-xs text-muted-foreground">Expected gross</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(Number(s.salary ?? 0))}
                      </p>
                    </div>
                    {canAdd && (
                      <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => {
                            openCreate();
                            setForm((f) => ({
                              ...f,
                              staff_id: String(s.id),
                              base_salary: String(s.salary ?? ''),
                              month: filters.month,
                            }));
                            setAdvanceRecoveryPlan(buildRecoveryPlan(String(s.id)));
                          }}
                        >
                          Pay salary
                        </Button>
                      </div>
                    )}
                  </div>
                ))}
              </div>
            </CardContent>
          </Card>
        );
      })()}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Banknote className="h-4 w-4" /> Salary Records
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : salaries.length === 0 ? (
            <EmptyState title="No salary payments for this month">Pick another month above, or pay the staff listed as pending.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Month</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Gross</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Bonus</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Deductions</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net Paid</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Approval</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((s) => (
                    <tr key={s.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{s.staff_name}</td>
                      <td className="py-3 px-3 text-muted-foreground">{s.month}</td>
                      <td className="py-3 px-3 text-right">{formatCurrency(Number(s.base_salary))}</td>
                      <td className="py-3 px-3 text-right">
                        <div className="text-emerald-600">{formatCurrency(Number(s.bonus))}</div>
                        {Array.isArray(s.bonus_lines) && s.bonus_lines.length > 0 && (
                          <div className="mt-1 text-[10px] text-muted-foreground space-y-0.5">
                            {s.bonus_lines.map((l, i) => (
                              <div key={i} className="flex justify-end gap-2">
                                <span>{l.label}</span>
                                <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                              </div>
                            ))}
                          </div>
                        )}
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="text-red-600">{formatCurrency(Number(s.deductions))}</div>
                        {Array.isArray(s.deduction_lines) && s.deduction_lines.length > 0 && (
                          <div className="mt-1 text-[10px] text-muted-foreground space-y-0.5">
                            {s.deduction_lines.map((l, i) => (
                              <div key={i} className="flex justify-end gap-2">
                                <span>{l.label}</span>
                                <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                              </div>
                            ))}
                          </div>
                        )}
                      </td>
                      <td className="py-3 px-3 text-right font-semibold">{formatCurrency(netAmount(s))}</td>
                      <td className="py-3 px-3 capitalize text-muted-foreground">{s.payment_method ?? '—'}</td>
                      <td className="py-3 px-3 text-muted-foreground">{s.paid_date ? formatDate(s.paid_date) : '—'}</td>
                      <td className="py-3 px-3">
                        <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>
                          {s.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3">{approvalBadge(s)}</td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <EntryActionsSheet
                            title={`Salary — ${s.staff_name} (${s.month})`}
                            entryId={s.id}
                            companyId={companyId}
                            module="salary_payments"
                            status={s.status}
                            approveUrl={canApprove ? `/companies/${companyId}/salary-payments/${s.id}/approve` : undefined}
                            rejectUrl={canApprove ? `/companies/${companyId}/salary-payments/${s.id}/reject` : undefined}
                            onChanged={loadData}
                            onEdit={canEdit ? () => openEdit(s) : undefined}
                            details={[
                              { label: 'Staff', value: s.staff_name },
                              { label: 'Month', value: s.month },
                              { label: 'Gross', value: formatCurrency(Number(s.base_salary)) },
                              { label: 'Bonus', value: formatCurrency(Number(s.bonus)) },
                              { label: 'Deductions', value: formatCurrency(Number(s.deductions)) },
                              { label: 'Net', value: formatCurrency(netAmount(s)) },
                              { label: 'Method', value: s.payment_method ?? '—' },
                              { label: 'Paid Date', value: s.paid_date ? formatDate(s.paid_date) : '—' },
                              { label: 'Reference', value: s.reference_no || '—' },
                            ]}
                          />
                          {canEdit && (
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => openEdit(s)}
                              title="Edit salary"
                            >
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                          )}
                          {canDelete && (
                            <Button aria-label="Delete"
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(s.id)}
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
                    <td className="py-3 px-3" colSpan={2}>
                      Total — {salaries.length} {salaries.length === 1 ? 'entry' : 'entries'}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(salaries.reduce((s, x) => s + Number(x.base_salary ?? 0), 0))}
                    </td>
                    <td className="py-3 px-3 text-right text-emerald-700">
                      {formatCurrency(salaries.reduce((s, x) => s + Number(x.bonus ?? 0), 0))}
                    </td>
                    <td className="py-3 px-3 text-right text-red-700">
                      {formatCurrency(salaries.reduce((s, x) => s + Number(x.deductions ?? 0), 0))}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(salaries.reduce((s, x) => s + netAmount(x), 0))}
                    </td>
                    <td className="py-3 px-3" colSpan={5} />
                  </tr>
                </tfoot>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((s) => (
                <div key={s.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{s.staff_name}</p>
                      <p className="text-xs text-muted-foreground">
                        {s.month} · {s.paid_date ? formatDate(s.paid_date) : '—'}
                      </p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(netAmount(s))}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Gross: {formatCurrency(Number(s.base_salary))}</span>
                    <span className="text-emerald-600">Bonus: {formatCurrency(Number(s.bonus))}</span>
                    <span className="text-red-600">Deductions: {formatCurrency(Number(s.deductions))}</span>
                    <span className="capitalize">Method: {s.payment_method ?? '—'}</span>
                    <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                    {approvalBadge(s)}
                  </div>
                  {Array.isArray(s.bonus_lines) && s.bonus_lines.length > 0 && (
                    <div className="mt-1 text-[10px] text-muted-foreground space-y-0.5">
                      {s.bonus_lines.map((l, i) => (
                        <div key={i} className="flex justify-between gap-2">
                          <span>Bonus · {l.label}</span>
                          <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                        </div>
                      ))}
                    </div>
                  )}
                  {Array.isArray(s.deduction_lines) && s.deduction_lines.length > 0 && (
                    <div className="mt-1 text-[10px] text-muted-foreground space-y-0.5">
                      {s.deduction_lines.map((l, i) => (
                        <div key={i} className="flex justify-between gap-2">
                          <span>Deduction · {l.label}</span>
                          <span className="tabular-nums">{formatCurrency(Number(l.amount))}</span>
                        </div>
                      ))}
                    </div>
                  )}
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <EntryActionsSheet
                      title={`Salary — ${s.staff_name} (${s.month})`}
                      entryId={s.id}
                      companyId={companyId}
                      module="salary_payments"
                      status={s.status}
                      approveUrl={canApprove ? `/companies/${companyId}/salary-payments/${s.id}/approve` : undefined}
                      rejectUrl={canApprove ? `/companies/${companyId}/salary-payments/${s.id}/reject` : undefined}
                      onChanged={loadData}
                      onEdit={canEdit ? () => openEdit(s) : undefined}
                      details={[
                        { label: 'Staff', value: s.staff_name },
                        { label: 'Month', value: s.month },
                        { label: 'Gross', value: formatCurrency(Number(s.base_salary)) },
                        { label: 'Bonus', value: formatCurrency(Number(s.bonus)) },
                        { label: 'Deductions', value: formatCurrency(Number(s.deductions)) },
                        { label: 'Net', value: formatCurrency(netAmount(s)) },
                        { label: 'Method', value: s.payment_method ?? '—' },
                        { label: 'Paid Date', value: s.paid_date ? formatDate(s.paid_date) : '—' },
                        { label: 'Reference', value: s.reference_no || '—' },
                      ]}
                    />
                    {canEdit && (
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => openEdit(s)}
                        title="Edit salary"
                      >
                        <Pencil className="h-3.5 w-3.5" />
                      </Button>
                    )}
                    {canDelete && (
                      <Button aria-label="Delete"
                        size="sm"
                        variant="ghost"
                        className="text-red-600 hover:text-red-700"
                        onClick={() => handleDelete(s.id)}
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    )}
                  </div>
                </div>
              ))}
              <div className="rounded-lg border bg-muted/40 p-3 text-sm font-semibold">
                <div className="flex items-center justify-between">
                  <span>
                    Total — {salaries.length} {salaries.length === 1 ? 'entry' : 'entries'}
                  </span>
                  <span>{formatCurrency(salaries.reduce((s, x) => s + netAmount(x), 0))}</span>
                </div>
                <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs font-normal text-muted-foreground">
                  <span>Gross: {formatCurrency(salaries.reduce((s, x) => s + Number(x.base_salary ?? 0), 0))}</span>
                  <span className="text-emerald-700">Bonus: {formatCurrency(salaries.reduce((s, x) => s + Number(x.bonus ?? 0), 0))}</span>
                  <span className="text-red-700">Deductions: {formatCurrency(salaries.reduce((s, x) => s + Number(x.deductions ?? 0), 0))}</span>
                </div>
              </div>
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={salaries.length}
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
            <DialogTitle>{editingId ? 'Edit Salary' : 'Pay Salary'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Staff</Label>
                <Select
                  value={form.staff_id}
                  onValueChange={(v) => {
                    const s = staffList.find((x) => String(x.id) === v);
                    // Their own cycle, not the calendar's. Editing an existing
                    // payment leaves the dates it was saved with alone.
                    const cycle = editingId
                      ? { start: form.period_start, end: form.period_end }
                      : periodFor(v, form.month);
                    setForm({
                      ...form,
                      staff_id: v,
                      base_salary:
                        grossFor(v, cycle.start, cycle.end)
                        ?? (s ? String(s.salary) : form.base_salary),
                      period_start: cycle.start,
                      period_end: cycle.end,
                    });
                    setAdvanceRecoveryPlan(editingId ? {} : buildRecoveryPlan(v));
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
                  onChange={(e) => {
                    const m = e.target.value;
                    const cycle = periodFor(form.staff_id, m);
                    setForm({
                      ...form,
                      month: m,
                      period_start: cycle.start,
                      period_end: cycle.end,
                      base_salary:
                        grossFor(form.staff_id, cycle.start, cycle.end) ?? form.base_salary,
                    });
                  }}
                  required
                />
                <p className="text-xs text-muted-foreground">
                  {selectedJoinDate
                    ? 'Picks the cycle starting in this month. Both dates below stay editable.'
                    : 'Changing the month resets the date range below.'}
                </p>
              </div>
            </div>

            <div className="grid grid-cols-2 gap-4">
              <div className="space-y-2">
                <Label>Payout Period — From</Label>
                <Input
                  type="date"
                  value={form.period_start}
                  onChange={(e) =>
                    setForm({
                      ...form,
                      period_start: e.target.value,
                      month: e.target.value ? e.target.value.slice(0, 7) : form.month,
                      base_salary:
                        grossFor(form.staff_id, e.target.value, form.period_end)
                        ?? form.base_salary,
                    })
                  }
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Payout Period — To</Label>
                <Input
                  type="date"
                  value={form.period_end}
                  min={form.period_start || undefined}
                  onChange={(e) =>
                    setForm({
                      ...form,
                      period_end: e.target.value,
                      base_salary:
                        grossFor(form.staff_id, form.period_start, e.target.value)
                        ?? form.base_salary,
                    })
                  }
                  required
                />
              </div>
            </div>
            {form.period_start && form.period_end && (
              <p className="text-xs text-muted-foreground">
                Calculating salary for{' '}
                <strong>{daysBetween(form.period_start, form.period_end)} day(s)</strong>.
                {selectedJoinDate ? (
                  <>
                    {' '}Cycle anchored to a join date of{' '}
                    <strong>{selectedJoinDate.slice(0, 10)}</strong>, so this runs to the day before
                    the next one starts.
                  </>
                ) : null}
                {cycleBasis ? (
                  <>
                    {' '}Gross prefilled as{' '}
                    <strong>
                      {daysBetween(form.period_start, form.period_end)}/{cycleBasis} of the monthly
                      salary
                    </strong>{' '}
                    — a full cycle pays the month in full, a part of one pays that part. Editable.
                  </>
                ) : null}{' '}
                Each staff member can have a different period — duplicates for the same staff/range are blocked.
              </p>
            )}

            <div className="space-y-2">
              <Label>Gross Amount</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={form.base_salary}
                onChange={(e) => setForm({ ...form, base_salary: e.target.value })}
                required
              />
            </div>

            {form.staff_id && form.month && attendanceInfo && (
              <div className="rounded-md border border-blue-200 bg-blue-50/40 p-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="text-sm">
                    <div className="font-medium">Attendance summary — {form.month}</div>
                    <div className="text-xs text-muted-foreground">
                      Paid {attendanceInfo.paid_days} · Days off {attendanceInfo.days_off ?? 0} · Unpaid {attendanceInfo.unpaid_days} · Per-day{' '}
                      {formatCurrency(attendanceInfo.per_day_rate)}
                    </div>
                    <div className="text-xs text-muted-foreground">
                      P {attendanceInfo.counts.present} · ½ {attendanceInfo.counts.half_day} · L{' '}
                      {attendanceInfo.counts.leave} · A {attendanceInfo.counts.absent} · H {attendanceInfo.counts.holiday}
                    </div>
                    {((attendanceInfo.overtime_approved_minutes ?? 0) > 0 ||
                      (attendanceInfo.overtime_pending_minutes ?? 0) > 0) && (
                      <div className="text-xs font-medium">
                        Overtime approved {formatMinutes(attendanceInfo.overtime_approved_minutes ?? 0)}
                        {(attendanceInfo.overtime_pending_minutes ?? 0) > 0 &&
                          ` · ${formatMinutes(attendanceInfo.overtime_pending_minutes ?? 0)} still to review`}
                      </div>
                    )}
                  </div>
                  <div className="text-right">
                    <div className="text-xs text-muted-foreground">Suggested deduction</div>
                    <div className="text-lg font-semibold">{formatCurrency(attendanceTotal)}</div>
                    {(attendanceInfo.absence_fine ?? 0) > 0 && (
                      <div className="text-xs text-muted-foreground">
                        Unpaid days {formatCurrency(attendanceInfo.suggested_deduction)} + fine{' '}
                        {formatCurrency(attendanceInfo.absence_fine ?? 0)} for {attendanceInfo.absent_days} day(s)
                        without approved leave
                      </div>
                    )}
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      onClick={applyAttendanceDeduction}
                      disabled={attendanceTotal <= 0}
                      className="mt-1"
                    >
                      Apply to deductions
                    </Button>
                  </div>
                </div>
              </div>
            )}

            <LineItemBlock
              title="Deductions"
              colorClass="border-red-200 bg-red-50/40"
              items={deductions}
              onChange={setDeductionsState}
            />
            <LineItemBlock
              title="Bonuses / Allowances"
              colorClass="border-emerald-200 bg-emerald-50/40"
              items={bonuses}
              onChange={setBonusesState}
            />

            {!editingId && form.staff_id && (
              <OutstandingAdvancesPanel
                advances={outstandingAdvances.filter((a) => String(a.staff_id) === form.staff_id)}
                plan={advanceRecoveryPlan}
                onPlanChange={setAdvanceRecoveryPlan}
              />
            )}

            <div className="rounded-md border bg-muted/40 p-3">
              <div className="flex items-center justify-between text-xs text-muted-foreground">
                <span>Gross</span>
                <span>{formatCurrency(parseFloat(form.base_salary) || 0)}</span>
              </div>
              <div className="flex items-center justify-between text-xs text-emerald-700">
                <span>+ Bonuses</span>
                <span>{formatCurrency(computedBonus)}</span>
              </div>
              <div className="flex items-center justify-between text-xs text-red-700">
                <span>− Deductions</span>
                <span>{formatCurrency(computedDeductions)}</span>
              </div>
              {plannedAdvanceRecovery > 0 && (
                <div className="flex items-center justify-between text-xs text-amber-700">
                  <span>− Advance recovery</span>
                  <span>{formatCurrency(plannedAdvanceRecovery)}</span>
                </div>
              )}
              <div className="mt-1 flex items-center justify-between border-t pt-2 text-sm font-bold">
                <span>Net Payable</span>
                <span>{formatCurrency(Math.max(0, liveNet))}</span>
              </div>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Payment Date</Label>
                <Input
                  type="date"
                  value={form.paid_date}
                  onChange={(e) => setForm({ ...form, paid_date: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Payment Method</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={form.payment_method}
                  onChange={(v) => setForm({ ...form, payment_method: v })}
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label>Reference No. (optional)</Label>
              <Input
                value={form.reference_no}
                onChange={(e) => setForm({ ...form, reference_no: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Notes</Label>
              <Textarea
                rows={2}
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
              />
            </div>

            <AttachmentsInput
              entityType="salary_payments"
              entityId={editingId}
              pendingFiles={pendingFiles}
              onPendingChange={setPendingFiles}
            />

            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Pay Salary'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function OutstandingAdvancesPanel({
  advances,
  plan,
  onPlanChange,
}: {
  advances: OutstandingAdvance[];
  plan: Record<string, number>;
  onPlanChange: (p: Record<string, number>) => void;
}) {
  const totalRemaining = advances.reduce((s, a) => s + Number(a.remaining ?? 0), 0);
  const totalWithInterest = advances.reduce((s, a) => s + advanceWithInterest(a), 0);
  const totalInterest = totalWithInterest - totalRemaining;
  const totalRecovering = Object.values(plan).reduce((s, v) => s + (Number(v) || 0), 0);

  if (advances.length === 0) {
    return (
      <div className="rounded-md border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800">
        No unrecovered advances for this staff member.
      </div>
    );
  }

  function updateRow(id: string, value: string) {
    const next = { ...plan };
    const num = parseFloat(value);
    if (!value || Number.isNaN(num) || num <= 0) {
      delete next[id];
    } else {
      next[id] = Number(num.toFixed(2));
    }
    onPlanChange(next);
  }

  return (
    <div className="space-y-2">
      <div className="rounded-md border border-red-300 bg-red-50 p-3">
        <div className="flex items-center justify-between text-xs">
          <div className="flex items-center gap-2">
            <AlertTriangle className="h-4 w-4 text-red-600" />
            <span className="font-semibold text-red-900">
              Outstanding due (with interest)
            </span>
          </div>
          <span className="text-lg font-bold text-red-700">
            {formatCurrency(totalWithInterest)}
          </span>
        </div>
        <div className="mt-1 grid grid-cols-3 gap-2 text-[11px] text-red-800">
          <div className="flex justify-between border-t border-red-200 pt-1">
            <span>Principal</span>
            <span className="font-semibold">{formatCurrency(totalRemaining)}</span>
          </div>
          <div className="flex justify-between border-t border-red-200 pt-1">
            <span>Interest</span>
            <span className="font-semibold">{formatCurrency(totalInterest)}</span>
          </div>
          <div className="flex justify-between border-t border-red-200 pt-1">
            <span>Advances</span>
            <span className="font-semibold">{advances.length}</span>
          </div>
        </div>
      </div>
      <div className="rounded-md border border-amber-200 bg-amber-50/40">
      <div className="flex items-center gap-2 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">
        <AlertTriangle className="h-3.5 w-3.5" />
        Unrecovered advances ({advances.length}) — auto-deducted from this salary
      </div>
      <div className="overflow-x-auto hidden sm:block">
        <table className="w-full text-xs">
          <thead>
            <tr className="border-b text-left text-muted-foreground">
              <th className="py-1.5 px-3 font-semibold">Date</th>
              <th className="py-1.5 px-3 text-right font-semibold">Remaining</th>
              <th className="py-1.5 px-3 text-right font-semibold">Rate</th>
              <th className="py-1.5 px-3 text-right font-semibold">Due w/ interest</th>
              <th className="py-1.5 px-3 text-right font-semibold">Deduct</th>
            </tr>
          </thead>
          <tbody>
            {advances.map((a) => (
              <tr key={String(a.id)} className="border-b last:border-0">
                <td className="py-1.5 px-3">{formatDate(a.date)}</td>
                <td className="py-1.5 px-3 text-right">{formatCurrency(Number(a.remaining ?? 0))}</td>
                <td className="py-1.5 px-3 text-right text-muted-foreground">
                  {Number(a.interest_rate ?? 0)}%
                </td>
                <td className="py-1.5 px-3 text-right font-semibold text-amber-900">
                  {formatCurrency(advanceWithInterest(a))}
                </td>
                <td className="py-1.5 px-3 text-right">
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    max={advanceWithInterest(a)}
                    value={plan[String(a.id)] ?? ''}
                    onChange={(e) => updateRow(String(a.id), e.target.value)}
                    className="h-7 w-28 text-right"
                    placeholder="0"
                  />
                </td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr className="bg-amber-100/50 font-semibold">
              <td className="py-2 px-3">Totals</td>
              <td className="py-2 px-3 text-right">{formatCurrency(totalRemaining)}</td>
              <td />
              <td className="py-2 px-3 text-right">{formatCurrency(totalWithInterest)}</td>
              <td className="py-2 px-3 text-right text-amber-900">{formatCurrency(totalRecovering)}</td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div className="space-y-2 p-2 sm:hidden">
        {advances.map((a) => (
          <div key={String(a.id)} className="rounded-md border bg-background p-3">
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="break-words font-medium">{formatDate(a.date)}</p>
                <p className="text-[11px] text-muted-foreground">Rate: {Number(a.interest_rate ?? 0)}%</p>
              </div>
              <p className="shrink-0 text-right font-semibold text-amber-900">
                {formatCurrency(advanceWithInterest(a))}
              </p>
            </div>
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
              <span>Remaining: {formatCurrency(Number(a.remaining ?? 0))}</span>
              <span>Due w/ interest: {formatCurrency(advanceWithInterest(a))}</span>
            </div>
            <div className="mt-2 flex items-center justify-between gap-2 border-t pt-2">
              <Label className="text-[11px] font-semibold">Deduct</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                max={advanceWithInterest(a)}
                value={plan[String(a.id)] ?? ''}
                onChange={(e) => updateRow(String(a.id), e.target.value)}
                className="h-7 w-28 text-right"
                placeholder="0"
              />
            </div>
          </div>
        ))}
        <div className="rounded-md bg-amber-100/50 p-3 text-xs font-semibold">
          <div className="flex items-center justify-between">
            <span>Totals</span>
            <span className="text-amber-900">Deduct: {formatCurrency(totalRecovering)}</span>
          </div>
          <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 font-normal text-muted-foreground">
            <span>Remaining: {formatCurrency(totalRemaining)}</span>
            <span>Due w/ interest: {formatCurrency(totalWithInterest)}</span>
          </div>
        </div>
      </div>
      </div>
    </div>
  );
}

function LineItemBlock({
  title,
  items,
  onChange,
  colorClass,
}: {
  title: string;
  items: LineItem[];
  onChange: (items: LineItem[]) => void;
  colorClass?: string;
}) {
  function addItem() {
    onChange([...items, { label: '', amount: '0' }]);
  }
  function updateItem(idx: number, field: keyof LineItem, value: string) {
    const next = [...items];
    next[idx] = { ...next[idx], [field]: value };
    onChange(next);
  }
  function removeItem(idx: number) {
    onChange(items.filter((_, i) => i !== idx));
  }
  const total = sumItems(items);

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <Label className="text-sm font-semibold">{title}</Label>
        <Button type="button" size="sm" variant="outline" onClick={addItem}>
          <Plus className="mr-1 h-3.5 w-3.5" /> Add
        </Button>
      </div>
      <div className={`space-y-1.5 rounded-md border p-2 ${colorClass ?? ''}`}>
        {items.length === 0 ? (
          <p className="py-2 text-center text-xs text-muted-foreground">No {title.toLowerCase()}</p>
        ) : (
          items.map((item, i) => (
            <div key={i} className="grid grid-cols-[1fr_150px_auto] gap-2">
              <Input
                placeholder="Label"
                value={item.label}
                onChange={(e) => updateItem(i, 'label', e.target.value)}
              />
              <Input
                type="number"
                step="0.01"
                min="0"
                placeholder="0.00"
                className="text-right"
                value={item.amount}
                onChange={(e) => updateItem(i, 'amount', e.target.value)}
              />
              <Button aria-label="Delete"
                type="button"
                size="sm"
                variant="ghost"
                className="text-red-600"
                onClick={() => removeItem(i)}
              >
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            </div>
          ))
        )}
        <div className="flex items-center justify-between border-t pt-1.5 text-xs font-semibold">
          <span>Subtotal</span>
          <span>{formatCurrency(total)}</span>
        </div>
      </div>
    </div>
  );
}
