import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  TrendingUp,
  TrendingDown,
  Wallet,
  ArrowDownUp,
  Landmark,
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
} from 'recharts';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';

interface CompanyStats {
  opening_balance: number;
  total_income: number;
  total_expense: number;
  net_balance: number;
  transaction_count?: number;
  currency?: string;
}

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  amount: number;
  type: 'income' | 'expense';
  payment_method?: string;
  status?: string;
}

function categoryName(c: Transaction['category']): string {
  if (!c) return '';
  if (typeof c === 'string') return c;
  return c.name ?? '';
}

interface ChartEntry {
  month: string;
  income: number;
  expense: number;
}

export default function CompanyDashboard() {
  const { companyId } = useParams<{ companyId: string }>();
  const [stats, setStats] = useState<CompanyStats | null>(null);
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [chartData, setChartData] = useState<ChartEntry[]>([]);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    loadDashboardData();
  }, [companyId]);

  async function loadDashboardData() {
    try {
      setIsLoading(true);

      const [statsRes, txRes, chartRes] = await Promise.allSettled([
        api.get(`/companies/${companyId}/stats`),
        api.get(`/companies/${companyId}/transactions?per_page=5`),
        api.get(`/companies/${companyId}/chart-data`),
      ]);

      if (statsRes.status === 'fulfilled') {
        const s = statsRes.value.data?.data ?? statsRes.value.data;
        setStats(s);
      }
      if (txRes.status === 'fulfilled') {
        const t = txRes.value.data?.data ?? txRes.value.data;
        setTransactions(Array.isArray(t) ? t : []);
      }
      if (chartRes.status === 'fulfilled') {
        const c = chartRes.value.data?.data ?? chartRes.value.data;
        setChartData(Array.isArray(c) ? c : []);
      }
    } finally {
      setIsLoading(false);
    }
  }

  if (isLoading) {
    return (
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
        {[1, 2, 3, 4].map((i) => (
          <div key={i} className="h-32 rounded-xl border bg-card animate-pulse" />
        ))}
      </div>
    );
  }

  const currency = stats?.currency ?? 'NPR';

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Company Dashboard</h1>
        <p className="text-sm text-muted-foreground">Overview of financials</p>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4">
        <StatCard
          title="Opening Balance"
          value={formatCurrency(Number(stats?.opening_balance ?? 0), currency)}
          icon={<Landmark className="h-4 w-4 text-indigo-500" />}
        />
        <StatCard
          title="Total Income"
          value={formatCurrency(Number(stats?.total_income ?? 0), currency)}
          icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Total Expenses"
          value={formatCurrency(Number(stats?.total_expense ?? 0), currency)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard
          title="Net Balance"
          value={formatCurrency(Number(stats?.net_balance ?? 0), currency)}
          icon={<Wallet className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Transactions"
          value={String(stats?.transaction_count ?? transactions.length)}
          icon={<ArrowDownUp className="h-4 w-4 text-orange-500" />}
        />
      </div>

      {Array.isArray(chartData) && chartData.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Monthly Income vs Expenses</CardTitle>
          </CardHeader>
          <CardContent>
            <ResponsiveContainer width="100%" height={320}>
              <BarChart data={chartData}>
                <CartesianGrid strokeDasharray="3 3" />
                <XAxis dataKey="month" />
                <YAxis />
                <Tooltip formatter={(v) => formatCurrency(Number(v), currency)} />
                <Legend />
                <Bar dataKey="income" fill="hsl(152 76% 36%)" />
                <Bar dataKey="expense" fill="hsl(0 84% 60%)" />
              </BarChart>
            </ResponsiveContainer>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Recent Transactions</CardTitle>
        </CardHeader>
        <CardContent>
          {transactions.length === 0 ? (
            <p className="text-sm text-muted-foreground py-6 text-center">No transactions yet</p>
          ) : (
            <div className="divide-y">
              {transactions.map((t) => (
                <div key={t.id} className="flex items-center justify-between py-3">
                  <div>
                    <p className="text-sm font-medium">{t.particulars}</p>
                    <p className="text-xs text-muted-foreground">
                      {formatDate(t.date)}
                      {categoryName(t.category) && ` · ${categoryName(t.category)}`}
                    </p>
                  </div>
                  <div className="flex items-center gap-3">
                    <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>
                      {t.type}
                    </Badge>
                    <span
                      className={`text-sm font-semibold ${
                        t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                      }`}
                    >
                      {formatCurrency(Number(t.amount), currency)}
                    </span>
                  </div>
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
