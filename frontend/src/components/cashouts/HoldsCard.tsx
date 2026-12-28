import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { some, type Hold, type HoldsPayload } from '@/lib/readyInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** COD kept back from vendors. It is still owed to them until it is released. */
export function HoldsCard({ companyId, canEdit, refresh, onChanged }: {
  companyId: string;
  canEdit: boolean;
  /** Changes when the page's own list was loaded again. */
  refresh: unknown;
  onChanged: () => void | Promise<void>;
}) {
  const [data, setData] = useState<HoldsPayload | null>(null);
  const [past, setPast] = useState(false);
  const [busy, setBusy] = useState(false);
  const base = `/companies/${companyId}/vendor-holds`;

  const load = useCallback(async () => {
    try {
      setData((await api.get(base)).data);
    } catch {
      // The payments above work without this.
    }
  }, [base]);
  useEffect(() => { load(); }, [load, refresh]);

  if (!data || (data.held.length === 0 && data.ended.length === 0)) return null;

  async function act(hold: Hold, what: 'release' | 'cancel') {
    try {
      setBusy(true);
      await api.post(`${base}/${hold.id}/${what}`);
      toast.success(what === 'release' ? 'Released. Its cashout waits to be paid' : 'Back on its cashout');
      await load();
      await onChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Held back</CardTitle>
        <p className="text-sm text-muted-foreground">
          {data.held.length > 0
            ? <>{some(data.held.length, 'hold')}, <span className="tabular-nums">{formatCurrency(data.total)}</span> still owed to vendors</>
            : 'Nothing is held now'}
        </p>
      </CardHeader>
      <CardContent className="space-y-3">
        <ul className="divide-y">
          {data.held.map((h) => (
            <li key={h.id} className="flex flex-col gap-2 py-3 text-sm sm:flex-row sm:items-center sm:justify-between sm:gap-4">
              <div className="flex min-w-0 flex-1 items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="break-words font-medium">{h.vendor_name}</p>
                  <p className="break-words text-xs text-muted-foreground">{h.reason}. Held {formatDate(h.held_on)}{h.reference_no && `, invoice ${h.reference_no}`}</p>
                </div>
                <span className="shrink-0 tabular-nums">{formatCurrency(h.amount)}</span>
              </div>
              {canEdit && (
                <div className="flex shrink-0 justify-end gap-2">
                  {h.can_cancel && <Button size="sm" variant="ghost" disabled={busy} onClick={() => act(h, 'cancel')}>Put back</Button>}
                  <Button size="sm" variant="outline" disabled={busy} onClick={() => act(h, 'release')}>Release</Button>
                </div>
              )}
            </li>
          ))}
        </ul>
        {data.ended.length > 0 && (
          <div className="border-t pt-2">
            <Button size="sm" variant="ghost" aria-expanded={past} onClick={() => setPast((x) => !x)}>{past ? 'Hide ended holds' : 'Show ended holds'}</Button>
            {past && (
              <ul className="divide-y">
                {data.ended.map((h) => (
                  <li key={h.id} className="flex items-start justify-between gap-3 py-2 text-sm">
                    <div className="min-w-0">
                      <p className="break-words">{h.vendor_name}</p>
                      <p className="break-words text-xs text-muted-foreground">{h.reason}. {h.state === 'released' ? `Released in ${h.release_no}` : 'Put back'}</p>
                    </div>
                    <span className="shrink-0 tabular-nums text-muted-foreground">{formatCurrency(h.amount)}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
