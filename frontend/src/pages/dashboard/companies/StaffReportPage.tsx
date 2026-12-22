import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Trophy,
  Bike,
  Users,
  CalendarX,
  ArrowLeftRight,
  CheckCircle2,
  XCircle,
  Clock,
  Coins,
  HandCoins,
  TrendingUp,
} from 'lucide-react';
import api, { fetchAllPages } from '@/lib/api';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { StatCard } from '@/components/dashboard/StatCard';

interface Staff {
  id: string;
  name: string;
  position?: string;
  is_active?: boolean;
  status?: string;
}

interface DailyCollection {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string };
  date: string;
  total_parcels: number;
  delivery_count: number;
  return_count: number;
  cash_in: number;
  fonepay_in: number;
  status: string;
}

interface DailyCashRow {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string };
  staff_name?: string;
  date: string;
  category?: string;
  payment_method?: string;
  amount: number;
  lines?: Array<{ payment_method?: string; category?: string; amount: number }>;
  status: string;
}

interface Advance {
  id: string;
  staff_id: string;
  staff_name?: string;
  amount: number;
  recovered: number;
  remaining: number;
  date: string;
  status: string;
}

interface Transaction {
  id: string;
  type: 'income' | 'expense';
  amount: number;
  date: string;
  payment_method?: string;
  status?: string;
  source?: string;
  staff_id?: string | null;
  staff?: { id: string; name: string } | null;
}

interface ContraEntry {
  id: string;
  date: string;
  from_method?: string;
  to_method?: string;
  amount: number;
}

const today = () => new Date().toISOString().split('T')[0];
const firstOfMonth = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
};

function dayOf(s: string | undefined | null): string {
  return String(s ?? '').slice(0, 10);
}

function inRange(d: string, start: string, end: string): boolean {
  const day = dayOf(d);
  return (!start || day >= start) && (!end || day <= end);
}

/** Net takes off approved expenses only; pending ones are shown beside them. */
interface RiderPerf {
  earnings: number;
  expenses: number;
  expensesPending: number;
  salary: number;
  net: number;
  delivered: number;
}

// Fallback for legacy/non-payment-method keys (transfer sources, etc.) and
// before the live payment-method list has loaded.
function fallbackMethodLabel(m: string): string {
  if (!m) return '—';
  if (m === 'rider_collection') return 'Rider collection';
  if (m === 'vendor_cashout') return 'Vendor (COD cashout)';
  return m.charAt(0).toUpperCase() + m.slice(1).replace(/_/g, ' ');
}

