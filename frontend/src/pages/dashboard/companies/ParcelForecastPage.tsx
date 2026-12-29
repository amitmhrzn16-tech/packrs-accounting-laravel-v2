import { useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { AlertTriangle, CalendarDays, Clock, MapPin } from 'lucide-react';
import { Area, Bar, BarChart, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate, formatDateBS } from '@/lib/utils';
import {
  apart, busiest, count, dayName, festivalLine, hourName, percent, readingLine, ridersAt, ridersLine, spotLabel,
  type Forecast, type ForecastDay, type Hours, type RiderSpot, type Score,
} from '@/lib/parcelForecast';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { LoadingRows } from '@/components/ui/loading-rows';

/** The two series colours, checked for colour blindness side by side. The same as on HR. */
const BLUE = '#257de0';
const ORANGE = '#f47230';
const GRID = '#e8eaee';
const INK = '#64748b';

const axis = { stroke: GRID, tick: { fill: INK, fontSize: 12 }, tickLine: false } as const;
const tip = {
  contentStyle: { borderRadius: 8, border: `1px solid ${GRID}`, fontSize: 12, color: '#0f172a' },
  itemStyle: { color: '#0f172a' },
  labelStyle: { color: INK },
} as const;

const TONES = {
  short: 'font-medium text-destructive', tight: 'text-amber-700 dark:text-amber-400', fine: 'text-muted-foreground', unknown: 'text-muted-foreground',
} as const;

const COLUMNS = 'gap-x-4 gap-y-1 md:grid-cols-[8.5rem_1fr_8rem_6rem_7.5rem_10rem]';

/** Days shown before "Show all". */
const FIRST_DAYS = 14;

export default function ParcelForecastPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('busy_days', 'edit');
  const [data, setData] = useState<Forecast | null>(null);
  const [hours, setHours] = useState<Hours | null>(null);
  const [all, setAll] = useState(false);
  const [saving, setSaving] = useState(false);

  useEffect(() => { load(); }, [companyId]);

  async function load() {
    try {
      const [forecast, byHour] = await Promise.all([
        api.get(`/companies/${companyId}/parcel-forecast`),
        api.get(`/companies/${companyId}/parcel-forecast/hours`),
      ]);
      setData(forecast.data);
      setHours(byHour.data);
    } catch {
      toast.error('Failed to load the busy days');
    }
  }

  async function turn(enabled: boolean) {
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}/parcel-forecast`, { enabled });
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  if (!data) return <LoadingRows />;

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Busy Days</h1>
          <p className="text-sm text-muted-foreground">How many parcels to expect, and whether the riders are enough. {readingLine(data)}</p>
          {data.note && <p className="text-xs text-destructive">Last try: {data.note}</p>}
        </div>
        {canEdit && (
          <Button variant={data.enabled ? 'outline' : 'default'} disabled={saving} onClick={() => turn(!data.enabled)}>
            {data.enabled ? 'Stop reading the DMS' : 'Start reading the DMS'}
          </Button>
        )}
      </div>

      {data.days.length === 0 ? (
        <Card><EmptyState title="No days to show yet">
          {data.enabled ? 'The first days show after a night of reading.' : 'Start reading the DMS to see the coming days. It only reads, and does it mostly at night.'}
        </EmptyState></Card>
      ) : (
        <>
          <BusiestDays data={data} />
          <DaysChart data={data} />
          <Card>
            <CardHeader><CardTitle className="flex items-center gap-2 text-base"><CalendarDays className="h-4 w-4" /> Day by day</CardTitle></CardHeader>
            <CardContent className="space-y-3 text-sm">
              <div className={`${COLUMNS} hidden border-b pb-2 font-medium text-muted-foreground md:grid`}>
                <span>Day</span><span>Festival</span>
                <span className="text-right" title="Every parcel, inside and outside the valley">All parcels</span>
                <span className="text-right">Valley riders</span>
                <span className="text-right" title={`At ${data.per_rider} parcels a rider, and how many are usually in`}>Riders needed</span>
                <span>Enough?</span>
              </div>
              {(all ? data.days : data.days.slice(0, FIRST_DAYS)).map((d) => <DayRow key={d.day} d={d} />)}
              {data.days.length > FIRST_DAYS && (
                <Button variant="outline" onClick={() => setAll(!all)}>{all ? 'Show two weeks' : `Show all ${data.days.length} days`}</Button>
              )}
              <p className="text-xs text-muted-foreground">
                All parcels includes those going outside the valley, which need no rider of ours at the door. Riders needed counts only the parcels
                for valley riders, at {data.per_rider} each, the limit set on Parcel Sorting. Riders usually in are those who
                delivered or checked in on the same weekday in the last eight weeks, less leave and days off in HR.{data.each != null && ` Lately a rider got about ${data.each} a day.`}
                Festival dates are known up to {formatDate(data.calendar_until)}.
              </p>
            </CardContent>
          </Card>
          {data.trust && <Trust data={data.trust} />}
        </>
      )}
      {hours && <DayHours hours={hours} />}
    </div>
  );
}

function BusiestDays({ data }: { data: Forecast }) {
  const short = data.days.filter((d) => (d.short ?? 0) > 0);
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {busiest(data.days).map((d) => (
          <Card key={d.day} data-stat="" className="p-4">
            <p className="text-xs text-muted-foreground">{dayName(d.day)} · {formatDateBS(d.day).replace(/, \d+$/, '')}</p>
            <p className="mt-1 text-xl font-semibold tracking-tight tabular-nums">{count(d.expected)}</p>
            <p className="text-xs text-muted-foreground">{count(d.low)} to {count(d.high)} parcels booked</p>
            <p className="text-xs text-muted-foreground">{count(d.to_riders)} for valley riders</p>
            <p className={`text-xs ${TONES[ridersLine(d).tone]}`}>{d.needed} riders needed{d.riders !== null && `, ${d.riders} usual`}</p>
          </Card>
        ))}
      </div>
      {data.yesterday && (
        <p className="text-sm text-muted-foreground">Yesterday {count(data.yesterday.parcels)} were expected and {count(data.yesterday.came)} came.</p>
      )}
      {short.length > 0 && (
        <p className="flex items-start gap-2 text-sm">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-destructive" />
          <span>Too few riders on {short.length === 1 ? 'one day' : `${short.length} days`}: {short.slice(0, 6).map((d) => `${dayName(d.day)} (${d.short} short)`).join(', ')}{short.length > 6 && ' and more below'}.</span>
        </p>
      )}
    </div>
  );
}

function DaysChart({ data }: { data: Forecast }) {
  const rows = [
    ...data.past.map((p) => ({ day: p.day, booked: p.booked })),
    ...data.days.map((d) => ({ day: d.day, expected: d.expected, range: [d.low, d.high], why: d.on.map((f) => f.name).join(', ') })),
  ];
  return (
    <Card className="p-4 sm:p-5">
      <h2 className="text-sm font-semibold">Parcels booked a day</h2>
      <p className="text-xs text-muted-foreground">The last four weeks, and what to expect. About three days in four end up inside the shaded range.</p>
      <div className="mt-3 h-72">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={rows} margin={{ top: 8, right: 8, left: -12, bottom: 0 }}>
            <CartesianGrid stroke={GRID} vertical={false} />
            <XAxis dataKey="day" tickFormatter={(d) => dayName(d).slice(4)} minTickGap={32} {...axis} />
            <YAxis {...axis} axisLine={false} tickFormatter={count} />
            <Tooltip {...tip}
              labelFormatter={(d: any) => {
                const why = rows.find((r) => r.day === d) as { why?: string } | undefined;
                return `${dayName(String(d))} · ${formatDateBS(String(d))}${why?.why ? ` · ${why.why}` : ''}`;
              }}
              formatter={(v: any, name: any) => [Array.isArray(v) ? `${count(v[0])} to ${count(v[1])}` : count(Number(v)), name]} />
            <Legend iconType="plainline" wrapperStyle={{ fontSize: 12 }} formatter={(v) => <span style={{ color: INK }}>{v}</span>} />
            <Area dataKey="range" name="Range" stroke="none" fill={ORANGE} fillOpacity={0.15} isAnimationActive={false} legendType="square" />
            <Line dataKey="booked" name="Booked" stroke={BLUE} strokeWidth={2} dot={false} isAnimationActive={false} />
            <Line dataKey="expected" name="Expected" stroke={ORANGE} strokeWidth={2} dot={false} isAnimationActive={false} />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </Card>
  );
}

function DayRow({ d }: { d: ForecastDay }) {
  const riders = ridersLine(d);
  const why = festivalLine(d);
  return (
    <div className={`${COLUMNS} grid items-start border-b pb-2`}>
      <span><span className="font-medium">{dayName(d.day)}</span><br /><span className="text-xs text-muted-foreground">{formatDateBS(d.day)}</span></span>
      <span>
        {d.on.map((f) => f.name).join(', ')}
        {why && <span className="block text-xs text-muted-foreground">{why}</span>}
      </span>
      <span className="tabular-nums md:text-right">
        <span className="mr-2 text-muted-foreground md:hidden">All parcels</span>
        <span className="font-medium">{count(d.expected)}</span> <span className="text-xs text-muted-foreground md:block">{count(d.low)} to {count(d.high)}</span>
      </span>
      <span className="tabular-nums md:text-right"><span className="mr-2 text-muted-foreground md:hidden">For valley riders</span>{count(d.to_riders)}</span>
      <span className="tabular-nums md:text-right">
        <span className="mr-2 text-muted-foreground md:hidden">Riders needed</span>{d.needed}{d.riders !== null && <span className="text-muted-foreground"> ({d.riders} usual)</span>}
      </span>
      <span className={TONES[riders.tone]}>{riders.text}{(d.on_leave > 0 || d.day_off > 0) && (
        <span className="block text-xs text-muted-foreground">{[d.on_leave > 0 && `${d.on_leave} on leave`, d.day_off > 0 && `${d.day_off} on a day off`].filter(Boolean).join(', ')}</span>
      )}</span>
    </div>
  );
}

function Trust({ data }: { data: NonNullable<Forecast['trust']> }) {
  const rows: [string, Score][] = [
    ['Up to a week ahead', data.week], ['One to four weeks ahead', data.month], ['Four to eight weeks ahead', data.later], ['Around Dashain and Tihar', data.festivals],
  ];
  return (
    <Card>
      <CardHeader><CardTitle className="text-base">How right it would have been</CardTitle></CardHeader>
      <CardContent className="space-y-2 text-sm">
        <p className="text-muted-foreground">Asked every week of the last year with only the days before it known, then laid beside what came.</p>
        <div className="grid grid-cols-[1fr_3.5rem_4.5rem_4rem] gap-x-2 sm:grid-cols-[1fr_5rem_7rem_6rem] sm:gap-x-4 border-b pb-2 font-medium text-muted-foreground">
          <span>Asked</span><span className="text-right">Off by</span><span className="text-right" title="The average of the last four same weekdays">A plain average</span><span className="text-right">In the range</span>
        </div>
        {rows.filter(([, s]) => s.days > 0).map(([name, s]) => (
          <div key={name} className="grid grid-cols-[1fr_3.5rem_4.5rem_4rem] gap-x-2 sm:grid-cols-[1fr_5rem_7rem_6rem] sm:gap-x-4 tabular-nums">
            <span>{name}</span><span className="text-right font-medium">{percent(s.miss)}</span>
            <span className="text-right text-muted-foreground">{percent(s.simple_miss)}</span><span className="text-right">{percent(s.in_range)}</span>
          </div>
        ))}
      </CardContent>
    </Card>
  );
}

const STEPS: { key: keyof Hours['steps']; name: string }[] = [
  { key: 'received', name: 'Received from vendors' }, { key: 'given', name: 'Given to riders' }, { key: 'delivered', name: 'Delivered' },
];

/** From 6 AM to 10 PM: nothing moves outside them. */
const OPEN_HOURS = Array.from({ length: 17 }, (_, i) => i + 6);

function DayHours({ hours }: { hours: Hours }) {
  const located = Object.keys(hours.locations.hours).length > 0;
  return (
    <Card>
      <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Clock className="h-4 w-4" /> How the day runs</CardTitle></CardHeader>
      <CardContent className="space-y-6 text-sm">
        {hours.parcels === 0 ? (
          <p className="text-muted-foreground">No hours yet. Once reading is on, the hours of about 80 valley parcels are read each night.</p>
        ) : (
          <>
            <p className="text-muted-foreground">
              From {count(hours.parcels)} valley parcels of {hours.days} {hours.days === 1 ? 'day' : 'days'}, picked by chance. Share of the parcels in each hour.
            </p>
            <div className="grid gap-6 lg:grid-cols-3">
              {STEPS.map((s) => <HourBars key={s.key} name={s.name} hours={hours.steps[s.key]} />)}
            </div>
            {hours.areas.length > 0 && (
              <div>
                <h3 className="mb-2 font-medium">When each area gets its parcels</h3>
                <div className="grid gap-x-8 gap-y-1 sm:grid-cols-2">
                  {hours.areas.map((a) => (
                    <div key={a.area} className="flex justify-between gap-4 border-b py-1">
                      <span>{a.area}</span>
                      <span className="text-right tabular-nums text-muted-foreground">{hourName(a.hour)} to {hourName(a.hour + 2)} · {percent(a.share)} of {count(a.parcels)}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </>
        )}
        {hours.photos.days > 0 && (
          <div className="max-w-xl"><HourBars name={`Parcel photos in the WhatsApp groups, ${hours.photos.days} days`} hours={hours.photos.hours} /></div>
        )}
        <div>
          <h3 className="mb-2 flex items-center gap-2 font-medium"><MapPin className="h-4 w-4" /> Where riders are at each hour</h3>
          {located ? <RiderMap locations={hours.locations} /> : (
            <p className="text-muted-foreground">No rider sent a location in the last seven days. They do while the rider app is open, or all day with the new app.</p>
          )}
        </div>
      </CardContent>
    </Card>
  );
}

function HourBars({ name, hours }: { name: string; hours: number[] }) {
  const all = Math.max(1, hours.reduce((a, b) => a + b, 0));
  const rows = OPEN_HOURS.map((h) => ({ hour: h, share: hours[h] / all, parcels: hours[h] }));
  return (
    <div>
      <h3 className="mb-1 font-medium">{name}</h3>
      <div className="h-40">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={rows} margin={{ top: 4, right: 4, left: -20, bottom: 0 }}>
            <CartesianGrid stroke={GRID} vertical={false} />
            <XAxis dataKey="hour" tickFormatter={hourName} interval={2} {...axis} />
            <YAxis tickFormatter={(v) => percent(v)} {...axis} axisLine={false} />
            <Tooltip {...tip} cursor={{ fill: GRID, opacity: 0.5 }} labelFormatter={(h) => `${hourName(Number(h))} to ${hourName(Number(h) + 1)}`}
              formatter={(v: any, _n: any, item: any) => [`${percent(Number(v))} (${count(item.payload.parcels)})`, name]} />
            <Bar dataKey="share" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
          </BarChart>
        </ResponsiveContainer>
      </div>
    </div>
  );
}

const VALLEY = L.latLngBounds([27.55, 85.15], [27.85, 85.6]);

/** Names that would cover another one wait until the map is zoomed in. */
function thinLabels(circles: L.CircleMarker[]) {
  const boxes = circles.map((c) => c.getTooltip()?.getElement());
  const show = apart(boxes.map((b) => b?.getBoundingClientRect() ?? { left: 0, right: 0, top: 0, bottom: 0 }));
  boxes.forEach((b, i) => { if (b) b.style.visibility = show[i] ? '' : 'hidden'; });
}

/** Lines as elements: a name is text, never markup. */
function textBox(lines: string[]): HTMLElement {
  const box = document.createElement('div');
  for (const text of lines) {
    const row = document.createElement('div');
    row.textContent = text;
    box.append(row);
  }
  return box;
}

function spotDetails(spot: RiderSpot, hour: number, days: number): HTMLElement {
  const box = textBox([
    `${hourName(hour)} to ${hourName(hour + 1)}: ${spot.riders} ${spot.riders === 1 ? 'rider' : 'riders'} a day`,
    ...(spot.who ?? []).map((w) => `${w.name}, ${w.days} of ${days} ${days === 1 ? 'day' : 'days'}`),
  ]);
  (box.firstChild as HTMLElement).style.fontWeight = '600';
  return box;
}

function RiderMap({ locations }: { locations: Hours['locations'] }) {
  const known = useMemo(() => Object.keys(locations.hours).map(Number).sort((a, b) => a - b), [locations]);
  const [hour, setHour] = useState(() => (known.includes(14) ? 14 : known[0]));
  const box = useRef<HTMLDivElement | null>(null);
  const map = useRef<L.Map | null>(null);
  const spots = useRef<L.LayerGroup | null>(null);
  const labels = useRef<L.CircleMarker[]>([]);
  const circles = useRef<L.CircleMarker[]>([]);
  const here = useMemo(() => [...(locations.hours[String(hour)] ?? [])].sort((a, b) => b.riders - a.riders), [hour, locations]);
  const names = useMemo(() => ridersAt(here), [here]);

  useEffect(() => {
    if (!box.current) return;
    const m = L.map(box.current, { scrollWheelZoom: false }).setView([27.7, 85.33], 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(m);
    spots.current = L.layerGroup().addTo(m);
    m.on('zoomend', () => thinLabels(labels.current));
    map.current = m;
    return () => { m.remove(); map.current = null; };
  }, []);

  useEffect(() => {
    if (!spots.current || !map.current) return;
    spots.current.clearLayers();
    labels.current = [];
    circles.current = [];
    // One rider far away must not shrink the valley to a dot.
    const near = here.filter((s) => VALLEY.contains([s.lat, s.lng]));
    const shown = near.length > 0 ? near : here;
    if (shown.length > 0) map.current.fitBounds(L.latLngBounds(shown.map((s) => [s.lat, s.lng])), { padding: [55, 55], maxZoom: 14, animate: false });
    for (const s of here) {
      const circle = L.circleMarker([s.lat, s.lng], { radius: 5 + 5 * Math.sqrt(s.riders), color: '#ffffff', weight: 2, fillColor: BLUE, fillOpacity: 0.7 })
        .bindPopup(spotDetails(s, hour, locations.days)).addTo(spots.current);
      circles.current.push(circle);
      const label = spotLabel(s);
      if (label.length === 0) continue;
      circle.bindTooltip(textBox(label), { permanent: true, direction: 'top', offset: [0, -4] });
      labels.current.push(circle);
    }
    thinLabels(labels.current);
  }, [here, hour, locations.days]);

  function find(spot: number) {
    const circle = circles.current[spot];
    map.current?.setView(circle.getLatLng(), 14, { animate: false });
    circle.openPopup();
  }

  return (
    <div className="space-y-3">
      <p className="text-muted-foreground">
        {locations.riders} {locations.riders === 1 ? 'rider' : 'riders'} over {locations.days} {locations.days === 1 ? 'day' : 'days'}, added up by square kilometre. A bigger circle is more riders.
        {locations.named && ' A name stands where that rider usually is at that hour. Tap a circle for everyone there, or a name below the map to find that rider.'}
      </p>
      <div className="flex flex-wrap gap-1.5">
        {known.map((h) => (
          <Button key={h} size="sm" variant={h === hour ? 'default' : 'outline'} aria-pressed={h === hour} onClick={() => setHour(h)}>{hourName(h)}</Button>
        ))}
      </div>
      <div ref={box} className="z-0 h-80 w-full rounded-md border" />
      {names.length > 0 && (
        <div className="flex flex-wrap gap-1.5" role="group" aria-label={`Riders at ${hourName(hour)}`}>
          {names.map((n, i) => <Button key={i} size="sm" variant="outline" onClick={() => find(n.spot)}>{n.name}</Button>)}
        </div>
      )}
    </div>
  );
}
