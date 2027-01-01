import { KINDS, type Draft } from '@/lib/vendorRebates';
import { Input } from '@/components/ui/input';

/** The three amounts of one line: inside the valley, and outside to NCM's branch or to the door. */
export function RateInputs({ draft, of, disabled, onEdit }: { draft: Draft; of: string; disabled: boolean; onEdit: (d: Partial<Draft>) => void }) {
  return KINDS.map(([kind, name]) => (
    <Input key={kind} aria-label={`${name}, ${of}`} inputMode="decimal" value={draft[kind]} disabled={disabled} onChange={(e) => onEdit({ [kind]: e.target.value })} className="min-w-0 px-2 tabular-nums sm:px-3" />
  ));
}
