import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Package, Coins, CalendarOff, CheckCircle2, Clock, XCircle, Banknote, HandCoins } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useAuth } from '@/contexts/AuthContext';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { MonthSummary } from '@/components/rider/MonthSummary';
import { StatCard } from '@/components/dashboard/StatCard';

interface Collection {
  id: string;
  date: string;
  total_parcels: number;
  parcel_amount: number;
  delivery_count: number;
  return_count: number;
  cash_in: number;
  fonepay_in: number;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
}

interface Leave {
  id: string;
  start_date: string;
  end_date: string;
  leave_type: string;
  status: 'pending' | 'approved' | 'rejected';
}

interface DailyCashLine {
  payment_method?: string;
  amount?: number | string;
  description?: string | null;
}

interface DailyCashRow {
  id: string;
  date: string;
  category?: string;
  amount: number;
  payment_method?: string;
  lines?: DailyCashLine[] | null;
  status: string;
}

interface SalaryRow {
  id: string;
  month: string;
  base_salary: number;
  bonus: number;
  deductions: number;
  advance_deduction?: number;
  net_amount?: number;
  status: string;
  paid_date?: string | null;
  bonus_lines?: Array<{ label: string; amount: number }> | null;
  deduction_lines?: Array<{ label: string; amount: number }> | null;
}

