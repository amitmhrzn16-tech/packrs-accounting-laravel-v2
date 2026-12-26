import { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { chargeOf, createdText, estimate, holdProblem, oldestFirst, some, type CancelledPayload, type MadeInvoice, type ReadyParcel, type ReadyVendor } from '@/lib/readyInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { CancelledList } from '@/components/cashouts/CancelledList';
import { HoldFields } from '@/components/cashouts/HoldFields';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { LoadingRows } from '@/components/ui/loading-rows';

/** One vendor's parcels, what the invoice comes to, and the one press that makes it in the DMS. */
export function MakeInvoiceDialog({ companyId, vendor, from, to, bank, canMake, onClose, onChanged, onOpenCashout }: {
  companyId: string;
  vendor: ReadyVendor;
  /** The days the parcels were created, or empty for all. */
  from: string;
  to: string;
  bank: number;
  canMake: boolean;
  onClose: () => void;
  onChanged: () => void | Promise<void>;
  onOpenCashout: (id: string) => void;
}) {
  const [parcels, setParcels] = useState<ReadyParcel[] | null>(null);
  const [more, setMore] = useState(false);
  // Null while the DMS looks them up, which takes longer than the parcels themselves.
  const [dates, setDates] = useState<Record<string, string> | null>(null);
  const [cancelled, setCancelled] = useState<CancelledPayload>({ rows: [], taken_on: null });
  const [taking, setTaking] = useState<string[]>([]);
  const [leftOut, setLeftOut] = useState<string[]>([]);
  const [holding, setHolding] = useState(false);
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState('');
  const [step, setStep] = useState<'pick' | 'sure' | 'making'>('pick');
  const [problem, setProblem] = useState<string | null>(null);
  const [made, setMade] = useState<MadeInvoice | null>(null);
  const base = `/companies/${companyId}/ready-to-invoice`;

  const read = useCallback(async () => {
    setParcels(null);
    setProblem(null);
    try {
      const res = await api.get(`${base}/parcels`, { params: { vendor: vendor.vendor_name, ...(from ? { from } : {}), ...(to ? { to } : {}) }, timeout: 120_000 });
      setParcels(res.data.parcels);
      setMore(res.data.more);
      const found: CancelledPayload = res.data.cancelled;
      setCancelled(found);
      setTaking((found?.rows ?? []).filter((r) => !r.earlier).map((r) => r.number));
    } catch (err: any) {
      setProblem(err?.response?.data?.message || 'The DMS did not answer. Try again in a minute.');
    }
  }, [base, vendor.vendor_name, from, to]);
  useEffect(() => { read(); }, [read]);

  const ready = parcels !== null && parcels.length > 0;
  useEffect(() => {
    if (!ready) return;
    let gone = false;
    setDates(null);
    api.get(`${base}/dates`, { params: { vendor: vendor.vendor_name }, timeout: 150_000 })
      .then((res) => { if (!gone) setDates(res.data.dates); })
      // The invoice doesn't need them.
      .catch(() => { if (!gone) setDates({}); });
    return () => { gone = true; };
  }, [ready, base, vendor.vendor_name]);

  const listed = oldestFirst(parcels ?? [], dates);
  const picked = listed.filter((p) => !leftOut.includes(p.number));
  const hold = holding ? amount : '';
  const unpaid = estimate(picked, bank, 0).pays && !vendor.left_out ? (cancelled?.rows ?? []) : [];
  const taken = unpaid.filter((r) => taking.includes(r.number));
  const off = chargeOf(taken);
  const sums = estimate(picked, bank, Number(hold) || 0, off);
  const cashout = sums.pays && !vendor.left_out;

  function ask() {
    const wrong = cashout && off > 0 && sums.left <= 0
      ? 'The cancelled invoices come to as much as this payment. Untick some of them.'
      : cashout && holding ? holdProblem(amount, reason, sums.left) : null;
    setProblem(wrong);
    if (!wrong) setStep('sure');
  }

  async function make() {
    setStep('making');
    setProblem(null);
    try {
      const res = await api.post(base, {
        vendor: vendor.vendor_name,
        parcels: picked.map((p) => p.number),
        ...(taken.length > 0 ? { cancelled: taken.map((r) => r.number) } : {}),
        ...(cashout && Number(hold) > 0 ? { hold_amount: Number(hold), hold_reason: reason.trim() } : {}),
      }, { timeout: 420_000 });
      setMade(res.data);
    } catch (err: any) {
      // Without an answer nobody knows, and a second press could make a second invoice.
      if (!err?.response || err.response.status >= 500) {
        setMade({ state: 'unsure', number: null, invoice: null, cashout: null, message: 'No answer came back, so the invoice may have been made. Look on the DMS invoice page before trying again.' });
      } else {
        setProblem(err.response.data?.message || 'That did not work. Nothing was made.');
        setStep('pick');
        return;
      }
    }
    await onChanged();
  }

  return (
    <Dialog open onOpenChange={(o) => !o && step !== 'making' && onClose()}>
      <DialogContent className="max-h-[92vh] max-w-2xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="break-words pr-8">{vendor.vendor_name}</DialogTitle>
          <DialogDescription>{made ? 'DMS invoice' : `Verified parcels waiting for a DMS invoice${from ? `, from ${formatDate(from)}` : ''}${to ? `, to ${formatDate(to)}` : ''}`}</DialogDescription>
        </DialogHeader>

        {made ? (
          <div className="space-y-4 text-sm">
            <p className={made.state === 'made' ? 'text-base font-medium' : 'rounded-md bg-amber-100 px-3 py-2 text-amber-900'}>
              {made.state === 'made' ? `Invoice ${made.number} is made.` : made.message}
            </p>
            {made.state === 'made' && (
              <>
                {made.message && <p className="rounded-md bg-amber-100 px-3 py-2 text-amber-900">{made.message}</p>}
                <p className="text-muted-foreground">
                  {made.cashout
                    ? `Its cashout for ${formatCurrency(Number(made.cashout.cashout_amount))} is waiting. Nothing is paid yet.`
                    : 'It has no cashout, because there is nothing to pay out or this vendor is left out.'}
                </p>
              </>
            )}
            <div className="flex justify-end gap-2">
              <Button variant={made.cashout ? 'ghost' : 'default'} onClick={onClose}>Close</Button>
              {made.cashout && <Button onClick={() => { onOpenCashout(made.cashout!.id); onClose(); }}>Open cashout</Button>}
            </div>
          </div>
        ) : (
          <>
            {problem && <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900" role="alert">{problem}</p>}
            {!parcels && !problem && <><p className="text-sm text-muted-foreground">Asking the DMS</p><LoadingRows /></>}
            {!parcels && problem && <div className="flex justify-end"><Button variant="outline" onClick={read}>Try again</Button></div>}
            {parcels?.length === 0 && <p className="text-sm text-muted-foreground">No verified parcels {from || to ? 'from these dates' : 'now'}. The DMS can only invoice a parcel after it is verified.</p>}

            {parcels && parcels.length > 0 && (
              <>
                {more && <p className="text-sm text-muted-foreground">These are the first {parcels.length}. The rest come after this invoice.</p>}
                <ul className={`max-h-72 divide-y overflow-y-auto border-y ${step === 'pick' ? '' : 'opacity-60'}`}>
                  {listed.map((p) => {
                    const out = leftOut.includes(p.number);
                    return (
                      <li key={p.number}>
                        <label className="flex min-h-12 cursor-pointer items-center gap-3 py-2 text-sm">
                          <input type="checkbox" className="h-4 w-4 shrink-0" checked={!out} disabled={step !== 'pick' || !canMake}
                            onChange={() => setLeftOut((x) => (out ? x.filter((n) => n !== p.number) : [...x, p.number]))} />
                          <span className="min-w-0 flex-1">
                            <span className="flex flex-wrap items-baseline gap-x-2">
                              <span className="font-medium">{p.number}</span>
                              <span className="text-xs text-muted-foreground">{createdText(dates, p.number)}</span>
                            </span>
                            <span className="block break-words text-xs text-muted-foreground">{[p.customer, p.address].filter(Boolean).join(', ')}</span>
                          </span>
                          <span className={`shrink-0 text-right tabular-nums ${out ? 'text-muted-foreground line-through' : ''}`}>
                            {formatCurrency(p.cod)}
                            <span className="block text-xs text-muted-foreground">charge {formatCurrency(p.delivery + p.pickup)}</span>
                          </span>
                        </label>
                      </li>
                    );
                  })}
                </ul>

                {cancelled === null && !vendor.left_out && (
                  <p className="text-sm text-muted-foreground">
                    Its cancelled invoices could not be read, so none are taken off. <Button size="sm" variant="ghost" disabled={step !== 'pick'} onClick={read}>Try again</Button>
                  </p>
                )}
                {unpaid.length > 0 && (
                  <CancelledList rows={unpaid} takenOn={cancelled?.taken_on ?? null} taking={taking} fixed={step !== 'pick' || !canMake} onTaking={setTaking} />
                )}

                <div className="space-y-1.5 text-sm">
                  <Row label={`COD of ${some(picked.length, 'parcel')}`} value={formatCurrency(sums.cod)} />
                  <Row label="Pickup and delivery" value={`- ${formatCurrency(sums.charges)}`} />
                  {cashout && <Row label="Bank charge" value={`- ${formatCurrency(bank)}`} />}
                  {cashout && off > 0 && <Row label={some(taken.length, 'cancelled invoice')} value={`- ${formatCurrency(off)}`} />}
                  {cashout && Number(hold) > 0 && <Row label="Held back" value={`- ${formatCurrency(Number(hold))}`} />}
                  <div className="flex items-baseline justify-between gap-3 border-t pt-2">
                    <span>{cashout ? 'To pay the vendor' : 'No cashout'}</span>
                    <span className="text-lg font-semibold tabular-nums">{formatCurrency(cashout ? sums.toPay : 0)}</span>
                  </div>
                  {!cashout && (
                    <p className="text-muted-foreground">{vendor.left_out ? 'This vendor is left out, so only the DMS invoice is made.' : 'Its charges are as much as its COD, so nothing is paid out.'}</p>
                  )}
                </div>

                {canMake && cashout && step === 'pick' && (holding ? (
                  <div className="space-y-2 border-t pt-4">
                    <div className="flex items-center justify-between gap-3">
                      <p className="text-sm font-medium">Hold part of it</p>
                      <Button size="sm" variant="ghost" onClick={() => { setHolding(false); setAmount(''); setReason(''); setProblem(null); }}>Don&apos;t hold</Button>
                    </div>
                    <HoldFields amount={amount} reason={reason} onAmount={setAmount} onReason={setReason} />
                  </div>
                ) : (
                  <Button size="sm" variant="outline" className="self-start" onClick={() => setHolding(true)}>Hold part of it</Button>
                ))}

                {canMake && (
                  <div className="space-y-3 border-t pt-4">
                    {step !== 'pick' && (
                      <p className="text-sm">
                        {step === 'making'
                          ? 'Making it in the DMS. This can take a minute, so keep this open.'
                          : `This makes a real DMS invoice for ${some(picked.length, 'parcel')} of ${vendor.vendor_name}. It can't be taken back from here.`}
                      </p>
                    )}
                    <div className="flex flex-wrap justify-end gap-2">
                      {step === 'pick'
                        ? <Button disabled={picked.length === 0} onClick={ask}>Generate invoice</Button>
                        : (
                          <>
                            <Button variant="ghost" disabled={step === 'making'} onClick={() => setStep('pick')}>Back</Button>
                            <Button disabled={step === 'making'} onClick={make}>{step === 'making' ? 'Making it' : 'Yes, make it'}</Button>
                          </>
                        )}
                    </div>
                  </div>
                )}
              </>
            )}
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex items-baseline justify-between gap-3">
      <span className="min-w-0 break-words text-muted-foreground">{label}</span>
      <span className="shrink-0 tabular-nums">{value}</span>
    </div>
  );
}
