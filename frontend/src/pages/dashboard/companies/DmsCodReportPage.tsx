import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Banknote,
  Download,
  Loader2,
  Printer,
  RefreshCcw,
  ScanSearch,
  TrendingDown,
  Truck,
  Wallet,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import DmsCodReportPrint from '@/components/DmsCodReportPrint';
import type { PrintableCodRow } from '@/components/DmsCodReportPrint';

interface Row extends PrintableCodRow {
  vendor_ref?: string | null;
  raw?: Record<string, string> | null;
  fetched_at?: string | null;
}

interface Totals {
  lines: number;
  cod_amount: number;
  charge: number;
  net_amount: number;
}

function today(): string {
  return new Date().toLocaleDateString('en-CA');
}

function daysAgo(n: number): string {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toLocaleDateString('en-CA');
}

function amount(value?: number | string | null) {
  // Blank, not zero. "The report does not say" and "the report says nil" are
  // different facts and only one of them means nothing is owed.
  if (value === null || value === undefined || value === '') return '—';
  return formatCurrency(Number(value));
}

/**
 * The DMS panel's COD report.
 *
 * Read from what has been pulled rather than fetched live: the panel is scraped,
 * so each read is a login plus a handful of paged requests. A screen that went
 * to the panel on every view would be slow and would hammer somebody else's
 * admin panel for no gain.
 */
