import { Plus, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCurrency } from '@/lib/utils';

export interface ParticularLine {
  label: string;
  amount: string;
}

export interface VoucherPreset {
  label: string;
  amount?: number | string | null;
  category_id?: string | null;
  /** Paid by the parcel: rupees each, already worked into `amount`. */
  per_parcel?: number | null;
}

/**
 * The lines that make up a voucher, and the company's presets above them.
 *
 * The presets are the point: a rider taps "Fuel" and gets the label, the usual
 * amount and — through the parent — the expense category it books to, none of
 * which they would otherwise be able to supply from the roadside. Anything not
 * on the list can still be typed, and arrives for the approver to classify.
 */
export function ParticularsEditor({
  lines,
  presets,
  onChange,
  onPresetCategory,
  disabled,
}: {
  lines: ParticularLine[];
  presets: VoucherPreset[];
  onChange: (lines: ParticularLine[]) => void;
  /** Fired when a preset carrying a category is added, so the form can adopt it. */
  onPresetCategory?: (categoryId: string) => void;
  disabled?: boolean;
}) {
  const total = lines.reduce((sum, l) => sum + (parseFloat(l.amount) || 0), 0);

  function addPreset(preset: VoucherPreset) {
    const next: ParticularLine = {
      label: preset.label,
      amount: preset.amount != null && preset.amount !== '' ? String(preset.amount) : '',
    };
    // Replace the trailing blank row rather than leaving a gap above the new one.
    const blankLast = lines.length > 0 && !lines[lines.length - 1].label.trim();
    onChange(blankLast ? [...lines.slice(0, -1), next] : [...lines, next]);
    if (preset.category_id && onPresetCategory) onPresetCategory(preset.category_id);
  }

  function setLine(index: number, patch: Partial<ParticularLine>) {
    onChange(lines.map((l, i) => (i === index ? { ...l, ...patch } : l)));
  }

  return (
    <div className="space-y-2">
      <Label>Particulars</Label>

      {presets.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {presets.map((preset, i) => (
            <Button
              key={`${preset.label}-${i}`}
              type="button"
              variant="outline"
              size="sm"
              disabled={disabled}
              className="h-10 sm:h-7 text-xs"
              onClick={() => addPreset(preset)}
            >
              <Plus className="mr-1 h-3 w-3" />
              {preset.label}
              {preset.amount ? (
                <span className="ml-1 text-muted-foreground">
                  {formatCurrency(Number(preset.amount))}
                </span>
              ) : null}
            </Button>
          ))}
        </div>
      )}

      <div className="space-y-2">
        {lines.map((line, i) => (
          <div key={i} className="flex gap-2">
            <Input
              value={line.label}
              disabled={disabled}
              placeholder="What the money is for"
              onChange={(e) => setLine(i, { label: e.target.value })}
              className="flex-1"
            />
            <Input
              type="number"
              min="0"
              step="0.01"
              inputMode="decimal"
              disabled={disabled}
              value={line.amount}
              placeholder="0.00"
              onChange={(e) => setLine(i, { amount: e.target.value })}
              className="w-28 sm:w-32"
            />
            <Button
              type="button"
              variant="ghost"
              size="icon"
              disabled={disabled || lines.length === 1}
              title="Remove line"
              onClick={() => onChange(lines.filter((_, idx) => idx !== i))}
            >
              <X className="h-4 w-4" />
            </Button>
          </div>
        ))}
      </div>

      <div className="flex items-center justify-between">
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={disabled}
          onClick={() => onChange([...lines, { label: '', amount: '' }])}
        >
          <Plus className="mr-1 h-3 w-3" /> Add line
        </Button>
        <span className="text-sm text-muted-foreground">
          Total <strong className="text-foreground tabular-nums">{formatCurrency(total)}</strong>
        </span>
      </div>
    </div>
  );
}

export default ParticularsEditor;
