import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { ChevronLeft, ChevronRight, Phone } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { STATE_TEXT, isoDay, readAtText, shiftDay, type RiderParcel } from '@/lib/riderParcels';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

interface Day {
  date: string;
  linked: boolean;
  read_at: string | null;
  counts: { total: number; out: number; delivered: number; back: number };
  cod_delivered: number;
  cod_to_collect: number;
  parcels: RiderParcel[];
  earlier: RiderParcel[];
}

function ParcelRow({ p, showDate }: { p: RiderParcel; showDate?: boolean }) {
  return (
    <div className="rounded-lg border p-3">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="break-words font-medium">{p.customer_name || 'No name'}</p>
          <p className="break-words text-xs text-muted-foreground">{p.customer_address || 'No address'}</p>
        </div>
        <div className="shrink-0 text-right">
          <p className="font-semibold tabular-nums">{p.prepaid ? 'Paid' : formatCurrency(p.amount)}</p>
          <Badge variant={p.state === 'delivered' ? 'default' : p.state === 'back' ? 'destructive' : 'secondary'}>
            {STATE_TEXT[p.state]}
          </Badge>
        </div>
      </div>
      <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 border-t pt-2 text-xs text-muted-foreground">
        <span>{p.tracking}</span>
        {p.vendor && <span>{p.vendor}</span>}
        {p.status && <span>{p.status}</span>}
        {showDate && p.date && <span>Since {formatDate(p.date)}</span>}
        {p.customer_phone && p.state === 'out' && (
          <a className="ml-auto inline-flex items-center gap-1 font-medium text-primary" href={`tel:${p.customer_phone}`}>
            <Phone className="h-3 w-3" /> Call
          </a>
        )}
      </div>
    </div>
  );
}

/** The parcels the DMS has under this rider's name, one day at a time. */
export default function RiderParcelsPage() {
  const today = isoDay(new Date());
  const [asked] = useSearchParams();
  const [date, setDate] = useState(() => {
    const day = asked.get('date') ?? '';
    return /^\d{4}-\d{2}-\d{2}$/.test(day) && day <= today ? day : today;
  });
  const [day, setDay] = useState<Day | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let current = true;
    setDay(null);
    setFailed(false);
    api
      .get('/rider/parcels', { params: { date } })
      .then((res) => current && setDay(res.data))
      .catch(() => current && setFailed(true));
    return () => {
      current = false;
    };
  }, [date]);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">My parcels</h1>
        <p className="text-sm text-muted-foreground">
          What the DMS has under your name. A parcel is on the day its status last changed.
        </p>
      </div>

      <div className="flex items-center gap-2">
        <Button variant="outline" size="icon" aria-label="Day before" onClick={() => setDate(shiftDay(date, -1))}>
          <ChevronLeft className="h-4 w-4" />
        </Button>
        <Input
          type="date"
          aria-label="Date"
          value={date}
          max={today}
          onChange={(e) => e.target.value && setDate(e.target.value)}
          className="w-44"
        />
        <Button
          variant="outline"
          size="icon"
          aria-label="Day after"
          disabled={date >= today}
          onClick={() => setDate(shiftDay(date, 1))}
        >
          <ChevronRight className="h-4 w-4" />
        </Button>
      </div>

      {failed ? (
        <p className="text-sm text-red-700">Your parcels could not be loaded. Check your internet and try again.</p>
      ) : !day ? (
        <div className="space-y-2">
          {[1, 2, 3].map((i) => (
            <div key={i} className="h-20 animate-pulse rounded-md bg-muted" />
          ))}
        </div>
      ) : (
        <>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Parcels', String(day.counts.total)],
              ['Delivered', String(day.counts.delivered)],
              ['COD collected', formatCurrency(day.cod_delivered)],
              ['COD to collect', formatCurrency(day.cod_to_collect)],
            ].map(([label, value]) => (
              <Card key={label} className="p-3">
                <p className="text-xs text-muted-foreground">{label}</p>
                <p className="text-lg font-semibold tabular-nums">{value}</p>
              </Card>
            ))}
          </div>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">{formatDate(day.date)}</CardTitle>
              <p className="text-xs text-muted-foreground">{readAtText(day.read_at)}</p>
            </CardHeader>
            <CardContent className="space-y-2">
              {day.parcels.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  {day.linked
                    ? 'No parcels for this day.'
                    : 'Your name is not matched with the DMS yet. Ask the office to match it.'}
                </p>
              ) : (
                day.parcels.map((p) => <ParcelRow key={p.tracking} p={p} />)
              )}
            </CardContent>
          </Card>

          {day.earlier.length > 0 && (
            <Card>
              <CardHeader>
                <CardTitle className="text-base">Still with you from earlier days ({day.earlier.length})</CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                {day.earlier.map((p) => (
                  <ParcelRow key={p.tracking} p={p} showDate />
                ))}
              </CardContent>
            </Card>
          )}
        </>
      )}
    </div>
  );
}
