import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import api from '@/lib/api';
import { RIDER_NEWS, markNewsSeen, missedLine, unseenNews, type RiderNews } from '@/lib/riderNews';
import type { MissedDays } from '@/lib/riderMissed';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

interface Props {
  riderId: string;
  /** The rider asked for it from the menu, so it opens with news already seen too. */
  asked: boolean;
  /** Closed by the rider, or there was nothing to show. */
  onClose: () => void;
}

/** Tells a rider once what changed in the portal, and what is waiting for them. */
export function WhatsNew({ riderId, asked, onClose }: Props) {
  const navigate = useNavigate();
  const [news, setNews] = useState<RiderNews[]>([]);
  const [waiting, setWaiting] = useState<string | null>(null);

  useEffect(() => {
    const wanted = asked ? RIDER_NEWS : unseenNews(riderId);
    if (wanted.length === 0) {
      onClose();
      return;
    }
    let cancelled = false;
    (async () => {
      let missed: MissedDays | null = null;
      let failed = false;
      try {
        if (wanted.some((n) => n.dms)) missed = (await api.get('/rider/missed-days', { _skipAuthRedirect: true } as never)).data;
      } catch {
        // Not told and not marked as seen, so it comes the next time.
        failed = true;
      }
      if (cancelled) return;
      const shown = wanted.filter((n) => !n.dms || missed?.counted_from);
      const days = missed?.days.filter((d) => d.status === 'missed').length ?? 0;
      setWaiting(missedLine(days, formatCurrency(missed?.missed ?? 0)));
      setNews(shown);
      if (shown.length === 0) {
        if (asked && failed) toast.error('Could not load what is new. Check your internet and try again.');
        else if (asked) toast('Nothing new right now.');
        onClose();
      }
    })();
    return () => {
      cancelled = true;
    };
    // onClose is a new function on every render of the layout.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [riderId, asked]);

  function close(to?: string) {
    markNewsSeen(riderId, news);
    setNews([]);
    onClose();
    if (to) navigate(to);
  }

  return (
    <Dialog open={news.length > 0} onOpenChange={(open) => !open && close()}>
      <DialogContent className="max-h-[85svh] w-[calc(100%-2rem)] overflow-y-auto rounded-lg">
        <DialogHeader className="pr-8 text-left">
          <DialogTitle>What&rsquo;s new</DialogTitle>
          <DialogDescription>{waiting ?? 'These changes are in your rider portal now.'}</DialogDescription>
        </DialogHeader>
        {news.map((n) => (
          <section key={n.id} className="space-y-2">
            <h3 className="font-medium">{n.title}</h3>
            <p className="text-xs text-muted-foreground">{formatDate(n.date)}</p>
            <ul className="list-disc space-y-1 pl-5 text-sm">
              {n.points.map((p) => <li key={p}>{p}</li>)}
            </ul>
            {n.link && <Button variant="outline" className="min-h-11 w-full" onClick={() => close(n.link!.to)}>{n.link.label}</Button>}
          </section>
        ))}
        <Button className="min-h-11 w-full" onClick={() => close()}>Got it</Button>
      </DialogContent>
    </Dialog>
  );
}
