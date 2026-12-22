import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, RefreshCw, Wallet } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { bankGap, inOrder, totalBalance, type AccountBalance } from '@/lib/accountBalances';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

const REFRESH_MS = 20_000;

interface Transfer {
  id: string;
  date: string;
  from_method: string | null;
  to_method: string | null;
  amount: number | string;
}

interface Props {
  companyId: string;
  /** The last few transfers too, for a page that does not list them. */
  showTransfers?: boolean;
  /** Reads again whenever this changes, e.g. after an entry was saved. */
  changed?: unknown;
}

/**
 * Every account a person has and what is in it, kept current while the page is
 * in view. The books' own balance, and beside it what the bank last reported.
 */
export default function AccountBalancesCard({ companyId, showTransfers = false, changed }: Props) {
  const [accounts, setAccounts] = useState<AccountBalance[] | null>(null);
  const [transfers, setTransfers] = useState<Transfer[]>([]);
  const [readAt, setReadAt] = useState<Date | null>(null);
  const [failed, setFailed] = useState(false);
  const [reading, setReading] = useState(false);
  // Answers can overtake each other; only the newest question's counts.
  const asked = useRef(0);

  async function load() {
    const mine = ++asked.current;
    setReading(true);
    try {
      const [balances, latest] = await Promise.all([
        api.get(`/companies/${companyId}/payment-methods/balances`, { params: { bank: 1 } }),
        showTransfers ? api.get(`/companies/${companyId}/contra-entries`, { params: { per_page: 5 } }) : null,
      ]);
      if (mine !== asked.current) return;
      setAccounts(inOrder(balances.data?.data ?? []));
      setTransfers(latest?.data?.data ?? []);
      setReadAt(new Date());
      setFailed(false);
    } catch {
      if (mine === asked.current) setFailed(true);
    } finally {
      if (mine === asked.current) setReading(false);
    }
  }

  useEffect(() => {
    load();
    const whenSeen = () => {
      if (document.visibilityState === 'visible') load();
    };
    const timer = setInterval(whenSeen, REFRESH_MS);
    document.addEventListener('visibilitychange', whenSeen);
    return () => {
      asked.current++;
      clearInterval(timer);
      document.removeEventListener('visibilitychange', whenSeen);
    };
  }, [companyId, showTransfers, changed]);

  const name = (key: string | null) => accounts?.find((a) => a.key === key)?.label ?? key ?? '—';

  return (
    <Card>
      <CardHeader className="flex flex-row items-start justify-between gap-3 space-y-0">
        <div>
          <CardTitle className="flex items-center gap-2 text-base">
            <Wallet className="h-4 w-4" /> Account balances
          </CardTitle>
          <p className={`mt-1 text-xs ${failed ? 'text-red-600' : 'text-muted-foreground'}`}>
            {failed
              ? `Could not refresh.${readAt ? ` These are from ${readAt.toLocaleTimeString()}.` : ''}`
              : readAt
                ? `Updated ${readAt.toLocaleTimeString()}`
                : 'Loading…'}
          </p>
        </div>
        <Button type="button" size="sm" variant="ghost" onClick={load} disabled={reading} aria-label="Refresh balances">
          <RefreshCw className={`h-4 w-4 ${reading ? 'animate-spin' : ''}`} />
        </Button>
      </CardHeader>
      {accounts && (
        <CardContent className="space-y-4">
          <div>
            <p className="text-xs text-muted-foreground">All accounts together</p>
            <p className={`text-2xl font-bold tabular-nums ${totalBalance(accounts) < 0 ? 'text-red-600' : ''}`}>
              {formatCurrency(totalBalance(accounts))}
            </p>
          </div>

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {accounts.map((a) => {
              const gap = bankGap(a);
              return (
                <div key={a.key} className="rounded-lg border p-3">
                  <p className="truncate text-sm font-medium">{a.label}</p>
                  <p className={`mt-1 text-lg font-bold tabular-nums ${a.balance < 0 ? 'text-red-600' : 'text-emerald-600'}`}>
                    {formatCurrency(a.balance)}
                  </p>
                  {a.bank && (
                    <div className="mt-2 space-y-1 border-t pt-2 text-xs text-muted-foreground">
                      <div className="flex justify-between gap-2">
                        <span>Bank said on {formatDate(a.bank.date)}</span>
                        <span className="font-medium tabular-nums">{formatCurrency(a.bank.balance)}</span>
                      </div>
                      {gap !== 0 && gap !== null && (
                        <div className="flex justify-between gap-2 text-amber-600">
                          <span>Not in the books yet</span>
                          <span className="font-medium tabular-nums">{formatCurrency(gap)}</span>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              );
            })}
          </div>

          {showTransfers && (
            <div className="border-t pt-3">
              <div className="mb-2 flex items-center justify-between">
                <p className="text-sm font-medium">Latest transfers</p>
                <Link to={`/dashboard/companies/${companyId}/contra`} className="text-xs text-blue-600 hover:underline">
                  Contra entries
                </Link>
              </div>
              {transfers.length === 0 ? (
                <p className="text-sm text-muted-foreground">No transfers between your accounts yet</p>
              ) : (
                <ul className="divide-y text-sm">
                  {transfers.map((t) => (
                    <li key={t.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                      <span className="flex min-w-0 items-center gap-2">
                        <span className="text-xs text-muted-foreground">{formatDate(t.date)}</span>
                        {name(t.from_method)}
                        <ArrowRight className="h-3 w-3 text-muted-foreground" />
                        {name(t.to_method)}
                      </span>
                      <span className="font-medium tabular-nums">{formatCurrency(Number(t.amount))}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}
        </CardContent>
      )}
    </Card>
  );
}
