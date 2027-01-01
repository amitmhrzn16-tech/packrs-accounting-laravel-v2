import { useState } from 'react';
import { Plus, X } from 'lucide-react';
import { matches, monthName, stepWords, type Amounts, type RebateBook } from '@/lib/vendorRebates';
import { AmountsForm } from '@/components/rebates/AmountsForm';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

/** Which vendors get a rebate, picked by name, each with rates of its own or the standard ones. Nobody else gets one. */
export function RebateVendors({ book, canEdit, busy, onChoose, onOwn }: {
  book: RebateBook;
  canEdit: boolean;
  busy: boolean;
  onChoose: (vendor: string, on: boolean) => Promise<boolean>;
  onOwn: (vendor: string, own: Amounts | null) => Promise<boolean>;
}) {
  const [q, setQ] = useState('');
  // By name: one that was just added has its rates open to be set.
  const [open, setOpen] = useState<string | null>(null);
  const found = matches(book.others, q);
  const { unit, steps } = book.setting;

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Vendors who get a rebate</CardTitle>
        <p className="text-sm text-muted-foreground">Only these vendors get one, each with its own rates or the standard ones. Marketing has this same list.</p>
      </CardHeader>
      <CardContent className="space-y-4">
        {book.chosen.length === 0 ? <p className="text-sm">No vendor is picked yet, so nobody gets a rebate.</p> : (
          <ul className="divide-y rounded-lg border text-sm">
            {book.chosen.map((v) => (
              <li key={v.key} className="px-3 py-2">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                  <div className="min-w-0 flex-1 basis-56">
                    <p className="break-words font-medium">{v.vendor}</p>
                    {v.own ? stepWords(v.own).map((w) => <p key={w} className="text-muted-foreground">{w}</p>) : <p className="text-muted-foreground">Standard rates</p>}
                  </div>
                  {canEdit && (
                    <div className="flex items-center gap-1">
                      <Button size="sm" variant="outline" aria-expanded={open === v.vendor} aria-label={`${v.own ? 'Change' : 'Set'} rates of ${v.vendor}`} disabled={busy} onClick={() => setOpen(open === v.vendor ? null : v.vendor)}>{open === v.vendor ? 'Close' : v.own ? 'Change rates' : 'Set its own rates'}</Button>
                      <Button variant="ghost" size="icon" aria-label={`Take ${v.vendor} off`} disabled={busy} onClick={() => onChoose(v.vendor, false)}><X className="h-4 w-4" /></Button>
                    </div>
                  )}
                </div>
                {canEdit && open === v.vendor && (
                  <div className="mt-3 border-t pb-2 pt-3">
                    <AmountsForm key={JSON.stringify(v.own)} start={v.own ?? { unit, steps }} saved={v.own} save={`Save for ${v.vendor}`} disabled={busy}
                      onSave={async (own) => { if (await onOwn(v.vendor, own)) setOpen(null); }}
                      also={v.own && <Button size="sm" variant="ghost" disabled={busy} onClick={async () => { if (await onOwn(v.vendor, null)) setOpen(null); }}>Use the standard rates</Button>} />
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
        {canEdit && (
          <div className="max-w-md space-y-2">
            <Input type="search" aria-label="Add a vendor by name" placeholder="Type a vendor's name to add it" value={q} onChange={(e) => setQ(e.target.value)} />
            {q.trim() !== '' && (found.length === 0 ? <p className="text-sm text-muted-foreground">No other vendor has this in its name.</p> : (
              <ul className="divide-y rounded-lg border text-sm">
                {found.map((o) => (
                  <li key={o.vendor} className="flex items-center justify-between gap-3 py-1 pl-3 pr-1">
                    <span className="min-w-0 break-words">{o.vendor}<span className="block text-muted-foreground">{o.parcels > 0 ? `${o.parcels.toLocaleString('en-IN')} parcels in ${monthName(book.month)}` : `None invoiced in ${monthName(book.month)}`}</span></span>
                    <Button size="sm" variant="outline" aria-label={`Add ${o.vendor}`} disabled={busy} onClick={async () => { setQ(''); if (await onChoose(o.vendor, true)) setOpen(o.vendor); }}><Plus className="mr-1 h-4 w-4" /> Add</Button>
                  </li>
                ))}
              </ul>
            ))}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
