import { useState } from 'react';
import { Plus, X } from 'lucide-react';
import { matches, monthName, ownWords, type RebateBook } from '@/lib/vendorRebates';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

/** Which vendors get a rebate, picked by name. Nobody else gets one. */
export function RebateVendors({ book, canEdit, busy, onChoose }: {
  book: RebateBook;
  canEdit: boolean;
  busy: boolean;
  onChoose: (vendor: string, on: boolean) => void;
}) {
  const [q, setQ] = useState('');
  const found = matches(book.others, q);

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Vendors who get a rebate</CardTitle>
        <p className="text-sm text-muted-foreground">Only these vendors get one. Marketing picks from this same list.</p>
      </CardHeader>
      <CardContent className="space-y-4">
        {book.chosen.length === 0 ? <p className="text-sm">No vendor is picked yet, so nobody gets a rebate.</p> : (
          <ul className="flex flex-wrap gap-2">
            {book.chosen.map((v) => (
              <li key={v.key} className="flex min-h-10 min-w-0 items-center gap-1 rounded-lg border pl-3 pr-1 text-sm">
                <span className="min-w-0 break-words font-medium">{v.vendor}{v.own && <span className="font-normal text-muted-foreground">, {ownWords(v.own)}</span>}</span>
                {canEdit && <Button variant="ghost" size="icon" aria-label={`Take ${v.vendor} off`} disabled={busy} onClick={() => onChoose(v.vendor, false)}><X className="h-4 w-4" /></Button>}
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
                    <Button size="sm" variant="outline" aria-label={`Add ${o.vendor}`} disabled={busy} onClick={() => { setQ(''); onChoose(o.vendor, true); }}><Plus className="mr-1 h-4 w-4" /> Add</Button>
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
