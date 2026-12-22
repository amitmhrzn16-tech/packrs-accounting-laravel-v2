import { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, BookCheck, Download, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import {
  STATUS_LABELS,
  differs,
  enteredMessage,
  monthName,
  needsLooking,
  type BooksCompare,
  type MonthFigures,
  type NcmTransferRow,
} from '@/lib/ncmBooks';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Props {
  companyId: string | undefined;
  /** May ask NCM for transfers. */
  canPull: boolean;
  /** May write the entries: NCM edit, and add on daily cash and expenses. */
  canEnter: boolean;
  /** May drop an automatic entry in favour of a typed one. */
  canRemove: boolean;
  /** Something changed, so the page around this should read again. */
  onChanged: () => void;
}

/** Local dates, not UTC: before 5:45 in the morning those are different days here. */
function isoDate(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function startOfMonth(): string {
  const d = new Date();
  return isoDate(new Date(d.getFullYear(), d.getMonth(), 1));
}

/**
 * NCM's COD transfers against the books: pull them, enter them, and see month
 * by month whether both sides say the same.
 */
export default function NcmTransfersInBooks({ companyId, canPull, canEnter, canRemove, onChanged }: Props) {
  const [range, setRange] = useState({ from: startOfMonth(), to: isoDate(new Date()) });
  const [compare, setCompare] = useState<BooksCompare | null>(null);
  const [rows, setRows] = useState<NcmTransferRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState<string | null>(null);
  const [autoFrom, setAutoFrom] = useState(isoDate(new Date()));

  const base = `/companies/${companyId}/ncm/cod-transfers`;

  const load = useCallback(async () => {
    if (!range.from || !range.to || range.from > range.to) return;
    try {
      const [booksRes, rowsRes] = await Promise.all([
        api.get(`${base}/books`, { params: range }),
        api.get(base, { params: { ...range, with_books: 1, per_page: 200 } }),
      ]);
      setCompare(booksRes.data);
      setRows(rowsRes.data?.data ?? []);
      if (booksRes.data?.automatic?.from) setAutoFrom(booksRes.data.automatic.from);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not compare NCM with the books');
    } finally {
      setLoading(false);
    }
  }, [base, range]);

  useEffect(() => {
    load();
  }, [load]);

  // While NCM is being read, look again every ten seconds. The server clears
  // the request when it is done, which is what stops this.
  const pulling = compare?.pull.waiting ?? false;
  useEffect(() => {
    if (!pulling) return;
    const timer = setInterval(load, 10_000);
    return () => clearInterval(timer);
  }, [pulling, load]);

  async function act(key: string, call: () => Promise<string>) {
    try {
      setBusy(key);
      toast.success(await call());
      await load();
      onChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(null);
    }
  }

  const pull = () =>
    act('pull', async () => (await api.post(`${base}/pull`, range)).data?.message ?? 'Asked NCM');

  const enter = (row?: NcmTransferRow, anyway = false) =>
    act(row?.id ?? 'enter', async () => {
      const res = await api.post(`${base}/enter`, {
        ...range,
        ...(row ? { ids: [row.id], anyway } : {}),
      });
      return enteredMessage(res.data);
    });

  const keepTyped = (row: NcmTransferRow) =>
    act(row.id, async () => {
      await api.post(`${base}/${row.id}/keep-typed`);
      return 'The automatic entry was removed and the typed one kept';
    });

  const setAutomatic = (on: boolean) =>
    act('automatic', async () => {
      await api.put(`${base}/automatic`, { on, from: autoFrom });
      return on ? `New transfers from ${formatDate(autoFrom)} are entered as pending` : 'Automatic entry is off';
    });

  const look = needsLooking(rows);
  const ready = compare?.total.counts.ready ?? 0;
  const setup = compare?.setup;

  return (
    <Card>
      <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <CardTitle className="flex items-center gap-2 text-base">
            <BookCheck className="h-4 w-4" /> NCM COD transfers in the books
          </CardTitle>
          <p className="mt-1 max-w-xl text-xs text-muted-foreground">
            Each transfer goes in as the COD NCM collected, the charges it kept, and any rebate. Every
            entry starts pending. Entries typed by hand are left as they are.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Input
            type="date"
            value={range.from}
            max={range.to || undefined}
            onChange={(e) => setRange({ ...range, from: e.target.value })}
            className="w-[150px]"
            aria-label="NCM transfers from"
          />
          <span className="text-xs text-muted-foreground">to</span>
          <Input
            type="date"
            value={range.to}
            min={range.from || undefined}
            onChange={(e) => setRange({ ...range, to: e.target.value })}
            className="w-[150px]"
            aria-label="NCM transfers to"
          />
          {canPull && (
            <Button variant="outline" size="sm" onClick={pull} disabled={busy !== null || pulling}>
              {pulling || busy === 'pull' ? (
                <Loader2 className="mr-1 h-4 w-4 animate-spin" />
              ) : (
                <Download className="mr-1 h-4 w-4" />
              )}
              {pulling ? 'Reading NCM...' : 'Pull from NCM'}
            </Button>
          )}
          {canEnter && ready > 0 && (
            <Button size="sm" onClick={() => enter()} disabled={busy !== null || Boolean(setup?.missing)}>
              {busy === 'enter' && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}
              Enter {ready} as pending
            </Button>
          )}
        </div>
      </CardHeader>

      <CardContent className="space-y-4">
        {setup?.missing && (
          <p className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            {setup.missing}
          </p>
        )}

        {canEnter && compare && (
          <div className="flex flex-wrap items-center gap-3 rounded-md border p-3">
            <label className="flex items-center gap-2 text-sm font-medium">
              <input
                type="checkbox"
                className="h-4 w-4"
                checked={compare.automatic.on}
                disabled={busy !== null || (!compare.automatic.on && Boolean(setup?.missing))}
                onChange={(e) => setAutomatic(e.target.checked)}
              />
              Enter new transfers automatically
            </label>
            <div className="flex items-center gap-2">
              <Label htmlFor="ncm-auto-from" className="text-xs text-muted-foreground">
                for transfers from
              </Label>
              <Input
                id="ncm-auto-from"
                type="date"
                value={autoFrom}
                disabled={compare.automatic.on}
                onChange={(e) => setAutoFrom(e.target.value)}
                className="w-[150px]"
              />
            </div>
            <p className="w-full text-xs text-muted-foreground">
              Runs with the hourly sync. Once it is on, NCM no longer needs typing by hand.
              {setup?.person && setup.payment_method && (
                <> Entries go under {setup.person}, {setup.payment_method.replace(/_/g, ' ')}.</>
              )}
            </p>
          </div>
        )}

        {loading ? (
          <div className="h-24 animate-pulse rounded bg-muted" />
        ) : !compare || compare.months.length === 0 ? (
          <p className="py-6 text-center text-sm text-muted-foreground">
            No NCM transfers held for these dates. Pull them from NCM to compare.
          </p>
        ) : (
          <MonthTable compare={compare} />
        )}

        {compare && (compare.total.not_compared ?? 0) > 0 && (
          <p className="text-xs text-muted-foreground">
            {compare.total.not_compared} typed{' '}
            {compare.total.not_compared === 1 ? 'entry is' : 'entries are'} not compared yet, because
            NCM has not been read for those days. Pull these dates from NCM to check them.
          </p>
        )}

        {compare && compare.total.typed_only.length > 0 && (
          <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            <p className="flex items-center gap-2 font-medium">
              <AlertTriangle className="h-4 w-4" /> In the books under NCM, but no transfer says so
            </p>
            <ul className="mt-1 space-y-0.5 text-xs">
              {compare.total.typed_only.map((e, i) => (
                <li key={i}>
                  {formatDate(e.date)}: {e.kind} {formatCurrency(e.amount)} ({e.status})
                </li>
              ))}
            </ul>
          </div>
        )}

        {look.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                  <th className="px-2 py-2">Transfer</th>
                  <th className="px-2 py-2 text-right">COD</th>
                  <th className="px-2 py-2 text-right">Charges</th>
                  <th className="px-2 py-2 text-right">Rebate</th>
                  <th className="px-2 py-2 text-right">Paid</th>
                  <th className="px-2 py-2">Books</th>
                  <th className="px-2 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {look.map((t) => (
                  <tr key={t.id} className="border-b align-top last:border-0">
                    <td className="px-2 py-2 whitespace-nowrap">
                      <div className="font-mono text-xs">{t.cod_id}</div>
                      <div className="text-xs text-muted-foreground">
                        {t.transfer_date ? formatDate(t.transfer_date) : '-'}
                      </div>
                    </td>
                    <Money value={t.statement_cod} />
                    <Money value={t.statement_charge} />
                    <Money value={t.statement_credit} />
                    <Money value={t.amount} />
                    <td className="px-2 py-2">
                      <Badge variant={t.books!.status === 'check' ? 'destructive' : 'secondary'}>
                        {STATUS_LABELS[t.books!.status]}
                      </Badge>
                      {t.books!.note && (
                        <p className="mt-1 max-w-sm text-xs text-muted-foreground">{t.books!.note}</p>
                      )}
                    </td>
                    <td className="px-2 py-2">
                      <div className="flex justify-end gap-1">
                        {canEnter && t.books!.status === 'ready' && (
                          <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => enter(t)}>
                            Enter
                          </Button>
                        )}
                        {canEnter && t.books!.can_force && (
                          <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => enter(t, true)}>
                            Enter anyway
                          </Button>
                        )}
                        {canRemove && t.books!.can_keep_typed && (
                          <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => keepTyped(t)}>
                            Keep the typed one
                          </Button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </CardContent>
    </Card>
  );
}

function Money({ value }: { value: number | string | null | undefined }) {
  return (
    <td className="px-2 py-2 text-right tabular-nums">
      {value === null || value === undefined ? '-' : formatCurrency(Number(value))}
    </td>
  );
}

function MonthTable({ compare }: { compare: BooksCompare }) {
  const rows: Array<{ label: string; m: MonthFigures }> = compare.months.map((m) => ({
    label: monthName(m.month ?? ''),
    m,
  }));
  if (rows.length > 1) rows.push({ label: 'Total', m: compare.total });

  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b text-left text-xs uppercase text-muted-foreground">
            <th className="px-2 py-2">Month</th>
            <th className="px-2 py-2" />
            <th className="px-2 py-2 text-right">COD collected</th>
            <th className="px-2 py-2 text-right">Charges</th>
            <th className="px-2 py-2 text-right">Rebate</th>
            <th className="px-2 py-2 text-right">Paid to bank</th>
          </tr>
        </thead>
        {rows.map(({ label, m }) => (
          <tbody key={label} className="border-b last:border-0">
            <tr>
              <td className="px-2 pt-2 align-top" rowSpan={3}>
                <div className="font-medium">{label}</div>
                <div className="text-xs text-muted-foreground">
                  {m.transfers} transfer{m.transfers === 1 ? '' : 's'}, {m.counts.in_books} in the books
                </div>
              </td>
              <td className="px-2 pt-2 text-xs text-muted-foreground">NCM</td>
              <Money value={m.ncm.cod} />
              <Money value={m.ncm.charge} />
              <Money value={m.ncm.credit} />
              <Money value={m.ncm.net} />
            </tr>
            <tr>
              <td className="px-2 text-xs text-muted-foreground">Books</td>
              <Money value={m.books.collection} />
              <Money value={m.books.charge} />
              <Money value={m.books.credit} />
              <Money value={m.books.net} />
            </tr>
            <tr>
              <td className="px-2 pb-2 text-xs text-muted-foreground">Difference</td>
              {(['collection', 'charge', 'credit', 'net'] as const).map((k) => (
                <td
                  key={k}
                  className={`px-2 pb-2 text-right font-medium tabular-nums ${
                    differs(m.difference[k], m.transfers) ? 'text-red-600' : 'text-muted-foreground'
                  }`}
                >
                  {formatCurrency(m.difference[k])}
                </td>
              ))}
            </tr>
          </tbody>
        ))}
      </table>
    </div>
  );
}
