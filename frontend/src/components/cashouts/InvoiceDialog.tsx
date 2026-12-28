import { useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import {
  canJoin, chargeLines, chargeTotal, compare, heldOn, invoiceNumbers, isRead, payable, readyLines,
  type CashoutFigures, type ChargeLine,
} from '@/lib/cashoutInvoices';
import { holdProblem } from '@/lib/readyInvoices';
import { ExtraCharges } from '@/components/cashouts/ExtraCharges';
import { HoldFields } from '@/components/cashouts/HoldFields';
import { InvoicePdf } from '@/components/cashouts/InvoicePdf';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export function InvoiceDialog({ companyId, cashout, all, canEdit, onClose, onChanged, onPay }: {
  companyId: string;
  cashout: CashoutFigures;
  all: CashoutFigures[];
  canEdit: boolean;
  onClose: () => void;
  onChanged: () => void | Promise<void>;
  onPay: () => void;
}) {
  const numbers = invoiceNumbers(cashout.reference_no);
  const [number, setNumber] = useState(numbers[0]);
  const [lines, setLines] = useState<ChargeLine[]>(chargeLines(cashout));
  const [banking, setBanking] = useState(String(Number(cashout.banking_charges ?? 0)));
  const [joined, setJoined] = useState<string[]>([]);
  const [hold, setHold] = useState<{ amount: string; reason: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const waiting = (cashout.status ?? 'pending') === 'pending';
  // A split payment adds up to the old amount, so it is changed where its parts are.
  const open = canEdit && waiting && !cashout.payment_lines?.length;
  const extras = chargeTotal(lines);
  const net = payable(cashout, extras, Number(banking) || 0);
  const others = canEdit ? canJoin(cashout, all) : [];
  const changed = JSON.stringify([lines, Number(banking) || 0]) !== JSON.stringify([chargeLines(cashout), Number(cashout.banking_charges ?? 0)]);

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

  function save() {
    const { lines: extra_charges, problem } = readyLines(lines);
    if (problem) return toast.error(problem);
    if (net < 0) return toast.error('The charges are more than the COD');
    send(() => api.put(`/companies/${companyId}/cod-cashouts/${cashout.id}`, {
      extra_charges, banking_charges: Number(banking) || 0, cashout_amount: net,
    }), 'Charges saved');
  }

  function keepBack() {
    const wrong = hold!.amount.trim() === '' ? 'Write how much to hold' : holdProblem(hold!.amount, hold!.reason, net);
    if (wrong) return toast.error(wrong);
    send(() => api.post(`/companies/${companyId}/cod-cashouts/${cashout.id}/hold`, { amount: Number(hold!.amount), reason: hold!.reason.trim() }), 'Held. The rest can be paid');
  }

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92vh] max-w-5xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="pr-8">{cashout.vendor_name}</DialogTitle>
          <DialogDescription>
            {numbers.length > 1 ? `DMS invoices ${numbers.join(' and ')}` : `DMS invoice ${numbers[0]}`}
          </DialogDescription>
        </DialogHeader>

        <div className="grid min-w-0 grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
          <div className="min-w-0 space-y-5">
            <Figures cashout={cashout} />

            <div className="space-y-2">
              <p className="text-sm font-medium">Extra charges</p>
              {open ? (
                <ExtraCharges lines={lines} onChange={setLines} disabled={busy} />
              ) : (
                <>
                  {lines.map((l, i) => <Row key={i} label={l.label} value={formatCurrency(Number(l.amount))} />)}
                  <p className="text-xs text-muted-foreground">
                    {!waiting
                      ? `This one is ${cashout.status === 'cancelled' ? 'rejected' : 'paid'}. A charge found now goes on this vendor's next cashout.`
                      : lines.length === 0 ? 'None.' : ''}
                  </p>
                </>
              )}
            </div>

            <div className="space-y-2 border-t pt-4">
              {open && (
                <div className="flex items-center justify-between gap-3">
                  <Label htmlFor="bank-charge" className="text-sm font-normal text-muted-foreground">Bank charge</Label>
                  <Input id="bank-charge" className="w-28 text-right" type="number" step="0.01" min="0" value={banking} disabled={busy} onChange={(e) => setBanking(e.target.value)} />
                </div>
              )}
              {!open && <Row label="Bank charge" value={formatCurrency(Number(banking))} />}
              {Number(cashout.commission ?? 0) > 0 && <Row label="Commission" value={formatCurrency(Number(cashout.commission))} />}
              {Number(cashout.cancellation_charges ?? 0) > 0 && <Row label="Cancellation" value={formatCurrency(Number(cashout.cancellation_charges))} />}
              {heldOn(cashout) > 0 && <Row label={`Held back: ${cashout.holds!.map((h) => h.reason).join(', ')}`} value={`- ${formatCurrency(heldOn(cashout))}`} />}
              <div className="flex items-baseline justify-between gap-3">
                <span className="text-sm">To pay the vendor</span>
                <span className="text-lg font-semibold tabular-nums">{formatCurrency(net)}</span>
              </div>
            </div>

            {open && (hold ? (
              <div className="space-y-3 border-t pt-4">
                <p className="text-sm font-medium">Hold part of this payment</p>
                <HoldFields amount={hold.amount} reason={hold.reason} disabled={busy}
                  onAmount={(amount) => setHold({ ...hold, amount })} onReason={(reason) => setHold({ ...hold, reason })} />
                <p className="text-xs text-muted-foreground">{changed ? 'Save the charges first.' : 'It stays owed to the vendor, and waits under Payments due until you release it.'}</p>
                <div className="flex justify-end gap-2">
                  <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setHold(null)}>Back</Button>
                  <Button type="button" size="sm" variant="outline" disabled={busy || changed} onClick={keepBack}>Hold it</Button>
                </div>
              </div>
            ) : (
              <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setHold({ amount: '', reason: '' })}>Hold part of this payment</Button>
            ))}

            {others.length > 0 && (
              <div className="space-y-2 border-t pt-4">
                <p className="text-sm font-medium">Pay together with</p>
                {others.map((o) => (
                  <label key={o.id} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm">
                    <input type="checkbox" className="h-4 w-4" checked={joined.includes(o.id)} disabled={busy || changed}
                      onChange={(e) => setJoined((j) => (e.target.checked ? [...j, o.id] : j.filter((x) => x !== o.id)))} />
                    <span className="flex-1">Invoice {o.reference_no}</span>
                    <span className="tabular-nums">{formatCurrency(payable(o, Number(o.additional_charges ?? 0), Number(o.banking_charges ?? 0)))}</span>
                  </label>
                ))}
                {changed && <p className="text-xs text-muted-foreground">Save the charges first.</p>}
                {joined.length > 0 && (
                  <Button type="button" variant="outline" size="sm" disabled={busy}
                    onClick={() => send(() => api.post(`/companies/${companyId}/cod-cashouts/${cashout.id}/combine`, { cashout_ids: joined }), 'Now one cashout')}>
                    Make them one cashout
                  </Button>
                )}
              </div>
            )}

            {canEdit && waiting && (
              <div className="flex flex-wrap justify-end gap-2 border-t pt-4">
                {changed
                  ? <Button type="button" onClick={save} disabled={busy}>{busy ? 'Saving' : 'Save charges'}</Button>
                  : <Button type="button" onClick={onPay} disabled={busy}>{cashout.payment_method ? 'Edit cashout' : 'Choose how it is paid'}</Button>}
              </div>
            )}
          </div>

          <div className="min-w-0 space-y-3">
            {numbers.length > 1 && (
              <div className="flex flex-wrap gap-2">
                {numbers.map((x) => <Button key={x} type="button" size="sm" variant={x === number ? 'secondary' : 'ghost'} aria-pressed={x === number} onClick={() => setNumber(x)}>{x}</Button>)}
              </div>
            )}
            <InvoicePdf companyId={companyId} number={number} />
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex items-baseline justify-between gap-3 text-sm">
      <span className="min-w-0 break-words text-muted-foreground">{label}</span>
      <span className="shrink-0 tabular-nums">{value}</span>
    </div>
  );
}

