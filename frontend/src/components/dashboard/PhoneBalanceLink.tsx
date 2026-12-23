import { useEffect, useState } from 'react';
import { Loader2, Smartphone } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { nepalTime } from '@/lib/ncmBalanceLink';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

interface PhoneLink {
  enabled: boolean;
  issued_at: string;
  last_read_at: string | null;
}

/**
 * The private link a phone widget reads its figures from.
 *
 * It is on screen only right after it is made: the server keeps a hash of it,
 * so there is nothing to show again.
 */
export default function PhoneBalanceLink() {
  const [link, setLink] = useState<PhoneLink | null>(null);
  const [url, setUrl] = useState('');
  const [pin, setPin] = useState('');
  const [loaded, setLoaded] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api
      .get('/user/phone-link')
      .then(({ data }) => {
        setLink(data.link);
        setLoaded(true);
      })
      // A card that cannot load stays away rather than offering to make a link
      // that may already exist, which would end the one in use.
      .catch(() => undefined);
  }, []);

  async function send(work: () => Promise<{ data: { link: PhoneLink; url?: string } }>, done: string) {
    setBusy(true);
    try {
      const { data } = await work();
      setLink(data.link);
      setUrl(data.url ?? '');
      setPin('');
      toast.success(done);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work. Nothing was changed.');
    } finally {
      setBusy(false);
    }
  }

  function issue() {
    if (link && !window.confirm('Replace the link? The one in use stops working at once.')) return;
    send(() => api.post('/user/phone-link', { pin }), link ? 'Link replaced' : 'Link made');
  }

  if (!loaded) return null;

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2 text-base">
          <Smartphone className="h-4 w-4" /> Your figures on your phone
          <Badge variant={link?.enabled ? 'default' : 'secondary'}>
            {!link ? 'Not set up' : link.enabled ? 'On' : 'Off'}
          </Badge>
        </CardTitle>
        <p className="text-sm text-muted-foreground">
          A private link for your phone widgets. It shows each of your companies&rsquo; account balances,
          what the bank last said, the latest transfers, profit and loss, expenses, pending expense
          vouchers and staff advances with names. It cannot change anything.
        </p>
      </CardHeader>
      <CardContent className="space-y-4 text-sm">
        {url && (
          <div className="space-y-2 rounded border border-amber-300 bg-amber-50/40 p-3">
            <p className="font-medium">Copy this link now. It is not shown again.</p>
            <div className="flex flex-wrap items-center gap-2">
              <code className="min-w-0 flex-1 break-all rounded border bg-muted px-3 py-2 text-xs">{url}</code>
              <Button
                type="button"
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
          </div>
        )}
        <p className="text-xs text-muted-foreground">
          Anyone who has the link sees all of this without your password or PIN. If it gets out,
          replace it here.
          {link?.last_read_at && ` Last read ${nepalTime(link.last_read_at)}.`}
        </p>
        <div className="flex flex-wrap items-center gap-2">
          <Input
            type="password"
            inputMode="numeric"
            autoComplete="off"
            maxLength={4}
            placeholder="Your PIN"
            aria-label="Your PIN, to make the link"
            className="w-28"
            value={pin}
            onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))}
          />
          <Button type="button" variant={link ? 'outline' : 'default'} disabled={busy || pin.length !== 4} onClick={issue}>
            {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {link ? 'Replace link' : 'Make link'}
          </Button>
          {link && (
            <Button
              type="button"
              variant={link.enabled ? 'outline' : 'default'}
              disabled={busy || (!link.enabled && pin.length !== 4)}
              onClick={() =>
                send(
                  () => api.put('/user/phone-link', { enabled: !link.enabled, ...(link.enabled ? {} : { pin }) }),
                  link.enabled ? 'Switched off' : 'Switched on',
                )
              }
            >
              {link.enabled ? 'Switch off' : 'Switch on'}
            </Button>
          )}
        </div>
      </CardContent>
    </Card>
  );
}
