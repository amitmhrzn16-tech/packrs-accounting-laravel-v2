import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import api from '@/lib/api';
import { takeNew, type RiderAlert } from '@/lib/riderAlerts';

const POLL_MS = 60_000;

/** The rider's alerts, kept current while the portal is on screen. New ones pop up, unless `hold` is set. */
export function useRiderAlerts(riderId: string | undefined, hold = false) {
  const [alerts, setAlerts] = useState<RiderAlert[]>([]);
  const [unread, setUnread] = useState(0);
  const navigate = useNavigate();
  const go = useRef(navigate);
  go.current = navigate;

  const read = useCallback(async (ids?: string[]) => {
    try {
      const res = await api.post('/rider/alerts/read', ids ? { ids } : {}, { _skipAuthRedirect: true } as never);
      setAlerts(res.data.alerts);
      setUnread(res.data.unread);
    } catch {
      // Still unread on the server, so the next look shows it as it is.
    }
  }, []);

  useEffect(() => {
    if (!riderId) return;
    let cancelled = false;
    async function look() {
      if (document.visibilityState === 'hidden') return;
      try {
        const res = await api.get('/rider/alerts', { _skipAuthRedirect: true } as never);
        if (cancelled) return;
        setAlerts(res.data.alerts);
        setUnread(res.data.unread);
        if (hold) return;
        for (const a of takeNew(riderId!, res.data.alerts)) {
          toast(a.title, {
            id: a.id,
            description: a.body,
            duration: 12_000,
            action: a.link ? { label: 'Open', onClick: () => { void read([a.id]); go.current(a.link!); } } : undefined,
          });
        }
      } catch {
        // No signal. The next look tries again.
      }
    }
    void look();
    const timer = setInterval(() => void look(), POLL_MS);
    const onShow = () => void look();
    document.addEventListener('visibilitychange', onShow);
    return () => {
      cancelled = true;
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onShow);
    };
  }, [riderId, hold, read]);

  return { alerts, unread, read };
}
