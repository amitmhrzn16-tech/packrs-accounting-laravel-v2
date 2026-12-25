import { useCallback, useEffect, useRef, useState } from 'react';
import { RefreshCw, Settings2, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { WHY, type InvoicePayload, type InvoiceSettings } from '@/lib/cashoutInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/**
 * The switch for filling cashouts from DMS invoices, and the invoices that
 * wait for a person. Nothing here pays or approves.
 */
export function FromInvoicesCard({ companyId, vendors, canSwitch, canEdit, canAdd, onChanged }: {
  companyId: string;
  vendors: string[];
  canSwitch: boolean;
  canEdit: boolean;
  canAdd: boolean;
  onChanged: () => void | Promise<void>;
}) {
  const [data, setData] = useState<InvoicePayload | null>(null);
  const [setup, setSetup] = useState(false);
  const [busy, setBusy] = useState(false);
  const [charge, setCharge] = useState('');
  const base = `/companies/${companyId}/cashout-invoices`;
  const changed = useRef(onChanged);
  changed.current = onChanged;

  const load = useCallback(async () => {
    try {
      const res = await api.get(base);
      setData(res.data);
      setCharge(String(res.data.settings.banking_charge));
      return res.data as InvoicePayload;
    } catch {
      // The page's own list works without this.
      return null;
    }
  }, [base]);
  useEffect(() => { load(); }, [load]);

  // A reading takes about a minute. The new cashouts show without a reload.
  const reading = data?.settings.reading ?? false;
  useEffect(() => {
    if (!reading) return;
    let tries = 0;
    const timer = setInterval(async () => {
      const next = await load();
      if ((next && !next.settings.reading) || ++tries > 20) {
        clearInterval(timer);
        changed.current();
      }
    }, 10_000);
    return () => clearInterval(timer);
  }, [reading, load]);

  if (!data?.available || (!data.settings.enabled && !canSwitch)) return null;
  const s = data.settings;

  async function act(work: () => Promise<any>, done: string) {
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
  const save = (change: Partial<InvoiceSettings>, done = 'Saved') => act(() => api.put(`${base}/settings`, change), done);

  if (!s.enabled) {
    return (
      <Card>
        <CardContent className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-sm font-medium">Fill cashouts from DMS invoices</p>
            <p className="text-sm text-muted-foreground">
              Each new invoice becomes a pending cashout with its COD and charges. Your team still pays and approves.
            </p>
          </div>
          <Button variant="outline" className="shrink-0" disabled={busy} onClick={() => save({ enabled: true }, 'On. The first reading starts within a minute')}>Switch on</Button>
        </CardContent>
      </Card>
    );
  }

  return (
    <Card>
      <CardHeader className="pb-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <CardTitle className="text-base">From DMS invoices</CardTitle>
            <p className="mt-1 text-sm text-muted-foreground">
              {reading ? 'Reading the DMS now' : s.last_read_at ? `Last read ${when(s.last_read_at)}` : 'Not read yet'}
            </p>
          </div>
          <div className="flex gap-2">
            {canEdit && (
              <Button size="sm" variant="outline" disabled={busy || reading} onClick={() => act(() => api.post(`${base}/read`), 'It reads within a minute')}>
                <RefreshCw className="mr-2 h-4 w-4" /> Read now
              </Button>
            )}
            {canSwitch && (
              <Button size="sm" variant="ghost" aria-expanded={setup} onClick={() => setSetup((x) => !x)}>
                <Settings2 className="mr-2 h-4 w-4" /> Settings
              </Button>
            )}
          </div>
        </div>
      </CardHeader>
      <CardContent className="space-y-4">
        {s.note && <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{s.note}</p>}

        {setup && canSwitch && (
          <div className="space-y-4 border-t pt-4">
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1">
                <Label htmlFor="usual-bank-charge">Bank charge on each new cashout</Label>
                <div className="flex gap-2">
                  <Input id="usual-bank-charge" type="number" min="0" step="0.01" className="w-28" value={charge} onChange={(e) => setCharge(e.target.value)} />
                  <Button variant="outline" disabled={busy || charge === '' || Number(charge) === s.banking_charge} onClick={() => save({ banking_charge: Number(charge) })}>Save</Button>
                </div>
              </div>
              <div className="space-y-1">
                <Label>Vendors to leave out</Label>
                <Combobox value="" placeholder="Add a vendor" onChange={(v) => v && !s.skip_vendors.includes(v) && save({ skip_vendors: [...s.skip_vendors, v] })}
                  options={vendors.map((v) => ({ value: v, label: v }))} />
                <div className="flex flex-wrap gap-2 pt-1">
                  {s.skip_vendors.map((v) => (
                    <Button key={v} size="sm" variant="secondary" disabled={busy} aria-label={`Stop leaving out ${v}`} onClick={() => save({ skip_vendors: s.skip_vendors.filter((x) => x !== v) })}>
                      {v} <X className="ml-1 h-3.5 w-3.5" />
                    </Button>
                  ))}
                </div>
              </div>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="text-sm text-muted-foreground">Invoices from {s.start_from ? formatDate(s.start_from) : 'today'} on. Read once an hour, 9 AM to 9 PM.</p>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => save({ enabled: false }, 'Off. The cashouts already made stay')}>Switch off</Button>
            </div>
          </div>
        )}

        {data.waiting.length > 0 ? (
          <div>
            <p className="pb-1 text-sm font-medium">Invoices without a cashout</p>
            <ul className="divide-y">
              {data.waiting.map((i) => (
                <li key={i.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                  <div className="min-w-0">
                    <p className="break-words">{i.vendor_name} <span className="text-muted-foreground">· {i.number}</span></p>
                    <p className="text-xs text-muted-foreground">{formatDate(i.issued_on)} · {WHY[i.why]}</p>
                  </div>
                  <div className="flex shrink-0 items-center gap-3">
                    <span className={`tabular-nums ${i.total < 0 ? 'text-red-600' : ''}`}>{formatCurrency(i.total)}</span>
                    {canAdd && (i.why === 'deleted' || i.why === 'left_out') && (
                      <Button size="sm" variant="outline" disabled={busy} onClick={() => act(async () => { await api.post(`${base}/${i.id}/cashout`); await onChanged(); }, 'Cashout made')}>Make cashout</Button>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          </div>
        ) : (
          s.last_read_at && <p className="text-sm text-muted-foreground">Every invoice has its cashout.</p>
        )}
      </CardContent>
    </Card>
  );
}
