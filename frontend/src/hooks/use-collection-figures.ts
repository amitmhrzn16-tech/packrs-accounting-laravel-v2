import { useCallback, useEffect, useRef, useState } from 'react';
import api from '@/lib/api';
import type { RiderParcel } from '@/lib/riderParcels';

/** What a day's collection should come to, from the parcels in the DMS. */
export interface Figures {
  date: string;
  /** The check is on for this date: a different amount needs a reason and an admin. */
  must_match: boolean;
  /** The DMS was read for this day after it ended, so nothing is missing from it. */
  read_whole?: boolean;
  linked: boolean;
  read_at: string | null;
  checking: boolean;
  check_failed: boolean;
  nearby: RiderParcel[];
  total_parcels: number;
  parcel_amount: number;
  delivery_count: number;
  return_count: number;
  return_amount: number;
  cod_amount: number;
  /** Not delivered and not returned: in none of the figures above. */
  out_count?: number;
  out_amount?: number;
}

const POLL_MS = 10_000;

export function useCollectionFigures(date: string | null, also: string[]) {
  const [figures, setFigures] = useState<Figures | null>(null);
  const [failed, setFailed] = useState(false);
  const asked = useRef(0);
  const parcels = also.join(',');

  const load = useCallback(async () => {
    if (!date) return;
    // A slow answer for an earlier date must not land on this one.
    const mine = ++asked.current;
    try {
      const res = await api.get('/rider/collection-figures', {
        params: { date, parcels: parcels ? parcels.split(',') : undefined },
      });
      if (mine !== asked.current) return;
      setFigures(res.data);
      setFailed(false);
    } catch {
      if (mine === asked.current) setFailed(true);
    }
  }, [date, parcels]);

  useEffect(() => {
    setFigures((f) => (f && f.date === date ? f : null));
    load();
  }, [load, date]);

  const checking = figures?.checking ?? false;
  useEffect(() => {
    if (!checking) return;
    const timer = setInterval(load, POLL_MS);
    return () => clearInterval(timer);
  }, [checking, load]);

  const checkAgain = useCallback(async () => {
    await api.post('/rider/dms-check', { date });
    await load();
  }, [date, load]);

  return { figures, failed, checkAgain };
}
