import { useState } from 'react';
import { dayNames, type PaymentSchedule } from '@/lib/cashoutInvoices';
import { formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/** Each vendor's payment days and the next one, learnt from the DMS or set by a person. */
export function PaymentDays({ schedule }: { schedule: PaymentSchedule }) {
  const [open, setOpen] = useState(false);
  const [find, setFind] = useState('');
  const rows = schedule.vendors.filter((v) => v.name.toLowerCase().includes(find.trim().toLowerCase()));

  return (
    <div className="border-t pt-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-muted-foreground">
          {schedule.learnt_at
            ? `${schedule.vendors.length} vendors have payment days, learnt from three months of DMS invoices. Last learnt ${formatDate(schedule.learnt_at)}.`
            : 'Payment days are learnt from the DMS at the next reading.'}
        </p>
        {schedule.vendors.length > 0 && (
          <Button size="sm" variant="ghost" aria-expanded={open} onClick={() => setOpen((x) => !x)}>{open ? 'Hide payment days' : 'Show payment days'}</Button>
        )}
      </div>
      {open && (
        <div className="mt-2 space-y-2">
          {schedule.vendors.length > 10 && (
            <Input value={find} onChange={(e) => setFind(e.target.value)} placeholder="Find a vendor" aria-label="Find a vendor" className="sm:max-w-xs" />
          )}
          <ul className="max-h-80 divide-y overflow-y-auto">
            {rows.map((v) => (
              <li key={v.name} className="flex items-center justify-between gap-3 py-2 text-sm">
                <div className="min-w-0">
                  <p className="break-words">{v.name}</p>
                  <p className="text-xs text-muted-foreground">
                    {v.set_by_hand ? 'Set on the Vendors page' : v.seen && `Invoiced on ${v.seen[0]} of the last ${v.seen[1]} such days`}
                  </p>
                </div>
                <div className="shrink-0 text-right">
                  <p>{dayNames(v.days)}</p>
                  {v.next && <p className="text-xs text-muted-foreground">Next {formatDate(v.next)}</p>}
                </div>
              </li>
            ))}
          </ul>
          <p className="text-xs text-muted-foreground">To use other days for a vendor, set them on the Vendors / Clients page.</p>
        </div>
      )}
    </div>
  );
}
