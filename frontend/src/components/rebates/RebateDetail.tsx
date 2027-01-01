import { useState } from 'react';
import { nextWords, rateWords, type Rate, type RebateRow, type Unit } from '@/lib/vendorRebates';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const today = () => new Date().toLocaleDateString('en-CA');

/** What is behind one vendor's rebate, its own amount, and writing down that it was given. */
export function RebateDetail({ row, canEdit, canApprove, busy, onOwn, onGiven, onUndo }: {
  row: RebateRow;
  canEdit: boolean;
  canApprove: boolean;
  busy: boolean;
  onOwn: (rate: Rate | null) => void;
  onGiven: (day: string | null, note: string) => void;
  onUndo: () => void;
}) {
  const [unit, setUnit] = useState<Unit>(row.own?.unit ?? row.unit);
  const [rate, setRate] = useState(row.own ? String(row.own.rate) : '');
  const [day, setDay] = useState(row.given_on ?? today());
  const [note, setNote] = useState(row.given_note ?? '');
  const amount = Number(rate);
  const fine = rate.trim() !== '' && amount >= 0 && amount <= (unit === 'percent' ? 100 : 1000);

  return (
    <div className="grid gap-5 py-1 text-sm lg:grid-cols-2">
      <div className="space-y-2">
        <p className="font-medium">Delivery charges this month</p>
        <p className="text-muted-foreground">
          Average {formatCurrency(row.average)} a parcel.{row.inside !== null && ` Inside the valley ${formatCurrency(row.inside)}, outside ${formatCurrency(row.outside ?? 0)}.`}
        </p>
        <ul className="divide-y rounded-lg border">
          {row.invoices.map((i) => (
            <li key={i.number} className="flex flex-wrap justify-between gap-x-4 px-3 py-2 tabular-nums">
              <span>Invoice {i.number}, {formatDate(i.issued_on)}</span>
              <span className="text-muted-foreground">{i.parcels} parcels, {formatCurrency(i.charges)}</span>
            </li>
          ))}
        </ul>
        {nextWords(row) && <p className="text-muted-foreground">{nextWords(row)}.</p>}
        {row.capped && <p className="text-amber-800">The amount would be more than the delivery charges, so the rebate stops there.</p>}
        {row.since && <p className="text-amber-800">The DMS changed after the approval: now {row.since.parcels} parcels and {formatCurrency(row.since.charges)}. Take the approval back to work it out again.</p>}
      </div>

      <div className="space-y-4">
        {canEdit && row.state === 'open' && (
          <div className="space-y-2">
            <p className="font-medium">This vendor's own amount</p>
            <p className="text-muted-foreground">{row.own ? `${rateWords(row.own)}, instead of the list.` : 'It follows the list. Type an amount to give it its own, or 0 for no rebate.'}</p>
            <div className="flex flex-wrap items-center gap-2">
              <Input aria-label="Own amount" inputMode="decimal" value={rate} onChange={(e) => setRate(e.target.value)} disabled={busy} className="w-24 tabular-nums" />
              <select aria-label="Of what" value={unit} onChange={(e) => setUnit(e.target.value as Unit)} disabled={busy} className="h-11 rounded-md border border-input bg-card px-2 text-base sm:h-9 sm:text-sm">
                <option value="parcel">Rs a parcel</option><option value="percent">% of charges</option>
              </select>
              <Button size="sm" variant="outline" disabled={busy || !fine} onClick={() => onOwn({ unit, rate: amount })}>Save</Button>
              {row.own && <Button size="sm" variant="ghost" disabled={busy} onClick={() => onOwn(null)}>Follow the list</Button>}
            </div>
          </div>
        )}

        {row.state !== 'open' && (
          <div className="space-y-2">
            <p className="font-medium">{row.state === 'given' ? `Given on ${formatDate(row.given_on!)}` : 'Approved, not given yet'}</p>
            <p className="text-muted-foreground">
              {row.approved_by && `Approved by ${row.approved_by}. `}{row.given_note && `${row.given_note}. `}This is a note only: no entry is made in the books and no cashout changes.
            </p>
            {canApprove && (row.state === 'given' ? (
              <Button size="sm" variant="ghost" disabled={busy} onClick={() => onGiven(null, '')}>It wasn't given</Button>
            ) : (
              <div className="flex flex-wrap items-center gap-2">
                <Input type="date" aria-label="Day it was given" value={day} max={today()} onChange={(e) => setDay(e.target.value)} disabled={busy} className="w-40" />
                <Input aria-label="How it was given" placeholder="How, in a few words" value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} disabled={busy} className="w-full sm:w-56" />
                <Button size="sm" variant="outline" disabled={busy || !day} onClick={() => onGiven(day, note.trim())}>Mark as given</Button>
                <Button size="sm" variant="ghost" disabled={busy} onClick={onUndo}>Take the approval back</Button>
              </div>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
