import { useEffect, useState } from 'react';
import { Plus, X } from 'lucide-react';
import { draftOf, stepsOf, type Draft, type RebateBook, type Step, type Unit } from '@/lib/vendorRebates';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/** The amounts for every vendor: one list, set here or in marketing. */
export function RebateAmounts({ book, canEdit, busy, onSave }: {
  book: RebateBook;
  canEdit: boolean;
  busy: boolean;
  onSave: (unit: Unit, steps: Step[]) => void;
}) {
  const [unit, setUnit] = useState<Unit>(book.setting.unit);
  const [draft, setDraft] = useState<Draft[]>([]);
  const [all, setAll] = useState(false);
  // A new version is somebody's saved amounts, here or in marketing. What was being typed gives way to it.
  useEffect(() => {
    setUnit(book.setting.unit);
    setDraft(book.setting.steps.length ? draftOf(book.setting.steps) : [{ from: '1', rate: '' }]);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [book.setting.version]);

  const { steps, wrong } = stepsOf(draft.filter((d, i) => !(draft.length === 1 && i === 0 && d.rate.trim() === '')), unit);
  const same = unit === book.setting.unit && JSON.stringify(steps) === JSON.stringify(book.setting.steps.map((s) => ({ from: s.from, rate: s.rate })));
  const edit = (i: number, d: Partial<Draft>) => setDraft(draft.map((x, n) => (n === i ? { ...x, ...d } : x)));
  const changes = all ? book.changes : book.changes.slice(0, 1);

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Rebate amount</CardTitle>
        <p className="text-sm text-muted-foreground">
          The month's number of parcels picks the line, and its amount counts for all of that month's parcels. Marketing sets this same list.
        </p>
      </CardHeader>
      <CardContent className="space-y-4">
        <div className="flex gap-1" role="group" aria-label="How the rebate is worked out">
          {([['parcel', 'Rs a parcel'], ['percent', '% of delivery charges']] as [Unit, string][]).map(([u, label]) => (
            <Button key={u} size="sm" variant={unit === u ? 'secondary' : 'ghost'} aria-pressed={unit === u} disabled={!canEdit || busy} onClick={() => setUnit(u)}>{label}</Button>
          ))}
        </div>

        <div className="max-w-md space-y-2">
          <div className="grid grid-cols-[1fr_1fr_2.75rem] gap-2 text-xs text-muted-foreground">
            <span id="rebate-from">From this many parcels</span><span id="rebate-rate">{unit === 'percent' ? 'Percent' : 'Rupees a parcel'}</span><span />
          </div>
          {draft.map((d, i) => (
            <div key={i} className="grid grid-cols-[1fr_1fr_2.75rem] items-center gap-2">
              <Input aria-labelledby="rebate-from" inputMode="numeric" value={d.from} disabled={!canEdit || busy} onChange={(e) => edit(i, { from: e.target.value })} className="tabular-nums" />
              <Input aria-labelledby="rebate-rate" inputMode="decimal" value={d.rate} disabled={!canEdit || busy} onChange={(e) => edit(i, { rate: e.target.value })} className="tabular-nums" />
              {canEdit && draft.length > 1 && (
                <Button variant="ghost" size="icon" aria-label={`Take out line ${i + 1}`} disabled={busy} onClick={() => setDraft(draft.filter((_, n) => n !== i))}><X className="h-4 w-4" /></Button>
              )}
            </div>
          ))}
          {wrong && <p role="alert" className="text-sm text-red-700">{wrong}</p>}
          {canEdit && (
            <div className="flex flex-wrap items-center gap-2 pt-1">
              <Button size="sm" variant="ghost" disabled={busy || draft.length >= 8} onClick={() => setDraft([...draft, { from: '', rate: '' }])}><Plus className="mr-1 h-4 w-4" /> Add a line</Button>
              <Button size="sm" disabled={busy || same || wrong !== null} onClick={() => onSave(unit, steps)}>Save amounts</Button>
            </div>
          )}
        </div>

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
