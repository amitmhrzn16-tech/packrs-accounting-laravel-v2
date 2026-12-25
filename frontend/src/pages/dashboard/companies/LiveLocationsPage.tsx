import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { RefreshCw, Search, Phone, X, MapPin, AlertTriangle, ChevronDown, ChevronUp } from 'lucide-react';
import api from '@/lib/api';
import { Card } from '@/components/ui/card';
import {
  STATE_COLOR,
  dayEntries,
  durationText,
  initials,
  riderState,
  stateLabel,
  type DayEntry,
  type RiderState,
} from '@/lib/liveMap';

interface RiderLocation {
  staff_id: string;
  name: string | null;
  position: string | null;
  phone: string | null;
  lat: number;
  lng: number;
  distance_km: number;
  last_location_at: string | null;
  age_minutes: number | null;
  is_live: boolean;
  check_in: string | null;
  motion?: 'moving' | 'stopped' | null;
  stopped_since?: string | null;
  tracker?: 'background' | 'app_open' | null;
}

interface TrailPoint {
  lat: number;
  lng: number;
  accuracy: number | null;
  segment_km: number;
  recorded_at: string | null;
}

interface TrailDetail {
  staff: { id: string; name: string | null; position: string | null; phone: string | null };
  status: string | null;
  distance_km: number;
  check_in: string | null;
  first_seen: string | null;
  last_seen: string | null;
  age_minutes: number | null;
  is_live: boolean;
  last_lat: number | null;
  last_lng: number | null;
  points: TrailPoint[];
}

type RoleFilter = 'all' | 'rider' | 'staff';

const REFRESH_MS = 15_000;
const STATE_ORDER: Record<RiderState, number> = { moving: 0, stopped: 1, not_sharing: 2 };
const DEFAULT_CENTER: [number, number] = [27.7172, 85.324]; // Kathmandu

function isRiderRole(pos: string | null): boolean {
  return (pos ?? '').toLowerCase() === 'rider';
}

function agoText(min: number | null): string {
  if (min == null) return '—';
  if (min < 1) return 'just now';
  if (min < 60) return `${Math.round(min)} min ago`;
  return `${Math.floor(min / 60)}h ${Math.round(min % 60)}m ago`;
}

function fmtTime(iso: string | null): string {
  if (!iso) return '—';
  return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

function markerIcon(loc: RiderLocation, selected: boolean): L.DivIcon {
  const state = riderState(loc);
  const color = STATE_COLOR[state];
  const size = selected ? 46 : 40;
  const first = escapeHtml((loc.name ?? '?').split(/\s+/)[0]);
  return L.divIcon({
    className: 'rider-marker',
    html: `<div style="display:flex;flex-direction:column;align-items:center;opacity:${state === 'not_sharing' ? 0.75 : 1}">
      <div style="width:${size}px;height:${size}px;border-radius:50%;background:${color};
        border:3px solid #fff;box-shadow:0 2px 6px rgba(20,20,40,.3)${selected ? `,0 0 0 4px ${color}55` : ''};
        display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:${selected ? 15 : 13}px">${escapeHtml(initials(loc.name))}</div>
      <div style="margin-top:3px;padding:1px 6px;border-radius:6px;background:#fff;color:#1a1a2b;font-size:11px;font-weight:600;white-space:nowrap;box-shadow:0 1px 3px rgba(20,20,40,.25)">${first}</div>
    </div>`,
    iconSize: [80, size + 22],
    iconAnchor: [40, size / 2],
  });
}

function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string);
}

