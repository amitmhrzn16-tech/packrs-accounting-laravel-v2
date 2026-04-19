import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { ArrowLeftRight } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  amount: number;
  type: 'income' | 'expense';
  company?: { id: number; name: string };
  category?: { id: number; name: string };
  vendor?: { id: number; name: string };
  created_at?: string;
}

export default function IntercompanyPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/intercompany`);
      const payload = res.data?.data ?? res.data;
      setTransactions(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load intercompany transactions');
    } finally {
      setIsLoading(false);
    }
  }

  const totalIn = transactions
    .filter((t) => t.type === 'income')
    .reduce((s, t) => s + Number(t.amount), 0);
  const totalOut = transactions
    .filter((t) => t.type === 'expense')
    .reduce((s, t) => s + Number(t.amount), 0);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Intercompany</h1>
        <p className="text-sm text-muted-foreground">
          Transactions between companies in your organization
        </p>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <Card>
          <CardContent className="p-6">
            <p className="text-sm text-muted-foreground">Entries</p>
            <p className="text-2xl font-bold mt-1">{transactions.length}</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-6">
            <p className="text-sm text-muted-foreground">Incoming</p>
            <p className="text-2xl font-bold mt-1 text-emerald-600">{formatCurrency(totalIn)}</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="p-6">
            <p className="text-sm text-muted-foreground">Outgoing</p>
            <p className="text-2xl font-bold mt-1 text-red-600">{formatCurrency(totalOut)}</p>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ArrowLeftRight className="h-4 w-4" /> Intercompany Transactions
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : transactions.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <ArrowLeftRight className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No intercompany transactions</p>
              <p className="text-xs text-muted-foreground mt-1">
                Intercompany transactions will appear here when they're created
              </p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Counterparty</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                  </tr>
                </thead>
                <tbody>
                  {transactions.map((t) => (
                    <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                      <td className="py-3 px-3 font-medium">{t.particulars}</td>
                      <td className="py-3 px-3 text-muted-foreground">{t.vendor?.name ?? '—'}</td>
                      <td className="py-3 px-3 text-muted-foreground">{t.category?.name ?? '—'}</td>
                      <td className="py-3 px-3">
                        <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>
                          {t.type}
                        </Badge>
                      </td>
                      <td
                        className={`py-3 px-3 text-right font-semibold ${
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
          )}
        </CardContent>
      </Card>
    </div>
  );
}
