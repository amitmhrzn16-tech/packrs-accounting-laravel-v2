import { useEffect, useMemo, useState } from 'react';
import { Coins, TrendingDown, Banknote, HandCoins, MessageSquareWarning, CalendarCheck } from 'lucide-react';
import { useAuth } from '@/contexts/AuthContext';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Badge } from '@/components/ui/badge';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Staff {
  id: number | string;
  name: string;
}

interface Props {
  companyId: string | undefined;
  staff: Staff | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

export function StaffActivityDialog({ companyId, staff, open, onOpenChange }: Props) {
  const { user } = useAuth();
  const isAdmin = user?.role === 'super_admin' || user?.role === 'company_admin';
  const [loading, setLoading] = useState(false);
  const [dailyCash, setDailyCash] = useState<any[]>([]);
  const [expenses, setExpenses] = useState<any[]>([]);
  const [salaries, setSalaries] = useState<any[]>([]);
  const [advances, setAdvances] = useState<any[]>([]);
  const [complaints, setComplaints] = useState<any[]>([]);
  const [attendance, setAttendance] = useState<any[]>([]);

  useEffect(() => {
    if (!open || !companyId || !staff) return;
    let cancelled = false;
    setLoading(true);
    (async () => {
      try {
        const [dc, ex, sal, adv, comp, att] = await Promise.all([
          fetchAllPages<any>(`/companies/${companyId}/daily-cash`, { staff_id: String(staff.id) }).catch(() => [] as any[]),
          fetchAllPages<any>(`/companies/${companyId}/transactions`, { type: 'expense', staff_id: String(staff.id) }).catch(() => [] as any[]),
          fetchAllPages<any>(`/companies/${companyId}/salary-payments`, { staff_id: String(staff.id) }).catch(() => [] as any[]),
          fetchAllPages<any>(`/companies/${companyId}/advance-payments`, { staff_id: String(staff.id) }).catch(() => [] as any[]),
          isAdmin
            ? fetchAllPages<any>(`/companies/${companyId}/complaints`, { staff_id: String(staff.id) }).catch(() => [] as any[])
            : Promise.resolve([] as any[]),
          fetchAllPages<any>(`/companies/${companyId}/attendance`, { staff_id: String(staff.id) }).catch(() => [] as any[]),
        ]);
        if (cancelled) return;
        setDailyCash(dc);
        setExpenses(ex);
        setSalaries(sal);
        setAdvances(adv);
        setComplaints(comp);
        setAttendance(att);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [open, companyId, staff, isAdmin]);

  const totals = useMemo(() => {
    const dailyCashTotal = dailyCash.reduce((s, r) => s + Number(r.amount ?? 0), 0);
    const expenseTotal = expenses.reduce((s, r) => s + Number(r.amount ?? 0), 0);
    const salaryTotal = salaries.reduce((s, r) => s + Number(r.net_amount ?? r.net_salary ?? 0), 0);
    const advanceGiven = advances.reduce((s, r) => s + Number(r.amount ?? 0), 0);
    const advanceOutstanding = advances.reduce((s, r) => s + Number(r.remaining ?? 0), 0);
    const openComplaints = complaints.filter((c) => c.status === 'open').length;
    const monthKey = new Date().toISOString().slice(0, 7);
    const attMonth = attendance.filter((a) => (a.date ?? '').startsWith(monthKey));
    const present = attMonth.filter((a) => a.status === 'present').length;
    const absent = attMonth.filter((a) => a.status === 'absent').length;
    const paidDays = attMonth.reduce((s, a) => s + Number(a.paid_factor ?? 0), 0);
    return {
      dailyCashTotal, expenseTotal, salaryTotal, advanceGiven, advanceOutstanding, openComplaints,
      attendancePresent: present, attendanceAbsent: absent, attendancePaidDays: paidDays,
    };
  }, [dailyCash, expenses, salaries, advances, complaints, attendance]);

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Activity — {staff?.name ?? ''}</DialogTitle>
        </DialogHeader>

        {loading ? (
          <div className="space-y-2">
            {[1, 2, 3, 4].map((i) => (
              <div key={i} className="h-10 rounded bg-muted animate-pulse" />
            ))}
          </div>
        ) : (
          <div className="space-y-6">
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              <StatCard
                title="Daily Cash"
                value={formatCurrency(totals.dailyCashTotal)}
                subtitle={`${dailyCash.length} entries`}
                icon={<Coins className="h-4 w-4 text-blue-500" />}
              />
              <StatCard
                title="Expenses"
                value={formatCurrency(totals.expenseTotal)}
                subtitle={`${expenses.length} entries`}
                icon={<TrendingDown className="h-4 w-4 text-red-500" />}
              />
              <StatCard
                title="Salary Paid"
                value={formatCurrency(totals.salaryTotal)}
                subtitle={`${salaries.length} payouts`}
                icon={<Banknote className="h-4 w-4 text-emerald-500" />}
              />
              <StatCard
                title="Advances"
                value={formatCurrency(totals.advanceGiven)}
                subtitle={`${formatCurrency(totals.advanceOutstanding)} outstanding`}
                icon={<HandCoins className={`h-4 w-4 ${totals.advanceOutstanding > 0 ? 'text-amber-500' : 'text-muted-foreground'}`} />}
              />
              {isAdmin && (
                <StatCard
                  title="Complaints"
                  value={String(complaints.length)}
                  subtitle={totals.openComplaints > 0 ? `${totals.openComplaints} open` : 'all addressed'}
                  icon={<MessageSquareWarning className={`h-4 w-4 ${totals.openComplaints > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
                />
              )}
              <StatCard
                title="Attendance (month)"
                value={`${totals.attendancePresent}P / ${totals.attendanceAbsent}A`}
                subtitle={`${totals.attendancePaidDays.toFixed(2)} paid days`}
                icon={<CalendarCheck className="h-4 w-4 text-blue-500" />}
              />
            </div>

            <Section title="Daily Cash" rows={dailyCash} cols={[
              { label: 'Date', render: (r) => formatDate(r.date) },
              { label: 'Category', render: (r) => r.category ?? '—' },
              { label: 'Method', render: (r) => {
                const lines = Array.isArray(r.lines) ? r.lines : [];
                if (lines.length > 1 || r.payment_method === 'mixed') {
                  return (
                    <div className="space-y-0.5">
                      {lines.map((l: any, i: number) => (
                        <div key={i} className="text-[11px]">
                          <span className="capitalize">{String(l.payment_method ?? '—').replace(/_/g, ' ')}</span>
                          <span className="ml-1.5 tabular-nums text-muted-foreground">
                            {formatCurrency(Number(l.amount ?? 0))}
                          </span>
                        </div>
                      ))}
                    </div>
                  );
                }
                return <span className="capitalize">{String(r.payment_method ?? '—').replace(/_/g, ' ')}</span>;
              } },
              { label: 'Amount', align: 'right', render: (r) => formatCurrency(Number(r.amount ?? 0)) },
              { label: 'Status', render: (r) => <Badge variant={r.status === 'approved' ? 'default' : r.status === 'rejected' ? 'destructive' : 'secondary'}>{r.status}</Badge> },
            ]} />

            <Section title="Expenses" rows={expenses} cols={[
              { label: 'Date', render: (r) => formatDate(r.date) },
              { label: 'Particulars', render: (r) => r.particulars ?? '—' },
              { label: 'Method', render: (r) => r.payment_method ?? '—' },
              { label: 'Amount', align: 'right', render: (r) => formatCurrency(Number(r.amount ?? 0)) },
            ]} />

            <Section title="Salary Payments" rows={salaries} cols={[
              { label: 'Month', render: (r) => r.month ?? '—' },
              { label: 'Net', align: 'right', render: (r) => formatCurrency(Number(r.net_amount ?? r.net_salary ?? 0)) },
              { label: 'Status', render: (r) => <Badge variant={r.status === 'paid' ? 'default' : 'secondary'}>{r.status}</Badge> },
              { label: 'Paid', render: (r) => r.paid_date ? formatDate(r.paid_date) : '—' },
            ]} />

            <Section title="Attendance" rows={attendance} cols={[
              { label: 'Date', render: (r) => formatDate(r.date) },
              { label: 'Status', render: (r) => <Badge variant={r.status === 'present' ? 'default' : r.status === 'absent' ? 'destructive' : 'secondary'} className="capitalize">{String(r.status ?? '').replace(/_/g, ' ')}</Badge> },
              { label: 'Hours', align: 'right', render: (r) => r.hours != null ? Number(r.hours).toFixed(2) : '—' },
              { label: 'Paid', align: 'right', render: (r) => r.paid_factor != null ? Number(r.paid_factor).toFixed(2) : '—' },
              { label: 'Notes', render: (r) => r.notes ?? '—' },
            ]} />

            <Section title="Advances" rows={advances} cols={[
              { label: 'Date', render: (r) => formatDate(r.date) },
              { label: 'Amount', align: 'right', render: (r) => formatCurrency(Number(r.amount ?? 0)) },
              { label: 'Recovered', align: 'right', render: (r) => formatCurrency(Number(r.recovered ?? 0)) },
              { label: 'Outstanding', align: 'right', render: (r) => formatCurrency(Number(r.remaining ?? 0)) },
              { label: 'Status', render: (r) => <Badge variant={r.status === 'recovered' ? 'default' : r.status === 'partial' ? 'secondary' : 'destructive'}>{r.status}</Badge> },
            ]} />

            {isAdmin && (
              <Section title="Complaints" rows={complaints} cols={[
                { label: 'Date', render: (r) => formatDate(r.created_at) },
                { label: 'Subject', render: (r) => r.subject ?? '—' },
                { label: 'Category', render: (r) => <span className="capitalize">{r.category ?? '—'}</span> },
                { label: 'Priority', render: (r) => (
                  <Badge variant={r.priority === 'high' ? 'destructive' : r.priority === 'low' ? 'outline' : 'secondary'}>
                    {r.priority}
                  </Badge>
                ) },
                { label: 'Status', render: (r) => (
                  <Badge variant={r.status === 'resolved' ? 'default' : r.status === 'dismissed' ? 'destructive' : r.status === 'acknowledged' ? 'secondary' : 'outline'}>
                    {r.status}
                  </Badge>
                ) },
              ]} />
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

interface Col {
  label: string;
  align?: 'left' | 'right';
  render: (r: any) => React.ReactNode;
}

function Section({ title, rows, cols }: { title: string; rows: any[]; cols: Col[] }) {
  return (
    <div className="space-y-2">
      <h3 className="text-sm font-semibold">
        {title} <span className="text-muted-foreground font-normal">({rows.length})</span>
      </h3>
      {rows.length === 0 ? (
        <p className="text-xs text-muted-foreground">No {title.toLowerCase()} entries.</p>
      ) : (
        <>
          <div className="overflow-x-auto rounded-md border hidden sm:block">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b bg-muted/40">
                  {cols.map((c) => (
                    <th
                      key={c.label}
                      className={`py-1.5 px-2 font-semibold text-muted-foreground ${c.align === 'right' ? 'text-right' : 'text-left'}`}
                    >
                      {c.label}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.slice(0, 10).map((r, i) => (
                  <tr key={r.id ?? i} className="border-b last:border-0">
                    {cols.map((c) => (
                      <td
                        key={c.label}
                        className={`py-1.5 px-2 ${c.align === 'right' ? 'text-right tabular-nums' : ''}`}
                      >
                        {c.render(r)}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="space-y-3 sm:hidden">
            {rows.slice(0, 10).map((r, i) => {
              const primaryCol = cols[0];
              const amountCol = cols.find((c) => c.align === 'right');
              const restCols = cols.filter((c) => c !== primaryCol && c !== amountCol);
              return (
                <div key={r.id ?? i} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium text-xs">{primaryCol.render(r)}</p>
                    </div>
                    {amountCol && (
                      <p className="shrink-0 text-right font-semibold tabular-nums text-xs">{amountCol.render(r)}</p>
                    )}
                  </div>
                  {restCols.length > 0 && (
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      {restCols.map((c) => (
                        <span key={c.label} className="flex items-center gap-1">
                          <span>{c.label}:</span>
                          <span className="text-foreground">{c.render(r)}</span>
                        </span>
                      ))}
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        </>
      )}
      {rows.length > 10 && (
        <p className="text-xs text-muted-foreground">Showing 10 of {rows.length}.</p>
      )}
    </div>
  );
}
