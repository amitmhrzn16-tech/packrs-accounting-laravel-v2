import { useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Banknote, Download, Loader2, Receipt, RefreshCcw, ScanSearch, Truck, Wallet } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { needsPull, wholeRange } from '@/lib/codDates';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import { LoadingRows } from '@/components/ui/loading-rows';

/** One vendor's line of the panel's COD report, as the panel names its fields. */
interface Row {
  id: string;
  vendor_name: string;
  from_date: string;
  to_date: string;
  last_package_created_date: string | null;
  total_packages: number | null;
  total_cancelled_packages: number | null;
  total_ongoing_packages: number | null;
  total_left_for_invoice: number | null;
  total_invoiced_packages: number | null;
  total_release_cod_amount: number | null;
  total_ongoing_cod_amount: number | null;
  total_ready_to_bill_amount: number | null;
  total_invoiced_amount: number | null;
  total_delivery_charges_earned: number | null;
  total_pending_delivery_charges: number | null;
  total_actual_payment_to_be_collected: number | null;
  fetched_at?: string | null;
}

type Totals = Record<string, number> & { vendors: number };

interface HeldRange {
  from: string;
  to: string;
  vendors: number;
  fetched_at: string | null;
}

const COLUMNS: Array<{ key: keyof Row; label: string; money?: boolean }> = [
  { key: 'total_packages', label: 'Packages' },
  { key: 'total_cancelled_packages', label: 'Cancelled' },
  { key: 'total_ongoing_packages', label: 'Ongoing' },
  { key: 'total_left_for_invoice', label: 'Left for invoice' },
  { key: 'total_invoiced_packages', label: 'Invoiced' },
  { key: 'total_release_cod_amount', label: 'Released COD', money: true },
  { key: 'total_ongoing_cod_amount', label: 'Ongoing COD', money: true },
  { key: 'total_ready_to_bill_amount', label: 'Ready to bill', money: true },
  { key: 'total_invoiced_amount', label: 'Invoiced amount', money: true },
  { key: 'total_delivery_charges_earned', label: 'Charges earned', money: true },
  { key: 'total_pending_delivery_charges', label: 'Pending charges', money: true },
  { key: 'total_actual_payment_to_be_collected', label: 'To be collected', money: true },
];

function today(): string {
  return new Date().toLocaleDateString('en-CA');
}

function daysAgo(n: number): string {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toLocaleDateString('en-CA');
}

function amount(value?: number | string | null) {
  if (value === null || value === undefined || value === '') return '—';
  return formatCurrency(Number(value));
}

function count(value?: number | string | null) {
  if (value === null || value === undefined || value === '') return '—';
  return Number(value).toLocaleString();
}

/**
 * The DMS panel's COD report: one line per vendor for a date range.
 *
 * Read from what has been pulled, not fetched live. Each pull is kept for its
 * own date range, so the dates here pick which pull to show. Dates nothing is
 * kept for are pulled once by themselves, for anybody who may pull.
 */
