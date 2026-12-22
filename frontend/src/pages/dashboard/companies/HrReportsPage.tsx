import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Bike, Download, TrendingUp } from 'lucide-react';
import { toast } from 'sonner';
import { formatMinutes } from '@/lib/minutes';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

interface AttendanceRow {
  staff_id: string;
  staff_name: string;
  position?: string;
  /** They no longer work here. Their record of the time they did still counts. */
  has_left?: boolean;
  base_salary: number;
  working_days: number;
  per_day_rate: number;
  paid_days: number;
  unpaid_days: number;
  late_days?: number;
  absence_fine?: number;
  overtime_approved_minutes?: number;
  overtime_pending_minutes?: number;
  attendance_payable: number;
  counts: { present: number; absent: number; half_day: number; leave: number; holiday: number; weekend: number };
}

interface AttendanceSummary {
  month: string;
  days_in_month: number;
  rows: AttendanceRow[];
}

interface LeaveSummary {
  month: string;
  total: number;
  by_type: Record<string, number>;
  by_status: Record<string, number>;
  per_staff: Array<{ staff_id: string; staff_name: string; count: number; days: number }>;
}

interface PayrollVsAttendanceRow {
  staff_id: string;
  staff_name: string;
  base_salary: number;
  paid_factor: number;
  attendance_payable: number;
  salary_net: number | null;
  salary_status: string | null;
  variance: number | null;
}

interface PayrollVsAttendance {
  month: string;
  totals: { attendance_payable: number; salary_net: number; paid: number };
  rows: PayrollVsAttendanceRow[];
}

function currentMonthStart(): string {
  const d = new Date();
  return new Date(Date.UTC(d.getFullYear(), d.getMonth(), 1)).toISOString().slice(0, 10);
}

function currentMonthEnd(): string {
  const d = new Date();
  return new Date(Date.UTC(d.getFullYear(), d.getMonth() + 1, 0)).toISOString().slice(0, 10);
}

interface RiderPerfRow {
  staff_id: string;
  name: string;
  delivered: number;
  earnings: number;
  /** Approved, and what net takes off. */
  expenses: number;
  /** Claimed and not decided yet. Not taken off net. */
  expenses_pending: number;
  salary: number;
  net: number;
  net_after_pending: number;
}
interface RiderPerf {
  data: RiderPerfRow[];
  rate: number;
  totals: Omit<RiderPerfRow, 'staff_id' | 'name'>;
}

/** Late days and overtime, said only when there are some. */
function extras(r: { late_days?: number; absence_fine?: number; overtime_approved_minutes?: number; overtime_pending_minutes?: number }) {
  return [
    r.late_days ? ` · late ${r.late_days}×` : '',
    r.absence_fine ? ` · absence fine ${formatCurrency(r.absence_fine)}` : '',
    r.overtime_approved_minutes ? ` · overtime ${formatMinutes(r.overtime_approved_minutes)}` : '',
    r.overtime_pending_minutes ? ` · ${formatMinutes(r.overtime_pending_minutes)} overtime pending` : '',
  ].join('');
}