/** The invoice beside the cashout, once it has been read. Before that, the cashout alone. */
function Figures({ cashout }: { cashout: CashoutFigures }) {
  const rows = compare(cashout);
  if (!isRead(cashout)) {
    return <div className="space-y-2">{rows.map((r) => <Row key={r.label} label={r.label} value={formatCurrency(r.cashout)} />)}</div>;
  }

  return (
    <table className="w-full text-sm">
      <thead className="text-xs text-muted-foreground">
        <tr className="border-b">
          <th className="py-2 text-left font-medium"><span className="sr-only">Figure</span></th>
          <th className="py-2 pl-2 text-right font-medium">Invoice</th>
          <th className="py-2 pl-2 text-right font-medium">Cashout</th>
        </tr>
      </thead>
      <tbody>
        {rows.map((r) => (
          <tr key={r.label} className="border-b last:border-0">
            <td className="py-2 text-muted-foreground">{r.label}</td>
            <td className="py-2 pl-2 text-right tabular-nums">{formatCurrency(r.invoice)}</td>
            <td className={`py-2 pl-2 text-right tabular-nums ${r.same ? '' : 'font-medium text-amber-700'}`}>
              {formatCurrency(r.cashout)}
              {!r.same && <span className="block text-xs">not the same</span>}
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
