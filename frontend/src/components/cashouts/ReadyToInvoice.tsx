import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { dueReason, isDue, readyChoices, readyRows, some, type DueFilter, type ReadyPayload, type ReadyVendor } from '@/lib/readyInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { MakeInvoiceDialog } from '@/components/cashouts/MakeInvoiceDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LoadingRows } from '@/components/ui/loading-rows';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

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
  const [kind, setKind] = useState<DueFilter>('now');
  const [vendor, setVendor] = useState('all');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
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

  const choices = readyChoices(data.vendors);
  // A day with nothing due shows them all.
  const shownKind = choices.some((c) => c.value === kind) ? kind : 'all';
  const found = readyRows(data.vendors, shownKind, vendor, from);
  const shown = all ? found : found.slice(0, SHORT);
  const due = data.vendors.filter((v) => isDue(v, 'now'));
  const filtered = vendor !== 'all' || from !== '' || to !== '';

  return (
    <Card>
      <CardHeader className="pb-3">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <CardTitle className="text-base">Ready to invoice</CardTitle>
            <p className="mt-1 text-sm text-muted-foreground">
              {due.length} due now of {some(data.vendors.length, 'vendor')} with parcels waiting.{' '}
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
        {data.vendors.length > 0 && (
          <div className="grid grid-cols-2 items-end gap-3 sm:flex sm:flex-wrap">
            <div className="col-span-2 space-y-1 sm:col-span-1">
              <Label className="text-xs text-muted-foreground">Invoice due</Label>
              <Select value={shownKind} onValueChange={(v) => { setKind(v as DueFilter); setVendor('all'); setAll(false); }}>
                <SelectTrigger className="sm:w-44" aria-label="Which vendors to show"><SelectValue /></SelectTrigger>
                <SelectContent>{choices.map((c) => <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>)}</SelectContent>
              </Select>
            </div>
            <div className="col-span-2 space-y-1 sm:col-span-1">
              <Label className="text-xs text-muted-foreground">Vendor</Label>
              <Combobox value={vendor} onChange={setVendor} placeholder="Search vendor" className="sm:w-56"
                options={[{ value: 'all', label: 'All vendors' }, ...data.vendors.map((v) => ({ value: v.vendor_name, label: v.vendor_name })).sort((a, b) => a.label.localeCompare(b.label))]} />
            </div>
            <div className="space-y-1">
              <Label htmlFor="parcels-from" className="text-xs text-muted-foreground">Parcels from</Label>
              <Input id="parcels-from" type="date" value={from} max={to || data.today} onChange={(e) => setFrom(e.target.value)} className="sm:w-40" />
            </div>
            <div className="space-y-1">
              <Label htmlFor="parcels-to" className="text-xs text-muted-foreground">Parcels to</Label>
              <Input id="parcels-to" type="date" value={to} min={from} max={data.today} onChange={(e) => setTo(e.target.value)} className="sm:w-40" />
            </div>
            {filtered && <Button variant="ghost" className="justify-self-start" onClick={() => { setVendor('all'); setFrom(''); setTo(''); }}>Clear</Button>}
          </div>
        )}
        {data.vendors.length === 0 && <p className="text-sm text-muted-foreground">No parcels are waiting for an invoice.</p>}
        {data.vendors.length > 0 && found.length === 0 && <p className="text-sm text-muted-foreground">No vendor fits these filters.</p>}
        <ul className="divide-y">
          {shown.map((v) => (
            <li key={v.vendor_name} className="flex items-center justify-between gap-3 py-2.5 text-sm">
              <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                  <span className="break-words font-medium">{v.vendor_name}</span>
                  {v.due.state === 'late' && <Badge variant="destructive">Late</Badge>}
                  {v.due.state === 'today' && <Badge>Today</Badge>}
                  {v.due.state === 'likely' && <Badge variant="outline">Likely due</Badge>}
                </p>
                <p className="text-xs text-muted-foreground">
                  {v.due.on && `${v.due.every ? 'Around' : 'Due'} ${formatDate(v.due.on)}. `}{dueReason(v.due)}{v.due.last ? `, last invoiced ${formatDate(v.due.last)}` : ''}{v.left_out && ', left out of cashouts'}
                </p>
              </div>
              <div className="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-3">
                <span className="whitespace-nowrap text-right tabular-nums">
                  {formatCurrency(v.verified ? v.verified.cod : v.amount)}
                  <span className="block text-xs text-muted-foreground">{v.verified ? `${v.verified.parcels} verified` : some(v.parcels, 'parcel')}</span>
                </span>
                <Button size="sm" variant="outline" onClick={() => setOpen(v)}>Open</Button>
              </div>
            </li>
          ))}
        </ul>
        {shown.length < found.length && <Button size="sm" variant="ghost" onClick={() => setAll(true)}>Show all {found.length}</Button>}
        <p className="text-xs text-muted-foreground">
          Amounts are COD before charges. &quot;Verified&quot; is what the DMS can invoice now. The others come from the COD report, where parcels not verified yet count too. Parcel dates are the days they were created, and apply when you open a vendor.
          {!data.learnt_at && ' Invoice days are learnt from six months of DMS invoices at the next reading.'}
        </p>
      </CardContent>

      {open && (
        <MakeInvoiceDialog companyId={companyId} vendor={open} from={from} to={to} bank={data.banking_charge} canMake={canAdd}
          onClose={() => setOpen(null)} onOpenCashout={onOpenCashout}
          onChanged={async () => { await load(); await onChanged(); }} />
      )}
    </Card>
  );
}
