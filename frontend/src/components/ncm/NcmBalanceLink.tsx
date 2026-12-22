import { useEffect, useState } from 'react';
import { Loader2, Smartphone } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { balanceLinkState, nepalTime, type BalanceLink } from '@/lib/ncmBalanceLink';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const STATE_LABEL = {
  none: 'Not set up',
  off: 'Off',
  waiting: 'Fills in at the next sync',
  late: 'Not updating',
  on: 'On',
} as const;

/**
 * The private link a phone widget reads the NCM balance from.
 *
 * The full link is on screen only right after it is made: the server keeps a
 * hash of it, so there is nothing to show again.
 */
export default function NcmBalanceLink({
  companyId,
  canEdit,
  syncedAt,
}: {
  companyId?: string;
  canEdit: boolean;
  /** When the page last knew of an NCM sync. A new time means new figures. */
  syncedAt?: string | null;
}) {
  const [link, setLink] = useState<BalanceLink | null>(null);
  const [url, setUrl] = useState('');
  const [goal, setGoal] = useState('700000');
  const [loaded, setLoaded] = useState(false);
  const [busy, setBusy] = useState(false);

  const path = `/companies/${companyId}/ncm/balance-link`;

  function take(next: BalanceLink | null) {
    setLink(next);
    if (next) setGoal(String(next.goal));
  }

  // Another company's page: nothing of the last one may stay, its link least.
  useEffect(() => {
    setUrl('');
    setLoaded(false);
  }, [path]);

  useEffect(() => {
    let live = true;
    api
      .get(path)
      .then(({ data }) => {
        if (!live) return;
        take(data.link);
        setLoaded(true);
      })
      // A card that cannot load stays away rather than offering to make a link
      // that may already exist, which would end the one in use.
      .catch(() => undefined);
    return () => {
      live = false;
    };
  }, [path, syncedAt]);

  async function send(work: () => Promise<{ data: { link: BalanceLink; url?: string } }>, done: string) {
    setBusy(true);
    try {
      const { data } = await work();
      take(data.link);
      if (data.url) setUrl(data.url);
      toast.success(done);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work. Nothing was changed.');
    } finally {
      setBusy(false);
    }
  }

  function issue() {
    if (link && !window.confirm('Replace the link? The one in use stops working at once.')) return;
    send(() => api.post(path, { goal: Number(goal) }), link ? 'Link replaced' : 'Link made');
  }

  if (!loaded) return null;

  const state = balanceLinkState(link);
  const goalChanged = link !== null && Number(goal) !== link.goal;

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2 text-base">
          <Smartphone className="h-4 w-4" /> NCM balance on your phone
          <Badge variant={state === 'on' ? 'default' : 'secondary'}>{STATE_LABEL[state]}</Badge>
        </CardTitle>
        <p className="text-sm text-muted-foreground">
          A private link for the phone widget. It is updated by the hourly NCM sync and shows the
          last totals: pending COD, pending value, parcel counts, the last payout, your target and the
          time read. No orders, customers or bank details.
        </p>
      </CardHeader>
      <CardContent className="space-y-4 text-sm">
        {url && (
          <div className="space-y-2 rounded border border-amber-300 bg-amber-50/40 p-3">
            <p className="font-medium">Copy this link now. It is not shown again.</p>
            <div className="flex flex-wrap items-center gap-2">
              <code className="min-w-0 flex-1 break-all rounded border bg-muted px-3 py-2 text-xs">{url}</code>
              <Button
                variant="outline"
                size="sm"
                onClick={() =>
                  navigator.clipboard
                    .writeText(url)
                    .then(() => toast.success('Link copied'))
                    .catch(() => toast.error('Could not copy. Select the link and copy it by hand.'))
                }
              >
                Copy
              </Button>
            </div>
            <p className="text-xs text-muted-foreground">
              Anyone who has it can see these totals. If it gets out, replace it here.
            </p>
          </div>
        )}

        {link?.read_at && link.pending_cod !== null && (
          <p>
            {formatCurrency(link.pending_cod)} pending on {link.pending_cod_parcels} parcel(s)
            {link.pending_value !== null && <>, {formatCurrency(link.pending_value)} not delivered yet</>}.
            Read {nepalTime(link.read_at)}.
            {link.last_payout && (
              <>
                {' '}
                Last payout {formatCurrency(link.last_payout.amount)} on {formatDate(link.last_payout.on)}.
              </>
            )}
          </p>
        )}

        {state === 'late' && (
          <p className="rounded-md border border-red-200 bg-red-50 p-3 text-red-900">
            The NCM sync has not brought new figures for more than two hours. The link still shows the
            ones above, with their time. If the sync failed, the reason is under &ldquo;COD settlements
            from NCM&rdquo; on this page.
          </p>
        )}

        {canEdit && (
          <div className="flex flex-wrap items-end gap-2">
            <div className="space-y-2">
              <Label htmlFor="ncm-balance-goal">Target (Rs)</Label>
              <Input
                id="ncm-balance-goal"
                type="number"
                min={1}
                value={goal}
                onChange={(e) => setGoal(e.target.value)}
                className="w-[150px]"
              />
            </div>
            {link && goalChanged && (
              <Button
                variant="outline"
                disabled={busy || !(Number(goal) >= 1)}
                onClick={() => send(() => api.put(path, { goal: Number(goal) }), 'Target saved')}
              >
                Save target
              </Button>
            )}
            <Button
              variant={link ? 'outline' : 'default'}
              disabled={busy || !(Number(goal) >= 1)}
              onClick={issue}
            >
              {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              {link ? 'Replace link' : 'Make link'}
            </Button>
            {state === 'off' && (
              <Button disabled={busy} onClick={() => send(() => api.put(path, { enabled: true }), 'Switched on')}>
                Switch on
              </Button>
            )}
            {link?.enabled && (
              <Button
                variant="outline"
                disabled={busy}
                onClick={() => send(() => api.put(path, { enabled: false }), 'Switched off')}
              >
                Switch off
              </Button>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
