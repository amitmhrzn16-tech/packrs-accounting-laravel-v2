import { useState } from 'react';
import { type Amounts, type RebateBook } from '@/lib/vendorRebates';
import { AmountsForm } from '@/components/rebates/AmountsForm';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/** The standard amounts, for picked vendors without their own, set here or in marketing. */
export function RebateAmounts({ book, canEdit, busy, onSave }: {
  book: RebateBook;
  canEdit: boolean;
  busy: boolean;
  onSave: (amounts: Amounts) => void;
}) {
  const [all, setAll] = useState(false);
  const changes = all ? book.changes : book.changes.slice(0, 1);
  const { unit, steps } = book.setting;

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Standard rates</CardTitle>
        <p className="text-sm text-muted-foreground">For the picked vendors that have no rates of their own. Only delivered parcels count. Marketing sets these same rates.</p>
      </CardHeader>
      <CardContent className="space-y-4">
        {/* Somebody's saved rates, here or in marketing, replace what was being typed. */}
        <AmountsForm key={JSON.stringify([unit, steps])} start={{ unit, steps }} saved={{ unit, steps }} save="Save standard rates" disabled={!canEdit || busy} hidden={!canEdit} onSave={onSave} />

        {changes.length > 0 && (
          <div className="space-y-1.5 border-t pt-3 text-sm">
            {changes.map((c, i) => (
              <p key={i} className="break-words text-muted-foreground">
                <span className="text-foreground">{c.vendor_name ? `${c.vendor_name}: ` : ''}{c.now}</span>. {c.changed_by} in {c.changed_in}, {when(c.at)}. Before: {c.was}.
              </p>
            ))}
            {book.changes.length > 1 && <Button size="sm" variant="link" className="h-auto px-0 tap-text" onClick={() => setAll(!all)}>{all ? 'Show only the last change' : 'Show earlier changes'}</Button>}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