export default function DmsCodReportPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId!);
  const canEdit = can('dms_cod_report', 'edit');

  const [rows, setRows] = useState<Row[]>([]);
  const [totals, setTotals] = useState<Totals | null>(null);
  const [ranges, setRanges] = useState<HeldRange[]>([]);
  const [lastError, setLastError] = useState<string | null>(null);
  const [lastAttemptedAt, setLastAttemptedAt] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [pulling, setPulling] = useState(false);
  const [probing, setProbing] = useState(false);
  const [downloading, setDownloading] = useState(false);
  const [probe, setProbe] = useState<{
    found: boolean;
    url?: string;
    description?: string;
    headers: string[];
    unmapped: string[];
  } | null>(null);

  const [from, setFrom] = useState(daysAgo(30));
  const [to, setTo] = useState(today());
  // Which vendor to pull. Empty pulls every vendor, as on the panel.
  const [vendor, setVendor] = useState('');
  const [vendorOptions, setVendorOptions] = useState<
    Array<{ vendor_name: string; dms_vendor_ref: string | null }>
  >([]);
  const [search, setSearch] = useState('');
  // Only the vendors with no COD that still have something to bill.
  const [zeroOnly, setZeroOnly] = useState(false);
  const [zeroCount, setZeroCount] = useState(0);

  // Which load is the newest, so a slow answer for the dates before can't land on top of it.
  const loadNumber = useRef(0);
  // Goes up after a pull. The dates may have changed while it ran, and the list is for the ones picked now.
  const [reload, setReload] = useState(0);
  const asked = useRef(new Set<string>());
  // The dates whose answer is on the page, so an empty list is known to be theirs.
  const [answered, setAnswered] = useState('');
  const readAt = rows.reduce((last, r) => (r.fetched_at && r.fetched_at > last ? r.fetched_at : last), '');
  const datesReady = wholeRange(from, to);

  const params = useMemo(
    () => ({
      ...(from ? { from } : {}),
      ...(to ? { to } : {}),
      ...(search ? { search } : {}),
      ...(zeroOnly ? { zero_cod: 1 } : {}),
    }),
    [from, to, search, zeroOnly]
  );

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading, from, to, search, zeroOnly, reload]);

  // Nothing kept for these dates: ask the panel, once the typing has stopped.
  useEffect(() => {
    if (!companyId || featuresLoading || isLoading || pulling || answered !== `${from}:${to}`) return;
    const filtered = Boolean(search || zeroOnly || vendor);
    if (!needsPull({ from, to, kept: rows.length, filtered, canPull: canEdit, asked: asked.current })) return;
    const timer = setTimeout(() => handlePull(), 1200);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading, isLoading, pulling, answered, from, to, search, zeroOnly, vendor, rows.length, canEdit]);

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    api
      .get(`/companies/${companyId}/dms-sync/vendors`)
      .then((res) => setVendorOptions(res.data?.data ?? []))
      .catch(() => setVendorOptions([]));
  }, [companyId, featuresLoading]);

  async function loadData() {
    const mine = ++loadNumber.current;
    // Each pull is for its own two dates. With one missing, overlapping pulls would be added
    // together, and with From after To the list for the dates before would stay on the page.
    if (!datesReady) {
      setRows([]);
      setTotals(null);
      setIsLoading(false);
      return;
    }
    try {
      setIsLoading(true);
      const res = await api.get(`/companies/${companyId}/dms-sync/cod-report`, {
        params: { ...params, per_page: 500 },
      });
      if (mine !== loadNumber.current) return;
      const body = res.data ?? {};
      setAnswered(`${from}:${to}`);
      setRows(body.data ?? []);
      setTotals(body.totals ?? null);
      setZeroCount(body.zero_cod ?? 0);
      setRanges(body.ranges ?? []);
      setLastError(body.last_error ?? null);
      setLastAttemptedAt(body.last_attempted_at ?? null);
    } catch (err: any) {
      if (mine !== loadNumber.current) return;
      setRows([]);
      setTotals(null);
      toast.error(err?.response?.data?.message || 'Could not load the COD report');
    } finally {
      if (mine === loadNumber.current) setIsLoading(false);
    }
  }

  async function handlePull() {
    if (!from || !to) {
      toast.error('Pick a date range to pull.');
      return;
    }
    try {
      setPulling(true);
      if (!vendor) asked.current.add(`${from}:${to}`);
      const res = await api.post(`/companies/${companyId}/dms-sync/cod-report/refresh`, {
        from,
        to,
        ...(vendor ? { vendor } : {}),
      });
      toast.success(`${res.data?.stored ?? 0} vendor line(s) pulled from the panel.`);
    } catch (err: any) {
      const d = err?.response?.data;
      toast.error(d?.error || d?.message || 'The pull failed', { duration: 12_000 });
    } finally {
      setPulling(false);
      setReload((n) => n + 1);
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
        description: d.description,
        headers: d.headers ?? [],
        unmapped: d.unmapped ?? [],
      });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not check the report', { duration: 12_000 });
    } finally {
      setProbing(false);
    }
  }

  async function handleDownload() {
    try {
      setDownloading(true);
      const res = await api.get(`/companies/${companyId}/dms-sync/cod-report/export`, {
        params,
        responseType: 'blob',
      });
      const url = URL.createObjectURL(res.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = `dms-cod-report-${from}-to-${to}.xlsx`;
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      toast.error('Could not download the spreadsheet');
    } finally {
      setDownloading(false);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">DMS COD Report</h1>
          <p className="text-sm text-muted-foreground">
            Each vendor's packages and COD for the dates picked, as the DMS panel reports them
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {canEdit && (
            <Button variant="outline" onClick={handlePull} disabled={pulling}>
              {pulling ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCcw className="mr-2 h-4 w-4" />}
              {pulling ? 'Pulling…' : 'Pull from panel'}
            </Button>
          )}
          {canEdit && (
            <Button variant="outline" onClick={handleProbe} disabled={probing} title="Ask the panel once without storing anything">
              {probing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ScanSearch className="mr-2 h-4 w-4" />}
              Check connection
            </Button>
          )}
          <Button variant="outline" onClick={handleDownload} disabled={downloading || rows.length === 0}>
            {downloading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Download className="mr-2 h-4 w-4" />}
            Excel
          </Button>
        </div>
      </div>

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
              {probe.found ? 'The panel answered with the COD report' : 'The panel did not answer with the COD report'}
            </CardTitle>
          </CardHeader>
          <CardContent className={`space-y-2 text-sm ${probe.found ? 'text-sky-900' : 'text-amber-900'}`}>
            {probe.url && (
              <div>
                <span className="font-semibold">Asked:</span> <code className="text-xs">{probe.url}</code>
              </div>
            )}
            {probe.description && <p>{probe.description}</p>}
            {probe.found && (
              <div>
                <span className="font-semibold">Fields:</span> {probe.headers.join(' | ') || '(none)'}
              </div>
            )}
            {probe.unmapped.length > 0 && (
              <div>
                <span className="font-semibold">New fields not shown here:</span> {probe.unmapped.join(' | ')}
              </div>
            )}
            <Button size="sm" variant="ghost" onClick={() => setProbe(null)}>
              Dismiss
            </Button>
          </CardContent>
        </Card>
      )}

      <div className="grid grid-cols-2 gap-4 md:grid-cols-5">
        <StatCard
          title="Packages"
          value={count(totals?.total_packages)}
          icon={<Truck className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Released COD"
          value={amount(totals?.total_release_cod_amount)}
          icon={<Banknote className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Ongoing COD"
          value={amount(totals?.total_ongoing_cod_amount)}
          icon={<Banknote className="h-4 w-4 text-amber-500" />}
        />
        <StatCard
          title="Ready to bill"
          value={amount(totals?.total_ready_to_bill_amount)}
          icon={<Receipt className="h-4 w-4 text-sky-500" />}
        />
        <StatCard
          title="To be collected"
          value={amount(totals?.total_actual_payment_to_be_collected)}
          icon={<Wallet className="h-4 w-4 text-purple-500" />}
        />
      </div>

      <Card>
        <CardContent className="grid grid-cols-2 items-end gap-3 pt-4 sm:flex sm:flex-wrap sm:pt-5">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From</Label>
            <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="sm:w-40" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To</Label>
            <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} className="sm:w-40" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Vendor to pull</Label>
            <Input
              value={vendor}
              onChange={(e) => setVendor(e.target.value)}
              placeholder="empty for all vendors"
              className="sm:w-52"
              list="dms-cod-report-vendors"
            />
            <datalist id="dms-cod-report-vendors">
              {vendorOptions.map((v) => (
                <option key={`${v.vendor_name}-${v.dms_vendor_ref ?? ''}`} value={v.vendor_name} />
              ))}
            </datalist>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Find vendor</Label>
            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="name" className="sm:w-48" />
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="pb-2">
          <CardTitle className="flex items-center gap-2 text-base">
            Vendors
            <Badge variant="secondary">{totals?.vendors ?? 0}</Badge>
          </CardTitle>
          <div className="flex flex-wrap gap-2 pt-2">
            <Button size="sm" variant={zeroOnly ? 'ghost' : 'secondary'} aria-pressed={!zeroOnly} onClick={() => setZeroOnly(false)}>All vendors</Button>
            <Button size="sm" variant={zeroOnly ? 'secondary' : 'ghost'} aria-pressed={zeroOnly} onClick={() => setZeroOnly(true)}>
              Zero COD, still to bill ({zeroCount})
            </Button>
          </div>
          {readAt && (
            <p className="text-sm text-muted-foreground">
              {from} to {to}, read from the DMS on {new Date(readAt).toLocaleString()}.
            </p>
          )}
          {zeroOnly && (
            <p className="text-sm text-muted-foreground">
              No COD to pay these vendors, but delivered parcels without an invoice, or charges not paid yet. Make their bills on COD Cashout, under Delivery bills.
            </p>
          )}
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <LoadingRows />
          ) : rows.length === 0 ? (
            <div className="space-y-2 py-8 text-center text-sm text-muted-foreground">
              {!datesReady ? <p>Pick both dates, with From on or before To.</p> : pulling ? <p>Getting these dates from the DMS. This can take a minute.</p> : zeroOnly && ranges.some((r) => r.from === from && r.to === to) ? <p>No vendor with zero COD has anything left to bill for these dates.</p> : <p>
                Nothing has been pulled for {from || '…'} to {to || '…'}.
                {canEdit ? ' Press “Pull from panel” to get it.' : ' Somebody with edit access needs to pull it.'}
              </p>}
              {ranges.length > 0 && (
                <div>
                  <p>Dates already pulled:</p>
                  <div className="mt-1 flex flex-wrap justify-center gap-2">
                    {ranges.map((r) => (
                      <Button
                        key={`${r.from}-${r.to}`}
                        size="sm"
                        variant="outline"
                        onClick={() => {
                          setFrom(r.from);
                          setTo(r.to);
                        }}
                      >
                        {r.from} to {r.to} ({r.vendors})
                      </Button>
                    ))}
                  </div>
                </div>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40">
                    <th className="sticky left-0 bg-muted px-3 py-2 text-left font-semibold">Vendor</th>
                    <th className="px-3 py-2 text-left font-semibold">Last package</th>
                    {COLUMNS.map((c) => (
                      <th key={c.key} className="whitespace-nowrap px-3 py-2 text-right font-semibold">
                        {c.label}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0">
                      <td className="sticky left-0 bg-card px-3 py-2 font-medium">{r.vendor_name}</td>
                      <td className="px-3 py-2">{r.last_package_created_date ? String(r.last_package_created_date).slice(0, 10) : '—'}</td>
                      {COLUMNS.map((c) => (
                        <td key={c.key} className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                          {c.money ? amount(r[c.key] as number | null) : count(r[c.key] as number | null)}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
                {totals && (
                  <tfoot>
                    <tr className="border-t bg-muted/30 font-semibold">
                      <td className="sticky left-0 bg-muted px-3 py-2">Total</td>
                      <td className="px-3 py-2" />
                      {COLUMNS.map((c) => (
                        <td key={c.key} className="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                          {c.money ? amount(totals[c.key as string]) : count(totals[c.key as string])}
                        </td>
                      ))}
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
