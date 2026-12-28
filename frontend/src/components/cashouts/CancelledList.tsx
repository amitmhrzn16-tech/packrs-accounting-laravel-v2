import { useState } from 'react';
import { some, type CancelledInvoice } from '@/lib/readyInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';

/** The vendor's cancelled and return invoices still Unpaid in the DMS. The ticked ones come off this payment. */
export function CancelledList({ rows, takenOn, taking, fixed, onTaking }: {
  rows: CancelledInvoice[];
  /** The last cashout that already took a cancellation charge. */
  takenOn: string | null;
  taking: string[];
  fixed: boolean;
  onTaking: (numbers: string[]) => void;
}) {
  const [all, setAll] = useState(false);
  const earlier = rows.filter((r) => r.earlier);
  const shown = all ? rows : rows.filter((r) => !r.earlier);
  const every = shown.length > 0 && shown.every((r) => taking.includes(r.number));

  return (
    <div className="space-y-2">
      <div className="flex min-h-9 items-center justify-between gap-3">
        <p className="text-sm font-medium">Unpaid cancelled invoices</p>
        {shown.length > 1 && !fixed && (
          <Button size="sm" variant="ghost" onClick={() => onTaking(every ? [] : shown.map((r) => r.number))}>{every ? 'Untick all' : 'Tick all'}</Button>
        )}
      </div>
      {shown.length > 0 && (
        <ul className={`max-h-52 divide-y overflow-y-auto border-y ${fixed ? 'opacity-60' : ''}`}>
          {shown.map((r) => {
            const on = taking.includes(r.number);
            return (
              <li key={r.number}>
                <label className="flex min-h-12 cursor-pointer items-center gap-3 py-2 text-sm">
                  <input type="checkbox" className="h-4 w-4 shrink-0" checked={on} disabled={fixed}
                    onChange={() => onTaking(on ? taking.filter((n) => n !== r.number) : [...taking, r.number])} />
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-baseline gap-x-2">
                      <span className="font-medium">{r.number}</span>
                      <span className="text-xs text-muted-foreground">{formatDate(r.issued_on)}, {some(r.parcels, 'parcel')}</span>
                    </span>
                    {r.earlier && <span className="block text-xs text-muted-foreground">May be taken off already</span>}
                  </span>
                  <span className={`shrink-0 tabular-nums ${on ? '' : 'text-muted-foreground line-through'}`}>{formatCurrency(r.charge)}</span>
                </label>
              </li>
            );
          })}
        </ul>
      )}
      {earlier.length > 0 && takenOn && (
        <p className="text-xs text-muted-foreground">
          {earlier.length} from {formatDate(takenOn)} or before {earlier.length === 1 ? 'is' : 'are'} not ticked, because the cashout of that day took a cancellation charge.{' '}
          <Button size="sm" variant="ghost" className="h-auto px-1 py-0 text-xs" onClick={() => setAll(!all)}>{all ? 'Hide' : 'Show'}</Button>
        </p>
      )}
    </div>
  );
}
