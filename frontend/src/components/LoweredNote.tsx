import { formatCurrency } from '@/lib/utils';
import { differenceBefore, needsRecheck, type Lowered } from '@/lib/riderCod';
import { Badge } from '@/components/ui/badge';

/** Parcels whose amount went down after the day was counted: before, now and the status. */
export default function LoweredNote({ row }: { row: { difference: number | string; lowered?: Lowered[] } }) {
  if (!needsRecheck(row)) return null;
  return (
    <div className="mt-1 min-w-48 text-xs text-amber-700">
      <Badge variant="warning">Check again</Badge>
      {row.lowered!.map((l) => (
        <div key={`${l.date ?? ''}${l.package_number}`} className="mt-0.5">
          {l.package_number}: was {formatCurrency(l.before)}, now {formatCurrency(l.now)}
          {l.status ? ` (${l.status})` : ''}
          {l.after_submission ? ', changed after the rider submitted' : ''}
        </div>
      ))}
      {differenceBefore(row) !== Number(row.difference) && (
        <div className="mt-0.5">With the amount before, the difference is {formatCurrency(differenceBefore(row))}.</div>
      )}
    </div>
  );
}
