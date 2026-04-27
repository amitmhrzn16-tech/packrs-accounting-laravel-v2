import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Users, UserCheck, CalendarCheck, CalendarX, Clock, Banknote, AlertCircle, ArrowRight } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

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

interface PendingLeave {
  id: string;
  staff?: { id: string; name: string };
  start_date: string;
  end_date: string;
  is_half_day?: boolean;
  half_day_period?: string | null;
  leave_type: string;
  reason?: string | null;
  days_count?: number;
}

export default function HrDashboardPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [overview, setOverview] = useState<Overview | null>(null);
  const [pending, setPending] = useState<PendingLeave[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        const [ov, pl] = await Promise.all([
          api.get(`/companies/${companyId}/hr/overview`),
          api.get(`/companies/${companyId}/leave-requests`, { params: { status: 'pending', per_page: 10 } }),
        ]);
        if (cancelled) return;
        setOverview(ov.data);
        setPending(pl.data?.data ?? []);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold tracking-tight">HR Dashboard</h1>
        <p className="text-sm text-gray-500">Headcount, attendance, leaves, and payroll at a glance.</p>
      </div>

      {loading && <div className="text-sm text-gray-500">Loading...</div>}

      {overview && (
        <>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
            <StatCard
              title="Total Staff"
              value={String(overview.headcount)}
              icon={<Users className="h-5 w-5" />}
              breakdown={[
                { label: 'Active', value: String(overview.active), tone: 'positive' },
                { label: 'Riders', value: String(overview.riders) },
                { label: 'Inactive', value: String(overview.headcount - overview.active), tone: 'neutral' },
              ]}
            />
            <StatCard
              title={`Attendance — ${overview.today.date}`}
              value={`${overview.today.present + overview.today.half_day} / ${overview.active}`}
              icon={<CalendarCheck className="h-5 w-5" />}
              subtitle="Marked today"
              breakdown={[
                { label: 'Present', value: String(overview.today.present), tone: 'positive' },
                { label: 'Half day', value: String(overview.today.half_day), tone: 'neutral' },
                { label: 'On leave', value: String(overview.today.on_leave), tone: 'neutral' },
                { label: 'Absent', value: String(overview.today.absent), tone: 'negative' },
                { label: 'Unmarked', value: String(overview.today.unmarked), tone: 'neutral' },
              ]}
            />
            <StatCard
              title="Pending Leave Requests"
              value={String(overview.pending_leaves)}
              icon={<AlertCircle className="h-5 w-5" />}
              subtitle={overview.pending_leaves > 0 ? 'Action needed' : 'All clear'}
            />
            <StatCard
              title={`Payroll — ${overview.payroll.month}`}
              value={formatCurrency(overview.payroll.total)}
              icon={<Banknote className="h-5 w-5" />}
              breakdown={[
                { label: 'Records', value: String(overview.payroll.count) },
                { label: 'Paid', value: formatCurrency(overview.payroll.paid), tone: 'positive' },
                {
                  label: 'Unpaid',
                  value: formatCurrency(Math.max(0, overview.payroll.total - overview.payroll.paid)),
                  tone: 'negative',
                },
              ]}
            />
          </div>

          <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card className="p-5">
              <div className="flex items-center justify-between">
                <h2 className="text-base font-semibold">Quick links</h2>
              </div>
              <div className="mt-3 space-y-2">
                <QuickLink to={`/dashboard/companies/${companyId}/staff`} icon={<UserCheck className="h-4 w-4" />} label="Staff & Riders" />
                <QuickLink to={`/dashboard/companies/${companyId}/attendance`} icon={<CalendarCheck className="h-4 w-4" />} label="Mark attendance" />
                <QuickLink to={`/dashboard/companies/${companyId}/leave-requests`} icon={<Clock className="h-4 w-4" />} label="Leave requests" />
                <QuickLink to={`/dashboard/companies/${companyId}/salary`} icon={<Banknote className="h-4 w-4" />} label="Salary payments" />
                <QuickLink to={`/dashboard/companies/${companyId}/hr-reports`} icon={<CalendarX className="h-4 w-4" />} label="HR reports" />
              </div>
            </Card>

            <Card className="p-5 lg:col-span-2">
              <div className="flex items-center justify-between">
                <h2 className="text-base font-semibold">Pending leave requests</h2>
                <Link to={`/dashboard/companies/${companyId}/leave-requests`} className="text-sm text-blue-600 hover:underline">
                  View all
                </Link>
              </div>
              {pending.length === 0 ? (
                <p className="mt-3 text-sm text-gray-500">No pending leave requests.</p>
              ) : (
                <div className="mt-3 overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="text-left text-xs uppercase text-gray-500">
                      <tr>
                        <th className="py-2">Staff</th>
                        <th className="py-2">From</th>
                        <th className="py-2">To</th>
                        <th className="py-2">Type</th>
                        <th className="py-2">Days</th>
                      </tr>
                    </thead>
                    <tbody>
                      {pending.map((l) => (
                        <tr key={l.id} className="border-t">
                          <td className="py-2 font-medium">{l.staff?.name ?? '—'}</td>
                          <td className="py-2">{l.start_date}</td>
                          <td className="py-2">{l.end_date}</td>
                          <td className="py-2 capitalize">
                            {l.leave_type}
                            {l.is_half_day && (
                              <Badge variant="outline" className="ml-2">
                                ½ {l.half_day_period === 'second_half' ? 'PM' : 'AM'}
                              </Badge>
                            )}
                          </td>
                          <td className="py-2">{l.days_count ?? '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Card>
          </div>
        </>
      )}
    </div>
  );
}

function QuickLink({ to, icon, label }: { to: string; icon: React.ReactNode; label: string }) {
  return (
    <Link to={to}>
      <Button variant="outline" className="w-full justify-between">
        <span className="flex items-center gap-2 text-sm">
          {icon}
          {label}
        </span>
        <ArrowRight className="h-4 w-4 opacity-50" />
      </Button>
    </Link>
  );
}