export default function DmsCodReportPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId!);
  const canEdit = can('dms_sync', 'edit');

  const [rows, setRows] = useState<Row[]>([]);
  const [totals, setTotals] = useState<Totals | null>(null);
  const [held, setHeld] = useState<number>(0);
  const [lastError, setLastError] = useState<string | null>(null);
  // When that failure happened. The line stays until a pull succeeds, so
  // without the time an old failure reads as today's.
  const [lastAttemptedAt, setLastAttemptedAt] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [pulling, setPulling] = useState(false);
  const [probing, setProbing] = useState(false);
  const [downloading, setDownloading] = useState(false);
  const [printing, setPrinting] = useState(false);
  const [probe, setProbe] = useState<{
    found: boolean;
    url?: string;
    landed?: string | null;
    description?: string;
    tables?: Array<{ headers: string[]; rows: number }>;
    headers: string[];
    unmapped: string[];
  } | null>(null);

  const [from, setFrom] = useState(daysAgo(30));
  const [to, setTo] = useState(today());
  const [vendor, setVendor] = useState('');
  // The vendors the connection knows, offered as you type, so a name does not
  // have to be spelt exactly as the panel spells it.
  const [vendorOptions, setVendorOptions] = useState<
    Array<{ vendor_name: string; dms_vendor_ref: string | null }>
  >([]);
  const [search, setSearch] = useState('');

  const params = useMemo(
    () => ({
      ...(from ? { from } : {}),
      ...(to ? { to } : {}),
      ...(vendor ? { vendor } : {}),
      ...(search ? { search } : {}),
    }),
    [from, to, vendor, search]
  );

  useEffect(() => {
    // Wait for /my-features: can() answers false while it is still loading, so
    // running first would decide permanently that this user cannot pull.
    if (!companyId || featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading, from, to, vendor, search]);

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    api
      .get(`/companies/${companyId}/dms-sync/vendors`)
      .then((res) => setVendorOptions(res.data?.data ?? []))
      // A missing list only loses the suggestions; typing still works.
      .catch(() => setVendorOptions([]));
  }, [companyId, featuresLoading]);

  async function loadData() {
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/dms-sync/cod-report`, {
        params: { ...params, per_page: 200 },
      });
      const body = res.data ?? {};
      setRows(body.data ?? []);
      // Totals come from the server over the whole filtered range, not summed
      // from the rows on screen — the question is what a period owes.
      setTotals(body.totals ?? null);
      setHeld(Number(body.held ?? 0));
      setLastError(body.last_error ?? null);
      setLastAttemptedAt(body.last_attempted_at ?? null);
    } catch (err: any) {
      // Deliberately not swallowed: a failure here set the table to zero rows
      // and said nothing, so every reason it can fail looked like "no COD in
      // this range" and the date filter got the blame.
      toast.error(err?.response?.data?.message || 'Could not load the COD report');
    } finally {
      setIsLoading(false);
    }
  }

  async function handlePull() {
    if (!from || !to) {
      toast.error('Pick a date range to pull.');
      return;
    }
    try {
      setPulling(true);
      const res = await api.post(`/companies/${companyId}/dms-sync/cod-report/refresh`, {
        from,
        to,
        ...(vendor ? { vendor } : {}),
      });
      const d = res.data ?? {};
      toast.success(`${d.stored ?? 0} COD line(s) pulled from the panel.`);
      await loadData();
    } catch (err: any) {
      const d = err?.response?.data;
      // The reason, not a generic failure. Every way this can fail — a refused
      // login, a blocked IP, a changed layout — has a message worth reading,
      // and throwing them away is what made the NCM sync unfixable for weeks.
      toast.error(d?.error || d?.message || 'The pull failed', { duration: 12_000 });
      await loadData();
    } finally {
      setPulling(false);
    }
  }

  async function handleProbe() {
    if (!from || !to) {
      toast.error('Pick a date range first.');
      return;
    }
    try {
      setProbing(true);
      const res = await api.post(`/companies/${companyId}/dms-sync/cod-report/probe`, {
        from,
        to,
        ...(vendor ? { vendor } : {}),
      });
      const d = res.data ?? {};
      setProbe({
        found: d.found !== false,
        url: d.url,
        landed: d.landed,
        description: d.description,
        tables: d.tables ?? [],
        headers: (d.headers ?? []).filter(Boolean),
        unmapped: d.unmapped ?? [],
      });
      toast.success(
        d.found === false
          ? 'The panel answered, but nothing on the page reads as the COD report.'
          : 'Read the report’s column headings.'
      );
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not read the report’s columns', {
        duration: 12_000,
      });
    } finally {
      setProbing(false);
    }
  }

  async function handleDownload() {
    try {
      setDownloading(true);
      // Through the API client, not a bare href: a plain link arrives
      // unauthenticated and saves a login page as .xlsx.
      const res = await api.get(`/companies/${companyId}/dms-sync/cod-report/export`, {
        params,
        responseType: 'blob',
      });
      const url = URL.createObjectURL(res.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'dms-cod-report.xlsx';
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      toast.error('Could not download the spreadsheet');
    } finally {
      setDownloading(false);
    }
  }

  const [printRows, setPrintRows] = useState<Row[]>([]);

  async function handlePrint() {
    try {
      setPrinting(true);
      // Every row in the range, not the 200 on screen: a statement that silently
      // prints the first page is worse than one that takes a moment.
      const all = await fetchAllPages<Row>(`/companies/${companyId}/dms-sync/cod-report`, params);
      setPrintRows(all.length ? all : rows);
    } catch {
      setPrintRows(rows);
    } finally {
      setPrinting(false);
    }
  }

  return (
    <div className="space-y-6">
      {printRows.length > 0 && (
        <DmsCodReportPrint
          rows={printRows}
          range={{ from, to }}
          totals={totals ?? undefined}
          onClose={() => setPrintRows([])}
        />
      )}

      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">DMS COD Report</h1>
          <p className="text-sm text-muted-foreground">
            COD collected per parcel, as the DMS panel reports it
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {canEdit && (
            <Button variant="outline" onClick={handlePull} disabled={pulling}>
              {pulling ? (
                <Loader2 className="mr-2 h-4 w-4 animate-spin" />
              ) : (
                <RefreshCcw className="mr-2 h-4 w-4" />
              )}
              {pulling ? 'Pulling…' : 'Pull from panel'}
            </Button>
          )}
          {canEdit && (
            <Button variant="outline" onClick={handleProbe} disabled={probing} title="Read the report's column headings without storing anything">
              {probing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ScanSearch className="mr-2 h-4 w-4" />}
              Check columns
            </Button>
          )}
          <Button variant="outline" onClick={handlePrint} disabled={printing || rows.length === 0}>
            {printing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Printer className="mr-2 h-4 w-4" />}
            PDF
          </Button>
          <Button variant="outline" onClick={handleDownload} disabled={downloading || rows.length === 0}>
            {downloading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Download className="mr-2 h-4 w-4" />}
            Excel
          </Button>
        </div>
      </div>

      {/* The last failure, where somebody wondering why the list is empty can
          see it — not only in storage/logs. */}
      {lastError && (
        <Card className="border-red-300 bg-red-50/60">
          <CardContent className="py-3 text-sm text-red-900">
            <span className="font-semibold">
              The last pull failed
              {lastAttemptedAt ? ` (${new Date(lastAttemptedAt).toLocaleString()})` : ''}:
            </span>{' '}
            {lastError}
            <span className="mt-1 block text-xs text-red-800">
              This message stays until a pull succeeds. Press “Pull from panel” to try again.
            </span>
          </CardContent>
        </Card>
      )}

      {probe && (
        <Card className={probe.found ? 'border-sky-300 bg-sky-50/50' : 'border-amber-400 bg-amber-50/60'}>
          <CardHeader className="pb-2">
            <CardTitle className={`text-base ${probe.found ? 'text-sky-900' : 'text-amber-900'}`}>
              {probe.found
                ? 'What the panel’s report actually has'
                : 'The panel answered, but this is not the COD report'}
            </CardTitle>
          </CardHeader>
          <CardContent
            className={`space-y-2 text-sm ${probe.found ? 'text-sky-900' : 'text-amber-900'}`}
          >
            {/* The unreadable case, which is the one this button exists for.
                Every table the page had, with its headings — enough to tell a
                login page from a dashboard from a report whose columns are
                simply named differently than guessed. */}
            {!probe.found && (
              <>
                {probe.url && (
                  <div>
                    <span className="font-semibold">Asked:</span>{' '}
                    <code className="text-xs">{probe.url}</code>
                  </div>
                )}
                {probe.landed && (
                  <div>
                    <span className="font-semibold">Ended up at:</span>{' '}
                    <code className="text-xs">{probe.landed}</code>
                  </div>
                )}
                {probe.description && <p>{probe.description}</p>}
                {(probe.tables?.length ?? 0) > 0 && (
                  <div>
                    <span className="font-semibold">Tables on that page:</span>
                    <ul className="mt-1 list-disc space-y-0.5 pl-5 text-xs">
                      {probe.tables!.map((t, i) => (
                        <li key={i}>
                          {t.rows} row(s) —{' '}
                          {t.headers.length ? t.headers.join(' | ') : '(no header row)'}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}
                <p className="text-xs">
                  Send this to whoever maintains the integration: it says which page was
                  requested, where it ended up, and what was on it.
                </p>
              </>
            )}
            {probe.found && (
            <div>
              <span className="font-semibold">Columns found:</span>{' '}
              {probe.headers.length ? probe.headers.join(' | ') : '(no header row)'}
            </div>
            )}
            {probe.unmapped.length > 0 && (
              <div>
                <span className="font-semibold">Not being read:</span> {probe.unmapped.join(' | ')}
                <p className="mt-1 text-xs">
                  These columns exist on the report and nothing is mapped to them. If one of them
                  holds a figure that belongs here, say which and it gets added.
                </p>
              </div>
            )}
            <Button size="sm" variant="ghost" onClick={() => setProbe(null)}>
              Dismiss
            </Button>
          </CardContent>
        </Card>
      )}

      <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
        <StatCard
          title="Parcels in range"
          value={String(totals?.lines ?? 0)}
          icon={<Truck className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="COD collected"
          value={amount(totals?.cod_amount)}
          icon={<Banknote className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Charges"
          value={amount(totals?.charge)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard
          title="Net payable"
          value={amount(totals?.net_amount)}
          icon={<Wallet className="h-4 w-4 text-purple-500" />}
        />
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From</Label>
            <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To</Label>
            <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} className="w-40" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Vendor</Label>
            <Input
              value={vendor}
              onChange={(e) => setVendor(e.target.value)}
              placeholder="id or name"
              className="w-48"
              list="dms-cod-report-vendors"
            />
            <datalist id="dms-cod-report-vendors">
              {vendorOptions.map((v) => (
                <option
                  key={`${v.vendor_name}-${v.dms_vendor_ref ?? ''}`}
                  value={v.vendor_name}
                  label={v.dms_vendor_ref && /^\d+$/.test(v.dms_vendor_ref) ? `id ${v.dms_vendor_ref}` : undefined}
                />
              ))}
            </datalist>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Search</Label>
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="package or customer"
              className="w-56"
            />
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="pb-2">
          <CardTitle className="flex items-center gap-2 text-base">
            COD lines
            <Badge variant="secondary">{totals?.lines ?? 0}</Badge>
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <p className="py-8 text-center text-sm text-muted-foreground">Loading…</p>
          ) : rows.length === 0 ? (
            /* Two different facts with two different next steps. Printing
               "nothing has been pulled" when a thousand rows are held, just not
               in these dates, is how a working pull reads as a broken one. */
            <div className="py-8 text-center text-sm text-muted-foreground">
              {held > 0 ? (
                <>
                  <p>Nothing in these dates — {held} COD line(s) are held in total.</p>
                  <Button
                    variant="link"
                    onClick={() => {
                      setFrom('');
                      setTo('');
                    }}
                  >
                    Show all {held}
                  </Button>
                </>
              ) : (
                <p>
                  No COD lines have been pulled yet.
                  {canEdit
                    ? ' Pick a range and press “Pull from panel”.'
                    : ' Somebody with edit access needs to pull them.'}
                </p>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40">
                    <th className="px-3 py-2 text-left font-semibold">Date</th>
                    <th className="px-3 py-2 text-left font-semibold">Package</th>
                    <th className="px-3 py-2 text-left font-semibold">Vendor</th>
                    <th className="px-3 py-2 text-left font-semibold">Customer</th>
                    <th className="px-3 py-2 text-left font-semibold">Status</th>
                    <th className="px-3 py-2 text-right font-semibold">COD</th>
                    <th className="px-3 py-2 text-right font-semibold">Charge</th>
                    <th className="px-3 py-2 text-right font-semibold">Net</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0">
                      <td className="px-3 py-2">{r.date ? String(r.date).slice(0, 10) : '—'}</td>
                      <td className="px-3 py-2 font-mono text-xs">{r.package_no}</td>
                      <td className="px-3 py-2">{r.vendor_name || '—'}</td>
                      <td className="px-3 py-2">{r.customer || '—'}</td>
                      <td className="px-3 py-2">{r.status || '—'}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{amount(r.cod_amount)}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{amount(r.charge)}</td>
                      <td className="px-3 py-2 text-right tabular-nums font-medium">
                        {amount(r.net_amount)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {(totals?.lines ?? 0) > rows.length && (
                <p className="px-3 py-2 text-xs text-muted-foreground">
                  Showing {rows.length} of {totals?.lines}. Narrow the dates, or use Excel/PDF for
                  the whole range.
                </p>
              )}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
