import { useState } from 'react';
import { Copy } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { chargeTotal, readyLines, type ChargeLine } from '@/lib/cashoutInvoices';
import { against, billText, lineText, linesOf, type BillLine, type VendorBill, type VendorToBill } from '@/lib/vendorBills';
import { formatCurrency, formatDate } from '@/lib/utils';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { ExtraCharges } from '@/components/cashouts/ExtraCharges';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Can = { add: boolean; edit: boolean; remove: boolean };

/** One vendor's bill: before it is made, and after. Nothing here sends it. */
export function BillDialog({ companyId, companyName, vendor, bill, can, onClose, onChanged }: {
  companyId: string;
  companyName: string;
  vendor?: VendorToBill;
  bill?: VendorBill;
  can: Can;
  onClose: () => void;
  onChanged: () => void | Promise<void>;
}) {
  const base = `/companies/${companyId}/vendor-bills`;
  const [extras, setExtras] = useState<ChargeLine[]>([]);
  const [leftOut, setLeftOut] = useState<string[]>([]);
  const [step, setStep] = useState<'pay' | 'cashout' | 'cancel' | null>(null);
  const [date, setDate] = useState(new Date().toLocaleDateString('en-CA'));
  const [method, setMethod] = useState('');
  const [reference, setReference] = useState('');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const { active: methods } = usePaymentMethods(companyId);
  const methodName = (key: string) => methods.find((m) => m.key === key)?.label ?? key;

  const picked = (vendor?.invoices ?? []).filter((i) => !leftOut.includes(i.id));
  const total = bill ? bill.amount : picked.reduce((s, i) => s + i.owed, 0) + chargeTotal(extras);
  const lines: BillLine[] = bill ? bill.lines : linesOf(vendor!);
  const checked = vendor && against(vendor.report);
  const paidInDms = (vendor?.invoices ?? []).filter((i) => i.paid_in_dms).length;

  async function send(work: () => Promise<unknown>, done: string) {
    try {
      setBusy(true);
      await work();
      toast.success(done);
      await onChanged();
      onClose();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }

  function make() {
    const { lines: extra, problem } = readyLines(extras);
    if (problem) return toast.error(problem);
    send(() => api.post(base, { invoice_ids: picked.map((i) => i.id), extras: extra }), 'Bill made');
  }

  async function copy() {
    try {
      await navigator.clipboard.writeText(billText(bill!, companyName));
      toast.success('Copied. Paste it to the vendor');
    } catch {
      toast.error('Could not copy it');
    }
  }

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92vh] max-w-lg overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="break-words pr-8">{bill?.vendor_name ?? vendor!.vendor_name}</DialogTitle>
          <DialogDescription>{bill ? `${bill.bill_no}, ${formatDate(bill.billed_on)}` : 'Delivery charges its COD does not cover'}</DialogDescription>
        </DialogHeader>

        <ul className="divide-y border-y">
          {lines.map((l, i) => {
            const { title, detail } = lineText(l);
            const invoice = vendor?.invoices[i];
            const out = !!invoice && leftOut.includes(invoice.id);
            return (
              <li key={i}>
                <label className={`flex min-h-12 items-center gap-3 py-2 text-sm ${invoice ? 'cursor-pointer' : ''}`}>
                  {invoice && (
                    <input type="checkbox" className="h-4 w-4 shrink-0" checked={!out} disabled={busy}
                      onChange={() => setLeftOut((x) => (out ? x.filter((id) => id !== invoice.id) : [...x, invoice.id]))} />
                  )}
                  <span className="min-w-0 flex-1">
                    <span className="block break-words">{title}</span>
                    {detail && <span className="block text-xs text-muted-foreground">{detail}</span>}
                    {invoice?.paid_in_dms && <span className="block text-xs text-amber-700">Marked paid in the DMS</span>}
                  </span>
                  <span className={`shrink-0 tabular-nums ${out ? 'text-muted-foreground line-through' : ''}`}>{formatCurrency(l.amount)}</span>
                </label>
              </li>
            );
          })}
        </ul>

        {vendor && (
          <>
            {checked && !checked.same && (
              <p className="text-sm text-amber-700">
                {checked.text} for this vendor.{vendor.report!.more > 0 ? ' That is usually return charges. Add them below if this bill should have them.' : ''}
              </p>
            )}
            {paidInDms > 0 && (
              <p className="text-sm text-muted-foreground">Already paid, going by the DMS? Make the bill, then record the payment, so the money is in the books.</p>
            )}
            <div className="space-y-2">
              <p className="text-sm font-medium">Extra charges</p>
              <ExtraCharges lines={extras} onChange={setExtras} disabled={busy} />
            </div>
          </>
        )}

        <div className="flex items-baseline justify-between gap-3">
          <span className="text-sm">{bill ? 'Total' : 'Total to bill'}</span>
          <span className="text-lg font-semibold tabular-nums">{formatCurrency(total)}</span>
        </div>

        {vendor && can.add && (
          <div className="flex justify-end">
            <Button type="button" onClick={make} disabled={busy || picked.length === 0}>{busy ? 'Making' : 'Make bill'}</Button>
          </div>
        )}

        {bill && (
          <div className="space-y-4 border-t pt-4">
            {bill.differs && <p className="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">The DMS changed one of these invoices after it was billed. Cancel this bill and make it again to use the new figures.</p>}
            {bill.paid && <p className="text-sm">Paid {formatDate(bill.paid.date)}, {methodName(bill.paid.method)}. {bill.paid.status === 'approved' ? 'The income entry is approved.' : 'The income entry waits for approval.'}</p>}
            {bill.cashout_no && <p className="text-sm">Taken off cashout {bill.cashout_no}.</p>}
            {bill.state === 'cancelled' && <p className="text-sm">Cancelled: {bill.cancel_reason}</p>}

            {step === 'pay' && (
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-1"><Label htmlFor="bill-paid-on">Paid on</Label><Input id="bill-paid-on" type="date" value={date} onChange={(e) => setDate(e.target.value)} /></div>
                <div className="space-y-1"><Label>How</Label><PaymentMethodSelect companyId={companyId} value={method} onChange={setMethod} placeholder="Choose" /></div>
                <div className="space-y-1 sm:col-span-2"><Label htmlFor="bill-reference">Reference, if any</Label><Input id="bill-reference" value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></div>
                <p className="text-xs text-muted-foreground sm:col-span-2">This adds an income entry for {formatCurrency(bill.amount)} that waits for approval.</p>
              </div>
            )}
            {step === 'cashout' && (
              <div className="space-y-1">
                <p className="pb-1 text-sm text-muted-foreground">Which waiting cashout should it come off?</p>
                {bill.cashouts.map((c) => (
                  <button key={c.id} type="button" disabled={busy} className="flex min-h-12 w-full items-center justify-between gap-3 rounded-md border px-3 py-2 text-left text-sm hover:bg-muted/50"
                    onClick={() => send(() => api.post(`${base}/${bill.id}/cashout`, { cashout_id: c.id }), `Taken off ${c.invoice_no}`)}>
                    <span>{c.invoice_no}<span className="block text-xs text-muted-foreground">{formatDate(c.date)}</span></span>
                    <span className="text-right tabular-nums">{formatCurrency(c.amount - bill.amount)}<span className="block text-xs text-muted-foreground">left to pay, was {formatCurrency(c.amount)}</span></span>
                  </button>
                ))}
              </div>
            )}
            {step === 'cancel' && (
              <div className="space-y-1"><Label htmlFor="bill-cancel">Why is it cancelled?</Label><Input id="bill-cancel" value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} /></div>
            )}

            <div className="flex flex-wrap justify-end gap-2">
              {step === null ? (
                <>
                  {bill.state !== 'cancelled' && <Button type="button" variant="outline" onClick={copy}><Copy className="mr-2 h-4 w-4" /> Copy bill</Button>}
                  {bill.state === 'open' && can.remove && <Button type="button" variant="ghost" onClick={() => setStep('cancel')}>Cancel bill</Button>}
                  {bill.state === 'open' && can.edit && bill.cashouts.length > 0 && <Button type="button" variant="outline" onClick={() => setStep('cashout')}>Take off a cashout</Button>}
                  {bill.state === 'open' && can.edit && <Button type="button" onClick={() => setStep('pay')}>Record payment</Button>}
                </>
              ) : (
                <>
                  <Button type="button" variant="ghost" disabled={busy} onClick={() => setStep(null)}>Back</Button>
                  {step === 'pay' && <Button type="button" disabled={busy || !method || !date} onClick={() => send(() => api.post(`${base}/${bill.id}/payment`, { date, payment_method: method, reference_no: reference || null }), 'Payment recorded')}>Save payment</Button>}
                  {step === 'cancel' && <Button type="button" variant="outline" disabled={busy || !reason.trim()} onClick={() => send(() => api.post(`${base}/${bill.id}/cancel`, { reason: reason.trim() }), 'Bill cancelled')}>Cancel this bill</Button>}
                </>
              )}
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
