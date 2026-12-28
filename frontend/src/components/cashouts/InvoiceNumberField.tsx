import { useEffect, useRef, useState } from 'react';
import api from '@/lib/api';
import { figures, invoiceNumbers, otherVendor, type Lookup } from '@/lib/cashoutInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The DMS invoice a cashout pays. It is looked up as it is typed, so a number
 * the DMS doesn't have shows before anybody presses Create. The server checks
 * it again when the cashout is saved.
 */
export function InvoiceNumberField({ companyId, value, vendor, autoFill, has, onChange, onFill }: {
  companyId: string;
  value: string;
  vendor: string;
  /** Fill the figures in by itself, on a new cashout with none yet. */
  autoFill: boolean;
  /** COD, inside and outside valley charges on the form now. */
  has: [number, number, number];
  onChange: (value: string) => void;
  onFill: (found: Lookup) => void;
}) {
  const [found, setFound] = useState<Lookup | null>(null);
  const [state, setState] = useState<'idle' | 'looking' | 'failed'>('idle');
  const fill = useRef({ autoFill, onFill });
  fill.current = { autoFill, onFill };
  const numbers = invoiceNumbers(value).join('/');

  useEffect(() => {
    setFound(null);
    if (!numbers || numbers.length < 4) {
      setState('idle');
      return;
    }
    let current = true;
    setState('looking');
    const timer = setTimeout(async () => {
      try {
        const res = await api.get(`/companies/${companyId}/cashout-invoices/lookup`, { params: { reference: numbers } });
        if (!current) return;
        setFound(res.data);
        setState('idle');
        if (fill.current.autoFill && res.data.invoices.length > 0 && res.data.missing.length === 0) fill.current.onFill(res.data);
      } catch {
        if (current) setState('failed');
      }
    }, 600);
    return () => { current = false; clearTimeout(timer); };
  }, [companyId, numbers]);

  const its = found && found.invoices.length > 0 ? figures(found) : null;
  const same = its && [its.total_cod_payment, its.inside_valley_charges, its.outside_valley_charges].every((v, i) => Math.abs(Number(v) - has[i]) < 0.01);
  const other = found && otherVendor(found, vendor);

  return (
    <div className="space-y-2">
      <Label htmlFor="dms-invoice">DMS invoice number <span className="text-red-500">*</span></Label>
      <Input id="dms-invoice" value={value} onChange={(e) => onChange(e.target.value)} placeholder="27758, or 27757/27758 for two" required aria-describedby="dms-invoice-found" />
      <div id="dms-invoice-found" aria-live="polite" className="space-y-1 text-sm">
        {!value && <p className="text-muted-foreground">Generate the invoice in the DMS first. Its COD and charges fill in here.</p>}
        {value && !numbers && <p className="text-red-600">Type the number of the DMS invoice, not a bank or cheque number.</p>}
        {state === 'looking' && <p className="text-muted-foreground">Looking in the DMS</p>}
        {state === 'failed' && <p className="text-red-600">The DMS didn't answer. Try again in a minute.</p>}
        {found?.invoices.map((i) => (
          <p key={i.number}>
            {i.number} · {i.vendor_name} · {formatDate(i.issued_on)} · COD <span className="tabular-nums">{formatCurrency(i.cod)}</span>
          </p>
        ))}
        {found && found.missing.length > 0 && (
          <p className="text-red-600">The DMS has no invoice {found.missing.join(' or ')}. Generate it there first.</p>
        )}
        {other && <p className="text-amber-700">In the DMS this invoice is for {other}.</p>}
        {found && its && !same && found.missing.length === 0 && (
          <Button type="button" size="sm" variant="outline" onClick={() => onFill(found)}>Use its figures</Button>
        )}
      </div>
    </div>
  );
}
