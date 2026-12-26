import { Link } from 'react-router-dom';
import { TrendingUp, TrendingDown, ArrowRight } from 'lucide-react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCurrency } from '@/lib/utils';

interface CompanyCardProps {
  id: string | number;
  name: string;
  currency: string;
  totalIncome: number;
  totalExpense: number;
  netBalance: number;
  transactionCount: number;
  /** The rest of the address, e.g. `?fy=2082`, so the company opens on the same year. */
  search?: string;
}

/** Two letters to know a company by: "Hill Top Shoes" is HT. */
function initials(name: string) {
  const words = name.split(/\s+/).filter((w) => /^[\p{L}\p{N}]/u.test(w));
  return (words.length > 1 ? words[0][0] + words[1][0] : (words[0] ?? name).slice(0, 2)).toUpperCase();
}

export function CompanyCard({
  id,
  name,
  currency,
  totalIncome,
  totalExpense,
  netBalance,
  transactionCount,
  search = '',
}: CompanyCardProps) {
  return (
    <Link
      to={`/dashboard/companies/${id}${search}`}
      className="rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
    >
      <Card className="h-full cursor-pointer transition-colors hover:border-primary/50">
        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-3 sm:pb-3">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary text-sm font-semibold text-primary-foreground" aria-hidden="true">
              {initials(name)}
            </div>
            <div>
              <CardTitle className="text-base">{name}</CardTitle>
              <p className="text-xs text-muted-foreground">
                {transactionCount} transactions
              </p>
            </div>
          </div>
          <ArrowRight className="h-4 w-4 text-muted-foreground" />
        </CardHeader>
        <CardContent>
          {/* A line each on a phone, where three lakh figures do not fit side by side. */}
          <div className="space-y-1.5 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0 [&>div]:flex [&>div]:items-baseline [&>div]:justify-between sm:[&>div]:block">
            <div>
              <p className="text-xs text-muted-foreground flex items-center gap-1">
                <TrendingUp className="h-3 w-3 text-emerald-500" /> Income
              </p>
              <p className="text-sm font-medium tabular-nums">
                {formatCurrency(totalIncome, currency)}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground flex items-center gap-1">
                <TrendingDown className="h-3 w-3 text-red-500" /> Expense
              </p>
              <p className="text-sm font-medium tabular-nums">
                {formatCurrency(totalExpense, currency)}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Net</p>
              <p
                className={`text-sm font-semibold tabular-nums ${
                  netBalance >= 0 ? 'text-emerald-600' : 'text-red-600'
                }`}
              >
                {formatCurrency(netBalance, currency)}
              </p>
            </div>
          </div>
        </CardContent>
      </Card>
    </Link>
  );
}
