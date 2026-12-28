import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { against, type VendorBill, type VendorBillsPayload, type VendorToBill } from '@/lib/vendorBills';
import { formatCurrency, formatDate } from '@/lib/utils';
import { BillDialog } from '@/components/cashouts/BillDialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

const SHORT = 5;
const STATE = { open: '', paid: 'Paid', taken_off: 'Taken off a cashout', cancelled: 'Cancelled' } as const;
const some = (n: number, one: string, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;

/**
 * Vendors with no COD to pay out still owe their delivery charges. This lists
 * them each day, so they are billed. Nothing is billed or sent by itself.
 */
export function VendorBillsCard({ companyId, canSwitch, canAdd, canEdit, canDelete, refresh, onChanged }: {
  companyId: string;
  canSwitch: boolean;
  canAdd: boolean;
  canEdit: boolean;
  canDelete: boolean;
  /** Changes when the page's own list was loaded again. */
  refresh: unknown;
  onChanged: () => void | Promise<void>;
}) {
  const [data, setData] = useState<VendorBillsPayload | null>(null);
  const [open, setOpen] = useState<{ vendor?: VendorToBill; bill?: VendorBill } | null>(null);
  const [all, setAll] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const base = `/companies/${companyId}/vendor-bills`;

  const load = useCallback(async () => {
    try {
      setData((await api.get(base)).data);
    } catch {
      // The page's own list works without this.
    }
  }, [base]);
  useEffect(() => { load(); }, [load, refresh]);

  // A reading takes about a minute or two. What it finds shows without a reload.
  const reading = data?.settings.reading ?? false;
  useEffect(() => {
    if (!reading) return;
    const timer = setInterval(load, 10_000);
    return () => clearInterval(timer);
  }, [reading, load]);

  if (!data?.available || (!data.settings.enabled && !canSwitch)) return null;

  async function turn(enabled: boolean) {
    try {
      setBusy(true);
      setData((await api.put(`${base}/settings`, { enabled })).data);
      toast.success(enabled ? 'On. The first reading starts within a minute' : 'Off. The bills already made stay');
      await onChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }

  if (!data.settings.enabled) {
    return (
      <Card>
        <CardContent className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-sm font-medium">Bill vendors with zero COD</p>
            <p className="text-sm text-muted-foreground">
              Lists every day the vendors whose COD doesn't cover their delivery charges, checked against the COD report. You make each bill, and nothing is sent.
            </p>
          </div>
          <Button variant="outline" className="shrink-0" disabled={busy} onClick={() => turn(true)}>Switch on</Button>
        </CardContent>
      </Card>
    );
  }

  const { to_bill, not_invoiced, bills, settings } = data;
  const waiting = bills.filter((b) => b.state === 'open');
  const done = bills.filter((b) => b.state !== 'open');
  const sum = (rows: { amount: number }[]) => formatCurrency(rows.reduce((s, r) => s + r.amount, 0));

  /** The first few, and the rest on a press. */
  const list = <T,>(key: string, rows: T[], draw: (row: T) => React.ReactNode) => (
    <>
      <ul className="divide-y">{(all.includes(key) ? rows : rows.slice(0, SHORT)).map(draw)}</ul>
      {rows.length > SHORT && !all.includes(key) && (
        <Button size="sm" variant="ghost" onClick={() => setAll((a) => [...a, key])}>Show all {rows.length}</Button>
      )}
    </>
  );

  return (
    <Card>
      <CardHeader className="pb-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <CardTitle className="text-base">Delivery bills</CardTitle>
            <p className="mt-1 text-sm text-muted-foreground">
              Vendors whose COD doesn't cover their charges. {reading ? 'Reading the DMS now' : settings.read_on ? `COD report read ${formatDate(settings.read_on)}` : 'COD report not read yet'}
            </p>
          </div>
          {canSwitch && <Button size="sm" variant="ghost" disabled={busy} onClick={() => turn(false)}>Switch off</Button>}
        </div>
      </CardHeader>
      <CardContent className="space-y-5">
        {settings.note && <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{settings.note}</p>}

        <section>
          <Heading title="To bill" total={to_bill.length ? sum(to_bill) : null} />
          {to_bill.length === 0 ? <p className="text-sm text-muted-foreground">Every invoice is paid out or billed.</p> : list('to', to_bill, (v) => {
            const report = against(v.report);
            return (
              <li key={v.vendor_name} className="flex items-center justify-between gap-3 py-2 text-sm">
                <div className="min-w-0">
                  <p className="break-words">{v.vendor_name}</p>
                  <p className="text-xs text-muted-foreground">
                    {v.zero_cod ? 'Zero COD' : 'Charges above its COD'}, {some(v.invoices.length, 'invoice')}, {some(v.parcels, 'parcel')}
                  </p>
                  {report && <p className={`text-xs ${report.same ? 'text-muted-foreground' : 'text-amber-700'}`}>{report.text}</p>}
                </div>
                <div className="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-3">
                  <span className="whitespace-nowrap tabular-nums">{formatCurrency(v.amount)}</span>
                  <Button size="sm" variant="outline" onClick={() => setOpen({ vendor: v })}>{canAdd ? 'Make bill' : 'Open'}</Button>
                </div>
              </li>
            );
          })}
        </section>

        {waiting.length > 0 && (
          <section>
            <Heading title="Waiting for payment" total={sum(waiting)} />
            {list('waiting', waiting, (b) => <BillRow key={b.id} bill={b} onOpen={() => setOpen({ bill: b })} />)}
          </section>
        )}

        {not_invoiced.length > 0 && (
          <section>
            <Heading title="Zero COD, no DMS invoice yet" total={some(not_invoiced.reduce((s, r) => s + r.parcels, 0), 'parcel')} />
            <p className="pb-1 text-xs text-muted-foreground">From the COD report. Make their invoice in the DMS, and the charges come up above with the next reading.</p>
            {list('not', not_invoiced, (r) => (
              <li key={r.vendor_name} className="flex items-center justify-between gap-3 py-2 text-sm">
                <span className="min-w-0 break-words">{r.vendor_name}</span>
                <span className="shrink-0 text-right tabular-nums">
                  {r.parcels > 0 && some(r.parcels, 'parcel')}
                  {r.more > 0 && <span className="block text-xs text-muted-foreground">{formatCurrency(r.more)} other charges, usually returns</span>}
                </span>
              </li>
            ))}
          </section>
        )}

        {done.length > 0 && (
          <section>
            <Heading title="Settled" total={null} />
            {list('done', done, (b) => <BillRow key={b.id} bill={b} onOpen={() => setOpen({ bill: b })} />)}
          </section>
        )}
      </CardContent>

      {open && (
        <BillDialog companyId={companyId} companyName={data.company} vendor={open.vendor} bill={open.bill}
          can={{ add: canAdd, edit: canEdit, remove: canDelete }} onClose={() => setOpen(null)}
          onChanged={async () => { await load(); await onChanged(); }} />
      )}
    </Card>
  );
}

function Heading({ title, total }: { title: string; total: string | null }) {
  return (
    <div className="flex items-baseline justify-between gap-3 pb-1 text-sm font-medium">
      <p>{title}</p>
      {total && <p className="shrink-0 tabular-nums">{total}</p>}
    </div>
  );
}

function BillRow({ bill, onOpen }: { bill: VendorBill; onOpen: () => void }) {
  return (
    <li className="flex items-center justify-between gap-3 py-2 text-sm">
      <div className="min-w-0">
        <p className="break-words">{bill.vendor_name}</p>
        <p className="text-xs text-muted-foreground">{bill.bill_no}, {formatDate(bill.billed_on)}{STATE[bill.state] && `, ${STATE[bill.state]}`}</p>
        {bill.differs && <p className="text-xs text-amber-700">Changed in the DMS since</p>}
      </div>
      <div className="flex shrink-0 items-center gap-3">
        <span className={`whitespace-nowrap tabular-nums ${bill.state === 'cancelled' ? 'text-muted-foreground line-through' : ''}`}>{formatCurrency(bill.amount)}</span>
        <Button size="sm" variant="outline" onClick={onOpen}>Open</Button>
      </div>
    </li>
  );
}
