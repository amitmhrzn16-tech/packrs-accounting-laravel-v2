import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** How much of a vendor's COD to keep back, and why. */
export function HoldFields({ amount, reason, onAmount, onReason, disabled }: {
  amount: string;
  reason: string;
  onAmount: (v: string) => void;
  onReason: (v: string) => void;
  disabled?: boolean;
}) {
  return (
    <div className="grid gap-3 sm:grid-cols-[9rem_minmax(0,1fr)]">
      <div className="space-y-1">
        <Label htmlFor="hold-amount">Amount</Label>
        <Input id="hold-amount" type="number" inputMode="decimal" step="0.01" min="0" value={amount} disabled={disabled} onChange={(e) => onAmount(e.target.value)} />
      </div>
      <div className="space-y-1">
        <Label htmlFor="hold-reason">Why</Label>
        <Input id="hold-reason" value={reason} maxLength={255} placeholder="Return still to check" disabled={disabled} onChange={(e) => onReason(e.target.value)} />
      </div>
    </div>
  );
}
