import { Fragment, useCallback, useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { ChevronDown, Download, HandCoins, Loader2, Receipt, RefreshCcw, Truck, Wallet } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { cn, formatCurrency } from '@/lib/utils';
import { monthName, notYet, rowWords, shown, type RebateBook, type RebateRow, type Show } from '@/lib/vendorRebates';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { RebateAmounts } from '@/components/rebates/RebateAmounts';
import { RebateVendors } from '@/components/rebates/RebateVendors';
import { RebateDetail } from '@/components/rebates/RebateDetail';
import { StatCard } from '@/components/dashboard/StatCard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { LoadingRows } from '@/components/ui/loading-rows';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });
const TABS: [Show, string][] = [['all', 'All'], ['open', 'To approve'], ['approved', 'Approved'], ['given', 'Given']];

/**
 * What each vendor gets back for a month: its parcels and delivery charges from
 * the DMS's invoices, and the amounts set here or in marketing. Nothing here
 * pays anybody, makes an entry or changes a cashout.
 */
export default function VendorRebatesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('vendor_rebates', 'edit');
  const canApprove = can('vendor_rebates', 'approve');
  const [book, setBook] = useState<RebateBook | null>(null);
  const [busy, setBusy] = useState(false);
  const [show, setShow] = useState<Show>('all');
  const [q, setQ] = useState('');
  const [open, setOpen] = useState<string | null>(null);
  const [picked, setPicked] = useState<string[]>([]);
  const base = `/companies/${companyId}/vendor-rebates`;

  const load = useCallback((month?: string) => api.get(base, { params: month ? { month } : {} })
    .then((res) => setBook(res.data))
    .catch((err) => toast.error(err?.response?.data?.message || 'The rebates could not be loaded')), [base]);
  useEffect(() => { load(); }, [load]);

  // A reading takes a minute or two. What it finds shows without a reload.
  const waiting = book?.reading.waiting ?? false;
  const month = book?.month;
  useEffect(() => {
    if (!waiting) return;
    const timer = setInterval(() => load(month), 8000);
    return () => clearInterval(timer);
  }, [waiting, month, load]);
  // The parcels take longer: each is opened once.
  const reading = (book?.totals.reading ?? 0) > 0;
  useEffect(() => {
    if (!reading || waiting) return;
    const timer = setInterval(() => load(month), 30000);
    return () => clearInterval(timer);
  }, [reading, waiting, month, load]);

  // Marketing may have set an amount meanwhile, so it looks again when the page is come back to.
  useEffect(() => {
    const look = () => { if (month) load(month); };
    window.addEventListener('focus', look);
    return () => window.removeEventListener('focus', look);
  }, [month, load]);

  async function send(how: 'put' | 'post' | 'delete', path: string, data: object, done: string) {
    try {
      setBusy(true);
      const params = { month: book?.month };
      const res = how === 'delete' ? await api.delete(base + path, { params }) : await api[how](base + path, data, { params });
      setBook(res.data);
      setPicked([]);
      toast.success(done);
      return true;
    } catch (err: any) {
      // Somebody was first: their amounts come with the refusal.
      if (err?.response?.status === 409) setBook(err.response.data);
      toast.error(err?.response?.data?.message || 'That did not work');
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function download(vendor?: RebateRow) {
    try {
      setBusy(true);
      const res = await api.get(`${base}/download`, { params: { month, vendor: vendor?.key }, responseType: 'blob' });
      const url = URL.createObjectURL(res.data as Blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `vendor-rebates-${vendor ? `${vendor.key.replace(/[^a-z0-9]+/gi, '-')}-` : ''}${month}.xlsx`;
      a.click();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch {
      toast.error('The file could not be made');
    } finally {
      setBusy(false);
    }
  }

  if (!book) return <LoadingRows />;
  const rows = shown(book.rows, show, q);
  const stop = notYet(book);
  const open_ = book.rows.filter((r) => r.state === 'open' && r.rebate > 0);
  const ticks = canApprove && !stop;
  const visible = rows.filter((r) => r.state === 'open' && r.rebate > 0 && r.reading.failed === 0).map((r) => r.key);
  const allPicked = visible.length > 0 && visible.every((k) => picked.includes(k));
  const sum = book.rows.filter((r) => picked.includes(r.key)).reduce((n, r) => n + r.rebate, 0);
  const pick = (key: string) => setPicked(picked.includes(key) ? picked.filter((k) => k !== key) : [...picked, key]);

  const detail = (r: RebateRow) => (
    <RebateDetail key={`${r.key}${r.state}`} row={r} canEdit={canEdit} canApprove={canApprove} busy={busy}
      onGiven={(day, note) => send('put', `/${r.id}/given`, { given_on: day, note }, day ? 'Written down as given' : 'Back to approved')}
      onUndo={() => send('delete', `/${r.id}`, {}, 'The approval is taken back')}
      onDownload={() => download(r)} />
  );
  const tick = (r: RebateRow) => ticks && visible.includes(r.key)
    ? <label className="flex h-10 w-10 items-center justify-center"><input type="checkbox" className="h-4 w-4" aria-label={`Pick ${r.vendor}`} checked={picked.includes(r.key)} onChange={() => pick(r.key)} /></label> : null;
  const state = (r: RebateRow) => (r.state === 'open' ? null : <Badge variant="outline">{r.state}</Badge>);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Vendor Rebates</h1>
          <p className="text-sm text-muted-foreground">What each vendor gets back for a month, from its delivered parcels</p>
        </div>
        {book.on && (
          <div className="flex flex-wrap gap-2">
            <select aria-label="Month" value={book.month} onChange={(e) => { setPicked([]); setOpen(null); load(e.target.value); }}
              className="h-11 rounded-md border border-input bg-card px-3 text-base sm:h-9 sm:text-sm">
              {book.months.map((m) => <option key={m.month} value={m.month}>{monthName(m.month)}</option>)}
            </select>
            {canEdit && book.rows.length > 0 && (
              <Button variant="outline" disabled={busy} onClick={() => download()}><Download className="mr-2 h-4 w-4" />Download parcels</Button>
            )}
            {canEdit && (
              <Button variant="outline" disabled={busy || waiting} onClick={() => send('post', '/read', { month: book.month }, 'The DMS is read within a minute or two')}>
                {waiting ? <Loader2 className="mr-2 h-4 w-4 animate-spin motion-reduce:animate-none" /> : <RefreshCcw className="mr-2 h-4 w-4" />}{waiting ? 'Reading the DMS' : 'Read now'}
              </Button>
            )}
          </div>
        )}
      </div>

      {!book.on ? (
        <Card>
          <CardContent className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <p className="text-sm font-medium">Vendor rebates are off</p>
              <p className="text-sm text-muted-foreground">Once on, this month's and last month's DMS invoices are read twice a day. Nothing is paid, entered in the books or told to a vendor.</p>
            </div>
            {canApprove && <Button className="shrink-0" disabled={busy} onClick={() => send('put', '/settings', { enabled: true }, 'On. The first reading starts within a minute')}>Switch on</Button>}
          </CardContent>
        </Card>
      ) : (
        <>
          <div className="grid grid-cols-2 lg:grid-cols-4">
            <StatCard title="Delivered parcels" value={book.totals.parcels.toLocaleString('en-IN')} icon={<Truck />} subtitle={book.totals.reading > 0 ? `${book.totals.reading} of ${book.totals.vendors} vendors still being read` : `${book.totals.vendors} vendors`} />
            <StatCard title="Delivery charges" value={formatCurrency(book.totals.charges)} icon={<Receipt />} />
            <StatCard title="Rebate" value={formatCurrency(book.totals.rebate)} icon={<HandCoins />}
              subtitle={`${book.totals.with_rebate} vendors${book.totals.charges > 0 ? `, ${((book.totals.rebate / book.totals.charges) * 100).toFixed(1)}% of charges` : ''}`} />
            <StatCard title="Charges left after it" value={formatCurrency(book.totals.kept)} icon={<Wallet />} />
          </div>

          {book.reading.problem && <p role="alert" className="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900">{book.reading.problem}</p>}
          <p className="text-sm text-muted-foreground">
            {book.reading.read_at ? `From the DMS's invoices of ${monthName(book.month)}, read ${when(book.reading.read_at)}. Cancelled and returned parcels don't count. ` : ''}{stop}
          </p>

          <RebateVendors book={book} canEdit={canEdit} busy={busy}
            onChoose={(vendor, on) => send('put', '/vendors', { version: book.setting.version, vendors: [vendor], on }, on ? `${vendor} gets a rebate now` : `${vendor} gets no rebate any more`)}
            onOwn={(vendor, own) => send('put', '/vendor', { version: book.setting.version, vendor, own }, own ? `${vendor} has its own rates, and the same in marketing` : `${vendor} gets the standard rates`)} />

          <RebateAmounts book={book} canEdit={canEdit} busy={busy}
            onSave={(amounts) => send('put', '/amounts', { version: book.setting.version, ...amounts }, 'Saved, and the same in marketing')} />

          <Card>
            <CardHeader className="gap-3 pb-3">
              <CardTitle className="text-base">Vendors</CardTitle>
              <div className="flex flex-wrap items-center gap-2">
                {TABS.map(([k, label]) => (
                  <Button key={k} size="sm" variant={show === k ? 'secondary' : 'ghost'} aria-pressed={show === k} onClick={() => setShow(k)}>
                    {label} ({shown(book.rows, k, '').length})
                  </Button>
                ))}
                <Input type="search" aria-label="Find a vendor" placeholder="Find a vendor" value={q} onChange={(e) => setQ(e.target.value)} className="w-full sm:ml-auto sm:w-52" />
              </div>
              {ticks && open_.length > 0 && (
                <div className="flex flex-wrap items-center gap-3 text-sm">
                  <Button size="sm" disabled={busy || picked.length === 0}
                    onClick={() => confirm(`Approve ${picked.length} ${picked.length === 1 ? 'rebate' : 'rebates'}, ${formatCurrency(sum)}, for ${monthName(book.month)}? They then stay as they are now.`)
                      && send('post', '/approve', { month: book.month, version: book.setting.version, vendors: picked }, 'Approved')}>
                    Approve {picked.length || ''}
                  </Button>
                  <label className="flex min-h-10 items-center gap-2"><input type="checkbox" className="h-4 w-4" checked={allPicked} disabled={visible.length === 0} onChange={() => setPicked(allPicked ? [] : visible)} /> All {visible.length} shown</label>
                  {picked.length > 0 && <span className="tabular-nums text-muted-foreground">{formatCurrency(sum)}</span>}
                </div>
              )}
            </CardHeader>
            <CardContent>
              {rows.length === 0 ? (
                <EmptyState title={book.rows.length ? 'No vendor fits this' : book.chosen.length === 0 ? 'No vendor is picked yet' : waiting ? 'Reading the DMS' : 'No invoices read for this month'}>
                  {book.rows.length ? 'Pick another list or clear the search.' : book.chosen.length === 0 ? 'Add the vendors who get a rebate above, and their month shows here.' : waiting ? 'The vendors show here in a minute or two.' : 'Press Read now, and the picked vendors invoiced in this month show here.'}
                </EmptyState>
              ) : (
                <>
                  <div className="space-y-3 sm:hidden">
                    {rows.map((r) => (
                      <div key={r.key} className="rounded-lg border p-3 text-sm">
                        <div className="flex items-start gap-1">
                          {tick(r)}
                          <button type="button" aria-expanded={open === r.key} onClick={() => setOpen(open === r.key ? null : r.key)} className="min-h-10 min-w-0 flex-1 text-left">
                            <span className="flex justify-between gap-3"><span className="min-w-0 break-words font-medium">{r.vendor}</span><span className="shrink-0 font-semibold tabular-nums">{formatCurrency(r.rebate)}</span></span>
                            <span className="flex justify-between gap-3 text-muted-foreground"><span>{r.parcels.toLocaleString('en-IN')} parcels, {formatCurrency(r.charges)}</span>{state(r)}</span>
                            <span className="block text-muted-foreground">{rowWords(r)}{r.own && ', its own rates'}</span>
                          </button>
                        </div>
                        {open === r.key && <div className="mt-3 border-t pt-3">{detail(r)}</div>}
                      </div>
                    ))}
                  </div>
                  <div className="hidden overflow-x-auto sm:block">
                    <table className="w-full text-sm">
                      <thead className="text-left text-muted-foreground">
                        <tr className="border-b">
                          {ticks && <th className="w-10" />}
                          <th className="py-2 pr-4 font-medium">Vendor</th><th className="px-3 py-2 text-right font-medium">Parcels</th><th className="px-3 py-2 text-right font-medium">Delivery charges</th>
                          <th className="px-3 py-2 font-medium">Amounts</th><th className="px-3 py-2 text-right font-medium">Rebate</th><th className="px-3 py-2 font-medium" /><th className="w-10" />
                        </tr>
                      </thead>
                      <tbody>
                        {rows.map((r) => (
                          <Fragment key={r.key}>
                            <tr className="border-b last:border-b-0">
                              {ticks && <td>{tick(r)}</td>}
                              <td className="max-w-[16rem] break-words py-2 pr-4 font-medium">{r.vendor}</td>
                              <td className="px-3 py-2 text-right tabular-nums">{r.parcels.toLocaleString('en-IN')}</td>
                              <td className="whitespace-nowrap px-3 py-2 text-right tabular-nums">{formatCurrency(r.charges)}</td>
                              <td className="px-3 py-2">{rowWords(r)}{r.own && <span className="text-muted-foreground">, its own rates</span>}</td>
                              <td className="whitespace-nowrap px-3 py-2 text-right font-semibold tabular-nums">{formatCurrency(r.rebate)}</td>
                              <td className="px-3 py-2">{state(r)}{(r.capped || r.since || r.reading.failed > 0) && <span className="text-amber-800">Look</span>}</td>
                              <td><Button size="icon" variant="ghost" aria-expanded={open === r.key} aria-label={`Details of ${r.vendor}`} onClick={() => setOpen(open === r.key ? null : r.key)}><ChevronDown className={cn('h-4 w-4', open === r.key && 'rotate-180')} /></Button></td>
                            </tr>
                            {open === r.key && <tr className="border-b bg-muted/40"><td colSpan={ticks ? 8 : 7} className="px-4 py-3">{detail(r)}</td></tr>}
                          </Fragment>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        </>
      )}
    </div>
  );
}
