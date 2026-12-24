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
import { StatCard } from '@/components/dashboard/StatCard';
import { Button } from '@/components/ui/button';
import { LoadingRows } from '@/components/ui/loading-rows';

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
        sub: `${Math.max(0, overview.active - overview.riders)} staff · ${overview.riders} riders`,
      },
      {
        title: 'Present Today',
        value: presentTotal,
        icon: UserCheck,
        sub: `${overview.today.present} present · ${overview.today.half_day} half day`,
      },
      {
        title: 'Absent / Off',
        value: absentTotal,
        icon: UserX,
        sub: `${overview.today.absent} absent · ${overview.today.on_leave} on leave`,
      },
      {
        title: 'Pending Leave Requests',
        value: overview.pending_leaves,
        icon: Plane,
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
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">HR Management Center</h1>
          <p className="text-sm text-muted-foreground">
            {new Date().toLocaleDateString(undefined, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" asChild>
            <Link to={`/dashboard/companies/${companyId}/attendance`}>
              <CalendarDays className="mr-2 h-4 w-4" /> Mark Attendance
            </Link>
          </Button>
          <Button asChild>
            <Link to={`/dashboard/companies/${companyId}/leave-requests`}>
              <Plane className="mr-2 h-4 w-4" /> Review Leaves
            </Link>
          </Button>
        </div>
      </div>

      {/* Stats */}
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        {(stats ?? []).map((s) => (
          <StatCard key={s.title} title={s.title} value={loading ? '—' : String(s.value)} icon={<s.icon />} subtitle={s.sub} />
        ))}
      </div>

      {/* Today's attendance + leave queue */}
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="overflow-hidden rounded-lg border bg-card lg:col-span-2">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b p-4 sm:p-5">
            <div>
              <h3 className="font-semibold">Today's Attendance</h3>
              <p className="text-xs text-gray-500">Snapshot for {overview?.today.date ?? ''}</p>
            </div>
            <div className="flex items-center gap-3">
              <label className="flex items-center gap-2 text-xs font-medium text-gray-600">
                Status
                <select
                  value={statusFilter}
                  onChange={(e) => setStatusFilter(e.target.value as AttendanceStatusFilter)}
                  className="h-10 rounded-md border border-input bg-card px-2.5 text-sm sm:h-8 sm:text-xs"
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
                className="tap-text text-sm font-medium text-primary hover:underline"
              >
                Open attendance →
              </Link>
            </div>
          </div>
          <div className="divide-y">
            {attendanceLoading ? (
              <div className="px-4"><LoadingRows /></div>
            ) : todayAttendance.length === 0 ? (
              <div className="p-4 text-sm text-muted-foreground sm:p-5">
                {statusFilter === 'all'
                  ? 'No attendance recorded yet today.'
                  : `No "${ATTENDANCE_STATUS_OPTIONS.find((o) => o.value === statusFilter)?.label.toLowerCase()}" entries today.`}
              </div>
            ) : (
              todayAttendance.map((a) => (
                <div key={a.id} className="flex items-center gap-4 p-4">
                  <div className="flex h-10 w-10 items-center justify-center rounded-full bg-primary/10 font-semibold text-primary">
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
                    className={`rounded-md px-2 py-0.5 text-xs font-medium capitalize ${STATUS_BADGE[a.status] ?? ''}`}
                  >
                    {a.status.replace('_', ' ')}
                  </span>
                </div>
              ))
            )}
          </div>
        </div>

        <div className="overflow-hidden rounded-lg border bg-card">
          <div className="flex items-center justify-between border-b p-4 sm:p-5">
            <h3 className="font-semibold">Pending Leave Requests</h3>
            <Link
              to={`/dashboard/companies/${companyId}/leave-requests`}
              className="tap-text text-sm font-medium text-primary hover:underline"
            >
              All →
            </Link>
          </div>
          <div className="divide-y">
            {loading ? (
              <div className="px-4"><LoadingRows /></div>
            ) : pending.length === 0 ? (
              <div className="p-4 text-sm text-muted-foreground sm:p-5">No pending leave requests.</div>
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
                      className={`rounded-md px-2 py-0.5 text-xs font-medium capitalize ${STATUS_BADGE[l.status] ?? ''}`}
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
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <RoleBreakdown
          title="Staff"
          icon={Users}
          count={totalStaff}
          present={presentStaffCount}
        />
        <RoleBreakdown
          title="Riders"
          icon={Bike}
          count={totalRiders}
          present={presentRiderCount}
        />
      </div>

      {/* Payroll summary */}
      {overview && (
        <div className="rounded-lg border bg-card p-4 sm:p-5">
          <div className="flex items-center justify-between">
            <h3 className="flex items-center gap-2 font-semibold">
              <Banknote className="h-5 w-5 text-emerald-600" />
              Payroll — {overview.payroll.month}
            </h3>
            <Link
              to={`/dashboard/companies/${companyId}/salary`}
              className="tap-text text-sm font-medium text-primary hover:underline"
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
}: {
  title: string;
  icon: typeof Users;
  count: number;
  present: number;
}) {
  const pct = count === 0 ? 0 : Math.round((present / count) * 100);
  return (
    <div className="rounded-lg border bg-card p-4 sm:p-5">
      <div className="flex items-center gap-3">
        <div className="flex h-10 w-10 items-center justify-center rounded-md bg-primary/10">
          <Icon className="h-5 w-5 text-primary" />
        </div>
        <div className="flex-1">
          <p className="text-sm text-gray-500">{title}</p>
          <p className="text-xl font-semibold tabular-nums">{count}</p>
        </div>
        <div className="text-right">
          <p className="text-xs text-gray-500">Today</p>
          <p className="text-lg font-semibold text-emerald-600">{pct}%</p>
        </div>
      </div>
      <div className="mt-4 h-2 w-full rounded-full bg-muted">
        <div
          className="h-2 rounded-full bg-emerald-500"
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
      <div className="text-xs text-muted-foreground">{label}</div>
      <div className={`mt-1 text-lg font-semibold tabular-nums ${tone ?? 'text-gray-900'}`}>
        {value}
      </div>
    </div>
  );
}
