import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Download,
  FileText,
  TrendingUp,
  TrendingDown,
  Wallet,
  ArrowDownUp,
  Landmark,
  CreditCard,
} from 'lucide-react';
import {
  BarChart,
  Bar,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  Legend,
  ResponsiveContainer,
  PieChart,
  Pie,
  Cell,
} from 'recharts';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { formatCurrency, formatDate } from '@/lib/utils';
import { FiscalYearSelect } from '@/components/dashboard/FiscalYearSelect';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';

interface ReportData {
  summary?: {
    total_income: number;
    total_expense: number;
    net_total?: number;
    net_income?: number;
    transaction_count?: number;
  };
  monthly_breakdown?: Array<{ month: string; income: number; expense: number }>;
  category_breakdown?: Array<{
    category_id?: string;
    category_name: string;
    income: number;
    expense: number;
  }>;
  payment_method_breakdown?: Array<{ payment_method: string; income: number; expense: number }>;
}

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  amount: number;
  type: 'income' | 'expense';
  payment_method?: string;
}

interface SalaryPayment {
  id: number;
  staff_name: string;
  month: string;
  status: string;
  base_salary: number;
  bonus: number;
  deductions: number;
  net_amount: number;
  date?: string;
  created_at?: string;
}

interface AdvancePayment {
  id: number;
  staff_name: string;
  amount: number;
  recovered_amount?: number;
  remaining?: number;
  date: string;
  reason?: string;
  status?: string;
}

interface DailyCashEntry {
  id: number;
  staff_name?: string;
  date: string;
  category?: string;
  amount: number;
  type?: string;
  description?: string;
}

function categoryName(c: Transaction['category']): string {
  if (!c) return '';
  if (typeof c === 'string') return c;
  return c.name ?? '';
}

const COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#06b6d4', '#f97316'];

function firstOfMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
}

function today() {
  return new Date().toISOString().split('T')[0];
}

function fmt(d: Date) {
  return d.toISOString().split('T')[0];
}

function quickRange(
  kind: 'today' | 'week' | 'month' | 'last-month' | 'quarter' | 'year' | 'last-year' | 'all'
): { start: string; end: string } {
  const now = new Date();
  const todayDate = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  switch (kind) {
    case 'today':
      return { start: fmt(todayDate), end: fmt(todayDate) };
    case 'week': {
      const day = todayDate.getDay();
      const monday = new Date(todayDate);
      monday.setDate(todayDate.getDate() - ((day + 6) % 7));
      return { start: fmt(monday), end: fmt(todayDate) };
    }
    case 'month':
      return {
        start: fmt(new Date(todayDate.getFullYear(), todayDate.getMonth(), 1)),
        end: fmt(todayDate),
      };
    case 'last-month': {
      const start = new Date(todayDate.getFullYear(), todayDate.getMonth() - 1, 1);
      const end = new Date(todayDate.getFullYear(), todayDate.getMonth(), 0);
      return { start: fmt(start), end: fmt(end) };
    }
    case 'quarter': {
      const q = Math.floor(todayDate.getMonth() / 3);
      return { start: fmt(new Date(todayDate.getFullYear(), q * 3, 1)), end: fmt(todayDate) };
    }
    case 'year':
      return { start: `${todayDate.getFullYear()}-01-01`, end: fmt(todayDate) };
    case 'last-year':
      return {
        start: `${todayDate.getFullYear() - 1}-01-01`,
        end: `${todayDate.getFullYear() - 1}-12-31`,
      };
    case 'all':
      return { start: '2020-01-01', end: fmt(todayDate) };
  }
}

