import { useEffect, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { nepalTime } from '@/lib/ncmBalanceLink';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

interface Link {
  enabled: boolean;
  read_at: string | null;
  problem: string | null;
  issued_at: string;
  parcels: number;
}

/**
 * The link that lets packrscourier.com.np find a parcel by mobile number.
 *
 * The full link is on screen only right after it is made: the server keeps a
 * hash of it, so there is nothing to show again.
 */
export default function TrackingLink({ companyId }: { companyId?: string }) {
  const [link, setLink] = useState<Link | null>(null);
  const [url, setUrl] = useState('');
  const [loaded, setLoaded] = useState(false);
  const [busy, setBusy] = useState(false);

  const path = `/companies/${companyId}/dms-sync/tracking-link`;

  useEffect(() => {
    let live = true;
    setUrl('');
    setLoaded(false);
    api
      .get(path)
      .then(({ data }) => {
        if (!live) return;
        setLink(data.link);
        setLoaded(true);
      })
      // A card that cannot load stays away rather than offering to make a link
      // that may already exist, which would end the one in use.
      .catch(() => undefined);
    return () => {
      live = false;
    };
  }, [path]);

  async function send(work: () => Promise<{ data: { link: Link; url?: string } }>, done: string) {
    setBusy(true);
    try {
      const { data } = await work();
      setLink(data.link);
      if (data.url) setUrl(data.url);
      toast.success(done);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work. Nothing was changed.');
    } finally {
      setBusy(false);
    }
  }

  function issue() {
    if (link && !window.confirm('Replace the link? Tracking on the website stops until you paste the new one there.')) return;
    send(() => api.post(path), link ? 'Link replaced' : 'Link made');
  }

  if (!loaded) return null;

  return (
    <Card>
      <CardHeader>
        <CardTitle className="text-base">Tracking by mobile number on the website</CardTitle>
      </CardHeader>
      <CardContent className="space-y-3 text-sm">
        <p className="text-muted-foreground">
          Customers type their mobile number on packrscourier.com.np and see the shop, where the parcel is and since
          when. Names, addresses and COD are never shown. The DMS is only read, once an hour from 7:45 AM to 10:45 PM.
        </p>

        {url && (
          <div className="space-y-2 rounded-md border p-3">
            <p className="font-medium">Copy this link now. It is not shown again.</p>
            <code className="block break-all rounded border bg-muted px-3 py-2 text-xs">{url}</code>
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
            <p className="text-xs text-muted-foreground">Paste it in the website&apos;s admin, under Tracking.</p>
          </div>
        )}

        {link && (
          <p>
            {!link.enabled
              ? 'Switched off. The website finds nothing.'
              : link.read_at
                ? `${link.parcels} parcels, read ${nepalTime(link.read_at)}.`
                : 'The first reading starts within a minute or two.'}
          </p>
        )}
        {link?.enabled && link.problem && <p className="text-destructive">The last reading failed: {link.problem}</p>}

        <div className="flex flex-wrap gap-2">
          <Button variant={link ? 'outline' : 'default'} disabled={busy} onClick={issue}>
            {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
            {link ? 'Replace link' : 'Make link'}
          </Button>
          {link && (
            <Button
              variant="outline"
              disabled={busy}
              onClick={() =>
                send(() => api.put(path, { enabled: !link.enabled }), link.enabled ? 'Switched off' : 'Switched on')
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
