import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Download, FileText, TrendingUp, TrendingDown, Wallet } from 'lucide-react';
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
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { StatCard } from '@/components/dashboard/StatCard';

interface ReportData {
  summary?: {
    total_income: number;
    total_expense: number;
    net_total?: number;
    net_income?: number;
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
  kind:
    | 'today'
    | 'week'
    | 'month'
    | 'last-month'
    | 'quarter'
    | 'year'
    | 'last-year'
    | 'all'
): { start: string; end: string } {
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  switch (kind) {
    case 'today':
      return { start: fmt(today), end: fmt(today) };
    case 'week': {
      const day = today.getDay();
      const monday = new Date(today);
      monday.setDate(today.getDate() - ((day + 6) % 7));
      return { start: fmt(monday), end: fmt(today) };
    }
    case 'month':
      return {
        start: fmt(new Date(today.getFullYear(), today.getMonth(), 1)),
        end: fmt(today),
      };
    case 'last-month': {
      const start = new Date(today.getFullYear(), today.getMonth() - 1, 1);
      const end = new Date(today.getFullYear(), today.getMonth(), 0);
      return { start: fmt(start), end: fmt(end) };
    }
    case 'quarter': {
      const q = Math.floor(today.getMonth() / 3);
      return {
        start: fmt(new Date(today.getFullYear(), q * 3, 1)),
        end: fmt(today),
      };
    }
    case 'year':
      return { start: `${today.getFullYear()}-01-01`, end: fmt(today) };
    case 'last-year':
      return {
        start: `${today.getFullYear() - 1}-01-01`,
        end: `${today.getFullYear() - 1}-12-31`,
      };
    case 'all':
      return { start: '2020-01-01', end: fmt(today) };
  }
}

export default function ReportsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [data, setData] = useState<ReportData | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [startDate, setStartDate] = useState(firstOfMonth());
  const [endDate, setEndDate] = useState(today());

  useEffect(() => {
    loadReport();
  }, [companyId, startDate, endDate]);

  async function loadReport() {
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/reports`, {
        params: { start_date: startDate, end_date: endDate },
      });
      const payload = res.data?.data ?? res.data;
      setData(payload && typeof payload === 'object' ? payload : null);
    } catch {
      toast.error('Failed to load report');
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

  const categoryPie = (data?.category_breakdown ?? []).map((c) => ({
    name: c.category_name,
    value: Number(c.income) + Number(c.expense),
  }));

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Reports</h1>
          <p className="text-sm text-muted-foreground">Financial reports and breakdowns</p>
        </div>
        <Button onClick={handleExport} disabled={isLoading}>
          <Download className="mr-2 h-4 w-4" /> Export PDF
        </Button>
      </div>

      <Card>
        <CardContent className="pt-6 space-y-4">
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
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div className="space-y-2">
              <Label>Start Date</Label>
              <Input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
            </div>
            <div className="space-y-2">
              <Label>End Date</Label>
              <Input type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} />
            </div>
          </div>
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard title="Total Income" value={formatCurrency(income)} icon={<TrendingUp className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Total Expense" value={formatCurrency(expense)} icon={<TrendingDown className="h-4 w-4 text-red-500" />} />
        <StatCard title="Net Income" value={formatCurrency(net)} icon={<Wallet className="h-4 w-4 text-blue-500" />} />
      </div>

      {Array.isArray(data?.monthly_breakdown) && data!.monthly_breakdown.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Monthly Breakdown</CardTitle>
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

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        {categoryPie.length > 0 && (
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Category Distribution</CardTitle>
            </CardHeader>
            <CardContent>
              <ResponsiveContainer width="100%" height={280}>
                <PieChart>
                  <Pie
                    data={categoryPie}
                    dataKey="value"
                    nameKey="name"
                    cx="50%"
                    cy="50%"
                    outerRadius={90}
                    label={(entry) => entry.name}
                  >
                    {categoryPie.map((_, i) => (
                      <Cell key={i} fill={COLORS[i % COLORS.length]} />
                    ))}
                  </Pie>
                  <Tooltip formatter={(v) => formatCurrency(Number(v))} />
                </PieChart>
              </ResponsiveContainer>
            </CardContent>
          </Card>
        )}

        {Array.isArray(data?.payment_method_breakdown) && data!.payment_method_breakdown.length > 0 && (
          <Card>
            <CardHeader>
              <CardTitle className="text-base flex items-center gap-2">
                <FileText className="h-4 w-4" /> By Payment Method
              </CardTitle>
            </CardHeader>
            <CardContent>
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-2 text-right font-semibold text-muted-foreground">Income</th>
                    <th className="py-2 px-2 text-right font-semibold text-muted-foreground">Expense</th>
                  </tr>
                </thead>
                <tbody>
                  {data!.payment_method_breakdown.map((pm, i) => (
                    <tr key={i} className="border-b last:border-0">
                      <td className="py-2 px-2 capitalize">{pm.payment_method}</td>
                      <td className="py-2 px-2 text-right text-emerald-600">{formatCurrency(Number(pm.income))}</td>
                      <td className="py-2 px-2 text-right text-red-600">{formatCurrency(Number(pm.expense))}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </CardContent>
          </Card>
        )}
      </div>

      {isLoading && (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          {[1, 2, 3].map((i) => <div key={i} className="h-32 rounded-xl border bg-card animate-pulse" />)}
        </div>
      )}
    </div>
  );
}
