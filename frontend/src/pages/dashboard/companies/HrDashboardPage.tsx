import { useEffect, useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
  AlertCircle,
  Bike,
  CalendarDays,
  CheckCircle2,
  Clock,
  Plane,
  UserCheck,
  UserX,
  Users,
  XCircle,
  Banknote,
  Navigation,
} from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';

interface Overview {
  headcount: number;
  active: number;
  riders: number;
  today: {
    date: string;
    present: number;
    half_day: number;
    on_leave: number;
    absent: number;
    unmarked: number;
  };
  pending_leaves: number;
  payroll: { month: string; count: number; total: number; paid: number };
}

interface AttendanceRow {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string; position?: string };
  status: 'present' | 'absent' | 'half_day' | 'leave' | 'holiday' | 'weekend';
  half_day_period?: 'first_half' | 'second_half' | null;
  check_in?: string | null;
  check_out?: string | null;
  distance_km?: number | string | null;
  last_lat?: number | string | null;
  last_lng?: number | string | null;
}

interface PendingLeave {
  id: string;
  staff?: { id: string; name: string };
  start_date: string;
  end_date: string;
  is_half_day?: boolean;
  half_day_period?: string | null;
  leave_type: string;
  reason?: string | null;
  days_count?: number | string;
  status: 'pending' | 'approved' | 'rejected';
}

const STATUS_BADGE: Record<string, string> = {
  present: 'bg-emerald-100 text-emerald-700',
  absent: 'bg-rose-100 text-rose-700',
  half_day: 'bg-amber-100 text-amber-700',
  leave: 'bg-sky-100 text-sky-700',
  holiday: 'bg-purple-100 text-purple-700',
  weekend: 'bg-gray-100 text-gray-600',
  pending: 'bg-amber-100 text-amber-700',
  approved: 'bg-emerald-100 text-emerald-700',
  rejected: 'bg-rose-100 text-rose-700',
};

function isRider(s?: { position?: string }): boolean {
  return (s?.position ?? '').toLowerCase() === 'rider';
}

type AttendanceStatusFilter =
  | 'all'
  | 'present'
  | 'half_day'
  | 'absent'
  | 'leave'
  | 'holiday'
  | 'weekend';

const ATTENDANCE_STATUS_OPTIONS: { value: AttendanceStatusFilter; label: string }[] = [
  { value: 'all', label: 'All statuses' },
  { value: 'present', label: 'Present' },
  { value: 'half_day', label: 'Half day' },
  { value: 'absent', label: 'Absent' },
  { value: 'leave', label: 'On leave' },
  { value: 'holiday', label: 'Holiday' },
  { value: 'weekend', label: 'Weekend' },
];