export default function StaffReportPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { methods: paymentMethods } = usePaymentMethods(companyId);
  const methodLabelMap = useMemo(
    () => Object.fromEntries(paymentMethods.map((m) => [m.key, m.label])),
    [paymentMethods],
  );
  // Live Settings label first, then the legacy fallback.
  const methodLabel = (m: string) => methodLabelMap[m] ?? fallbackMethodLabel(m);
  const [range, setRange] = useState({ start: firstOfMonth(), end: today() });
  const [loading, setLoading] = useState(true);
  const [staff, setStaff] = useState<Staff[]>([]);
  const [collections, setCollections] = useState<DailyCollection[]>([]);
  const [dailyCash, setDailyCash] = useState<DailyCashRow[]>([]);
  const [advances, setAdvances] = useState<Advance[]>([]);
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [contra, setContra] = useState<ContraEntry[]>([]);
  const [missedDate, setMissedDate] = useState(today());
  // Per-rider earnings/expenses/salary/net from the HR rider-performance
  // endpoint (the authoritative calc, incl. period-overlap salary matching).
  // Range-reactive because the endpoint scopes server-side. Degrades quietly
  // to {} if HR isn't enabled / the caller lacks the permission.
  const [riderPerf, setRiderPerf] = useState<
    Record<string, RiderPerf>
  >({});
  const [riderRate, setRiderRate] = useState<number | null>(null);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      try {
        setLoading(true);
        const [s, dc, dcash, adv, tx, ct] = await Promise.all([
          fetchAllPages<Staff>(`/companies/${companyId}/staff/options`),
          fetchAllPages<DailyCollection>(`/companies/${companyId}/daily-collections`).catch(() => [] as DailyCollection[]),
          fetchAllPages<DailyCashRow>(`/companies/${companyId}/daily-cash`).catch(() => [] as DailyCashRow[]),
          fetchAllPages<Advance>(`/companies/${companyId}/advance-payments`).catch(() => [] as Advance[]),
          fetchAllPages<Transaction>(`/companies/${companyId}/transactions`).catch(() => [] as Transaction[]),
          fetchAllPages<ContraEntry>(`/companies/${companyId}/contra-entries`).catch(() => [] as ContraEntry[]),
        ]);
        if (cancelled) return;
        setStaff(s);
        setCollections(dc);
        setDailyCash(dcash);
        setAdvances(adv);
        setTransactions(tx);
        setContra(ct);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/hr/rider-performance`, {
          params: { start_date: range.start, end_date: range.end },
        });
        if (cancelled) return;
        const map: Record<string, RiderPerf> = {};
        for (const row of res.data?.data ?? []) {
          map[String(row.staff_id)] = {
            earnings: Number(row.earnings ?? 0),
            expenses: Number(row.expenses ?? 0),
            expensesPending: Number(row.expenses_pending ?? 0),
            salary: Number(row.salary ?? 0),
            net: Number(row.net ?? 0),
            delivered: Number(row.delivered ?? 0),
          };
        }
        setRiderPerf(map);
        setRiderRate(res.data?.rate != null ? Number(res.data.rate) : null);
      } catch {
        if (!cancelled) {
          setRiderPerf({});
          setRiderRate(null);
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, range.start, range.end]);

  const activeStaff = useMemo(
    () => staff.filter((s) => (s as any).is_active !== false && s.status !== 'inactive'),
    [staff],
  );
  const riders = useMemo(
    () => activeStaff.filter((s) => (s.position ?? '').toLowerCase().includes('rider')),
    [activeStaff],
  );
  const nonRiders = useMemo(
    () => activeStaff.filter((s) => !(s.position ?? '').toLowerCase().includes('rider')),
    [activeStaff],
  );

  // ─── Rider performance ─────────────────────────────────────────────
  const riderRows = useMemo(() => {
    const map = new Map<string, {
      staff: Staff;
      submissions: number;
      parcels: number;
      delivered: number;
      returned: number;
      cashIn: number;
      fonepayIn: number;
      pending: number;
      approved: number;
      rejected: number;
    }>();
    for (const r of riders) {
      map.set(r.id, {
        staff: r,
        submissions: 0,
        parcels: 0,
        delivered: 0,
        returned: 0,
        cashIn: 0,
        fonepayIn: 0,
        pending: 0,
        approved: 0,
        rejected: 0,
      });
    }
    for (const c of collections) {
      if (!inRange(c.date, range.start, range.end)) continue;
      const sid = String(c.staff_id);
      const slot = map.get(sid);
      if (!slot) continue;
      slot.submissions += 1;
      slot.parcels += Number(c.total_parcels ?? 0);
      slot.delivered += Number(c.delivery_count ?? 0);
      slot.returned += Number(c.return_count ?? 0);
      slot.cashIn += Number(c.cash_in ?? 0);
      slot.fonepayIn += Number(c.fonepay_in ?? 0);
      if (c.status === 'approved') slot.approved += 1;
      else if (c.status === 'rejected') slot.rejected += 1;
      else slot.pending += 1;
    }
    return Array.from(map.values())
      .map((r) => ({ ...r, totalIn: r.cashIn + r.fonepayIn }))
      .sort((a, b) => b.totalIn - a.totalIn || b.delivered - a.delivered);
  }, [riders, collections, range]);

  // Advances per staff — given within range, and total still outstanding.
  const advancesByStaff = useMemo(() => {
    const map = new Map<string, { given: number; outstanding: number }>();
    for (const a of advances) {
      const sid = String(a.staff_id);
      const slot = map.get(sid) ?? { given: 0, outstanding: 0 };
      if (inRange(a.date, range.start, range.end)) slot.given += Number(a.amount ?? 0);
      slot.outstanding += Number(a.remaining ?? 0);
      map.set(sid, slot);
    }
    return map;
  }, [advances, range]);

  // ─── Staff (non-rider) performance ───────────────────────────────
  const staffPerf = useMemo(() => {
    const map = new Map<string, {
      staff: Staff;
      dailyCashAmount: number;
      dailyCashCount: number;
      expensesAmount: number;
      expensesCount: number;
      advancesGiven: number;
      advancesOutstanding: number;
    }>();
    for (const s of activeStaff) {
      map.set(s.id, {
        staff: s,
        dailyCashAmount: 0,
        dailyCashCount: 0,
        expensesAmount: 0,
        expensesCount: 0,
        advancesGiven: 0,
        advancesOutstanding: 0,
      });
    }
    for (const d of dailyCash) {
      if (!inRange(d.date, range.start, range.end)) continue;
      const slot = map.get(String(d.staff_id));
      if (!slot) continue;
      slot.dailyCashCount += 1;
      slot.dailyCashAmount += Number(d.amount ?? 0);
    }
    for (const t of transactions) {
      if (t.type !== 'expense') continue;
      if (!inRange(t.date, range.start, range.end)) continue;
      const sid = t.staff_id ? String(t.staff_id) : null;
      if (!sid) continue;
      const slot = map.get(sid);
      if (!slot) continue;
      slot.expensesCount += 1;
      slot.expensesAmount += Number(t.amount ?? 0);
    }
    for (const a of advances) {
      const sid = String(a.staff_id);
      const slot = map.get(sid);
      if (!slot) continue;
      if (inRange(a.date, range.start, range.end)) {
        slot.advancesGiven += Number(a.amount ?? 0);
      }
      slot.advancesOutstanding += Number(a.remaining ?? 0);
    }
    return Array.from(map.values())
      .filter((x) => !(x.staff.position ?? '').toLowerCase().includes('rider'))
      .sort((a, b) => b.dailyCashAmount + b.expensesAmount - (a.dailyCashAmount + a.expensesAmount));
  }, [activeStaff, dailyCash, transactions, advances, range]);

  // ─── Missed submissions on a date ─────────────────────────────────
  // A rider counts as having submitted if either path produced an entry
  // for that day: their own portal submission (daily_collections) OR an
  // admin-recorded DailyCash row tagged to them.
  const missedRiders = useMemo(() => {
    const submitted = new Set<string>();
    for (const c of collections) {
      if (dayOf(c.date) === missedDate) submitted.add(String(c.staff_id));
    }
    for (const d of dailyCash) {
      if (dayOf(d.date) === missedDate) submitted.add(String(d.staff_id));
    }
    return riders.filter((r) => !submitted.has(r.id));
  }, [collections, dailyCash, riders, missedDate]);

  // ─── Daily cash by category — with method breakdown ──────────────
  const dailyCashByCategory = useMemo(() => {
    const cats = new Map<string, { count: number; total: number; byMethod: Record<string, number> }>();
    for (const d of dailyCash) {
      if (!inRange(d.date, range.start, range.end)) continue;
      const lines = Array.isArray(d.lines) && d.lines.length > 0
        ? d.lines
        : [{ payment_method: d.payment_method, category: d.category, amount: d.amount }];
      for (const l of lines) {
        const cat = String(l.category ?? d.category ?? 'uncategorised');
        const slot = cats.get(cat) ?? { count: 0, total: 0, byMethod: {} };
        slot.count += 1;
        slot.total += Number(l.amount ?? 0);
        const m = String(l.payment_method ?? 'other');
        slot.byMethod[m] = (slot.byMethod[m] ?? 0) + Number(l.amount ?? 0);
        cats.set(cat, slot);
      }
    }
    const grand = Array.from(cats.values()).reduce((s, c) => s + c.total, 0);
    return Array.from(cats.entries())
      .map(([category, v]) => ({
        category,
        ...v,
        share: grand ? v.total / grand : 0,
      }))
      .sort((a, b) => b.total - a.total);
  }, [dailyCash, range]);

  const allCategoryMethods = useMemo(() => {
    const set = new Set<string>();
    for (const c of dailyCashByCategory) Object.keys(c.byMethod).forEach((m) => set.add(m));
    return Array.from(set).sort();
  }, [dailyCashByCategory]);

  // ─── Approved / rejected transactions ────────────────────────────
  const txStats = useMemo(() => {
    const stats = {
      approved: { count: 0, income: 0, expense: 0 },
      pending: { count: 0, income: 0, expense: 0 },
      rejected: { count: 0, income: 0, expense: 0 },
    };
    for (const t of transactions) {
      if (!inRange(t.date, range.start, range.end)) continue;
      const status = (t.status ?? 'pending') as 'approved' | 'pending' | 'rejected';
      const slot = stats[status] ?? stats.pending;
      slot.count += 1;
      if (t.type === 'income') slot.income += Number(t.amount ?? 0);
      else slot.expense += Number(t.amount ?? 0);
    }
    return stats;
  }, [transactions, range]);

  // ─── Contra movements — cash → other ─────────────────────────────
  const contraMoves = useMemo(() => {
    const buckets = new Map<string, { from: string; to: string; count: number; total: number }>();
    for (const c of contra) {
      if (!inRange(c.date, range.start, range.end)) continue;
      const key = `${c.from_method ?? '?'}→${c.to_method ?? '?'}`;
      const slot = buckets.get(key) ?? { from: c.from_method ?? '?', to: c.to_method ?? '?', count: 0, total: 0 };
      slot.count += 1;
      slot.total += Number(c.amount ?? 0);
      buckets.set(key, slot);
    }
    const cashOutgoing = Array.from(buckets.values())
      .filter((b) => b.from === 'cash' && b.to !== 'cash')
      .reduce((s, b) => s + b.total, 0);
    return { rows: Array.from(buckets.values()).sort((a, b) => b.total - a.total), cashOutgoing };
  }, [contra, range]);

  // ─── Advances summary ────────────────────────────────────────────
  const advancesSummary = useMemo(() => {
    let given = 0;
    let recovered = 0;
    let outstanding = 0;
    for (const a of advances) {
      if (inRange(a.date, range.start, range.end)) given += Number(a.amount ?? 0);
      recovered += Number(a.recovered ?? 0);
      outstanding += Number(a.remaining ?? 0);
    }
    return { given, recovered, outstanding };
  }, [advances, range]);

  // ─── Top-level totals ────────────────────────────────────────────
  const totals = useMemo(() => {
    const collectionsInRange = collections.filter((c) => inRange(c.date, range.start, range.end));
    const totalSubmissions = collectionsInRange.length;
    const totalDelivered = collectionsInRange.reduce((s, c) => s + Number(c.delivery_count ?? 0), 0);
    const totalCashIn = collectionsInRange.reduce((s, c) => s + Number(c.cash_in ?? 0), 0);
    const totalFonepayIn = collectionsInRange.reduce((s, c) => s + Number(c.fonepay_in ?? 0), 0);
    return {
      totalSubmissions,
      totalDelivered,
      totalCashIn,
      totalFonepayIn,
      totalRiders: riders.length,
      totalStaff: nonRiders.length,
    };
  }, [collections, range, riders.length, nonRiders.length]);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-bold">
          <Trophy className="h-6 w-6 text-amber-500" /> Staff &amp; Riders Report
        </h1>
        <p className="text-sm text-muted-foreground">
          Performance, missed submissions, and movement summary across the date range.
        </p>
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div className="space-y-2">
              <Label>From</Label>
              <Input
                type="date"
                value={range.start}
                onChange={(e) => setRange({ ...range, start: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>To</Label>
              <Input
                type="date"
                value={range.end}
                onChange={(e) => setRange({ ...range, end: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Missed-submission check date</Label>
              <Input
                type="date"
                value={missedDate}
                onChange={(e) => setMissedDate(e.target.value)}
              />
            </div>
          </div>
        </CardContent>
      </Card>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard
          title="Riders"
          value={String(totals.totalRiders)}
          subtitle={`${totals.totalStaff} other staff`}
          icon={<Bike className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Submissions"
          value={String(totals.totalSubmissions)}
          subtitle={`${totals.totalDelivered} delivered`}
          icon={<Users className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Cash + Fonepay QR"
          value={formatCurrency(totals.totalCashIn + totals.totalFonepayIn)}
          subtitle={`${formatCurrency(totals.totalCashIn)} cash, ${formatCurrency(totals.totalFonepayIn)} fonepay QR`}
          icon={<Coins className="h-4 w-4 text-amber-500" />}
        />
        <StatCard
          title="Advances Outstanding"
          value={formatCurrency(advancesSummary.outstanding)}
          subtitle={`${formatCurrency(advancesSummary.given)} given in range`}
          icon={<HandCoins className={`h-4 w-4 ${advancesSummary.outstanding > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
        />
      </div>

      {loading && (
        <div className="space-y-2">
          {[1, 2, 3].map((i) => <div key={i} className="h-20 rounded bg-muted animate-pulse" />)}
        </div>
      )}

      {/* Rider leaderboard */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Trophy className="h-4 w-4 text-amber-500" /> Rider Performance Leaderboard
          </CardTitle>
          {riderRate != null && (
            <p className="text-xs text-muted-foreground">
              Earnings = delivered × {formatCurrency(riderRate)}/parcel. Net = earnings − approved
              expenses − salary (over the selected range). Pending expenses are not taken off yet.
            </p>
          )}
        </CardHeader>
        <CardContent>
          {riderRows.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No riders.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">#</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Rider</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Submissions</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Delivered</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay QR</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total In</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Earnings</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Approved expenses</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Pending expenses</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Salary</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Advances</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Outstanding</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status mix</th>
                  </tr>
                </thead>
                <tbody>
                  {riderRows.map((r, idx) => (
                    <tr key={r.staff.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-2 px-3 text-muted-foreground tabular-nums">{idx + 1}</td>
                      <td className="py-2 px-3 font-medium">{r.staff.name}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{r.submissions}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{r.parcels}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-emerald-700">{r.delivered}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-red-700">{r.returned}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(r.cashIn)}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(r.fonepayIn)}</td>
                      <td className="py-2 px-3 text-right tabular-nums font-semibold">{formatCurrency(r.totalIn)}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-emerald-700">{formatCurrency(riderPerf[r.staff.id]?.earnings ?? 0)}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-red-700">{formatCurrency(riderPerf[r.staff.id]?.expenses ?? 0)}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-amber-700">{formatCurrency(riderPerf[r.staff.id]?.expensesPending ?? 0)}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-red-700">{formatCurrency(riderPerf[r.staff.id]?.salary ?? 0)}</td>
                      <td className={`py-2 px-3 text-right tabular-nums font-semibold ${(riderPerf[r.staff.id]?.net ?? 0) < 0 ? 'text-red-700' : 'text-emerald-700'}`}>{formatCurrency(riderPerf[r.staff.id]?.net ?? 0)}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(advancesByStaff.get(r.staff.id)?.given ?? 0)}</td>
                      <td className={`py-2 px-3 text-right tabular-nums ${(advancesByStaff.get(r.staff.id)?.outstanding ?? 0) > 0 ? 'text-amber-700 font-semibold' : 'text-muted-foreground'}`}>{formatCurrency(advancesByStaff.get(r.staff.id)?.outstanding ?? 0)}</td>
                      <td className="py-2 px-3 text-xs">
                        {r.approved > 0 && <Badge className="mr-1">{r.approved} ok</Badge>}
                        {r.pending > 0 && <Badge variant="secondary" className="mr-1">{r.pending} pen</Badge>}
                        {r.rejected > 0 && <Badge variant="destructive">{r.rejected} rej</Badge>}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {riderRows.map((r, idx) => (
                <div key={r.staff.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">
                        <span className="text-muted-foreground tabular-nums">#{idx + 1}</span> {r.staff.name}
                      </p>
                      <p className="text-xs text-muted-foreground">{r.submissions} submissions</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(r.totalIn)}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Parcels: <span className="tabular-nums">{r.parcels}</span></span>
                    <span>Delivered: <span className="tabular-nums text-emerald-700">{r.delivered}</span></span>
                    <span>Returned: <span className="tabular-nums text-red-700">{r.returned}</span></span>
                    <span>Cash: <span className="tabular-nums">{formatCurrency(r.cashIn)}</span></span>
                    <span>Fonepay QR: <span className="tabular-nums">{formatCurrency(r.fonepayIn)}</span></span>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 border-t pt-2 text-xs text-muted-foreground">
                    <span>Earnings: <span className="tabular-nums text-emerald-700">{formatCurrency(riderPerf[r.staff.id]?.earnings ?? 0)}</span></span>
                    <span>Approved expenses: <span className="tabular-nums text-red-700">{formatCurrency(riderPerf[r.staff.id]?.expenses ?? 0)}</span></span>
                    <span>Pending expenses: <span className="tabular-nums text-amber-700">{formatCurrency(riderPerf[r.staff.id]?.expensesPending ?? 0)}</span></span>
                    <span>Salary: <span className="tabular-nums text-red-700">{formatCurrency(riderPerf[r.staff.id]?.salary ?? 0)}</span></span>
                    <span>Net: <span className={`tabular-nums font-semibold ${(riderPerf[r.staff.id]?.net ?? 0) < 0 ? 'text-red-700' : 'text-emerald-700'}`}>{formatCurrency(riderPerf[r.staff.id]?.net ?? 0)}</span></span>
                    <span>Advances: <span className="tabular-nums">{formatCurrency(advancesByStaff.get(r.staff.id)?.given ?? 0)}</span></span>
                    <span>Outstanding: <span className={`tabular-nums ${(advancesByStaff.get(r.staff.id)?.outstanding ?? 0) > 0 ? 'text-amber-700 font-semibold' : ''}`}>{formatCurrency(advancesByStaff.get(r.staff.id)?.outstanding ?? 0)}</span></span>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-1 border-t pt-2 text-xs">
                    <span className="mr-1 text-muted-foreground">Status mix:</span>
                    {r.approved > 0 && <Badge className="mr-1">{r.approved} ok</Badge>}
                    {r.pending > 0 && <Badge variant="secondary" className="mr-1">{r.pending} pen</Badge>}
                    {r.rejected > 0 && <Badge variant="destructive">{r.rejected} rej</Badge>}
                    {r.approved === 0 && r.pending === 0 && r.rejected === 0 && <span>—</span>}
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Missed submissions */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <CalendarX className="h-4 w-4 text-red-500" /> Missed submissions on {formatDate(missedDate)}
            <Badge variant={missedRiders.length === 0 ? 'default' : 'destructive'}>
              {missedRiders.length}
            </Badge>
          </CardTitle>
        </CardHeader>
        <CardContent>
          {missedRiders.length === 0 ? (
            <p className="text-sm text-emerald-700">All riders submitted on this date. ✓</p>
          ) : (
            <div className="flex flex-wrap gap-2">
              {missedRiders.map((r) => (
                <span key={r.id} className="rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs text-red-700">
                  {r.name}
                </span>
              ))}
            </div>
          )}
        </CardContent>
      </Card>

      {/* Staff performance */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Users className="h-4 w-4 text-indigo-500" /> Staff Performance (non-rider)
          </CardTitle>
        </CardHeader>
        <CardContent>
          {staffPerf.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No staff.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Position</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Daily Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Expenses</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Advances Given</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Outstanding</th>
                  </tr>
                </thead>
                <tbody>
                  {staffPerf.map((row) => (
                    <tr key={row.staff.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-2 px-3 font-medium">{row.staff.name}</td>
                      <td className="py-2 px-3 text-muted-foreground capitalize">{row.staff.position ?? '—'}</td>
                      <td className="py-2 px-3 text-right tabular-nums">
                        {formatCurrency(row.dailyCashAmount)}
                        <span className="ml-1 text-xs text-muted-foreground">({row.dailyCashCount})</span>
                      </td>
                      <td className="py-2 px-3 text-right tabular-nums text-red-700">
                        {formatCurrency(row.expensesAmount)}
                        <span className="ml-1 text-xs text-muted-foreground">({row.expensesCount})</span>
                      </td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(row.advancesGiven)}</td>
                      <td className={`py-2 px-3 text-right tabular-nums ${row.advancesOutstanding > 0 ? 'text-amber-700 font-semibold' : 'text-muted-foreground'}`}>
                        {formatCurrency(row.advancesOutstanding)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {staffPerf.map((row) => (
                <div key={row.staff.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{row.staff.name}</p>
                      <p className="text-xs text-muted-foreground capitalize">{row.staff.position ?? '—'}</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">
                      {formatCurrency(row.dailyCashAmount)}
                      <span className="ml-1 text-xs font-normal text-muted-foreground">({row.dailyCashCount})</span>
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>
                      Expenses: <span className="tabular-nums text-red-700">{formatCurrency(row.expensesAmount)}</span> ({row.expensesCount})
                    </span>
                    <span>Advances Given: <span className="tabular-nums">{formatCurrency(row.advancesGiven)}</span></span>
                    <span>
                      Outstanding:{' '}
                      <span className={`tabular-nums ${row.advancesOutstanding > 0 ? 'text-amber-700 font-semibold' : ''}`}>
                        {formatCurrency(row.advancesOutstanding)}
                      </span>
                    </span>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Daily cash by category */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Coins className="h-4 w-4 text-amber-500" /> Daily Cash by Category
          </CardTitle>
        </CardHeader>
        <CardContent>
          {dailyCashByCategory.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No daily-cash entries in range.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Entries</th>
                    {allCategoryMethods.map((m) => (
                      <th key={m} className="py-2 px-3 text-right font-semibold text-muted-foreground">{methodLabel(m)}</th>
                    ))}
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">% of total</th>
                  </tr>
                </thead>
                <tbody>
                  {dailyCashByCategory.map((row) => (
                    <tr key={row.category} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-2 px-3 font-medium capitalize">{row.category}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{row.count}</td>
                      {allCategoryMethods.map((m) => (
                        <td key={m} className="py-2 px-3 text-right tabular-nums">
                          {row.byMethod[m] ? formatCurrency(row.byMethod[m]) : '—'}
                        </td>
                      ))}
                      <td className="py-2 px-3 text-right tabular-nums font-semibold">{formatCurrency(row.total)}</td>
                      <td className="py-2 px-3 text-right tabular-nums text-muted-foreground">
                        {(row.share * 100).toFixed(1)}%
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {dailyCashByCategory.map((row) => (
                <div key={row.category} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium capitalize">{row.category}</p>
                      <p className="text-xs text-muted-foreground">{row.count} entries · {(row.share * 100).toFixed(1)}% of total</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(row.total)}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    {allCategoryMethods.map((m) => (
                      <span key={m}>
                        {methodLabel(m)}: <span className="tabular-nums">{row.byMethod[m] ? formatCurrency(row.byMethod[m]) : '—'}</span>
                      </span>
                    ))}
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Approved / rejected transactions */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <CheckCircle2 className="h-4 w-4 text-emerald-500" /> Transactions by Status
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            {([
              { key: 'approved', label: 'Approved', stats: txStats.approved, icon: <CheckCircle2 className="h-4 w-4 text-emerald-500" />, tone: 'text-emerald-700' },
              { key: 'pending', label: 'Pending', stats: txStats.pending, icon: <Clock className="h-4 w-4 text-amber-500" />, tone: 'text-amber-700' },
              { key: 'rejected', label: 'Rejected', stats: txStats.rejected, icon: <XCircle className="h-4 w-4 text-red-500" />, tone: 'text-red-700' },
            ] as const).map((b) => (
              <div key={b.key} className="rounded-lg border p-3">
                <div className="flex items-center gap-2 text-sm font-medium">
                  {b.icon} {b.label}
                  <Badge variant="secondary" className="ml-auto">{b.stats.count}</Badge>
                </div>
                <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                  <div>
                    <div className="text-muted-foreground">Income</div>
                    <div className={`text-base font-semibold ${b.tone}`}>{formatCurrency(b.stats.income)}</div>
                  </div>
                  <div>
                    <div className="text-muted-foreground">Expense</div>
                    <div className="text-base font-semibold text-red-700">{formatCurrency(b.stats.expense)}</div>
                  </div>
                </div>
              </div>
            ))}
          </div>
        </CardContent>
      </Card>

      {/* Contra movements */}
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ArrowLeftRight className="h-4 w-4 text-blue-500" /> Method Movements (Contra)
            <Badge variant="secondary" className="ml-2">
              <TrendingUp className="mr-1 h-3 w-3" />
              {formatCurrency(contraMoves.cashOutgoing)} out of cash
            </Badge>
          </CardTitle>
        </CardHeader>
        <CardContent>
          {contraMoves.rows.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No contra entries in range.</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">From</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">To</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Transfers</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                  </tr>
                </thead>
                <tbody>
                  {contraMoves.rows.map((row, i) => (
                    <tr key={i} className="border-b last:border-0">
                      <td className="py-2 px-3">{methodLabel(row.from)}</td>
                      <td className="py-2 px-3">{methodLabel(row.to)}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{row.count}</td>
                      <td className="py-2 px-3 text-right tabular-nums font-semibold">
                        {formatCurrency(row.total)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {contraMoves.rows.map((row, i) => (
                <div key={i} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">
                        {methodLabel(row.from)} <ArrowLeftRight className="inline h-3 w-3 text-muted-foreground" /> {methodLabel(row.to)}
                      </p>
                      <p className="text-xs text-muted-foreground tabular-nums">{row.count} transfers</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(row.total)}</p>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <div className="flex justify-end">
        <Button variant="outline" onClick={() => window.print()}>
          Print / Export PDF
        </Button>
      </div>
    </div>
  );
}
