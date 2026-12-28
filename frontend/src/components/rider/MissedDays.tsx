import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { RefreshCcw } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { MISSED_TEXT, dayNotes, dmsLine, type MissedDay, type MissedDays as Missed } from '@/lib/riderMissed';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { LoadingRows } from '@/components/ui/loading-rows';

const SHOWN = 5;
const POLL_MS = 15_000;
/** The DMS takes a minute or two. After this the rider is told to come back. */
const POLLS = 16;

/** Days with money in the DMS and no submission, each one tap from its form. */
export function MissedDays() {
  const [data, setData] = useState<Missed | null>(null);
  const [failed, setFailed] = useState(false);
  const [all, setAll] = useState(false);
  const [reading, setReading] = useState<{ date: string; left: number } | null>(null);

  const load = useCallback(async () => {
    try {
      const res = await api.get('/rider/missed-days');
      setData(res.data);
      setFailed(false);
      return res.data as Missed;
    } catch {
      setFailed(true);
      return null;
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!reading) return;
    const timer = setTimeout(async () => {
      const now = await load();
      if (now && now.days.find((d) => d.date === reading.date)?.status !== 'unread') {
        setReading(null);
      } else if (reading.left <= 1) {
        setReading(null);
        toast.error('The DMS has not answered yet. Try again in a few minutes.');
      } else {
        setReading({ ...reading, left: reading.left - 1 });
      }
    }, POLL_MS);
    return () => clearTimeout(timer);
  }, [reading, load]);

  async function read(date: string) {
    try {
      await api.post('/rider/dms-check', { date });
      setReading({ date, left: POLLS });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not ask the DMS');
    }
  }

  // No DMS for this company, so there is nothing to compare with.
  if (data && !data.counted_from) return null;

  const days = data ? (all ? data.days : data.days.slice(0, SHOWN)) : [];

  return (
    <Card>
      <CardHeader>
        <div className="flex items-baseline justify-between gap-3">
          <CardTitle className="text-base">Days to hand in</CardTitle>
          {data && data.missed > 0 && (
            <p className="shrink-0 text-sm font-semibold tabular-nums">{formatCurrency(data.missed)} missed</p>
          )}
        </div>
        {data?.linked && data.days.length > 0 && (
          <p className="text-xs text-muted-foreground">
            Your deliveries come from the DMS. You add the cash, the Fonepay and any mistake.
          </p>
        )}
      </CardHeader>
      <CardContent>
        {failed && !data ? (
          <p className="text-sm text-red-700">Your days could not be loaded. Check your internet and open this again.</p>
        ) : !data ? (
          <LoadingRows rows={2} />
        ) : !data.linked ? (
          <p className="text-sm text-muted-foreground">
            Your name is not matched with the DMS yet. Ask the office to match it.
          </p>
        ) : data.days.length === 0 ? (
          <p className="text-sm text-muted-foreground">Nothing left to hand in up to yesterday.</p>
        ) : (
          <>
            <ul className="divide-y">
              {days.map((d) => (
                <Day key={d.date} day={d} reading={reading?.date === d.date} busy={reading !== null} onRead={() => read(d.date)} />
              ))}
            </ul>
            {data.days.length > SHOWN && (
              <Button variant="ghost" size="sm" className="mt-2" onClick={() => setAll(!all)}>
                {all ? 'Show fewer' : `Show all ${data.days.length} days`}
              </Button>
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}

function Day({ day, reading, busy, onRead }: { day: MissedDay; reading: boolean; busy: boolean; onRead: () => void }) {
  return (
    <li className="py-3 first:pt-0 last:pb-0">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
            {formatDate(day.date)}
            <Badge variant={day.status === 'missed' ? 'warning' : 'secondary'}>{MISSED_TEXT[day.status]}</Badge>
          </div>
          <p className="text-xs text-muted-foreground">
            {dmsLine(day)}
            {day.amount !== null && (
              <>
                {' · '}
                <Link className="font-medium text-primary" to={`/r/parcels?date=${day.date}`}>
                  See parcels
                </Link>
              </>
            )}
          </p>
        </div>
        {day.amount !== null && (
          <p className="shrink-0 text-right font-semibold tabular-nums">
            {day.status === 'unread' && <span className="block text-xs font-normal text-muted-foreground">So far</span>}
            {formatCurrency(day.amount)}
          </p>
        )}
      </div>
      {dayNotes(day).map((note) => (
        <p key={note} className="mt-1 break-words text-xs text-amber-900">
          {note}
        </p>
      ))}
      {day.status !== 'unread' ? (
        <Button asChild variant="outline" size="sm" className="mt-2 w-full sm:w-auto">
          <Link to={`/r/collections?day=${day.date}`}>Fill in {formatDate(day.date)}</Link>
        </Button>
      ) : (
        day.can_read && (
          <Button variant="outline" size="sm" className="mt-2 w-full sm:w-auto" onClick={onRead} disabled={busy}>
            <RefreshCcw className={`mr-1 h-3 w-3 ${reading ? 'animate-spin' : ''}`} />
            {reading ? 'Reading the DMS…' : 'Read the DMS again'}
          </Button>
        )
      )}
    </li>
  );
}