export default function HrReportsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [startDate, setStartDate] = useState<string>(currentMonthStart());
  const [endDate, setEndDate] = useState<string>(currentMonthEnd());
  const [filter, setFilter] = useState<'all' | 'staff' | 'rider'>('all');
  const [attendance, setAttendance] = useState<AttendanceSummary | null>(null);
  const [leaves, setLeaves] = useState<LeaveSummary | null>(null);
  const [pva, setPva] = useState<PayrollVsAttendance | null>(null);
  const [perf, setPerf] = useState<RiderPerf | null>(null);
  const [rate, setRate] = useState<string>('100');
  const [loading, setLoading] = useState(false);

  // Human label used in empty-state copy + CSV filename
  const rangeLabel = startDate === endDate ? startDate : `${startDate} → ${endDate}`;

  useEffect(() => {
    if (!companyId || !startDate || !endDate) return;
    if (endDate < startDate) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        const params = { start_date: startDate, end_date: endDate };
        const [a, l, p, rp] = await Promise.all([
          api.get(`/companies/${companyId}/attendance/summary`, { params }),
          api.get(`/companies/${companyId}/hr/leave-summary`, { params }),
          api.get(`/companies/${companyId}/hr/payroll-vs-attendance`, { params }),
          api
            .get(`/companies/${companyId}/hr/rider-performance`, {
              params: { ...params, rate: Number(rate) || 100 },
            })
            .catch(() => null),
        ]);
        if (cancelled) return;
        setAttendance(a.data);
        setLeaves(l.data);
        setPva(p.data);
        setPerf(rp?.data ?? null);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, startDate, endDate, rate]);

  // Seed the per-parcel rate from the company's saved default (once on mount).
  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}`)
      .then((r) => {
        const saved = r.data?.rider_parcel_rate;
        if (saved != null) setRate(String(Number(saved)));
      })
      .catch(() => {});
  }, [companyId]);

  async function saveDefaultRate() {
    try {
      await api.put(`/companies/${companyId}`, { rider_parcel_rate: Number(rate) || 0 });
      toast.success('Default parcel rate saved');
    } catch {
      toast.error('Failed to save default rate');
    }
  }

  function exportPerformanceCSV() {
    const header = ['Rank', 'Rider', 'Delivered', 'Earnings', 'Approved expenses', 'Pending expenses', 'Salary', 'Net', 'Net if pending is approved'];
    const lines = (perf?.data ?? []).map((r, i) =>
      [i + 1, r.name, r.delivered, r.earnings, r.expenses, r.expenses_pending, r.salary, r.net, r.net_after_pending]
        .map((v) => `"${String(v).replace(/"/g, '""')}"`)
        .join(','),
    );
    const csv = [header.join(','), ...lines].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `rider-performance-${startDate}_to_${endDate}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  const filteredRows = useMemo(() => {
    if (!attendance) return [];
    const isRider = (r: AttendanceRow) => (r.position ?? '').toLowerCase() === 'rider';
    return attendance.rows
      .filter((r) => (filter === 'all' ? true : filter === 'rider' ? isRider(r) : !isRider(r)))
      .map((r) => {
        const total =
          r.counts.present +
          r.counts.absent +
          r.counts.half_day +
          r.counts.leave +
          r.counts.holiday;
        const attended = r.counts.present + r.counts.half_day * 0.5;
        const denominator = total - r.counts.holiday;
        const rate = denominator <= 0 ? 0 : Math.round((attended / denominator) * 100);
        return { ...r, total, rate };
      })
      .sort((a, b) => b.rate - a.rate);
  }, [attendance, filter]);

  const totals = useMemo(() => {
    if (!attendance) return null;
    const init = {
      present: 0,
      absent: 0,
      half_day: 0,
      leave: 0,
      holiday: 0,
      weekend: 0,
      payable: 0,
      attended: 0,
      denominator: 0,
    };
    for (const r of filteredRows) {
      init.present += r.counts.present;
      init.absent += r.counts.absent;
      init.half_day += r.counts.half_day;
      init.leave += r.counts.leave;
      init.holiday += r.counts.holiday;
      init.weekend += r.counts.weekend;
      init.payable += r.attendance_payable;
      init.attended += r.counts.present + r.counts.half_day * 0.5;
      init.denominator += r.total - r.counts.holiday;
    }
    const rate = init.denominator <= 0 ? 0 : Math.round((init.attended / init.denominator) * 100);
    return { ...init, rate };
  }, [attendance, filteredRows]);

  function exportCSV() {
    const header = ['Name', 'Position', 'Present', 'HalfDay', 'Leave', 'Absent', 'Holiday', 'Days', 'Rate%', 'Payable', 'LateDays', 'OvertimeApprovedMinutes', 'OvertimePendingMinutes', 'AbsenceFine'];
    const lines = filteredRows.map((r) =>
      [
        r.staff_name,
        r.position ?? '',
        r.counts.present,
        r.counts.half_day,
        r.counts.leave,
        r.counts.absent,
        r.counts.holiday,
        r.total,
        r.rate,
        r.attendance_payable,
        r.late_days ?? 0,
        r.overtime_approved_minutes ?? 0,
        r.overtime_pending_minutes ?? 0,
        r.absence_fine ?? 0,
      ]
        .map((v) => `"${String(v).replace(/"/g, '""')}"`)
        .join(','),
    );
    const csv = [header.join(','), ...lines].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `attendance-${startDate}_to_${endDate}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className="space-y-6">
      {/* Hero */}
      <div className="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-gradient-to-r from-indigo-600 via-purple-600 to-pink-600 p-6 text-white shadow-xl shadow-indigo-500/30">
        <div className="flex items-center gap-4">
          <div className="rounded-xl bg-white/15 p-3 backdrop-blur">
            <TrendingUp className="h-7 w-7" />
          </div>
          <div>
            <h2 className="text-2xl font-bold">HR Reports</h2>
            <p className="text-sm text-purple-100">
              Attendance, leaves, and payroll-vs-attendance for the selected date range.
            </p>
          </div>
        </div>
        <Button
          variant="secondary"
          onClick={exportCSV}
          className="bg-white text-indigo-700 hover:bg-purple-50"
        >
          <Download className="mr-2 h-4 w-4" /> Export CSV
        </Button>
      </div>

      {/* Controls */}
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-gray-100 bg-white p-4 shadow">
        <div>
          <Label htmlFor="start_date" className="text-xs">
            From
          </Label>
          <Input
            id="start_date"
            type="date"
            value={startDate}
            max={endDate || undefined}
            onChange={(e) => setStartDate(e.target.value)}
            className="mt-1 w-44"
          />
        </div>
        <div>
          <Label htmlFor="end_date" className="text-xs">
            To
          </Label>
          <Input
            id="end_date"
            type="date"
            value={endDate}
            min={startDate || undefined}
            onChange={(e) => setEndDate(e.target.value)}
            className="mt-1 w-44"
          />
        </div>
        <div className="flex gap-2 pb-px">
          <button
            type="button"
            onClick={() => {
              setStartDate(currentMonthStart());
              setEndDate(currentMonthEnd());
            }}
            className="rounded-md border border-gray-300 px-2 py-1.5 text-xs text-gray-700 hover:bg-gray-50"
          >
            This month
          </button>
          <button
            type="button"
            onClick={() => {
              const d = new Date();
              const start = new Date(Date.UTC(d.getFullYear(), d.getMonth() - 1, 1))
                .toISOString().slice(0, 10);
              const end = new Date(Date.UTC(d.getFullYear(), d.getMonth(), 0))
                .toISOString().slice(0, 10);
              setStartDate(start);
              setEndDate(end);
            }}
            className="rounded-md border border-gray-300 px-2 py-1.5 text-xs text-gray-700 hover:bg-gray-50"
          >
            Last month
          </button>
        </div>

        <div className="ml-auto flex overflow-hidden rounded-lg border border-gray-300 text-sm">
          {(['all', 'staff', 'rider'] as const).map((k) => (
            <button
              key={k}
              type="button"
              onClick={() => setFilter(k)}
              className={`px-3 py-2 capitalize transition ${
                filter === k
                  ? 'bg-indigo-600 text-white'
                  : 'bg-white text-gray-700 hover:bg-gray-50'
              }`}
            >
              {k === 'all' ? 'All' : k + 's'}
            </button>
          ))}
        </div>
      </div>
      {endDate && startDate && endDate < startDate && (
        <p className="text-sm text-rose-600">
          "To" date must be on or after "From" date.
        </p>
      )}

      {loading && <div className="text-sm text-gray-500">Loading...</div>}

      <Tabs defaultValue="attendance">
        <TabsList>
          <TabsTrigger value="attendance">Attendance</TabsTrigger>
          <TabsTrigger value="leaves">Leaves</TabsTrigger>
          <TabsTrigger value="payroll">Payroll vs Attendance</TabsTrigger>
          <TabsTrigger value="performance">Rider Performance</TabsTrigger>
        </TabsList>

        <TabsContent value="performance">
          <div className="mb-4 flex flex-wrap items-center gap-3">
            <label className="flex items-center gap-2 text-sm">
              <span className="text-gray-600">Earning per delivered parcel</span>
              <input
                type="number"
                min="0"
                step="1"
                value={rate}
                onChange={(e) => setRate(e.target.value)}
                className="h-9 w-24 rounded-md border px-2"
              />
            </label>
            <Button type="button" variant="outline" size="sm" onClick={saveDefaultRate}>
              Save as default
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={exportPerformanceCSV}
              disabled={!perf || perf.data.length === 0}
            >
              <Download className="mr-1 h-3.5 w-3.5" /> Export CSV
            </Button>
            {perf && (
              <span className="text-xs text-gray-500">
                Net = (delivered × {formatCurrency(perf.rate)}) − approved expenses − rider salary. Pending
                expenses are not taken off until they are approved.
              </span>
            )}
          </div>

          {perf && perf.totals && (
            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
              <OverallCard label="Delivered" value={perf.totals.delivered} />
              <OverallCard label="Earnings" value={formatCurrency(perf.totals.earnings)} />
              <OverallCard label="Approved expenses" value={formatCurrency(perf.totals.expenses)} />
              <OverallCard label="Pending expenses" value={formatCurrency(perf.totals.expenses_pending)} />
              <OverallCard label="Salary" value={formatCurrency(perf.totals.salary)} />
              <OverallCard label="Net" value={formatCurrency(perf.totals.net)} highlight />
            </div>
          )}

          <Card className="overflow-hidden p-0 shadow-lg">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-xs uppercase tracking-wider text-gray-500">
                  <tr>
                    <th className="px-4 py-3">#</th>
                    <th className="px-4 py-3">Rider</th>
                    <th className="px-4 py-3 text-right">Delivered</th>
                    <th className="px-4 py-3 text-right">Earnings</th>
                    <th className="px-4 py-3 text-right">Approved expenses</th>
                    <th className="px-4 py-3 text-right">Pending expenses</th>
                    <th className="px-4 py-3 text-right">Salary</th>
                    <th className="px-4 py-3 text-right">Net</th>
                  </tr>
                </thead>
                <tbody className="divide-y">
                  {(perf?.data ?? []).map((r, i) => (
                    <tr key={r.staff_id} className={i < 3 ? 'bg-emerald-50/40' : ''}>
                      <td className="px-4 py-3 font-medium text-gray-500">{i + 1}</td>
                      <td className="px-4 py-3 font-medium">{r.name}</td>
                      <td className="px-4 py-3 text-right tabular-nums">{r.delivered}</td>
                      <td className="px-4 py-3 text-right tabular-nums text-emerald-700">
                        {formatCurrency(r.earnings)}
                      </td>
                      <td className="px-4 py-3 text-right tabular-nums text-red-600">
                        {formatCurrency(r.expenses)}
                      </td>
                      <td className="px-4 py-3 text-right tabular-nums text-amber-700">
                        {formatCurrency(r.expenses_pending)}
                      </td>
                      <td className="px-4 py-3 text-right tabular-nums text-red-600">
                        {formatCurrency(r.salary)}
                      </td>
                      <td
                        className={`px-4 py-3 text-right font-semibold tabular-nums ${
                          r.net >= 0 ? 'text-emerald-700' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(r.net)}
                        {r.expenses_pending > 0 && (
                          <span className="block text-xs font-normal text-gray-500">
                            {formatCurrency(r.net_after_pending)} if pending is approved
                          </span>
                        )}
                      </td>
                    </tr>
                  ))}
                  {(!perf || perf.data.length === 0) && (
                    <tr>
                      <td colSpan={8} className="px-4 py-8 text-center text-sm text-gray-500">
                        No rider performance data for {rangeLabel}
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </Card>
        </TabsContent>

        <TabsContent value="attendance">
          {/* Overall stats */}
          {totals && (
            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
              <OverallCard label="Attendance Rate" value={`${totals.rate}%`} highlight />
              <OverallCard label="Present" value={totals.present} />
              <OverallCard label="Half Day" value={totals.half_day} />
              <OverallCard label="Leave" value={totals.leave} />
              <OverallCard label="Absent" value={totals.absent} />
              <OverallCard label="Payable" value={formatCurrency(totals.payable)} />
            </div>
          )}

          {/* Per-staff table */}
          <Card className="overflow-hidden p-0 shadow-lg">
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-xs uppercase tracking-wider text-gray-500">
                  <tr>
                    <th className="px-4 py-3">Staff</th>
                    <th className="px-4 py-3">Position</th>
                    <th className="px-4 py-3 text-right">Present</th>
                    <th className="px-4 py-3 text-right">Half</th>
                    <th className="px-4 py-3 text-right">Leave</th>
                    <th className="px-4 py-3 text-right">Absent</th>
                    <th className="px-4 py-3 text-right">Days</th>
                    <th className="px-4 py-3 text-right">Payable</th>
                    <th className="px-4 py-3 text-right">Rate</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-200">
                  {filteredRows.length === 0 ? (
                    <tr>
                      <td colSpan={9} className="p-6 text-center text-gray-500">
                        No attendance data for {rangeLabel}.
                      </td>
                    </tr>
                  ) : (
                    filteredRows.map((r) => {
                      const isRider = (r.position ?? '').toLowerCase() === 'rider';
                      const rateColor =
                        r.rate >= 90
                          ? 'bg-emerald-500'
                          : r.rate >= 70
                          ? 'bg-amber-500'
                          : 'bg-rose-500';
                      return (
                        <tr key={r.staff_id} className="hover:bg-gray-50">
                          <td className="px-4 py-3">
                            <div className="flex items-center gap-3">
                              <div className="flex h-8 w-8 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-purple-600 text-xs font-semibold text-white">
                                {r.staff_name.charAt(0)}
                              </div>
                              <div>
                                <p className="flex items-center gap-1.5 font-medium text-gray-900">
                                  {r.staff_name}
                                  {isRider && <Bike className="h-3.5 w-3.5 text-orange-500" />}
                                  {/* Says why somebody with a full month here is
                                      not on the marking sheet any more. */}
                                  {r.has_left && (
                                    <span
                                      className="rounded border border-gray-300 bg-gray-100 px-1.5 py-0.5 text-[10px] font-normal text-gray-600"
                                      title="No longer works here — shown because they worked during this period"
                                    >
                                      left
                                    </span>
                                  )}
                                </p>
                                <p className="text-xs text-gray-500">
                                  {formatCurrency(r.base_salary)} · {r.paid_days} paid days
                                  {extras(r)}
                                </p>
                              </div>
                            </div>
                          </td>
                          <td className="px-4 py-3 capitalize text-gray-600">
                            {r.position ?? '—'}
                          </td>
                          <td className="px-4 py-3 text-right font-medium text-emerald-600">
                            {r.counts.present}
                          </td>
                          <td className="px-4 py-3 text-right text-amber-600">
                            {r.counts.half_day}
                          </td>
                          <td className="px-4 py-3 text-right text-sky-600">{r.counts.leave}</td>
                          <td className="px-4 py-3 text-right text-rose-600">
                            {r.counts.absent}
                          </td>
                          <td className="px-4 py-3 text-right text-gray-700">{r.total}</td>
                          <td className="px-4 py-3 text-right font-semibold tabular-nums">
                            {formatCurrency(r.attendance_payable)}
                          </td>
                          <td className="px-4 py-3 text-right">
                            <div className="ml-auto inline-flex min-w-[100px] flex-col items-end gap-1">
                              <span className="text-sm font-bold text-gray-900">{r.rate}%</span>
                              <div className="h-1.5 w-24 overflow-hidden rounded-full bg-gray-200">
                                <div
                                  className={`h-1.5 rounded-full ${rateColor}`}
                                  style={{ width: `${r.rate}%` }}
                                />
                              </div>
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>

            {/* Mobile cards */}
            <div className="space-y-3 p-3 sm:hidden">
              {filteredRows.length === 0 ? (
                <div className="rounded-lg border bg-card p-6 text-center text-gray-500">
                  No attendance data for {rangeLabel}.
                </div>
              ) : (
                filteredRows.map((r) => {
                  const isRider = (r.position ?? '').toLowerCase() === 'rider';
                  const rateColor =
                    r.rate >= 90
                      ? 'bg-emerald-500'
                      : r.rate >= 70
                      ? 'bg-amber-500'
                      : 'bg-rose-500';
                  return (
                    <div key={r.staff_id} className="rounded-lg border bg-card p-3">
                      <div className="flex items-start justify-between gap-3">
                        <div className="flex min-w-0 items-center gap-3">
                          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-purple-600 text-xs font-semibold text-white">
                            {r.staff_name.charAt(0)}
                          </div>
                          <div className="min-w-0">
                            <p className="flex items-center gap-1.5 break-words font-medium text-gray-900">
                              {r.staff_name}
                              {isRider && <Bike className="h-3.5 w-3.5 text-orange-500" />}
                              {r.has_left && (
                                <span
                                  className="rounded border border-gray-300 bg-gray-100 px-1.5 py-0.5 text-[10px] font-normal text-gray-600"
                                  title="No longer works here — shown because they worked during this period"
                                >
                                  left
                                </span>
                              )}
                            </p>
                            <p className="text-xs text-gray-500">
                              {formatCurrency(r.base_salary)} · {r.paid_days} paid days
                                  {extras(r)}
                            </p>
                          </div>
                        </div>
                        <p className="shrink-0 text-right font-semibold tabular-nums">
                          {formatCurrency(r.attendance_payable)}
                        </p>
                      </div>
                      <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                        <span className="capitalize">Position: {r.position ?? '—'}</span>
                        <span className="text-emerald-600">Present: {r.counts.present}</span>
                        <span className="text-amber-600">Half: {r.counts.half_day}</span>
                        <span className="text-sky-600">Leave: {r.counts.leave}</span>
                        <span className="text-rose-600">Absent: {r.counts.absent}</span>
                        <span>Days: {r.total}</span>
                      </div>
                      <div className="mt-2 flex items-center justify-between gap-3 border-t pt-2">
                        <span className="text-xs text-muted-foreground">Rate</span>
                        <div className="flex flex-col items-end gap-1">
                          <span className="text-sm font-bold text-gray-900">{r.rate}%</span>
                          <div className="h-1.5 w-24 overflow-hidden rounded-full bg-gray-200">
                            <div
                              className={`h-1.5 rounded-full ${rateColor}`}
                              style={{ width: `${r.rate}%` }}
                            />
                          </div>
                        </div>
                      </div>
                    </div>
                  );
                })
              )}
            </div>
          </Card>

          <p className="mt-2 text-xs text-gray-500">
            Rate counts present as full attendance and half-day as 0.5; holidays are excluded from the denominator.
          </p>
        </TabsContent>

        <TabsContent value="leaves">
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card className="p-4">
              <h3 className="text-sm font-semibold">By Type</h3>
              <ul className="mt-2 space-y-1 text-sm">
                {leaves &&
                  Object.entries(leaves.by_type).map(([k, v]) => (
                    <li key={k} className="flex items-center justify-between">
                      <span className="capitalize text-gray-600">{k}</span>
                      <Badge variant="outline">{v}</Badge>
                    </li>
                  ))}
                {(!leaves || Object.keys(leaves.by_type).length === 0) && (
                  <li className="text-gray-500">No leaves in {rangeLabel}.</li>
                )}
              </ul>
            </Card>
            <Card className="p-4">
              <h3 className="text-sm font-semibold">By Status</h3>
              <ul className="mt-2 space-y-1 text-sm">
                {leaves &&
                  Object.entries(leaves.by_status).map(([k, v]) => (
                    <li key={k} className="flex items-center justify-between">
                      <span className="capitalize text-gray-600">{k}</span>
                      <Badge variant={k === 'pending' ? 'default' : 'outline'}>{v}</Badge>
                    </li>
                  ))}
              </ul>
            </Card>
            <Card className="p-4 lg:col-span-1">
              <h3 className="text-sm font-semibold">Total leave requests</h3>
              <div className="mt-2 text-3xl font-bold">{leaves?.total ?? 0}</div>
              <div className="mt-1 text-xs text-gray-500">in {rangeLabel}</div>
            </Card>
          </div>
          <Card className="mt-4 overflow-hidden p-0">
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-xs uppercase text-gray-600">
                  <tr>
                    <th className="px-3 py-2">Staff</th>
                    <th className="px-3 py-2 text-right">Requests</th>
                    <th className="px-3 py-2 text-right">Days taken</th>
                  </tr>
                </thead>
                <tbody>
                  {(leaves?.per_staff ?? []).map((r) => (
                    <tr key={r.staff_id} className="border-t">
                      <td className="px-3 py-2 font-medium">{r.staff_name}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{r.count}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{r.days}</td>
                    </tr>
                  ))}
                  {(!leaves || leaves.per_staff.length === 0) && (
                    <tr>
                      <td colSpan={3} className="p-6 text-center text-gray-500">
                        No leaves recorded.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>

            {/* Mobile cards */}
            <div className="space-y-3 p-3 sm:hidden">
              {(leaves?.per_staff ?? []).map((r) => (
                <div key={r.staff_id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <p className="min-w-0 break-words font-medium">{r.staff_name}</p>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{r.days} days</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Requests: {r.count}</span>
                    <span>Days taken: {r.days}</span>
                  </div>
                </div>
              ))}
              {(!leaves || leaves.per_staff.length === 0) && (
                <div className="rounded-lg border bg-card p-6 text-center text-gray-500">
                  No leaves recorded.
                </div>
              )}
            </div>
          </Card>
        </TabsContent>

        <TabsContent value="payroll">
          <Card className="overflow-hidden p-0">
            {pva && (
              <div className="grid grid-cols-1 gap-2 border-b bg-gray-50 p-3 text-xs md:grid-cols-3">
                <Stat label="Attendance payable" value={formatCurrency(pva.totals.attendance_payable)} />
                <Stat label="Salary net (recorded)" value={formatCurrency(pva.totals.salary_net)} />
                <Stat label="Paid" value={formatCurrency(pva.totals.paid)} />
              </div>
            )}
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-xs uppercase text-gray-600">
                  <tr>
                    <th className="px-3 py-2">Staff</th>
                    <th className="px-3 py-2 text-right">Base salary</th>
                    <th className="px-3 py-2 text-right">Paid days</th>
                    <th className="px-3 py-2 text-right">Attendance payable</th>
                    <th className="px-3 py-2 text-right">Salary net</th>
                    <th className="px-3 py-2 text-right">Variance</th>
                    <th className="px-3 py-2">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {(pva?.rows ?? []).map((r) => {
                    const tone =
                      r.variance === null
                        ? ''
                        : r.variance < 0
                        ? 'text-red-600'
                        : r.variance > 0
                        ? 'text-emerald-600'
                        : '';
                    return (
                      <tr key={r.staff_id} className="border-t">
                        <td className="px-3 py-2 font-medium">{r.staff_name}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(r.base_salary)}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{r.paid_factor}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(r.attendance_payable)}</td>
                        <td className="px-3 py-2 text-right tabular-nums">
                          {r.salary_net === null ? <span className="text-gray-400">—</span> : formatCurrency(r.salary_net)}
                        </td>
                        <td className={`px-3 py-2 text-right tabular-nums ${tone}`}>
                          {r.variance === null ? '—' : formatCurrency(r.variance)}
                        </td>
                        <td className="px-3 py-2">
                          {r.salary_status ? <Badge variant="outline">{r.salary_status}</Badge> : <span className="text-gray-400">—</span>}
                        </td>
                      </tr>
                    );
                  })}
                  {(!pva || pva.rows.length === 0) && (
                    <tr>
                      <td colSpan={7} className="p-6 text-center text-gray-500">
                        No data for {rangeLabel}.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>

            {/* Mobile cards */}
            <div className="space-y-3 p-3 sm:hidden">
              {(pva?.rows ?? []).map((r) => {
                const tone =
                  r.variance === null
                    ? ''
                    : r.variance < 0
                    ? 'text-red-600'
                    : r.variance > 0
                    ? 'text-emerald-600'
                    : '';
                return (
                  <div key={r.staff_id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <p className="min-w-0 break-words font-medium">{r.staff_name}</p>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(r.attendance_payable)}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Base salary: {formatCurrency(r.base_salary)}</span>
                      <span>Paid days: {r.paid_factor}</span>
                      <span>
                        Salary net:{' '}
                        {r.salary_net === null ? '—' : formatCurrency(r.salary_net)}
                      </span>
                      <span className={tone}>
                        Variance: {r.variance === null ? '—' : formatCurrency(r.variance)}
                      </span>
                    </div>
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      {r.salary_status ? (
                        <Badge variant="outline">{r.salary_status}</Badge>
                      ) : (
                        <span className="text-xs text-gray-400">No status</span>
                      )}
                    </div>
                  </div>
                );
              })}
              {(!pva || pva.rows.length === 0) && (
                <div className="rounded-lg border bg-card p-6 text-center text-gray-500">
                  No data for {rangeLabel}.
                </div>
              )}
            </div>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}

function Stat({ label, value }: { label: string; value: number | string }) {
  return (
    <div>
      <div className="text-[11px] uppercase text-gray-500">{label}</div>
      <div className="text-sm font-semibold tabular-nums">{value}</div>
    </div>
  );
}

function OverallCard({
  label,
  value,
  highlight,
}: {
  label: string;
  value: number | string;
  highlight?: boolean;
}) {
  return (
    <div
      className={`rounded-xl border p-4 shadow ${
        highlight
          ? 'border-transparent bg-gradient-to-br from-indigo-600 to-purple-600 text-white'
          : 'border-gray-100 bg-white text-gray-900'
      }`}
    >
      <p
        className={`text-xs uppercase tracking-wider ${
          highlight ? 'opacity-90' : 'text-gray-500'
        }`}
      >
        {label}
      </p>
      <p className="mt-1 text-2xl font-bold">{value}</p>
    </div>
  );
}
