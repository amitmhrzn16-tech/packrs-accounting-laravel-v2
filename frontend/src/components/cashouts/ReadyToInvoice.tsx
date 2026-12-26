import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { some, type ReadyPayload, type ReadyVendor } from '@/lib/readyInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { MakeInvoiceDialog } from '@/components/cashouts/MakeInvoiceDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { LoadingRows } from '@/components/ui/loading-rows';

const SHORT = 20;

/** Vendors whose parcels wait for a DMS invoice. Each invoice is made by a person, one vendor at a time. */
export function ReadyToInvoice({ companyId, canSwitch, canAdd, onChanged, onOpenCashout }: {
  companyId: string;
  canSwitch: boolean;
  canAdd: boolean;
  onChanged: () => void | Promise<void>;
  onOpenCashout: (id: string) => void;
}) {
  const [data, setData] = useState<ReadyPayload | null>(null);
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState<ReadyVendor | null>(null);
  const [find, setFind] = useState('');
  const [all, setAll] = useState(false);
  const [busy, setBusy] = useState(false);
  const base = `/companies/${companyId}/ready-to-invoice`;

  const load = useCallback(async () => {
    try {
      setData((await api.get(base)).data);
      setFailed(false);
    } catch {
      setFailed(true);
    }
  }, [base]);
  useEffect(() => { load(); }, [load]);

  const reading = data?.reading ?? false;
  useEffect(() => {
    if (!reading) return;
    const timer = setInterval(load, 10_000);
    return () => clearInterval(timer);
  }, [reading, load]);

  async function send(work: () => Promise<unknown>, done: string) {
    try {
      setBusy(true);
      await work();
      toast.success(done);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }
  const turn = (enabled: boolean) => send(() => api.put(`${base}/settings`, { enabled }), enabled ? 'On. The list comes with the reading that starts now' : 'Off');

  if (!data) {
    return <Card><CardContent className="py-4">{failed ? <p className="text-sm text-muted-foreground">The list could not be loaded. <Button size="sm" variant="ghost" onClick={load}>Try again</Button></p> : <LoadingRows />}</CardContent></Card>;
  }

  if (!data.enabled) {
    return (
      <Card>
        <CardContent className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-sm font-medium">Make DMS invoices from here</p>
            <p className="text-sm text-muted-foreground">
              Lists the vendors with parcels waiting for an invoice. You open a vendor, check its parcels and press Generate. Nothing is made by itself.
            </p>
          </div>
          {canSwitch && <Button variant="outline" className="shrink-0" disabled={busy} onClick={() => turn(true)}>Switch on</Button>}
        </CardContent>
      </Card>
    );
  }

  const found = data.vendors.filter((v) => v.vendor_name.toLowerCase().includes(find.trim().toLowerCase()));
  const shown = all || find ? found : found.slice(0, SHORT);
  const today = data.vendors.filter((v) => v.usual_today).length;

  return (
    <Card>
      <CardHeader className="pb-3">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <CardTitle className="text-base">Ready to invoice</CardTitle>
            <p className="mt-1 text-sm text-muted-foreground">
              {some(data.vendors.length, 'vendor')}{today > 0 && `, ${today} usually invoiced today`}.{' '}
              {reading ? 'Reading the DMS now, which takes a few minutes' : data.read_at ? `COD report read ${formatDate(data.read_at)}` : 'COD report not read yet'}
            </p>
          </div>
          <div className="flex gap-2">
            <Button size="sm" variant="outline" disabled={busy || reading} onClick={() => send(() => api.post(`/companies/${companyId}/cashout-invoices/read`), 'Reading starts within a minute')}>Read now</Button>
            {canSwitch && <Button size="sm" variant="ghost" disabled={busy} onClick={() => turn(false)}>Switch off</Button>}
          </div>
        </div>
      </CardHeader>
      <CardContent className="space-y-3">
        {data.note && <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{data.note}</p>}
        {data.unsure.map((u) => (
          <p key={u.at} className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">
            The DMS did not say whether the invoice for {u.vendor_name} was made ({some(u.parcels, 'parcel')}). Look on its invoice page before making another.
          </p>
        ))}
        {data.vendors.length > 10 && <Input value={find} onChange={(e) => setFind(e.target.value)} placeholder="Find a vendor" aria-label="Find a vendor" className="sm:max-w-xs" />}
        {data.vendors.length === 0 && <p className="text-sm text-muted-foreground">No parcels are waiting for an invoice.</p>}
        <ul className="divide-y">
          {shown.map((v) => (
            <li key={v.vendor_name} className="flex items-center justify-between gap-3 py-2.5 text-sm">
              <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1"><span className="break-words font-medium">{v.vendor_name}</span>{v.usual_today && <Badge>Today</Badge>}</p>
                <p className="text-xs text-muted-foreground">{some(v.parcels, 'parcel')}{v.left_out && ', left out of cashouts'}</p>
              </div>
              <div className="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-3">
                <span className="whitespace-nowrap tabular-nums">{formatCurrency(v.amount)}</span>
                <Button size="sm" variant="outline" onClick={() => setOpen(v)}>Open</Button>
              </div>
            </li>
          ))}
        </ul>
        {shown.length < found.length && <Button size="sm" variant="ghost" onClick={() => setAll(true)}>Show all {found.length}</Button>}
        <p className="text-xs text-muted-foreground">Amounts are COD before charges. Parcels the DMS hasn&apos;t verified yet count here too, and can&apos;t be invoiced until they are.</p>
      </CardContent>

      {open && (
        <MakeInvoiceDialog companyId={companyId} vendor={open} bank={data.banking_charge} canMake={canAdd}
          onClose={() => setOpen(null)} onOpenCashout={onOpenCashout}
          onChanged={async () => { await load(); await onChanged(); }} />
      )}
    </Card>
  );
}