interface AdvanceRow {
  id: string;
  date: string;
  amount: number;
  recovered: number;
  remaining: number;
  status: string;
}

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function RiderDashboardPage() {
  const { user } = useAuth();
  const [collections, setCollections] = useState<Collection[]>([]);
  const [leaves, setLeaves] = useState<Leave[]>([]);
  const [dailyCash, setDailyCash] = useState<DailyCashRow[]>([]);
  const [salaries, setSalaries] = useState<SalaryRow[]>([]);
  const [advances, setAdvances] = useState<AdvanceRow[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const [c, l, dc, sal, adv] = await Promise.all([
          api.get('/rider/daily-collections', { params: { per_page: 10 } }),
          api.get('/rider/leave-requests', { params: { per_page: 10 } }),
          api.get('/rider/daily-cash', { params: { per_page: 50 } }).catch(() => null),
          api.get('/rider/salary-payments', { params: { per_page: 50 } }).catch(() => null),
          api.get('/rider/advance-payments', { params: { per_page: 50 } }).catch(() => null),
        ]);
        if (cancelled) return;
        setCollections(c.data?.data ?? []);
        setLeaves(l.data?.data ?? []);
        setDailyCash(dc?.data?.data ?? []);
        setSalaries(sal?.data?.data ?? []);
        setAdvances(adv?.data?.data ?? []);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  const pendingCollections = collections.filter((c) => c.status === 'pending').length;
  const approvedCollections = collections.filter((c) => c.status === 'approved').length;
  const rejectedCollections = collections.filter((c) => c.status === 'rejected').length;
  const lifetimeIn = collections
    .filter((c) => c.status === 'approved')
    .reduce((s, c) => s + Number(c.cash_in ?? 0) + Number(c.fonepay_in ?? 0), 0);

  const advancesOutstanding = advances.reduce((s, a) => s + Number(a.remaining ?? 0), 0);
  const advancesGivenTotal = advances.reduce((s, a) => s + Number(a.amount ?? 0), 0);
  const salaryPaidTotal = salaries
    .filter((s) => s.status === 'paid')
    .reduce((s, x) => s + Number(x.net_amount ?? 0), 0);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Hi {user?.name?.split(' ')[0] ?? 'Rider'}</h1>
        <p className="text-sm text-muted-foreground">
          Submit your daily collection and request leave from here.
        </p>
      </div>

      {/* What a rider opens this for, before the figures. */}
      <div className="grid grid-cols-2 gap-2 sm:flex">
        <Button asChild className="col-span-2">
          <Link to="/r/collections">
            <Coins className="mr-2 h-4 w-4" /> Submit Daily Collection
          </Link>
        </Button>
        <Button asChild variant="outline">
          <Link to="/r/parcels">
            <Package className="mr-2 h-4 w-4" /> My Parcels
          </Link>
        </Button>
        <Button asChild variant="outline">
          <Link to="/r/leaves">
            <CalendarOff className="mr-2 h-4 w-4" /> Request Leave
          </Link>
        </Button>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Pending submissions" value={String(pendingCollections)} icon={<Clock className="h-4 w-4 text-amber-500" />} />
        <StatCard title="Approved" value={String(approvedCollections)} icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Rejected" value={String(rejectedCollections)} icon={<XCircle className="h-4 w-4 text-red-500" />} />
        <StatCard title="Total handed in" value={formatCurrency(lifetimeIn)} icon={<Coins className="h-4 w-4 text-blue-500" />} />
      </div>

      <MonthSummary />

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Recent Collections</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
            </div>
          ) : collections.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No submissions yet.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay QR</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Comment</th>
                  </tr>
                </thead>
                <tbody>
                  {collections.map((c) => (
                    <tr key={c.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(c.date)}</td>
                      <td className="py-2 px-3 text-right">{c.total_parcels}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(c.cash_in ?? 0))}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(c.fonepay_in ?? 0))}</td>
                      <td className="py-2 px-3">{statusBadge(c.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{c.review_comment || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {collections.map((c) => (
                <div key={c.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{formatDate(c.date)}</p>
                      <p className="text-xs text-muted-foreground">{c.total_parcels} parcels</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">
                      {formatCurrency(Number(c.cash_in ?? 0) + Number(c.fonepay_in ?? 0))}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Cash: {formatCurrency(Number(c.cash_in ?? 0))}</span>
                    <span>Fonepay QR: {formatCurrency(Number(c.fonepay_in ?? 0))}</span>
                    <span className="flex items-center gap-1">Status: {statusBadge(c.status)}</span>
                  </div>
                  <div className="mt-2 flex items-start gap-1 border-t pt-2 text-xs text-muted-foreground">
                    <span className="shrink-0">Comment:</span>
                    <span className="break-words">{c.review_comment || '—'}</span>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Recent Leave Requests</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="h-10 rounded bg-muted animate-pulse" />
          ) : leaves.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No leave requests yet.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">From</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">To</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {leaves.map((l) => (
                    <tr key={l.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.start_date)}</td>
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.end_date)}</td>
                      <td className="py-2 px-3 capitalize">{l.leave_type}</td>
                      <td className="py-2 px-3">{statusBadge(l.status)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {leaves.map((l) => (
                <div key={l.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">
                        {formatDate(l.start_date)} – {formatDate(l.end_date)}
                      </p>
                      <p className="text-xs capitalize text-muted-foreground">{l.leave_type}</p>
                    </div>
                    <span className="shrink-0">{statusBadge(l.status)}</span>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard
          title="Salary paid"
          value={formatCurrency(salaryPaidTotal)}
          subtitle={`${salaries.length} payouts`}
          icon={<Banknote className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Advances outstanding"
          value={formatCurrency(advancesOutstanding)}
          subtitle={`${formatCurrency(advancesGivenTotal)} ever given`}
          icon={<HandCoins className={`h-4 w-4 ${advancesOutstanding > 0 ? 'text-amber-500' : 'text-muted-foreground'}`} />}
        />
        <StatCard
          title="Admin daily cash"
          value={formatCurrency(dailyCash.reduce((s, d) => s + Number(d.amount ?? 0), 0))}
          subtitle={`${dailyCash.length} entries`}
          icon={<Coins className="h-4 w-4 text-blue-500" />}
        />
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Daily Cash logged by admin</CardTitle>
        </CardHeader>
        <CardContent>
          {dailyCash.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              No daily cash entries yet.
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {dailyCash.slice(0, 10).map((d) => {
                    const lines = Array.isArray(d.lines) ? d.lines : [];
                    const showBreakdown = lines.length > 1 || d.payment_method === 'mixed';
                    return (
                      <tr key={d.id} className="border-b last:border-0">
                        <td className="py-2 px-3 text-muted-foreground">{formatDate(d.date)}</td>
                        <td className="py-2 px-3 capitalize">{d.category ?? '—'}</td>
                        <td className="py-2 px-3 text-muted-foreground">
                          {showBreakdown ? (
                            <div className="space-y-0.5">
                              {lines.map((l, i) => (
                                <div key={i} className="text-xs">
                                  <span className="capitalize">{(l.payment_method ?? '—').replace(/_/g, ' ')}</span>
                                  <span className="ml-2 tabular-nums">
                                    {formatCurrency(Number(l.amount ?? 0))}
                                  </span>
                                </div>
                              ))}
                            </div>
                          ) : (
                            <span className="capitalize">
                              {(d.payment_method ?? '—').replace(/_/g, ' ')}
                            </span>
                          )}
                        </td>
                        <td className="py-2 px-3 text-right tabular-nums font-semibold">
                          {formatCurrency(Number(d.amount ?? 0))}
                        </td>
                        <td className="py-2 px-3">{statusBadge(d.status)}</td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {dailyCash.slice(0, 10).map((d) => {
                const lines = Array.isArray(d.lines) ? d.lines : [];
                const showBreakdown = lines.length > 1 || d.payment_method === 'mixed';
                return (
                  <div key={d.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{formatDate(d.date)}</p>
                        <p className="text-xs capitalize text-muted-foreground">{d.category ?? '—'}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(Number(d.amount ?? 0))}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="flex items-center gap-1">Status: {statusBadge(d.status)}</span>
                    </div>
                    <div className="mt-2 border-t pt-2 text-xs text-muted-foreground">
                      <span className="font-medium">Method: </span>
                      {showBreakdown ? (
                        <div className="mt-0.5 space-y-0.5">
                          {lines.map((l, i) => (
                            <div key={i}>
                              <span className="capitalize">{(l.payment_method ?? '—').replace(/_/g, ' ')}</span>
                              <span className="ml-2 tabular-nums">
                                {formatCurrency(Number(l.amount ?? 0))}
                              </span>
                            </div>
                          ))}
                        </div>
                      ) : (
                        <span className="capitalize">
                          {(d.payment_method ?? '—').replace(/_/g, ' ')}
                        </span>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Salary Payments</CardTitle>
        </CardHeader>
        <CardContent>
          {salaries.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              No salary payments recorded yet.
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Month</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Gross</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Bonus</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Deductions</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Paid</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {salaries.slice(0, 10).map((s) => {
                    const net = Number(s.net_amount ?? (Number(s.base_salary) + Number(s.bonus) - Number(s.deductions) - Number(s.advance_deduction ?? 0)));
                    return (
                      <tr key={s.id} className="border-b last:border-0">
                        <td className="py-2 px-3 font-medium">{s.month}</td>
                        <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(s.base_salary ?? 0))}</td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          <div className="text-emerald-700">{formatCurrency(Number(s.bonus ?? 0))}</div>
                          {Array.isArray(s.bonus_lines) && s.bonus_lines.length > 0 && (
                            <div className="text-[10px] text-muted-foreground">
                              {s.bonus_lines.map((l) => `${l.label} ${formatCurrency(Number(l.amount))}`).join(' · ')}
                            </div>
                          )}
                        </td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          <div className="text-red-700">{formatCurrency(Number(s.deductions ?? 0))}</div>
                          {Array.isArray(s.deduction_lines) && s.deduction_lines.length > 0 && (
                            <div className="text-[10px] text-muted-foreground">
                              {s.deduction_lines.map((l) => `${l.label} ${formatCurrency(Number(l.amount))}`).join(' · ')}
                            </div>
                          )}
                        </td>
                        <td className="py-2 px-3 text-right tabular-nums font-semibold">
                          {formatCurrency(net)}
                        </td>
                        <td className="py-2 px-3 text-muted-foreground">
                          {s.paid_date ? formatDate(s.paid_date) : '—'}
                        </td>
                        <td className="py-2 px-3">
                          <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {salaries.slice(0, 10).map((s) => {
                const net = Number(s.net_amount ?? (Number(s.base_salary) + Number(s.bonus) - Number(s.deductions) - Number(s.advance_deduction ?? 0)));
                return (
                  <div key={s.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{s.month}</p>
                        <p className="text-xs text-muted-foreground">
                          Paid: {s.paid_date ? formatDate(s.paid_date) : '—'}
                        </p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(net)}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Gross: <span className="tabular-nums">{formatCurrency(Number(s.base_salary ?? 0))}</span></span>
                      <span className="text-emerald-700">Bonus: <span className="tabular-nums">{formatCurrency(Number(s.bonus ?? 0))}</span></span>
                      <span className="text-red-700">Deductions: <span className="tabular-nums">{formatCurrency(Number(s.deductions ?? 0))}</span></span>
                    </div>
                    {Array.isArray(s.bonus_lines) && s.bonus_lines.length > 0 && (
                      <div className="mt-1 text-[10px] text-muted-foreground">
                        Bonus: {s.bonus_lines.map((l) => `${l.label} ${formatCurrency(Number(l.amount))}`).join(' · ')}
                      </div>
                    )}
                    {Array.isArray(s.deduction_lines) && s.deduction_lines.length > 0 && (
                      <div className="mt-1 text-[10px] text-muted-foreground">
                        Deductions: {s.deduction_lines.map((l) => `${l.label} ${formatCurrency(Number(l.amount))}`).join(' · ')}
                      </div>
                    )}
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                    </div>
                  </div>
                );
              })}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Advances</CardTitle>
        </CardHeader>
        <CardContent>
          {advances.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              No advances on your account.
            </p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Recovered</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Outstanding</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {advances.slice(0, 10).map((a) => (
                    <tr key={a.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(a.date)}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(a.amount ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-emerald-700">
                        {formatCurrency(Number(a.recovered ?? 0))}
                      </td>
                      <td className={`py-2 px-3 text-right tabular-nums ${Number(a.remaining ?? 0) > 0 ? 'text-amber-700 font-semibold' : 'text-muted-foreground'}`}>
                        {formatCurrency(Number(a.remaining ?? 0))}
                      </td>
                      <td className="py-2 px-3">
                        <Badge variant={a.status === 'recovered' ? 'default' : a.status === 'partial' ? 'secondary' : 'destructive'}>
                          {a.status}
                        </Badge>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {advances.slice(0, 10).map((a) => (
                <div key={a.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{formatDate(a.date)}</p>
                      <p className="text-xs text-muted-foreground">
                        Amount: <span className="tabular-nums">{formatCurrency(Number(a.amount ?? 0))}</span>
                      </p>
                    </div>
                    <p className={`shrink-0 text-right font-semibold tabular-nums ${Number(a.remaining ?? 0) > 0 ? 'text-amber-700' : 'text-muted-foreground'}`}>
                      {formatCurrency(Number(a.remaining ?? 0))}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className="text-emerald-700">Recovered: <span className="tabular-nums">{formatCurrency(Number(a.recovered ?? 0))}</span></span>
                    <span>Outstanding: <span className="tabular-nums">{formatCurrency(Number(a.remaining ?? 0))}</span></span>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <Badge variant={a.status === 'recovered' ? 'default' : a.status === 'partial' ? 'secondary' : 'destructive'}>
                      {a.status}
                    </Badge>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
