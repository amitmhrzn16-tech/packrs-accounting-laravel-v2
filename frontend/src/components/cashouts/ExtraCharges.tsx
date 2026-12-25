import { Plus, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { ChargeLine } from '@/lib/cashoutInvoices';

/** Extra charges on a cashout, each with what it is for. */
export function ExtraCharges({ lines, onChange, disabled }: { lines: ChargeLine[]; onChange: (lines: ChargeLine[]) => void; disabled?: boolean }) {
  const set = (at: number, part: Partial<ChargeLine>) => onChange(lines.map((l, i) => (i === at ? { ...l, ...part } : l)));

  return (
    <div className="space-y-2">
      {lines.map((line, i) => (
        <div key={i} className="flex items-center gap-2">
          <Input aria-label="What it is for" className="min-w-0 flex-1" value={line.label} maxLength={100} disabled={disabled}
            placeholder="What it is for" onChange={(e) => set(i, { label: e.target.value })} />
          <Input aria-label="Amount" className="w-28 text-right" type="number" step="0.01" min="0" value={line.amount} disabled={disabled}
            placeholder="Amount" onChange={(e) => set(i, { amount: e.target.value })} />
          <Button type="button" variant="ghost" size="icon" className="tap shrink-0" aria-label="Remove this charge" disabled={disabled}
            onClick={() => onChange(lines.filter((_, x) => x !== i))}>
            <X className="h-4 w-4" />
          </Button>
        </div>
      ))}
      <Button type="button" variant="outline" size="sm" disabled={disabled} onClick={() => onChange([...lines, { label: '', amount: '' }])}>
        <Plus className="mr-1 h-3.5 w-3.5" /> Add a charge
      </Button>
    </div>
  );
}
