import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

interface AttendanceRow {
  staff_id: string;
  staff_name: string;
  position?: string;
  base_salary: number;
  working_days: number;
  per_day_rate: number;
  paid_days: number;
  unpaid_days: number;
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

function currentMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

export default function HrReportsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [month, setMonth] = useState<string>(currentMonth());
  const [attendance, setAttendance] = useState<AttendanceSummary | null>(null);
  const [leaves, setLeaves] = useState<LeaveSummary | null>(null);
  const [pva, setPva] = useState<PayrollVsAttendance | null>(null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!companyId || !month) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        const [a, l, p] = await Promise.all([
          api.get(`/companies/${companyId}/attendance/summary`, { params: { month } }),
          api.get(`/companies/${companyId}/hr/leave-summary`, { params: { month } }),
          api.get(`/companies/${companyId}/hr/payroll-vs-attendance`, { params: { month } }),
        ]);
        if (cancelled) return;
        setAttendance(a.data);
        setLeaves(l.data);
        setPva(p.data);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, month]);

  const totals = useMemo(() => {
    if (!attendance) return null;
    const init = { present: 0, absent: 0, half_day: 0, leave: 0, holiday: 0, weekend: 0, payable: 0 };
    for (const r of attendance.rows) {
      init.present += r.counts.present;
      init.absent += r.counts.absent;
      init.half_day += r.counts.half_day;
      init.leave += r.counts.leave;
      init.holiday += r.counts.holiday;
      init.weekend += r.counts.weekend;
      init.payable += r.attendance_payable;
    }
    return init;
  }, [attendance]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">HR Reports</h1>
          <p className="text-sm text-gray-500">Attendance, leaves, and payroll vs. attendance for the month.</p>
        </div>
        <div>
          <Label htmlFor="month" className="text-xs">
            Month
          </Label>
          <Input id="month" type="month" value={month} onChange={(e) => setMonth(e.target.value)} className="w-40" />
        </div>
      </div>

      {loading && <div className="text-sm text-gray-500">Loading...</div>}

      <Tabs defaultValue="attendance">
        <TabsList>
          <TabsTrigger value="attendance">Attendance</TabsTrigger>
          <TabsTrigger value="leaves">Leaves</TabsTrigger>
          <TabsTrigger value="payroll">Payroll vs Attendance</TabsTrigger>
        </TabsList>

        <TabsContent value="attendance">
          <Card className="overflow-hidden p-0">
            {totals && (
              <div className="grid grid-cols-2 gap-2 border-b bg-gray-50 p-3 text-xs md:grid-cols-7">
                <Stat label="Present" value={totals.present} />
                <Stat label="Half day" value={totals.half_day} />
                <Stat label="Leave" value={totals.leave} />
                <Stat label="Absent" value={totals.absent} />
                <Stat label="Holiday" value={totals.holiday} />
                <Stat label="Weekend" value={totals.weekend} />
                <Stat label="Total payable" value={formatCurrency(totals.payable)} />
              </div>
            )}
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-xs uppercase text-gray-600">
                  <tr>
                    <th className="px-3 py-2">Staff</th>
                    <th className="px-3 py-2">Position</th>
                    <th className="px-3 py-2 text-right">Base salary</th>
                    <th className="px-3 py-2 text-right">Per-day</th>
                    <th className="px-3 py-2 text-right">Paid days</th>
                    <th className="px-3 py-2 text-right">Unpaid days</th>
                    <th className="px-3 py-2 text-right">Payable</th>
                    <th className="px-3 py-2">Breakdown</th>
                  </tr>
                </thead>
                <tbody>
                  {(attendance?.rows ?? []).map((r) => (
                    <tr key={r.staff_id} className="border-t">
                      <td className="px-3 py-2 font-medium">{r.staff_name}</td>
                      <td className="px-3 py-2 capitalize text-gray-500">{r.position ?? '—'}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(r.base_salary)}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(r.per_day_rate)}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{r.paid_days}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{r.unpaid_days}</td>
                      <td className="px-3 py-2 text-right font-semibold tabular-nums">
                        {formatCurrency(r.attendance_payable)}
                      </td>
                      <td className="px-3 py-2 text-xs text-gray-500">
                        P {r.counts.present} · ½ {r.counts.half_day} · L {r.counts.leave} · A {r.counts.absent} · H{' '}
                        {r.counts.holiday}
                      </td>
                    </tr>
                  ))}
                  {(!attendance || attendance.rows.length === 0) && (
                    <tr>
                      <td colSpan={8} className="p-6 text-center text-gray-500">
                        No attendance data for {month}.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </Card>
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
                  <li className="text-gray-500">No leaves in {month}.</li>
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
              <div className="mt-1 text-xs text-gray-500">in {month}</div>
            </Card>
          </div>
          <Card className="mt-4 overflow-hidden p-0">
            <div className="overflow-x-auto">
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
            <div className="overflow-x-auto">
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
                        No data for {month}.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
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
