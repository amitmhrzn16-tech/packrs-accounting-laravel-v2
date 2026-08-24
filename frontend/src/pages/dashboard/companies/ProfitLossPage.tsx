import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  BarChart,
  Bar,
  CartesianGrid,
  XAxis,
  YAxis,
  Tooltip,
  ResponsiveContainer,
  Legend,
} from 'recharts';
import { TrendingUp, TrendingDown, Wallet, Truck, Banknote, HandCoins } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { FiscalYearSelect } from '@/components/dashboard/FiscalYearSelect';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { StatCard } from '@/components/dashboard/StatCard';

type Period = 'daily' | 'weekly' | 'monthly';

interface CodCharges {
  commission: number;
  inside_valley_charges: number;
  outside_valley_charges: number;
  banking_charges: number;
  cancellation_charges: number;
  additional_charges: number;
}

interface PLReport {
  period: { start: string; end: string };
  income: {
    transactions: number;
    cod_charges: number;
    cod_charges_breakdown: CodCharges;
    total: number;
  };
  expense: { transactions: number; total: number };
  deductions: { advances: number; salaries: number; total: number };
  /** Which side of the courier↔vendor trade these books are on. */
  perspective?: 'courier' | 'vendor';
  /**
   * What is owed in both directions, as of now — not over the report's period.
   * Reported beside the profit and never inside it: a receivable is revenue
   * already recognised, and a loan's principal is not an expense.
   */
  position?: {
    receivable: { entries: number; amount: number };
    payable: { entries: number; amount: number };
  };
  cod_additional_charges_excluded: number;
  net_profit: number;
  series?: Array<{
    bucket: string;
    income: number;
    cod_income: number;
    expense: number;
    advances: number;
    net: number;
  }>;
}

const today = () => new Date().toISOString().split('T')[0];
const daysAgo = (n: number) => {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toISOString().split('T')[0];
};
const monthStart = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
};

