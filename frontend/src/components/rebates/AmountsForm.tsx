import { useId, useState, type ReactNode } from 'react';
import { Plus, X } from 'lucide-react';
import { KINDS, UNITS, draftOf, emptyDraft, sameSteps, stepsOf, type Amounts, type Draft, type Unit } from '@/lib/vendorRebates';
import { RateInputs } from '@/components/rebates/RateInputs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/** One set of amounts: the minimum for a month, a rate for each kind of delivery, and more for bigger months. */
export function AmountsForm({ start, saved, save, disabled, hidden = false, also, onSave }: {
  /** What the form opens with. */
  start: Amounts;
  /** What is stored now, so there is nothing to save while it is the same. */
  saved: Amounts | null;
  save: string;
  disabled: boolean;
  /** For those who may only look. */
  hidden?: boolean;
  also?: ReactNode;
  onSave: (amounts: Amounts) => void;
}) {
  const id = useId();
  const [unit, setUnit] = useState<Unit>(start.unit);
  const [draft, setDraft] = useState<Draft[]>(start.steps.length ? draftOf(start.steps) : [emptyDraft('1')]);
  const { steps, wrong } = stepsOf(draft, unit);
  const same = saved !== null && unit === saved.unit && sameSteps(steps, saved.steps);
  // Nothing typed yet is not a mistake.
  const fresh = draft.length === 1 && KINDS.every(([k]) => draft[0][k].trim() === '');
  // Rs 10 back a parcel and a fixed rate of Rs 10 are far apart, so rates never move from one to the other.
  const pick = (u: Unit) => {
    setUnit(u);
    if ((u === 'fixed') !== (unit === 'fixed')) setDraft(u === start.unit && start.steps.length ? draftOf(start.steps) : draft.map((d) => emptyDraft(d.from)));
  };
  const edit = (i: number, d: Partial<Draft>) => setDraft(draft.map((x, n) => (n === i ? { ...x, ...d } : x)));

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-1" role="group" aria-label="How the rebate is worked out">
        {UNITS.map(([u, label]) => (
          <Button key={u} size="sm" variant={unit === u ? 'secondary' : 'ghost'} aria-pressed={unit === u} disabled={disabled} onClick={() => pick(u)}>{label}</Button>
        ))}
      </div>

      <div className="max-w-xl space-y-4">
        {unit === 'fixed' && <p className="text-sm text-muted-foreground">What a parcel costs the vendor in the end. What it was charged above this comes back: charged Rs 120 with a fixed rate of Rs 100, Rs 20 comes back. Type 0 where there is no fixed rate.</p>}
        <div>
          <label htmlFor={id} className="text-sm font-medium">Parcels a month to activate the rebate</label>
          <p id={`${id}-about`} className="text-sm text-muted-foreground">With fewer delivered parcels in the month there is no rebate. From this number on, all of them count.</p>
          <Input id={id} aria-describedby={`${id}-about`} inputMode="numeric" value={draft[0].from} disabled={disabled} onChange={(e) => edit(0, { from: e.target.value })} className="mt-1.5 w-32 tabular-nums" />
        </div>
        <div className="space-y-2">
          <div className="grid grid-cols-[1fr_1fr_1fr_1fr_2.5rem] items-end gap-2 text-xs text-muted-foreground">
            <span>Parcels a month</span>{KINDS.map(([k, name]) => <span key={k}>{name}, {unit === 'percent' ? '%' : 'Rs'}</span>)}
          </div>
          {draft.map((d, i) => (
            <div key={i} className="grid grid-cols-[1fr_1fr_1fr_1fr_2.5rem] items-center gap-2">
              {i === 0 ? <span className="text-sm tabular-nums">From {d.from.trim() || '…'}</span>
                : <Input aria-label={`From this many parcels, line ${i + 1}`} inputMode="numeric" value={d.from} disabled={disabled} onChange={(e) => edit(i, { from: e.target.value })} className="min-w-0 px-2 tabular-nums sm:px-3" />}
              <RateInputs draft={d} of={`line ${i + 1}`} disabled={disabled} onEdit={(x) => edit(i, x)} />
              {!disabled && i > 0 && (
                <Button variant="ghost" size="icon" aria-label={`Take out line ${i + 1}`} disabled={disabled} onClick={() => setDraft(draft.filter((_, n) => n !== i))}><X className="h-4 w-4" /></Button>
              )}
            </div>
          ))}
        </div>
        {wrong && !fresh && <p role="alert" className="text-sm text-red-700">{wrong}</p>}
        {!hidden && (
          <div className="flex flex-wrap items-center gap-2 pt-1">
            <Button size="sm" variant="ghost" disabled={disabled || draft.length >= 8} onClick={() => setDraft([...draft, emptyDraft()])}><Plus className="mr-1 h-4 w-4" /> Add rates for bigger months</Button>
            <Button size="sm" disabled={disabled || same || wrong !== null} onClick={() => onSave({ unit, steps })}>{save}</Button>
            {also}
          </div>
        )}
      </div>
    </div>
  );
}