export default function LiveLocationsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [locations, setLocations] = useState<RiderLocation[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [lastUpdated, setLastUpdated] = useState<Date | null>(null);

  // Filters.
  const [roleFilter, setRoleFilter] = useState<RoleFilter>('rider');
  const [search, setSearch] = useState('');
  const [stateFilter, setStateFilter] = useState<RiderState | 'all'>('all');

  // Selection / details.
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [trail, setTrail] = useState<TrailDetail | null>(null);
  const [showFixes, setShowFixes] = useState(false);

  const mapRef = useRef<L.Map | null>(null);
  const markersRef = useRef<Record<string, L.Marker>>({});
  const trailLayerRef = useRef<L.LayerGroup | null>(null);
  const containerRef = useRef<HTMLDivElement | null>(null);
  const fittedRef = useRef(false);

  const load = useCallback(async () => {
    if (!companyId) return;
    try {
      const res = await api.get(`/companies/${companyId}/live-locations`, {
        _skipAuthRedirect: true,
      } as never);
      setLocations(res.data?.data ?? []);
      setLastUpdated(new Date());
      setError(null);
    } catch (e: any) {
      setError(e?.response?.data?.message || 'Failed to load locations');
    }
  }, [companyId]);

  useEffect(() => {
    load();
    const t = setInterval(load, REFRESH_MS);
    return () => clearInterval(t);
  }, [load]);

  // Role and name filters; the state chips count within these.
  const inScope = useMemo(() => {
    const q = search.trim().toLowerCase();
    return locations.filter((l) => {
      if (roleFilter === 'rider' && !isRiderRole(l.position)) return false;
      if (roleFilter === 'staff' && isRiderRole(l.position)) return false;
      if (q && !(l.name ?? '').toLowerCase().includes(q)) return false;
      return true;
    });
  }, [locations, roleFilter, search]);

  const counts = useMemo(() => {
    const c: Record<RiderState, number> = { moving: 0, stopped: 0, not_sharing: 0 };
    for (const l of inScope) c[riderState(l)]++;
    return c;
  }, [inScope]);

  const filtered = useMemo(
    () =>
      inScope
        .filter((l) => stateFilter === 'all' || riderState(l) === stateFilter)
        .sort(
          (a, b) =>
            STATE_ORDER[riderState(a)] - STATE_ORDER[riderState(b)] ||
            (a.age_minutes ?? 1e9) - (b.age_minutes ?? 1e9) ||
            (a.name ?? '').localeCompare(b.name ?? ''),
        ),
    [inScope, stateFilter],
  );

  const selected = useMemo(() => locations.find((l) => l.staff_id === selectedId) ?? null, [locations, selectedId]);

  const selectRider = useCallback((loc: RiderLocation) => {
    setSelectedId(loc.staff_id);
    setShowFixes(false);
    mapRef.current?.setView([loc.lat, loc.lng], 15);
  }, []);

  // Init map once.
  useEffect(() => {
    if (mapRef.current || !containerRef.current) return;
    const map = L.map(containerRef.current).setView(DEFAULT_CENTER, 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors',
      maxZoom: 19,
    }).addTo(map);
    mapRef.current = map;
    return () => {
      map.remove();
      mapRef.current = null;
      markersRef.current = {};
      trailLayerRef.current = null;
      fittedRef.current = false;
    };
  }, []);

  // Sync markers with the filtered set.
  useEffect(() => {
    const map = mapRef.current;
    if (!map) return;
    const seen = new Set<string>();

    for (const loc of filtered) {
      seen.add(loc.staff_id);
      const isSel = loc.staff_id === selectedId;
      const existing = markersRef.current[loc.staff_id];
      if (existing) {
        existing.setLatLng([loc.lat, loc.lng]);
        existing.setIcon(markerIcon(loc, isSel));
        existing.setZIndexOffset(isSel ? 1000 : 0);
      } else {
        const m = L.marker([loc.lat, loc.lng], {
          icon: markerIcon(loc, isSel),
          title: loc.name ?? undefined,
          zIndexOffset: isSel ? 1000 : 0,
        }).addTo(map);
        m.on('click', () => {
          setSelectedId(loc.staff_id);
          setShowFixes(false);
        });
        markersRef.current[loc.staff_id] = m;
      }
    }

    for (const id of Object.keys(markersRef.current)) {
      if (!seen.has(id)) {
        markersRef.current[id].remove();
        delete markersRef.current[id];
      }
    }

    if (!fittedRef.current && filtered.length > 0) {
      const bounds = L.latLngBounds(filtered.map((l) => [l.lat, l.lng] as [number, number]));
      map.fitBounds(bounds, { padding: [50, 50], maxZoom: 15 });
      fittedRef.current = true;
    }
  }, [filtered, selectedId]);

  // Fetch the selected rider's trail (and refresh it as new fixes arrive).
  useEffect(() => {
    if (!selectedId || !companyId) {
      setTrail(null);
      return;
    }
    let cancelled = false;
    api
      .get(`/companies/${companyId}/live-locations/${selectedId}/trail`, { _skipAuthRedirect: true } as never)
      .then((res) => {
        if (!cancelled) setTrail(res.data);
      })
      .catch(() => {
        if (!cancelled) setTrail(null);
      });
    return () => {
      cancelled = true;
    };
  }, [selectedId, companyId, locations]);

  const day = useMemo<DayEntry[]>(() => (trail ? dayEntries(trail.points) : []), [trail]);

  // Draw the selected rider's route and their stops.
  useEffect(() => {
    const map = mapRef.current;
    if (!map) return;
    if (trailLayerRef.current) {
      trailLayerRef.current.remove();
      trailLayerRef.current = null;
    }
    if (!trail || trail.points.length === 0) return;
    const group = L.layerGroup();
    if (trail.points.length > 1) {
      L.polyline(
        trail.points.map((p) => [p.lat, p.lng] as [number, number]),
        { color: '#3a2fd1', weight: 5, opacity: 0.8, lineJoin: 'round', lineCap: 'round' },
      ).addTo(group);
    }
    const first = trail.points[0];
    L.circleMarker([first.lat, first.lng], { radius: 7, color: '#3a2fd1', weight: 3, fillColor: '#fff', fillOpacity: 1 })
      .bindTooltip(`Started ${fmtTime(first.recorded_at)}`)
      .addTo(group);
    for (const e of day) {
      if (e.kind === 'stop') {
        L.circleMarker([e.lat, e.lng], { radius: 6, color: '#fff', weight: 2, fillColor: '#3a2fd1', fillOpacity: 1 })
          .bindTooltip(`Stopped ${durationText(e.minutes)}, ${fmtTime(e.from)} to ${fmtTime(e.to)}`)
          .addTo(group);
      }
    }
    group.addTo(map);
    trailLayerRef.current = group;
  }, [trail, day]);

  const roleTabs: { key: RoleFilter; label: string }[] = [
    { key: 'rider', label: 'Riders' },
    { key: 'staff', label: 'Staff' },
    { key: 'all', label: 'Everyone' },
  ];

  const chips: { key: RiderState; label: string; bg: string; ink: string }[] = [
    { key: 'moving', label: 'moving', bg: 'bg-emerald-50', ink: 'text-emerald-800' },
    { key: 'stopped', label: 'stopped', bg: 'bg-indigo-50', ink: 'text-indigo-800' },
    { key: 'not_sharing', label: 'not sharing', bg: 'bg-orange-50', ink: 'text-orange-800' },
  ];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Riders right now</h1>
          <p className="text-sm text-muted-foreground">
            Live Locations · refreshes every 15 seconds
            {lastUpdated && ` · updated ${lastUpdated.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {chips.map((c) => (
            <button
              key={c.key}
              onClick={() => setStateFilter(stateFilter === c.key ? 'all' : c.key)}
              aria-pressed={stateFilter === c.key}
              className={`tap inline-flex min-h-9 items-center gap-1.5 rounded-full px-3 text-sm font-semibold ${c.bg} ${c.ink} ${
                stateFilter === c.key ? 'ring-2 ring-current' : ''
              }`}
            >
              <span className="h-2 w-2 rounded-full" style={{ background: STATE_COLOR[c.key] }} />
              {counts[c.key]} {c.label}
            </button>
          ))}
          <button
            onClick={load}
            className="tap flex min-h-9 items-center gap-1 rounded-md border px-3 text-sm hover:bg-muted"
          >
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </button>
        </div>
      </div>

      {error && (
        <div className="rounded-md border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">{error}</div>
      )}

      <div className="flex flex-col gap-4 lg:flex-row">
        <Card className="min-w-0 flex-1 overflow-hidden">
          <div ref={containerRef} className="h-[52vh] w-full lg:h-[72vh]" style={{ background: '#eef0ec' }} />
        </Card>

        <div className="flex w-full flex-col gap-4 lg:w-[400px] lg:flex-none">
          <Card className="p-2">
            <div className="flex flex-wrap items-center gap-2 p-1">
              <div className="inline-flex rounded-md border p-0.5">
                {roleTabs.map((t) => (
                  <button
                    key={t.key}
                    onClick={() => setRoleFilter(t.key)}
                    className={`tap rounded px-2.5 py-1 text-sm transition-colors ${
                      roleFilter === t.key ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'
                    }`}
                  >
                    {t.label}
                  </button>
                ))}
              </div>
              <div className="relative min-w-0 flex-1">
                <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <input
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Search name"
                  aria-label="Search name"
                  className="h-9 w-full rounded-md border pl-8 pr-3 text-sm outline-none focus:ring-2 focus:ring-primary/30"
                />
              </div>
            </div>

            {filtered.length === 0 ? (
              <p className="px-2 py-6 text-center text-sm text-muted-foreground">
                {locations.length === 0
                  ? 'No positions yet today. Riders show here once their app sends one.'
                  : 'No one matches these filters.'}
              </p>
            ) : (
              <div className="max-h-[40vh] overflow-y-auto lg:max-h-[30vh]">
                {filtered.map((l) => {
                  const st = riderState(l);
                  const on = l.staff_id === selectedId;
                  return (
                    <button
                      key={l.staff_id}
                      onClick={() => selectRider(l)}
                      className={`flex min-h-14 w-full items-center gap-3 rounded-lg px-2 py-2 text-left transition-colors hover:bg-muted/60 ${
                        on ? 'bg-primary/10' : ''
                      }`}
                    >
                      <span
                        className="flex h-9 w-9 flex-none items-center justify-center rounded-full text-sm font-bold text-white"
                        style={{ background: STATE_COLOR[st] }}
                      >
                        {initials(l.name)}
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-semibold">{l.name ?? 'Unknown'}</span>
                        <span className="block truncate text-xs text-muted-foreground">
                          {st === 'not_sharing' ? `Last seen ${agoText(l.age_minutes)}` : `Seen ${agoText(l.age_minutes)}`}
                          {l.tracker === 'app_open' && ' · older app'}
                        </span>
                      </span>
                      <span className="flex flex-col items-end">
                        <span
                          className={`text-xs font-semibold ${
                            st === 'moving' ? 'text-emerald-700' : st === 'stopped' ? 'text-indigo-700' : 'text-orange-700'
                          }`}
                        >
                          {stateLabel(l)}
                        </span>
                        <span className="text-[11px] tabular-nums text-muted-foreground">{l.distance_km.toFixed(1)} km</span>
                      </span>
                    </button>
                  );
                })}
              </div>
            )}
          </Card>

          {selected && trail && (
            <Card className="p-4">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <h2 className="truncate text-base font-bold">{trail.staff.name ?? 'Unknown'}'s day</h2>
                  <p className="text-xs text-muted-foreground">
                    {trail.distance_km.toFixed(1)} km · first seen {fmtTime(trail.first_seen)} · last seen{' '}
                    {fmtTime(trail.last_seen)}
                  </p>
                </div>
                <button
                  onClick={() => setSelectedId(null)}
                  className="tap rounded p-1 text-muted-foreground hover:bg-muted"
                  aria-label="Close"
                >
                  <X className="h-4 w-4" />
                </button>
              </div>

              {!trail.is_live && (
                <div className="mt-3 flex gap-2 rounded-lg bg-orange-50 px-3 py-2 text-sm text-orange-900">
                  <AlertTriangle className="mt-0.5 h-4 w-4 flex-none" />
                  <span>
                    The phone stopped sending at {fmtTime(trail.last_seen)}.
                    {selected.tracker === 'app_open'
                      ? ' It runs an older app that shares only while open, so ask them to update.'
                      : ' The rider may have turned off location or the phone may be off.'}
                  </span>
                </div>
              )}
              {trail.is_live && selected.tracker === 'app_open' && (
                <div className="mt-3 flex gap-2 rounded-lg bg-orange-50 px-3 py-2 text-sm text-orange-900">
                  <AlertTriangle className="mt-0.5 h-4 w-4 flex-none" />
                  <span>Older app: sharing ends when they close it. Ask them to update.</span>
                </div>
              )}

              <ol className="mt-3 max-h-[32vh] overflow-y-auto">
                {day.map((e, i) => (
                  <DayRow
                    key={i}
                    entry={e}
                    last={i === day.length - 1}
                    onShow={(lat, lng) => mapRef.current?.setView([lat, lng], 16)}
                  />
                ))}
                {trail.is_live && (
                  <li className="flex gap-3">
                    <span className="mt-1 h-3 w-3 flex-none rounded-full" style={{ background: STATE_COLOR[riderState(selected)] }} />
                    <span className="text-sm font-semibold">{stateLabel(selected)} now</span>
                  </li>
                )}
              </ol>

              <div className="mt-3 flex flex-wrap gap-2">
                {trail.staff.phone && (
                  <a
                    href={`tel:${trail.staff.phone}`}
                    className="inline-flex min-h-10 items-center gap-1.5 rounded-lg bg-primary px-3 text-sm font-semibold text-primary-foreground"
                  >
                    <Phone className="h-4 w-4" /> Call {trail.staff.phone}
                  </a>
                )}
                {trail.last_lat != null && trail.last_lng != null && (
                  <a
                    href={`https://www.google.com/maps?q=${trail.last_lat},${trail.last_lng}`}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex min-h-10 items-center gap-1.5 rounded-lg border px-3 text-sm font-semibold hover:bg-muted"
                  >
                    <MapPin className="h-4 w-4" /> Google Maps
                  </a>
                )}
                {trail.points.length > 0 && (
                  <button
                    onClick={() => setShowFixes((v) => !v)}
                    className="tap inline-flex min-h-10 items-center gap-1 rounded-lg border px-3 text-sm hover:bg-muted"
                  >
                    {showFixes ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                    All {trail.points.length} positions
                  </button>
                )}
              </div>

              {showFixes && (
                <div className="mt-3 max-h-64 overflow-auto rounded-md border">
                  <table className="w-full text-xs">
                    <thead className="sticky top-0 bg-muted/60">
                      <tr className="border-b">
                        <th className="px-2 py-1.5 text-left font-semibold text-muted-foreground">Time</th>
                        <th className="px-2 py-1.5 text-left font-semibold text-muted-foreground">Coordinates</th>
                        <th className="px-2 py-1.5 text-right font-semibold text-muted-foreground">Acc.</th>
                        <th className="px-2 py-1.5 text-right font-semibold text-muted-foreground">Leg</th>
                      </tr>
                    </thead>
                    <tbody>
                      {[...trail.points].reverse().map((p, i) => (
                        <tr key={i} className="border-b last:border-0">
                          <td className="px-2 py-1.5 tabular-nums">{fmtTime(p.recorded_at)}</td>
                          <td className="px-2 py-1.5 tabular-nums text-muted-foreground">
                            <a
                              href={`https://www.google.com/maps?q=${p.lat},${p.lng}`}
                              target="_blank"
                              rel="noreferrer"
                              className="underline"
                            >
                              {p.lat.toFixed(5)}, {p.lng.toFixed(5)}
                            </a>
                          </td>
                          <td className="px-2 py-1.5 text-right tabular-nums text-muted-foreground">
                            {p.accuracy != null ? `${Math.round(p.accuracy)}m` : '—'}
                          </td>
                          <td className="px-2 py-1.5 text-right tabular-nums text-muted-foreground">
                            {p.segment_km > 0 ? `${(p.segment_km * 1000).toFixed(0)}m` : '—'}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Card>
          )}
        </div>
      </div>
    </div>
  );
}

function DayRow({
  entry,
  last,
  onShow,
}: {
  entry: DayEntry;
  last: boolean;
  onShow: (lat: number, lng: number) => void;
}) {
  let dot = '#9a9aab';
  let title = '';
  let when = '';
  let place: [number, number] | null = null;
  switch (entry.kind) {
    case 'start':
      dot = STATE_COLOR.moving;
      title = 'First position';
      when = fmtTime(entry.at);
      place = [entry.lat, entry.lng];
      break;
    case 'drive':
      dot = STATE_COLOR.moving;
      title = `Driving ${durationText(entry.minutes)}${entry.km >= 0.1 ? `, ${entry.km.toFixed(1)} km` : ''}`;
      when = `${fmtTime(entry.from)} to ${fmtTime(entry.to)}`;
      break;
    case 'stop':
      dot = STATE_COLOR.stopped;
      title = `Stopped ${durationText(entry.minutes)}`;
      when = `${fmtTime(entry.from)} to ${fmtTime(entry.to)}`;
      place = [entry.lat, entry.lng];
      break;
    case 'gap':
      dot = STATE_COLOR.not_sharing;
      title = `No positions for ${durationText(entry.minutes)}`;
      when = `${fmtTime(entry.from)} to ${fmtTime(entry.to)}`;
      place = [entry.lat, entry.lng];
      break;
  }
  return (
    <li className="flex gap-3">
      <span className="flex w-3 flex-none flex-col items-center">
        <span className="mt-1 h-3 w-3 rounded-full" style={{ background: dot }} />
        <span className={`w-0.5 flex-1 ${last ? '' : 'bg-border'}`} style={{ minHeight: 14 }} />
      </span>
      <span className="pb-3">
        <span className="block text-sm font-semibold">{title}</span>
        <span className="block text-xs text-muted-foreground">
          {when}
          {place && (
            <>
              {' · '}
              <button onClick={() => onShow(place![0], place![1])} className="underline hover:text-foreground">
                show on map
              </button>
            </>
          )}
        </span>
      </span>
    </li>
  );
}