export default function ProfitLossPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [start, setStart] = useState(daysAgo(30));
  const [end, setEnd] = useState(today());
  const [period, setPeriod] = useState<Period>('daily');
  const [report, setReport] = useState<PLReport | null>(null);
  const [loading, setLoading] = useState(false);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/reports/profit-loss`, {
        params: { start_date: start, end_date: end, period },
      });
      setReport(res.data);
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    if (companyId) load();
  }, [companyId, start, end, period]);

  function applyPreset(preset: 'today' | 'week' | 'month' | '30d' | '90d') {
    if (preset === 'today') {
      setStart(today());
      setEnd(today());
      setPeriod('daily');
    } else if (preset === 'week') {
      setStart(daysAgo(6));
      setEnd(today());
      setPeriod('daily');
    } else if (preset === 'month') {
      setStart(monthStart());
      setEnd(today());
      setPeriod('daily');
    } else if (preset === '30d') {
      setStart(daysAgo(30));
      setEnd(today());
      setPeriod('daily');
    } else if (preset === '90d') {
      setStart(daysAgo(90));
      setEnd(today());
      setPeriod('weekly');
    }
  }

  const chart = useMemo(() => report?.series ?? [], [report]);
  const netProfit = report?.net_profit ?? 0;
  // The report says which side it drew from, so the page doesn't need its own
  // lookup — and can't disagree with the numbers it is rendering.
  const isVendor = report?.perspective === 'vendor';
  const statementPosition = {
    receivable: Number(report?.position?.receivable.amount ?? 0),
    payable: Number(report?.position?.payable.amount ?? 0),
  };

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Profit &amp; Loss</h1>
        <p className="text-sm text-muted-foreground">
          {isVendor
          ? 'Your income minus your expenses, advances, and salaries. The courier\u2019s charges are a cost here, not income.'
          : 'Income (including COD charges earned) minus expenses, advances, and salaries.'}
        </p>
      </div>

      <Card>
        <CardContent className="pt-6 space-y-4">
          <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="outline" onClick={() => applyPreset('today')}>Today</Button>
            <Button size="sm" variant="outline" onClick={() => applyPreset('week')}>This Week</Button>
            <Button size="sm" variant="outline" onClick={() => applyPreset('month')}>This Month</Button>
            <Button size="sm" variant="outline" onClick={() => applyPreset('30d')}>Last 30 Days</Button>
            <Button size="sm" variant="outline" onClick={() => applyPreset('90d')}>Last 90 Days</Button>
            {/* The presets are all rolling windows. A P&L is read against the
                year it will be filed for, which here is Shrawan–Ashad, and
                that was the one range the page could not express. */}
            <FiscalYearSelect
              startDate={start}
              endDate={end}
              onSelect={(s, e) => {
                if (!s || !e) return;
                setStart(s);
                setEnd(e);
              }}
            />
          </div>
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
            <div className="space-y-1">
              <Label>Start</Label>
              <Input type="date" value={start} onChange={(e) => setStart(e.target.value)} />
            </div>
            <div className="space-y-1">
              <Label>End</Label>
              <Input type="date" value={end} onChange={(e) => setEnd(e.target.value)} />
            </div>
            <div className="space-y-1">
              <Label>Group by</Label>
              <div className="flex gap-1">
                {(['daily', 'weekly', 'monthly'] as Period[]).map((p) => (
                  <Button
                    key={p}
                    size="sm"
                    variant={period === p ? 'default' : 'outline'}
                    onClick={() => setPeriod(p)}
                    className="capitalize flex-1"
                  >
                    {p}
                  </Button>
                ))}
              </div>
            </div>
            <div className="flex items-end">
              <Button className="w-full" onClick={load} disabled={loading}>
                {loading ? 'Loading…' : 'Refresh'}
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
        <StatCard
          title="Total Income"
          value={formatCurrency(report?.income.total ?? 0)}
          icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
          subtitle={isVendor ? 'Income transactions' : 'Transactions + COD charges'}
        />
        <StatCard
          title="Expenses"
          value={formatCurrency(report?.expense.total ?? 0)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard
          title="Advances"
          value={formatCurrency(report?.deductions.advances ?? 0)}
          icon={<HandCoins className="h-4 w-4 text-amber-500" />}
        />
        <StatCard
          title="Salaries Paid"
          value={formatCurrency(report?.deductions.salaries ?? 0)}
          icon={<Banknote className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Net Profit / Loss"
          value={formatCurrency(netProfit)}
          icon={<Wallet className={`h-4 w-4 ${netProfit >= 0 ? 'text-emerald-500' : 'text-red-500'}`} />}
          subtitle={netProfit >= 0 ? 'Profit' : 'Loss'}
        />
      </div>

      {/* Beside the profit, never folded into it. "We made 29,105" and "we owe
          400,000" are read together or not at all — the bottom line alone has
          talked businesses into spending money they did not have. */}
      {(statementPosition.receivable > 0 || statementPosition.payable > 0) && (
        <Card>
          <CardHeader className="pb-3">
            <CardTitle className="text-base">Owed, as things stand</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div className="rounded-md border p-3">
                <p className="text-xs text-muted-foreground">
                  Owed to you · {report?.position?.receivable.entries ?? 0} outstanding
                </p>
                <p className="mt-0.5 text-lg font-semibold text-emerald-700">
                  {formatCurrency(statementPosition.receivable)}
                </p>
              </div>
              <div className="rounded-md border p-3">
                <p className="text-xs text-muted-foreground">
                  You owe · {report?.position?.payable.entries ?? 0} outstanding
                </p>
                <p className="mt-0.5 text-lg font-semibold text-red-700">
                  {formatCurrency(statementPosition.payable)}
                </p>
              </div>
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              A balance as of today, not a total for the period above — narrowing the dates does
              not shrink a debt. Neither figure is counted in the profit: money owed to you was
              already recognised as income when it was earned, and a loan&apos;s principal is not
              an expense.
            </p>
          </CardContent>
        </Card>
      )}

      <div className={`grid grid-cols-1 gap-4 ${isVendor ? '' : 'lg:grid-cols-2'}`}>
        {/* Commission and delivery charges are the courier's revenue. On a
            vendor's books they are what they paid — already an expense entry
            since the cashout mirror splits them — so a panel headed "Income
            from COD Charges" is not a zero to display, it is the wrong side of
            the ledger and has no place here. */}
        {!isVendor && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Truck className="h-4 w-4" /> Income from COD Charges
            </CardTitle>
          </CardHeader>
          <CardContent>
            <div className="space-y-1 text-sm">
              {[
                ['Commission', report?.income.cod_charges_breakdown.commission ?? 0],
                ['Inside Valley', report?.income.cod_charges_breakdown.inside_valley_charges ?? 0],
                ['Outside Valley', report?.income.cod_charges_breakdown.outside_valley_charges ?? 0],
                ['Banking', report?.income.cod_charges_breakdown.banking_charges ?? 0],
                ['Cancellation', report?.income.cod_charges_breakdown.cancellation_charges ?? 0],
                ['Additional', report?.income.cod_charges_breakdown.additional_charges ?? 0],
              ].map(([label, v]) => (
                <div key={label} className="flex items-center justify-between border-b py-1.5">
                  <span className="text-muted-foreground">{label}</span>
                  <span className="font-medium text-emerald-700">{formatCurrency(Number(v))}</span>
                </div>
              ))}
              <div className="flex items-center justify-between pt-2 text-sm font-semibold">
                <span>Total COD income</span>
                <span className="text-emerald-700">{formatCurrency(report?.income.cod_charges ?? 0)}</span>
              </div>
            </div>
          </CardContent>
        </Card>
        )}

        <Card>
          <CardHeader>
            <CardTitle className="text-base">P&amp;L Composition</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="space-y-2 text-sm">
              <Row label="Income from transactions" value={report?.income.transactions ?? 0} tone="positive" />
              {/* Always zero on a vendor's books, and a zero line invites the
                  reader to wonder what is missing. Their COD arrives as an
                  income transaction and the courier's charges as an expense —
                  both already on the lines around this one. */}
              {!isVendor && (
                <Row label="Income from COD charges" value={report?.income.cod_charges ?? 0} tone="positive" />
              )}
              <div className="flex items-center justify-between border-t pt-2 font-semibold">
                <span>Total income</span>
                <span className="text-emerald-700">{formatCurrency(report?.income.total ?? 0)}</span>
              </div>
              <Row label="Expenses" value={-(report?.expense.total ?? 0)} tone="negative" />
              <Row label="Advances" value={-(report?.deductions.advances ?? 0)} tone="negative" />
              <Row label="Salaries" value={-(report?.deductions.salaries ?? 0)} tone="negative" />
              <div className="flex items-center justify-between border-t-2 pt-2 text-base font-bold">
                <span>Net profit / loss</span>
                <span className={netProfit >= 0 ? 'text-emerald-700' : 'text-red-700'}>
                  {formatCurrency(netProfit)}
                </span>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base capitalize">
            {period} breakdown ({formatDate(start)} → {formatDate(end)})
          </CardTitle>
        </CardHeader>
        <CardContent>
          {chart.length === 0 ? (
            <p className="py-12 text-center text-sm text-muted-foreground">No data in this range.</p>
          ) : (
            <ResponsiveContainer width="100%" height={320}>
              <BarChart data={chart}>
                <CartesianGrid strokeDasharray="3 3" />
                <XAxis dataKey="bucket" />
                <YAxis />
                <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                <Legend />
                <Bar dataKey="income" name="Income" stackId="in" fill="hsl(152 76% 36%)" />
                {/* A shop earns nothing from the courier's charges, so the bar
                    is always empty on their books — but the legend still named
                    it, which reads as a figure they should be seeing and are
                    not. The summary above already leaves it out. */}
                {!isVendor && (
                  <Bar dataKey="cod_income" name="COD charges" stackId="in" fill="hsl(152 50% 55%)" />
                )}
                <Bar dataKey="expense" name="Expenses" fill="hsl(0 84% 60%)" />
                <Bar dataKey="advances" name="Advances" fill="hsl(38 92% 50%)" />
                <Bar dataKey="net" name="Net" fill="hsl(221 83% 53%)" />
              </BarChart>
            </ResponsiveContainer>
          )}
        </CardContent>
      </Card>
    </div>
  );
}

function Row({
  label,
  value,
  tone,
}: {
  label: string;
  value: number;
  tone: 'positive' | 'negative';
}) {
  return (
    <div className="flex items-center justify-between">
      <span className="text-muted-foreground">{label}</span>
      <span className={tone === 'positive' ? 'text-emerald-700' : 'text-red-700'}>
        {formatCurrency(value)}
      </span>
    </div>
  );
}
