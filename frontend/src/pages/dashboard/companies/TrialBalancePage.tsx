import { Fragment, useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { Scale, RefreshCw, AlertTriangle, CheckCircle2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';

interface TrialBalanceLine {
  account_id: number;
  code: string;
  name_en: string;
  type: string;
  normal_balance: 'debit' | 'credit';
  debit_total: string;
  credit_total: string;
  balance: string;
}

interface TrialBalance {
  from: string | null;
  to: string;
  base_currency?: string | null;
  lines: TrialBalanceLine[];
  totals: { debit: string; credit: string; difference: string; balanced: boolean };
}

const TYPE_ORDER = ['asset', 'liability', 'equity', 'income', 'expense'];

const TYPE_LABELS: Record<string, string> = {
  asset: 'Assets',
  liability: 'Liabilities',
  equity: 'Equity',
  income: 'Income',
  expense: 'Expenses',
};

function startOfYear() {
  return `${new Date().getFullYear()}-01-01`;
}

function today() {
  return new Date().toISOString().split('T')[0];
}

/**
 * The trial balance: every account with what it was debited and credited, and
 * whether the two sides agree.
 *
 * Read from posted, un-reversed journal entries only — a draft entry is not yet
 * a fact about the business, and a reversed one has been undone. That is the
 * server's rule (TrialBalanceService); it is repeated here because it explains
 * why a figure somebody can see on a Transactions screen may not appear yet.
 */
export default function TrialBalancePage() {
  const { companyId } = useParams<{ companyId: string }>();
  const navigate = useNavigate();
  const { can } = useCompanyFeatures(companyId);
  const canRebuild = can('general_ledger', 'approve');

  const [data, setData] = useState<TrialBalance | null>(null);
  const [from, setFrom] = useState(startOfYear());
  const [to, setTo] = useState(today());
  const [loading, setLoading] = useState(true);
  const [rebuilding, setRebuilding] = useState(false);
  const [denied, setDenied] = useState(false);

  useEffect(() => {
    void load();
  }, [companyId, from, to]);

  async function load() {
    try {
      setLoading(true);
      setDenied(false);
      const res = await api.get(`/companies/${companyId}/reports/trial-balance`, {
        params: { from: from || undefined, to },
      });
      setData(res.data ?? null);
    } catch (err: any) {
      // A role without financial reports is a permission answer, not a broken
      // page — say so instead of showing an empty table that looks like books
      // with nothing in them.
      if (err?.response?.status === 403) setDenied(true);
      else toast.error(err?.response?.data?.message || 'Failed to load the trial balance');
    } finally {
      setLoading(false);
    }
  }

  async function rebuild() {
    if (
      !window.confirm(
        'Convert this company’s transactions, salary, advances, daily cash and COD '
          + 'settlements into journal entries?\n\nAnything already recorded is skipped, so this '
          + 'is safe to run more than once.',
      )
    ) {
      return;
    }
    try {
      setRebuilding(true);
      const res = await api.post(`/companies/${companyId}/accounting/rebuild-ledger`);
      toast.success(res.data?.message ?? 'Ledger rebuilt');
      if (res.data?.errors?.length) {
        toast.error(`${res.data.errors.length} row(s) could not be posted — see the journal.`);
      }
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to rebuild the ledger');
    } finally {
      setRebuilding(false);
    }
  }

  const grouped = useMemo(() => {
    const byType = new Map<string, TrialBalanceLine[]>();
    for (const line of data?.lines ?? []) {
      const key = byType.get(line.type) ?? [];
      key.push(line);
      byType.set(line.type, key);
    }
    return TYPE_ORDER.filter((t) => byType.has(t)).map((t) => ({
      type: t,
      lines: byType.get(t)!,
    }));
  }, [data]);

  const totals = data?.totals;

  return (
    <div className="space-y-4">
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold">
            <Scale className="h-6 w-6" /> Trial Balance
          </h1>
          <p className="text-sm text-muted-foreground">
            Every account&rsquo;s debits and credits from posted journal entries
          </p>
        </div>
        {canRebuild && (
          <Button variant="outline" disabled={rebuilding} onClick={rebuild}>
            <RefreshCw className={`mr-2 h-4 w-4 ${rebuilding ? 'animate-spin' : ''}`} />
            Rebuild from company data
          </Button>
        )}
      </div>

      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <div className="flex flex-wrap items-end gap-3">
            <div className="space-y-1">
              <Label className="text-xs">From</Label>
              <Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} className="w-[160px]" />
            </div>
            <div className="space-y-1">
              <Label className="text-xs">To</Label>
              <Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} className="w-[160px]" />
            </div>
          </div>
          {totals && (
            <Badge
              variant="outline"
              className={
                totals.balanced
                  ? 'border-emerald-200 bg-emerald-100 text-emerald-800'
                  : 'border-red-200 bg-red-100 text-red-800'
              }
            >
              {totals.balanced ? (
                <><CheckCircle2 className="mr-1 h-3 w-3" /> Balanced</>
              ) : (
                <><AlertTriangle className="mr-1 h-3 w-3" /> Out by {formatCurrency(Number(totals.difference))}</>
              )}
            </Badge>
          )}
        </CardHeader>
        <CardContent>
          {denied ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              Your role in this company does not include financial reports, so the trial balance
              cannot be shown. An owner or accountant can see it.
            </p>
          ) : loading ? (
            <div className="space-y-2">
              {[1, 2, 3, 4].map((i) => (
                <div key={i} className="h-10 animate-pulse rounded-md bg-muted" />
              ))}
            </div>
          ) : !data || data.lines.length === 0 ? (
            <div className="space-y-2 py-10 text-center">
              <p className="text-sm text-muted-foreground">
                No posted journal entries in this period.
              </p>
              {canRebuild && (
                <p className="text-xs text-muted-foreground">
                  If this company has transactions, salary or COD settlements recorded, press
                  &ldquo;Rebuild from company data&rdquo; to post them to the books. It also runs
                  nightly.
                </p>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                    <th className="px-2 py-2">Code</th>
                    <th className="px-2 py-2">Account</th>
                    <th className="px-2 py-2 text-right">Debit</th>
                    <th className="px-2 py-2 text-right">Credit</th>
                    <th className="px-2 py-2 text-right">Balance</th>
                  </tr>
                </thead>
                <tbody>
                  {grouped.map((group) => (
                    <Fragment key={group.type}>
                      <tr className="bg-muted/50">
                        <td colSpan={5} className="px-2 py-1.5 text-xs font-semibold uppercase">
                          {TYPE_LABELS[group.type] ?? group.type}
                        </td>
                      </tr>
                      {group.lines.map((line) => (
                        <tr
                          key={line.account_id}
                          className="cursor-pointer border-b last:border-0 hover:bg-muted/30"
                          title="Open this account's ledger"
                          onClick={() =>
                            navigate(
                              `/dashboard/companies/${companyId}/ledger`
                                + `?account=${line.account_id}&from=${from}&to=${to}`,
                            )
                          }
                        >
                          <td className="px-2 py-2 font-mono text-xs">{line.code}</td>
                          <td className="px-2 py-2">{line.name_en}</td>
                          <td className="px-2 py-2 text-right tabular-nums">
                            {formatCurrency(Number(line.debit_total))}
                          </td>
                          <td className="px-2 py-2 text-right tabular-nums">
                            {formatCurrency(Number(line.credit_total))}
                          </td>
                          <td className="px-2 py-2 text-right font-medium tabular-nums">
                            {formatCurrency(Number(line.balance))}
                          </td>
                        </tr>
                      ))}
                    </Fragment>
                  ))}
                </tbody>
                {totals && (
                  <tfoot>
                    <tr className="border-t-2 font-semibold">
                      <td className="px-2 py-2" colSpan={2}>
                        Total
                      </td>
                      <td className="px-2 py-2 text-right tabular-nums">
                        {formatCurrency(Number(totals.debit))}
                      </td>
                      <td className="px-2 py-2 text-right tabular-nums">
                        {formatCurrency(Number(totals.credit))}
                      </td>
                      <td className="px-2 py-2 text-right tabular-nums">
                        {totals.balanced ? '—' : formatCurrency(Number(totals.difference))}
                      </td>
                    </tr>
                  </tfoot>
                )}
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
