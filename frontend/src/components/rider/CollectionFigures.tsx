import { useState } from 'react';
import { RefreshCcw } from 'lucide-react';
import { toast } from 'sonner';
import type { Figures } from '@/hooks/use-collection-figures';
import { readAtText } from '@/lib/riderParcels';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

/**
 * What the DMS says the day comes to, next to what the rider is handing in.
 *
 * A difference has three ways out, in the order they usually help: read the
 * DMS again, add a parcel it shows on another day, or send it with a reason.
 */
export function CollectionFigures({
  figures,
  failed,
  handedIn,
  also,
  onAlso,
  onCheckAgain,
  reason,
  onReason,
  missedDay = false,
}: {
  figures: Figures | null;
  failed: boolean;
  handedIn: number;
  also: string[];
  onAlso: (parcels: string[]) => void;
  onCheckAgain: () => Promise<void>;
  reason: string;
  onReason: (reason: string) => void;
  /** Opened from the list of missed days: the parcels are only shown, not typed. */
  missedDay?: boolean;
}) {
  const [asking, setAsking] = useState(false);

  if (failed) {
    return <p className="text-xs text-red-700">The DMS figures could not be loaded. Check your internet and open this again.</p>;
  }
  if (!figures) return <p className="text-xs text-muted-foreground">Getting your parcels…</p>;
  const out = figures.out_count ?? 0;
  if (!figures.must_match && !missedDay && figures.total_parcels === 0 && out === 0) return null;

  const difference = +(handedIn - figures.cod_amount).toFixed(2);
  const matches = Math.abs(difference) < 0.01;

  async function ask() {
    try {
      setAsking(true);
      await onCheckAgain();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not ask the DMS');
    } finally {
      setAsking(false);
    }
  }

  return (
    <div className="space-y-3 rounded-md border p-3 text-sm">
      <div className="flex items-start justify-between gap-3">
        <div>
          <p className="font-medium">COD to hand in: {formatCurrency(figures.cod_amount)}</p>
          <p className="text-xs text-muted-foreground">
            {figures.check_failed && !figures.checking
              ? 'The DMS did not answer. Try again in a few minutes.'
              : readAtText(figures.read_at)}
          </p>
        </div>
        <Button type="button" variant="outline" size="sm" onClick={ask} disabled={asking || figures.checking}>
          <RefreshCcw className={`mr-1 h-3 w-3 ${figures.checking ? 'animate-spin' : ''}`} />
          {figures.checking ? 'Checking…' : 'Check again'}
        </Button>
      </div>

      {missedDay && figures.read_whole === false && (
        <p className="text-xs text-amber-800">
          The DMS was last read before this day was over, so this amount may be too low. Press Check again and wait until it
          is read. You can send it after that.
        </p>
      )}

      {missedDay && (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-1 border-t pt-2 text-xs sm:grid-cols-4">
          {[
            ['Total parcels', figures.total_parcels],
            ['Delivered', figures.delivery_count],
            ['Returned', figures.return_count],
            ['Returned amount', formatCurrency(figures.return_amount)],
          ].map(([label, value]) => (
            <div key={label}>
              <dt className="text-muted-foreground">{label}</dt>
              <dd className="font-medium tabular-nums">{value}</dd>
            </div>
          ))}
        </dl>
      )}

      {out > 0 && (
        <p className="text-xs text-muted-foreground">
          <span className="font-medium text-foreground">
            Still out: {out} {out === 1 ? 'parcel' : 'parcels'}, {formatCurrency(figures.out_amount ?? 0)}.
          </span>{' '}
          Not counted until the DMS shows them delivered or returned.
        </p>
      )}

      {!figures.linked && (
        <p className="text-xs text-amber-800">
          Your name is not matched with the DMS yet. Ask the office to match it.
        </p>
      )}

      {/* From the list, every day has a button of its own. */}
      {!missedDay && figures.nearby.length > 0 && !(matches && also.length === 0) && (
        <fieldset className="space-y-1">
          <legend className="text-xs text-muted-foreground">
            Also handing in parcels the DMS shows on another day? Tick them.
          </legend>
          {figures.nearby.map((p) => (
            <label key={p.tracking} className="flex items-center gap-2 text-xs">
              <input
                type="checkbox"
                checked={also.includes(p.tracking)}
                onChange={(e) =>
                  onAlso(e.target.checked ? [...also, p.tracking] : also.filter((t) => t !== p.tracking))
                }
              />
              <span className="min-w-0 flex-1 truncate">
                {p.tracking} · {p.customer_name ?? p.vendor} · {p.date ? formatDate(p.date) : ''}
              </span>
              <span className="tabular-nums">{formatCurrency(p.amount)}</span>
            </label>
          ))}
        </fieldset>
      )}

      {(figures.must_match || missedDay) && handedIn > 0 && matches && (
        <p className="text-xs font-medium text-emerald-700">Matches the DMS.</p>
      )}
      {/* A missed day has its own box for this, under the cash and Fonepay. */}
      {figures.must_match && !missedDay && !matches && (handedIn > 0 || reason !== '') && (
        <div className="space-y-1">
          <p className="text-xs font-medium text-red-700">
            {formatCurrency(Math.abs(difference))} {difference < 0 ? 'less' : 'more'} than the DMS.
          </p>
          <Label htmlFor="mismatch-reason" className="text-xs">
            If the amount is right, write why. An admin has to approve it.
          </Label>
          <Textarea
            id="mismatch-reason"
            rows={2}
            maxLength={500}
            value={reason}
            onChange={(e) => onReason(e.target.value)}
          />
        </div>
      )}
    </div>
  );
}
