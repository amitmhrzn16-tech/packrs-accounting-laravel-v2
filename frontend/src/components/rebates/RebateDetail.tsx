import { useState } from 'react';
import { Download } from 'lucide-react';
import { KINDS, amountsOf, draftOf, emptyDraft, nextWords, notesOf, ownWords, type Draft, type Own, type RebateRow, type Unit } from '@/lib/vendorRebates';
import { RateInputs } from '@/components/rebates/RateInputs';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const today = () => new Date().toLocaleDateString('en-CA');

/** What is behind one vendor's rebate, its own amounts, and writing down that it was given. */
export function RebateDetail({ row, canEdit, canApprove, busy, onOwn, onGiven, onUndo, onDownload }: {
  row: RebateRow;
  canEdit: boolean;
  canApprove: boolean;
  busy: boolean;
  onOwn: (own: Own | null) => void;
  onGiven: (day: string | null, note: string) => void;
  onUndo: () => void;
  onDownload: () => void;
}) {
  const [unit, setUnit] = useState<Unit>(row.own?.unit ?? row.unit);
  const [draft, setDraft] = useState<Draft>(row.own ? { ...draftOf([{ ...row.own, from: 1 }])[0], from: row.own.from ? String(row.own.from) : '' } : emptyDraft());
  const [day, setDay] = useState(row.given_on ?? today());
  const [note, setNote] = useState(row.given_note ?? '');
  const { rates, wrong } = amountsOf(draft, unit);
  const from = draft.from.trim();
  const fromFine = from === '' || (/^\d+$/.test(from) && Number(from) >= 1);
  const typed = KINDS.some(([k]) => draft[k].trim() !== '');
  const edit = (d: Partial<Draft>) => setDraft({ ...draft, ...d });

  return (
    <div className="grid gap-5 py-1 text-sm lg:grid-cols-2">
      <div className="space-y-2">
        <p className="font-medium">Delivered parcels this month</p>
        {!row.ready ? <p className="text-muted-foreground">Each parcel is opened once in the DMS, to see how it went and what it cost. {row.reading.read.toLocaleString('en-IN')} of {row.reading.of.toLocaleString('en-IN')} are done, and the rebate shows when all are.</p> : (
          <table className="w-full tabular-nums">
            <thead className="text-left text-muted-foreground"><tr className="border-b"><th className="py-1.5 pr-2 font-medium">Delivery</th><th className="px-2 py-1.5 text-right font-medium">Parcels</th><th className="px-2 py-1.5 text-right font-medium">Charges</th><th className="px-2 py-1.5 text-right font-medium">Rate</th><th className="py-1.5 pl-2 text-right font-medium">Rebate</th></tr></thead>
            <tbody>
              {KINDS.map(([k, name]) => {
                const s = row.split[k];
                return <tr key={k} className="border-b"><td className="py-1.5 pr-2">{name}</td><td className="px-2 py-1.5 text-right">{s.parcels.toLocaleString('en-IN')}</td><td className="px-2 py-1.5 text-right">{formatCurrency(s.charges)}</td><td className="px-2 py-1.5 text-right">{row.unit === 'percent' ? `${s.rate}%` : `Rs ${s.rate}`}</td><td className="py-1.5 pl-2 text-right">{formatCurrency(s.rebate)}</td></tr>;
              })}
            </tbody>
          </table>
        )}
        {nextWords(row) && <p className="text-muted-foreground">{nextWords(row)}.</p>}
        {row.capped && <p className="text-amber-800">Some parcels cost less than the amount, so their rebate stops at their charge.</p>}
        {notesOf(row).map((n) => <p key={n} className="text-amber-800">{n}</p>)}
        <p className="pt-2 font-medium">Its invoices</p>
        <ul className="divide-y rounded-lg border">
          {row.invoices.map((i) => (
            <li key={i.number} className="flex flex-wrap justify-between gap-x-4 px-3 py-2 tabular-nums">
              <span>Invoice {i.number}, {formatDate(i.issued_on)}</span>
              <span className="text-muted-foreground">{i.parcels} parcels, {formatCurrency(i.inside + i.outside)}</span>
            </li>
          ))}
        </ul>
        {canEdit && <Button size="sm" variant="outline" disabled={busy} onClick={onDownload}><Download className="mr-2 h-4 w-4" /> Download its parcels</Button>}
        {row.since && <p className="text-amber-800">The DMS changed after the approval: its invoices had {row.since.was} parcels and now have {row.since.parcels}. Take the approval back to work it out again.</p>}
      </div>

      <div className="space-y-4">
        {canEdit && row.state === 'open' && (
          <div className="space-y-2">
            <p className="font-medium">This vendor's own amounts</p>
            <p className="text-muted-foreground">{row.own ? `${ownWords(row.own)}, instead of the amounts above.` : 'It gets the amounts above. Type some here to give it its own.'}</p>
            <select aria-label="Of what" value={unit} onChange={(e) => setUnit(e.target.value as Unit)} disabled={busy} className="h-11 rounded-md border border-input bg-card px-2 text-base sm:h-9 sm:text-sm">
              <option value="parcel">Rs a parcel</option><option value="percent">% of charges</option>
            </select>
            <div className="grid max-w-md grid-cols-4 items-end gap-2 text-xs text-muted-foreground">
              <span>Parcels to activate</span>{KINDS.map(([k, name]) => <span key={k}>{name}</span>)}
            </div>
            <div className="grid max-w-md grid-cols-4 gap-2">
              <Input aria-label="Parcels a month to activate its rebate" inputMode="numeric" placeholder={row.own?.from ? '' : String(row.minimum ?? 1)} value={draft.from} disabled={busy} onChange={(e) => edit({ from: e.target.value })} className="min-w-0 px-2 tabular-nums sm:px-3" />
              <RateInputs draft={draft} of="its own" disabled={busy} onEdit={edit} />
            </div>
            {typed && (wrong || !fromFine) && <p role="alert" className="text-red-700">{wrong ?? 'The number of parcels has to be 1 or more, or empty for the same as the others.'}</p>}
            <div className="flex flex-wrap items-center gap-2">
              <Button size="sm" variant="outline" disabled={busy || !rates || !fromFine} onClick={() => rates && onOwn({ unit, from: from === '' ? null : Number(from), ...rates })}>Save</Button>
              {row.own && <Button size="sm" variant="ghost" disabled={busy} onClick={() => onOwn(null)}>Use the amounts above</Button>}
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
