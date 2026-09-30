import { useEffect, useState } from 'react';
import { useSearchParams, useParams } from 'react-router-dom';
import { BookOpen } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface AccountOption {
  id: number;
  code: string;
  name_en: string;
  type: string;
  is_active?: boolean;
}

interface LedgerLine {
  entry_id: number;
  entry_no: string | null;
  entry_date: string;
  memo: string | null;
  debit: string;
  credit: string;
  running_balance: string;
}

interface Ledger {
  account: { id: number; code: string; name_en: string; type: string; normal_balance: string };
  from: string;
  to: string;
  opening_balance: string;
  lines: LedgerLine[];
  closing_balance: string;
}

function startOfYear() {
  return `${new Date().getFullYear()}-01-01`;
}

function today() {
  return new Date().toISOString().split('T')[0];
}

/**
 * One account, line by line, with the balance carried down the page.
 *
 * Opening balance is not merely the first row's total: it is the account's own
 * opening figure plus everything posted before the range, which is what makes a
 * narrow date window still tell the truth about where the account stands.
 *
 * Reached from the trial balance by clicking an account, so the query string
 * carries the selection and the range — a ledger somebody can link to and come
 * back to is worth more than one that resets to the current year.
 */
export default function LedgerPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [params, setParams] = useSearchParams();

  const [accounts, setAccounts] = useState<AccountOption[]>([]);
  const [accountId, setAccountId] = useState(params.get('account') ?? '');
  const [from, setFrom] = useState(params.get('from') || startOfYear());
  const [to, setTo] = useState(params.get('to') || today());
  const [ledger, setLedger] = useState<Ledger | null>(null);
  const [loading, setLoading] = useState(false);
  const [denied, setDenied] = useState(false);

  useEffect(() => {
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/accounts`);
        const rows: AccountOption[] = res.data?.data ?? [];
        setAccounts(rows);
        // Nothing chosen and nothing in the URL: pick the first account rather
        // than show an empty page with a dropdown nobody has touched.
        if (!accountId && rows.length > 0) setAccountId(String(rows[0].id));
      } catch (err: any) {
        if (err?.response?.status === 403) setDenied(true);
        else toast.error('Failed to load the chart of accounts');
      }
    })();
  }, [companyId]);

  useEffect(() => {
    if (!accountId) return;
    // Keep the address bar in step, so this view can be linked and revisited.
    setParams({ account: accountId, from, to }, { replace: true });
    void load();
  }, [accountId, from, to]);

  async function load() {
    try {
      setLoading(true);
      setDenied(false);
      const res = await api.get(`/companies/${companyId}/reports/ledger/${accountId}`, {
        params: { from, to },
      });
      setLedger(res.data ?? null);
    } catch (err: any) {
      if (err?.response?.status === 403) setDenied(true);
      else toast.error(err?.response?.data?.message || 'Failed to load the ledger');
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-semibold">
          <BookOpen className="h-6 w-6" /> Ledger
        </h1>
        <p className="text-sm text-muted-foreground">
          Every posted line against one account, with the balance carried down
        </p>
      </div>

      <Card>
        <CardHeader className="flex flex-wrap items-end gap-3">
          <div className="space-y-1">
            <Label className="text-xs">Account</Label>
            <Select value={accountId} onValueChange={setAccountId}>
              <SelectTrigger className="w-[320px]">
                <SelectValue placeholder="Choose an account" />
              </SelectTrigger>
              <SelectContent>
                {accounts.map((a) => (
                  <SelectItem key={a.id} value={String(a.id)}>
                    {a.code} — {a.name_en}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs">From</Label>
            <Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} className="w-[160px]" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs">To</Label>
            <Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} className="w-[160px]" />
          </div>
        </CardHeader>
        <CardContent>
          {denied ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              Your role in this company does not include financial reports, so the ledger cannot be
              shown.
            </p>
          ) : !accountId ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              Choose an account to see its ledger.
            </p>
          ) : loading ? (
            <div className="space-y-2">
              {[1, 2, 3, 4].map((i) => (
                <div key={i} className="h-10 animate-pulse rounded-md bg-muted" />
              ))}
            </div>
          ) : !ledger ? (
            <p className="py-10 text-center text-sm text-muted-foreground">Nothing to show.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                    <th className="px-2 py-2">Date</th>
                    <th className="px-2 py-2">Entry</th>
                    <th className="px-2 py-2">Memo</th>
                    <th className="px-2 py-2 text-right">Debit</th>
                    <th className="px-2 py-2 text-right">Credit</th>
                    <th className="px-2 py-2 text-right">Balance</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="border-b bg-muted/40">
                    <td className="px-2 py-2 text-xs" colSpan={5}>
                      Opening balance as at {formatDate(ledger.from)}
                    </td>
                    <td className="px-2 py-2 text-right font-medium tabular-nums">
                      {formatCurrency(Number(ledger.opening_balance))}
                    </td>
                  </tr>
                  {ledger.lines.length === 0 ? (
                    <tr>
                      <td colSpan={6} className="px-2 py-8 text-center text-sm text-muted-foreground">
                        No movement on this account in this period.
                      </td>
                    </tr>
                  ) : (
                    ledger.lines.map((line, i) => (
                      <tr key={`${line.entry_id}-${i}`} className="border-b last:border-0 hover:bg-muted/30">
                        <td className="px-2 py-2 whitespace-nowrap">{formatDate(line.entry_date)}</td>
                        <td className="px-2 py-2 font-mono text-xs">{line.entry_no || '—'}</td>
                        <td className="max-w-[320px] px-2 py-2">
                          <span className="block truncate">{line.memo || '—'}</span>
                        </td>
                        <td className="px-2 py-2 text-right tabular-nums">
                          {Number(line.debit) ? formatCurrency(Number(line.debit)) : '—'}
                        </td>
                        <td className="px-2 py-2 text-right tabular-nums">
                          {Number(line.credit) ? formatCurrency(Number(line.credit)) : '—'}
                        </td>
                        <td className="px-2 py-2 text-right tabular-nums">
                          {formatCurrency(Number(line.running_balance))}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 font-semibold">
                    <td className="px-2 py-2" colSpan={5}>
                      Closing balance as at {formatDate(ledger.to)}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {formatCurrency(Number(ledger.closing_balance))}
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