export default function HrDashboardPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [overview, setOverview] = useState<Overview | null>(null);
  const [todayAttendance, setTodayAttendance] = useState<AttendanceRow[]>([]);
  const [attendanceLoading, setAttendanceLoading] = useState(true);
  const [statusFilter, setStatusFilter] = useState<AttendanceStatusFilter>('all');
  const [pending, setPending] = useState<PendingLeave[]>([]);
  const [loading, setLoading] = useState(true);

  // Overview + pending leaves load once per company.
  //
  // Settled rather than all: the leaves come from the Attendance module and the
  // overview from this one, so somebody granted HR without Attendance is
  // entitled to the second and refused the first. Sharing one Promise.all threw
  // the overview away with the refusal and left this page empty for a person
  // who was allowed to see most of it.
  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        const [ov, pl] = await Promise.allSettled([
          api.get(`/companies/${companyId}/hr/overview`),
          api.get(`/companies/${companyId}/leave-requests`, {
            params: { status: 'pending', per_page: 6 },
          }),
        ]);
        if (cancelled) return;
        if (ov.status === 'fulfilled') {
          setOverview(ov.value.data);
        }
        // No leaves and "not allowed to see leaves" look the same here on
        // purpose: the card simply does not appear.
        setPending(pl.status === 'fulfilled' ? (pl.value.data?.data ?? []) : []);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  // Today's attendance reloads whenever the status filter changes so
  // the rendered list always matches what the API returned for that
  // status — no client-side filtering on a partial page.
  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      setAttendanceLoading(true);
      try {
        const today = new Date().toISOString().slice(0, 10);
        const params: Record<string, string | number> = {
          from: today,
          to: today,
          per_page: 50,
        };
        if (statusFilter !== 'all') params.status = statusFilter;
        const res = await api.get(`/companies/${companyId}/attendance`, { params });
        if (cancelled) return;
        setTodayAttendance(res.data?.data ?? []);
      } catch {
        // Attendance is its own module. Somebody with HR alone is refused it,
        // which is not an error to shout about on a page that still has plenty
        // to show — the section stays empty.
        if (!cancelled) setTodayAttendance([]);
      } finally {
        if (!cancelled) setAttendanceLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, statusFilter]);

  const stats = useMemo(() => {
    if (!overview) return null;
    const presentTotal = overview.today.present + overview.today.half_day;
    const absentTotal = overview.today.absent + overview.today.on_leave;
    return [
      {
        title: 'Total Headcount',
        value: overview.headcount,
        icon: Users,
        gradient: 'from-indigo-500 to-purple-600',
        sub: `${Math.max(0, overview.active - overview.riders)} staff · ${overview.riders} riders`,
      },
      {
        title: 'Present Today',
        value: presentTotal,
        icon: UserCheck,
        gradient: 'from-emerald-500 to-teal-600',
        sub: `${overview.today.present} present · ${overview.today.half_day} half day`,
      },
      {
        title: 'Absent / Off',
        value: absentTotal,
        icon: UserX,
        gradient: 'from-rose-500 to-red-600',
        sub: `${overview.today.absent} absent · ${overview.today.on_leave} on leave`,
      },
      {
        title: 'Pending Leave Requests',
        value: overview.pending_leaves,
        icon: Plane,
        gradient: 'from-amber-500 to-orange-600',
        sub: overview.pending_leaves > 0 ? 'Awaiting your review' : 'All clear',
      },
    ];
  }, [overview]);

  const presentRiderCount = todayAttendance.filter(
    (a) => isRider(a.staff) && (a.status === 'present' || a.status === 'half_day'),
  ).length;
  const presentStaffCount = todayAttendance.filter(
    (a) => !isRider(a.staff) && (a.status === 'present' || a.status === 'half_day'),
  ).length;
  const totalRiders = overview?.riders ?? 0;
  const totalStaff = (overview?.active ?? 0) - totalRiders;

  return (
    <div className="space-y-6">
      {/* Hero */}
      <div className="relative overflow-hidden rounded-2xl bg-gradient-to-r from-indigo-600 via-purple-600 to-pink-600 p-8 text-white shadow-xl shadow-indigo-500/30">
        <div className="absolute right-0 top-0 h-64 w-64 rounded-full bg-white/10 blur-3xl" />
        <div className="absolute bottom-0 left-0 h-48 w-48 rounded-full bg-pink-500/20 blur-3xl" />
        <div className="relative z-10 flex flex-wrap items-start justify-between gap-4">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wider text-purple-100">
              {new Date().toLocaleDateString(undefined, {
                weekday: 'long',
                year: 'numeric',
                month: 'long',
                day: 'numeric',
              })}
            </p>
            <h2 className="mt-1 text-3xl font-bold">HR Management Center</h2>
            <p className="mt-1 text-lg text-purple-100">
              Track attendance, review leave requests, and manage your staff & riders.
            </p>
          </div>
          <div className="flex flex-wrap gap-3">
            <Link
              to={`/dashboard/companies/${companyId}/attendance`}
              className="flex items-center gap-2 rounded-xl bg-white/15 px-4 py-2.5 font-medium backdrop-blur transition hover:bg-white/25"
            >
              <CalendarDays className="h-5 w-5" /> Mark Attendance
            </Link>
            <Link
              to={`/dashboard/companies/${companyId}/leave-requests`}
              className="flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 font-medium text-indigo-700 shadow-lg transition hover:bg-purple-50"
            >
              <Plane className="h-5 w-5" /> Review Leaves
            </Link>
          </div>
        </div>
      </div>

      {/* Stats */}
      <div className="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
        {(stats ?? []).map((s) => {
          const Icon = s.icon;
          return (
            <div
              key={s.title}
              className="rounded-xl border border-gray-100 bg-white p-6 shadow-lg transition-all duration-300 hover:-translate-y-0.5 hover:shadow-2xl"
            >
              <div
                className={`flex h-12 w-12 items-center justify-center rounded-xl bg-gradient-to-br ${s.gradient} shadow-md`}
              >
                <Icon className="h-6 w-6 text-white" />
              </div>
              <p className="mt-4 text-sm text-gray-600">{s.title}</p>
              <p className="mt-1 text-3xl font-bold text-gray-900">{loading ? '—' : s.value}</p>
              <p className="mt-1 text-xs text-gray-500">{s.sub}</p>
            </div>
          );
        })}
      </div>

      {/* Today's attendance + leave queue */}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="overflow-hidden rounded-xl border border-gray-100 bg-white shadow-lg lg:col-span-2">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 bg-gradient-to-r from-indigo-50/50 to-purple-50/50 p-6">
            <div>
              <h3 className="text-lg font-semibold text-gray-900">Today's Attendance</h3>
              <p className="text-xs text-gray-500">Snapshot for {overview?.today.date ?? ''}</p>
            </div>
            <div className="flex items-center gap-3">
              <label className="flex items-center gap-2 text-xs font-medium text-gray-600">
                Status
                <select
                  value={statusFilter}
                  onChange={(e) => setStatusFilter(e.target.value as AttendanceStatusFilter)}
                  className="rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-xs font-medium text-gray-700 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500"
                >
                  {ATTENDANCE_STATUS_OPTIONS.map((opt) => (
                    <option key={opt.value} value={opt.value}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </label>
              <Link
                to={`/dashboard/companies/${companyId}/attendance`}
                className="text-sm font-medium text-indigo-600 hover:text-indigo-700"
              >
                Open attendance →
              </Link>
            </div>
          </div>
          <div className="divide-y divide-gray-200">
            {attendanceLoading ? (
              <div className="p-6 text-sm text-gray-500">Loading…</div>
            ) : todayAttendance.length === 0 ? (
              <div className="p-6 text-sm text-gray-500">
                {statusFilter === 'all'
                  ? 'No attendance recorded yet today.'
                  : `No "${ATTENDANCE_STATUS_OPTIONS.find((o) => o.value === statusFilter)?.label.toLowerCase()}" entries today.`}
              </div>
            ) : (
              todayAttendance.map((a) => (
                <div key={a.id} className="flex items-center gap-4 p-4">
                  <div className="flex h-10 w-10 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-purple-600 font-semibold text-white">
                    {(a.staff?.name ?? '?').charAt(0)}
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-2">
                      <p className="truncate font-medium text-gray-900">{a.staff?.name ?? '—'}</p>
                      {isRider(a.staff) && (
                        <Bike className="h-4 w-4 text-orange-500" aria-label="Rider" />
                      )}
                    </div>
                    <p className="truncate text-xs capitalize text-gray-500">
                      {a.staff?.position ?? '—'}
                    </p>
                  </div>
                  <div className="hidden min-w-[110px] text-right text-xs text-gray-500 sm:block">
                    <div>
                      {a.check_in ? `In ${a.check_in.slice(0, 5)}` : '—'}
                      {a.check_out ? ` · Out ${a.check_out.slice(0, 5)}` : ''}
                    </div>
                    {a.distance_km != null && Number(a.distance_km) > 0 && (
                      <div className="mt-0.5 flex items-center justify-end gap-1 font-medium text-emerald-600">
                        <Navigation className="h-3 w-3" />
                        {Number(a.distance_km).toFixed(2)} km
                        {a.last_lat != null && a.last_lng != null && (
                          <a
                            href={`https://www.google.com/maps?q=${a.last_lat},${a.last_lng}`}
                            target="_blank"
                            rel="noreferrer"
                            className="ml-1 text-blue-600 underline"
                            title="Last known location"
                          >
                            map
                          </a>
                        )}
                      </div>
                    )}
                  </div>
                  <span
                    className={`rounded-full px-3 py-1 text-xs font-semibold ${STATUS_BADGE[a.status] ?? ''}`}
                  >
                    {a.status.replace('_', ' ')}
                  </span>
                </div>
              ))
            )}
          </div>
        </div>

        <div className="overflow-hidden rounded-xl border border-gray-100 bg-white shadow-lg">
          <div className="flex items-center justify-between border-b border-gray-200 bg-gradient-to-r from-amber-50 to-orange-50 p-6">
            <h3 className="text-lg font-semibold text-gray-900">Pending Leave Requests</h3>
            <Link
              to={`/dashboard/companies/${companyId}/leave-requests`}
              className="text-sm font-medium text-indigo-600 hover:text-indigo-700"
            >
              All →
            </Link>
          </div>
          <div className="divide-y divide-gray-200">
            {loading ? (
              <div className="p-6 text-sm text-gray-500">Loading…</div>
            ) : pending.length === 0 ? (
              <div className="p-6 text-sm text-gray-500">No pending leave requests.</div>
            ) : (
              pending.map((l) => (
                <div key={l.id} className="p-4">
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-medium text-gray-900">{l.staff?.name ?? '—'}</p>
                      <p className="text-xs capitalize text-gray-500">
                        {l.leave_type} · {l.days_count ?? '—'} day
                        {String(l.days_count) === '1' ? '' : 's'}
                        {l.is_half_day ? ' (half)' : ''}
                      </p>
                      <p className="mt-1 text-xs text-gray-500">
                        {formatDate(l.start_date)}
                        {l.end_date !== l.start_date ? ` → ${formatDate(l.end_date)}` : ''}
                      </p>
                    </div>
                    <span
                      className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ${STATUS_BADGE[l.status] ?? ''}`}
                    >
                      {l.status === 'approved' ? (
                        <span className="inline-flex items-center gap-1">
                          <CheckCircle2 className="h-3 w-3" /> {l.status}
                        </span>
                      ) : l.status === 'rejected' ? (
                        <span className="inline-flex items-center gap-1">
                          <XCircle className="h-3 w-3" /> {l.status}
                        </span>
                      ) : (
                        <span className="inline-flex items-center gap-1">
                          <AlertCircle className="h-3 w-3" /> {l.status}
                        </span>
                      )}
                    </span>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </div>

      {/* Quick role breakdown */}
      <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
        <RoleBreakdown
          title="Staff"
          icon={Users}
          count={totalStaff}
          present={presentStaffCount}
          gradient="from-indigo-500 to-purple-600"
        />
        <RoleBreakdown
          title="Riders"
          icon={Bike}
          count={totalRiders}
          present={presentRiderCount}
          gradient="from-orange-500 to-rose-600"
        />
      </div>

      {/* Payroll summary */}
      {overview && (
        <div className="rounded-xl border border-gray-100 bg-white p-6 shadow-lg">
          <div className="flex items-center justify-between">
            <h3 className="flex items-center gap-2 text-lg font-semibold text-gray-900">
              <Banknote className="h-5 w-5 text-emerald-600" />
              Payroll — {overview.payroll.month}
            </h3>
            <Link
              to={`/dashboard/companies/${companyId}/salary`}
              className="text-sm font-medium text-indigo-600 hover:text-indigo-700"
            >
              Open payroll →
            </Link>
          </div>
          <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <PayrollStat label="Records" value={String(overview.payroll.count)} />
            <PayrollStat label="Total" value={formatCurrency(overview.payroll.total)} />
            <PayrollStat
              label="Paid"
              value={formatCurrency(overview.payroll.paid)}
              tone="text-emerald-600"
            />
            <PayrollStat
              label="Unpaid"
              value={formatCurrency(Math.max(0, overview.payroll.total - overview.payroll.paid))}
              tone="text-rose-600"
            />
          </div>
        </div>
      )}
    </div>
  );
}

function RoleBreakdown({
  title,
  icon: Icon,
  count,
  present,
  gradient,
}: {
  title: string;
  icon: typeof Users;
  count: number;
  present: number;
  gradient: string;
}) {
  const pct = count === 0 ? 0 : Math.round((present / count) * 100);
  return (
    <div className="rounded-xl border border-gray-100 bg-white p-6 shadow-lg">
      <div className="flex items-center gap-3">
        <div
          className={`flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br ${gradient} shadow`}
        >
          <Icon className="h-5 w-5 text-white" />
        </div>
        <div className="flex-1">
          <p className="text-sm text-gray-500">{title}</p>
          <p className="text-xl font-bold text-gray-900">{count}</p>
        </div>
        <div className="text-right">
          <p className="text-xs text-gray-500">Today</p>
          <p className="text-lg font-semibold text-emerald-600">{pct}%</p>
        </div>
      </div>
      <div className="mt-4 h-2.5 w-full rounded-full bg-gray-200">
        <div
          className={`h-2.5 rounded-full bg-gradient-to-r ${gradient} transition-all duration-500`}
          style={{ width: `${pct}%` }}
        />
      </div>
      <div className="mt-3 flex items-center gap-1 text-xs text-gray-500">
        <Clock className="h-3.5 w-3.5" /> {present} present right now
      </div>
    </div>
  );
}

function PayrollStat({
  label,
  value,
  tone,
}: {
  label: string;
  value: string;
  tone?: string;
}) {
  return (
    <div>
      <div className="text-xs uppercase tracking-wider text-gray-500">{label}</div>
      <div className={`mt-1 text-lg font-semibold tabular-nums ${tone ?? 'text-gray-900'}`}>
        {value}
      </div>
    </div>
  );
}