export default function ReportsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const [data, setData] = useState<ReportData | null>(null);
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [salary, setSalary] = useState<SalaryPayment[]>([]);
  const [advances, setAdvances] = useState<AdvancePayment[]>([]);
  const [dailyCash, setDailyCash] = useState<DailyCashEntry[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [startDate, setStartDate] = useState(firstOfMonth());
  const [endDate, setEndDate] = useState(today());

  useEffect(() => {
    // `can()` is false until the grants land, so loading before then would
    // decide the company has no payroll before anyone had said.
    if (featuresLoading) return;
    loadAll();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, startDate, endDate, featuresLoading]);

  async function loadAll() {
    try {
      setIsLoading(true);
      const results = await Promise.allSettled([
        api.get(`/companies/${companyId}/reports`, {
          params: { start_date: startDate, end_date: endDate },
        }),
        fetchAllPages<any>(`/companies/${companyId}/transactions`, { start_date: startDate, end_date: endDate }),
        // Payroll and rider cash belong to the courier's operation. A vendor
        // portal has these switched off, and `allSettled` turned each one into
        // a silent 404 on every load rather than a visible failure.
        can('salary', 'view') ? fetchAllPages<any>(`/companies/${companyId}/salary-payments`) : Promise.resolve([]),
        can('advances', 'view') ? fetchAllPages<any>(`/companies/${companyId}/advance-payments`) : Promise.resolve([]),
        can('daily_cash', 'view') ? fetchAllPages<any>(`/companies/${companyId}/daily-cash`) : Promise.resolve([]),
      ]);

      if (results[0].status === 'fulfilled') {
        const r = (results[0].value as any).data ?? {};
        setData(r);
      }
      if (results[1].status === 'fulfilled') setTransactions(results[1].value as any[]);
      if (results[2].status === 'fulfilled') setSalary(results[2].value as any[]);
      if (results[3].status === 'fulfilled') setAdvances(results[3].value as any[]);
      if (results[4].status === 'fulfilled') setDailyCash(results[4].value as any[]);
    } finally {
      setIsLoading(false);
    }
  }

  async function handleExport() {
    try {
      const res = await api.get(`/companies/${companyId}/reports/export`, {
        params: { start_date: startDate, end_date: endDate, format: 'pdf' },
        responseType: 'blob',
      });
      const url = URL.createObjectURL(res.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = `report-${startDate}_${endDate}.pdf`;
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      toast.error('Failed to export report');
    }
  }

  const income = Number(data?.summary?.total_income ?? 0);
  const expense = Number(data?.summary?.total_expense ?? 0);
  const net = Number(data?.summary?.net_total ?? data?.summary?.net_income ?? income - expense);
  const txCount = Number(data?.summary?.transaction_count ?? transactions.length);
  const incomeCount = transactions.filter((t) => t.type === 'income').length;
  const expenseCount = transactions.filter((t) => t.type === 'expense').length;

  const categoriesByIncome = useMemo(
    () =>
      (data?.category_breakdown ?? [])
        .filter((c) => Number(c.income) > 0)
        .map((c) => ({ name: c.category_name, value: Number(c.income) }))
        .sort((a, b) => b.value - a.value),
    [data]
  );

  const categoriesByExpense = useMemo(
    () =>
      (data?.category_breakdown ?? [])
        .filter((c) => Number(c.expense) > 0)
        .map((c) => ({ name: c.category_name, value: Number(c.expense) }))
        .sort((a, b) => b.value - a.value),
    [data]
  );

  const paymentIncome = useMemo(
    () =>
      (data?.payment_method_breakdown ?? [])
        .filter((p) => Number(p.income) > 0)
        .map((p) => ({ name: p.payment_method, value: Number(p.income) })),
    [data]
  );

  const paymentExpense = useMemo(
    () =>
      (data?.payment_method_breakdown ?? [])
        .filter((p) => Number(p.expense) > 0)
        .map((p) => ({ name: p.payment_method, value: Number(p.expense) })),
    [data]
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold">
            <FileText className="h-6 w-6 text-indigo-500" />
            Financial Reports
          </h1>
          <p className="text-sm text-muted-foreground">Generate detailed transaction reports by date range</p>
        </div>
        <Button onClick={handleExport} disabled={isLoading}>
          <Download className="mr-2 h-4 w-4" /> Export PDF
        </Button>
      </div>

      {/* Filters */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Report Filters</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap gap-2">
            {(
              [
                { label: 'Today', range: 'today' },
                { label: 'This Week', range: 'week' },
                { label: 'This Month', range: 'month' },
                { label: 'Last Month', range: 'last-month' },
                { label: 'This Quarter', range: 'quarter' },
                { label: 'This Year', range: 'year' },
                { label: 'Last Year', range: 'last-year' },
                { label: 'All Time', range: 'all' },
              ] as const
            ).map((q) => (
              <Button
                key={q.range}
                variant="outline"
                size="sm"
                onClick={() => {
                  const r = quickRange(q.range);
                  setStartDate(r.start);
                  setEndDate(r.end);
                }}
              >
                {q.label}
              </Button>
            ))}
            {/* The quick ranges are calendar months and rolling windows. The
                year this report is read against is Shrawan–Ashad. */}
            <FiscalYearSelect
              startDate={startDate}
              endDate={endDate}
              onSelect={(s, e) => {
                if (!s || !e) return;
                setStartDate(s);
                setEndDate(e);
              }}
            />
          </div>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div className="space-y-2">
              <Label>From Date</Label>
              <Input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
            </div>
            <div className="space-y-2">
              <Label>To Date</Label>
              <Input type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} />
            </div>
            <div className="flex items-end">
              <Button variant="outline" className="w-full" onClick={loadAll}>Generate Report</Button>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* 7 stat cards scrollable row */}
      <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3">
        <StatCard title="Opening Balance" value={formatCurrency(0)} icon={<Landmark className="h-4 w-4 text-indigo-500" />} />
        <StatCard
          title="Total Income"
          value={formatCurrency(income)}
          subtitle={`${incomeCount} entries`}
          icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Total Expense"
          value={formatCurrency(expense)}
          subtitle={`${expenseCount} entries`}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard title="Net Balance" value={formatCurrency(net)} icon={<Wallet className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Total Txns" value={String(txCount)} icon={<ArrowDownUp className="h-4 w-4 text-orange-500" />} />
        <StatCard title="Income Count" value={String(incomeCount)} icon={<TrendingUp className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Expense Count" value={String(expenseCount)} icon={<TrendingDown className="h-4 w-4 text-red-500" />} />
      </div>

      {/* Monthly bar chart */}
      {Array.isArray(data?.monthly_breakdown) && data!.monthly_breakdown.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Monthly Income vs Expenses</CardTitle>
          </CardHeader>
          <CardContent>
            <ResponsiveContainer width="100%" height={320}>
              <BarChart data={data!.monthly_breakdown}>
                <CartesianGrid strokeDasharray="3 3" />
                <XAxis dataKey="month" />
                <YAxis />
                <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                <Legend />
                <Bar dataKey="income" fill="hsl(152 76% 36%)" />
                <Bar dataKey="expense" fill="hsl(0 84% 60%)" />
              </BarChart>
            </ResponsiveContainer>
          </CardContent>
        </Card>
      )}

      {/* Payment method: income + expense */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="text-base flex items-center gap-2">
              <CreditCard className="h-4 w-4 text-emerald-500" /> Income by Payment Method
            </CardTitle>
          </CardHeader>
          <CardContent>
            {paymentIncome.length === 0 ? (
              <p className="py-8 text-center text-sm text-muted-foreground">No income data</p>
            ) : (
              <>
                <ResponsiveContainer width="100%" height={220}>
                  <PieChart>
                    <Pie data={paymentIncome} dataKey="value" nameKey="name" cx="50%" cy="50%" outerRadius={80} label>
                      {paymentIncome.map((_, i) => (
                        <Cell key={i} fill={COLORS[i % COLORS.length]} />
                      ))}
                    </Pie>
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                  </PieChart>
                </ResponsiveContainer>
                <table className="w-full mt-2 text-sm">
                  <tbody>
                    {paymentIncome.map((pm) => (
                      <tr key={pm.name} className="border-b last:border-0">
                        <td className="py-1 capitalize">{pm.name}</td>
                        <td className="py-1 text-right font-medium text-emerald-600">
                          {formatCurrency(pm.value)}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base flex items-center gap-2">
              <CreditCard className="h-4 w-4 text-red-500" /> Expenses by Payment Method
            </CardTitle>
          </CardHeader>
          <CardContent>
            {paymentExpense.length === 0 ? (
              <p className="py-8 text-center text-sm text-muted-foreground">No expense data</p>
            ) : (
              <>
                <ResponsiveContainer width="100%" height={220}>
                  <PieChart>
                    <Pie data={paymentExpense} dataKey="value" nameKey="name" cx="50%" cy="50%" outerRadius={80} label>
                      {paymentExpense.map((_, i) => (
                        <Cell key={i} fill={COLORS[i % COLORS.length]} />
                      ))}
                    </Pie>
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                  </PieChart>
                </ResponsiveContainer>
                <table className="w-full mt-2 text-sm">
                  <tbody>
                    {paymentExpense.map((pm) => (
                      <tr key={pm.name} className="border-b last:border-0">
                        <td className="py-1 capitalize">{pm.name}</td>
                        <td className="py-1 text-right font-medium text-red-600">
                          {formatCurrency(pm.value)}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </>
            )}
          </CardContent>
        </Card>
      </div>

      {/* By Category: income + expense */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Income by Category</CardTitle>
          </CardHeader>
          <CardContent>
            {categoriesByIncome.length === 0 ? (
              <p className="py-8 text-center text-sm text-muted-foreground">No income data</p>
            ) : (
              <>
                <ResponsiveContainer width="100%" height={220}>
                  <PieChart>
                    <Pie data={categoriesByIncome.slice(0, 8)} dataKey="value" nameKey="name" outerRadius={80} label>
                      {categoriesByIncome.slice(0, 8).map((_, i) => (
                        <Cell key={i} fill={COLORS[i % COLORS.length]} />
                      ))}
                    </Pie>
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                  </PieChart>
                </ResponsiveContainer>
                <ResponsiveContainer width="100%" height={160}>
                  <BarChart data={categoriesByIncome.slice(0, 8)}>
                    <CartesianGrid strokeDasharray="3 3" />
                    <XAxis dataKey="name" hide />
                    <YAxis />
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                    <Bar dataKey="value" fill="hsl(152 76% 36%)" />
                  </BarChart>
                </ResponsiveContainer>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base">Expenses by Category</CardTitle>
          </CardHeader>
          <CardContent>
            {categoriesByExpense.length === 0 ? (
              <p className="py-8 text-center text-sm text-muted-foreground">No expense data</p>
            ) : (
              <>
                <ResponsiveContainer width="100%" height={220}>
                  <PieChart>
                    <Pie data={categoriesByExpense.slice(0, 8)} dataKey="value" nameKey="name" outerRadius={80} label>
                      {categoriesByExpense.slice(0, 8).map((_, i) => (
                        <Cell key={i} fill={COLORS[i % COLORS.length]} />
                      ))}
                    </Pie>
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                  </PieChart>
                </ResponsiveContainer>
                <ResponsiveContainer width="100%" height={160}>
                  <BarChart data={categoriesByExpense.slice(0, 8)}>
                    <CartesianGrid strokeDasharray="3 3" />
                    <XAxis dataKey="name" hide />
                    <YAxis />
                    <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                    <Bar dataKey="value" fill="hsl(0 84% 60%)" />
                  </BarChart>
                </ResponsiveContainer>
              </>
            )}
          </CardContent>
        </Card>
      </div>

      {/* Transactions list */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Transactions</CardTitle>
        </CardHeader>
        <CardContent>
          {transactions.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No transactions in range</p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    </tr>
                  </thead>
                  <tbody>
                    {transactions.map((t) => (
                      <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-2 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                        <td className="py-2 px-3">{t.particulars}</td>
                        <td className="py-2 px-3 text-muted-foreground">{categoryName(t.category)}</td>
                        <td className="py-2 px-3">
                          <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                        </td>
                        <td className="py-2 px-3 capitalize text-muted-foreground">{t.payment_method ?? '—'}</td>
                        <td
                          className={`py-2 px-3 text-right font-semibold ${
                            t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                          }`}
                        >
                          {formatCurrency(Number(t.amount))}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="space-y-3 sm:hidden">
                {transactions.map((t) => (
                  <div key={t.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{t.particulars}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(t.date)}</p>
                      </div>
                      <p
                        className={`shrink-0 text-right font-semibold tabular-nums ${
                          t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(Number(t.amount))}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Category: {categoryName(t.category) || '—'}</span>
                      <span className="capitalize">Method: {t.payment_method ?? '—'}</span>
                      <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                    </div>
                  </div>
                ))}
              </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Salary Payments */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Salary Payments</CardTitle>
        </CardHeader>
        <CardContent>
          {salary.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No salary payments</p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Month</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Gross</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Deductions</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Bonus</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                    </tr>
                  </thead>
                  <tbody>
                    {salary.map((s) => (
                      <tr key={s.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-2 px-3 text-muted-foreground">
                          {s.date ? formatDate(s.date) : s.created_at ? formatDate(s.created_at) : '—'}
                        </td>
                        <td className="py-2 px-3 font-medium">{s.staff_name}</td>
                        <td className="py-2 px-3 text-muted-foreground">{s.month}</td>
                        <td className="py-2 px-3">
                          <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                        </td>
                        <td className="py-2 px-3 text-right">{formatCurrency(Number(s.base_salary))}</td>
                        <td className="py-2 px-3 text-right text-red-600">{formatCurrency(Number(s.deductions))}</td>
                        <td className="py-2 px-3 text-right text-emerald-600">{formatCurrency(Number(s.bonus))}</td>
                        <td className="py-2 px-3 text-right font-semibold">{formatCurrency(Number(s.net_amount))}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="space-y-3 sm:hidden">
                {salary.map((s) => (
                  <div key={s.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{s.staff_name}</p>
                        <p className="text-xs text-muted-foreground">
                          {s.date ? formatDate(s.date) : s.created_at ? formatDate(s.created_at) : '—'}
                        </p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(s.net_amount))}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Month: {s.month}</span>
                      <span>Gross: {formatCurrency(Number(s.base_salary))}</span>
                      <span className="text-red-600">Deductions: {formatCurrency(Number(s.deductions))}</span>
                      <span className="text-emerald-600">Bonus: {formatCurrency(Number(s.bonus))}</span>
                      <Badge variant={s.status === 'paid' ? 'default' : 'secondary'}>{s.status}</Badge>
                    </div>
                  </div>
                ))}
              </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Advance Payments */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Advance Payments</CardTitle>
        </CardHeader>
        <CardContent>
          {advances.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No advance payments</p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Purpose</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Recovered</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Outstanding</th>
                    </tr>
                  </thead>
                  <tbody>
                    {advances.map((a) => (
                      <tr key={a.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-2 px-3 text-muted-foreground">{formatDate(a.date)}</td>
                        <td className="py-2 px-3 font-medium">{a.staff_name}</td>
                        <td className="py-2 px-3 text-muted-foreground">{a.reason ?? '—'}</td>
                        <td className="py-2 px-3">
                          <Badge variant="outline">{a.status ?? 'active'}</Badge>
                        </td>
                        <td className="py-2 px-3 text-right">{formatCurrency(Number(a.amount))}</td>
                        <td className="py-2 px-3 text-right text-emerald-600">
                          {formatCurrency(Number(a.recovered_amount ?? 0))}
                        </td>
                        <td className="py-2 px-3 text-right font-semibold">
                          {formatCurrency(Number(a.remaining ?? a.amount - (a.recovered_amount ?? 0)))}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="space-y-3 sm:hidden">
                {advances.map((a) => (
                  <div key={a.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{a.staff_name}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(a.date)}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(a.amount))}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Purpose: {a.reason ?? '—'}</span>
                      <span className="text-emerald-600">
                        Recovered: {formatCurrency(Number(a.recovered_amount ?? 0))}
                      </span>
                      <span>
                        Outstanding: {formatCurrency(Number(a.remaining ?? a.amount - (a.recovered_amount ?? 0)))}
                      </span>
                      <Badge variant="outline">{a.status ?? 'active'}</Badge>
                    </div>
                  </div>
                ))}
              </div>
            </>
          )}
        </CardContent>
      </Card>

      {/* Daily Cash Collection & Payments */}
      <Card>
        <CardHeader>
          <CardTitle className="text-base">Daily Cash Collection &amp; Payments</CardTitle>
        </CardHeader>
        <CardContent>
          {dailyCash.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No daily cash entries</p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Description</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    </tr>
                  </thead>
                  <tbody>
                    {dailyCash.map((d) => (
                      <tr key={d.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-2 px-3 text-muted-foreground">{formatDate(d.date)}</td>
                        <td className="py-2 px-3 capitalize text-muted-foreground">{d.category ?? '—'}</td>
                        <td className="py-2 px-3">{d.description ?? '—'}</td>
                        <td className="py-2 px-3 text-muted-foreground">{d.type ?? '—'}</td>
                        <td className="py-2 px-3 text-muted-foreground">{d.staff_name ?? 'General'}</td>
                        <td className="py-2 px-3 text-right font-semibold">{formatCurrency(Number(d.amount))}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="space-y-3 sm:hidden">
                {dailyCash.map((d) => (
                  <div key={d.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{d.description ?? '—'}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(d.date)}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(d.amount))}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="capitalize">Category: {d.category ?? '—'}</span>
                      <span>Type: {d.type ?? '—'}</span>
                      <span>Staff: {d.staff_name ?? 'General'}</span>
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
