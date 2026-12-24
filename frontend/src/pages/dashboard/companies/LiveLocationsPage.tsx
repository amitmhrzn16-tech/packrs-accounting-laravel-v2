import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Navigation, RefreshCw, Bike, User, Search, Phone, X, MapPin, Clock, Route } from 'lucide-react';
import api from '@/lib/api';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';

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
  const color = selected ? '#6366f1' : loc.is_live ? '#10b981' : '#9ca3af';
  const size = selected ? 36 : 30;
  const initial = (loc.name ?? '?').charAt(0).toUpperCase();
  return L.divIcon({
    className: 'rider-marker',
    html: `<div style="
      width:${size}px;height:${size}px;border-radius:50% 50% 50% 0;
      transform:rotate(-45deg);background:${color};
      border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4);
      display:flex;align-items:center;justify-content:center;">
        <span style="transform:rotate(45deg);color:#fff;font-weight:700;font-size:${selected ? 14 : 12}px;">${initial}</span>
      </div>`,
    iconSize: [size, size],
    iconAnchor: [size / 2, size - 2],
    popupAnchor: [0, -size + 2],
  });
}

function popupHtml(loc: RiderLocation): string {
  const km = loc.distance_km.toFixed(2);
  return `<div style="min-width:150px">
    <div style="font-weight:700">${loc.name ?? 'Unknown'}</div>
    <div style="color:#6b7280;text-transform:capitalize">${loc.position ?? 'staff'}</div>
    <div style="margin-top:4px">Today: <b>${km} km</b></div>
    <div style="color:#6b7280">Seen: ${agoText(loc.age_minutes)}</div>
  </div>`;
}

export default function LiveLocationsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [locations, setLocations] = useState<RiderLocation[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [lastUpdated, setLastUpdated] = useState<Date | null>(null);

  // Filters.
  const [roleFilter, setRoleFilter] = useState<RoleFilter>('all');
  const [search, setSearch] = useState('');
  const [liveOnly, setLiveOnly] = useState(false);

  // Selection / details.
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [trail, setTrail] = useState<TrailDetail | null>(null);

  const mapRef = useRef<L.Map | null>(null);
  const markersRef = useRef<Record<string, L.Marker>>({});
  const trailLayerRef = useRef<L.Polyline | null>(null);
  const containerRef = useRef<HTMLDivElement | null>(null);
  const fittedRef = useRef(false);
  const selectedIdRef = useRef<string | null>(null);
  selectedIdRef.current = selectedId;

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

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return locations.filter((l) => {
      if (roleFilter === 'rider' && !isRiderRole(l.position)) return false;
      if (roleFilter === 'staff' && isRiderRole(l.position)) return false;
      if (liveOnly && !l.is_live) return false;
      if (q && !(l.name ?? '').toLowerCase().includes(q)) return false;
      return true;
    });
  }, [locations, roleFilter, liveOnly, search]);

  const selectRider = useCallback((loc: RiderLocation) => {
    setSelectedId(loc.staff_id);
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
        existing.setPopupContent(popupHtml(loc));
      } else {
        const m = L.marker([loc.lat, loc.lng], { icon: markerIcon(loc, isSel) })
          .addTo(map)
          .bindPopup(popupHtml(loc));
        m.on('click', () => setSelectedId(loc.staff_id));
        markersRef.current[loc.staff_id] = m;
      }
    }

    // Drop markers no longer in the filtered set.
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

  // Draw the selected rider's route line.
  useEffect(() => {
    const map = mapRef.current;
    if (!map) return;
    if (trailLayerRef.current) {
      trailLayerRef.current.remove();
      trailLayerRef.current = null;
    }
    if (trail && trail.points.length > 1) {
      const latlngs = trail.points.map((p) => [p.lat, p.lng] as [number, number]);
      trailLayerRef.current = L.polyline(latlngs, {
        color: '#6366f1',
        weight: 4,
        opacity: 0.85,
      }).addTo(map);
    }
  }, [trail]);

  const liveCount = useMemo(() => filtered.filter((l) => l.is_live).length, [filtered]);

  const roleTabs: { key: RoleFilter; label: string }[] = [
    { key: 'all', label: 'All' },
    { key: 'rider', label: 'Riders' },
    { key: 'staff', label: 'Staff' },
  ];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold">
            <Navigation className="h-6 w-6 text-emerald-500" />
            Live Locations
          </h1>
          <p className="text-sm text-muted-foreground">
            Realtime positions of riders &amp; staff · auto-refresh every 15s
          </p>
        </div>
        <div className="flex items-center gap-2 text-sm text-muted-foreground">
          <Badge variant="secondary" className="gap-1">
            <span className="h-2 w-2 rounded-full bg-emerald-500" /> {liveCount} live
          </Badge>
          <button
            onClick={load}
            className="tap flex items-center gap-1 rounded-md border px-2 py-1 hover:bg-muted"
          >
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </button>
        </div>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap items-center gap-3">
        <div className="inline-flex rounded-md border p-0.5">
          {roleTabs.map((t) => (
            <button
              key={t.key}
              onClick={() => setRoleFilter(t.key)}
              className={`tap rounded px-3 py-1 text-sm transition-colors ${
                roleFilter === t.key ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'
              }`}
            >
              {t.label}
            </button>
          ))}
        </div>
        <div className="relative">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search name…"
            className="h-9 w-52 rounded-md border pl-8 pr-3 text-sm outline-none focus:ring-2 focus:ring-primary/30"
          />
        </div>
        <label className="flex cursor-pointer items-center gap-1.5 text-sm">
          <input
            type="checkbox"
            checked={liveOnly}
            onChange={(e) => setLiveOnly(e.target.checked)}
            className="h-4 w-4 accent-primary"
          />
          Live only
        </label>
        <span className="text-sm text-muted-foreground">
          {filtered.length} shown
        </span>
      </div>

      {error && (
        <div className="rounded-md border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">
          {error}
        </div>
      )}

      <Card className="overflow-hidden">
        <div ref={containerRef} className="h-[58vh] w-full" style={{ background: '#e5e7eb' }} />
      </Card>

      {/* Details panel for the selected rider */}
      {trail && (
        <Card className="border-primary/40">
          <CardHeader className="flex flex-row items-start justify-between space-y-0">
            <CardTitle className="flex items-center gap-2 text-base">
              <span
                className={`flex h-8 w-8 items-center justify-center rounded-full ${
                  isRiderRole(trail.staff.position) ? 'bg-orange-100 text-orange-600' : 'bg-indigo-100 text-indigo-600'
                }`}
              >
                {isRiderRole(trail.staff.position) ? <Bike className="h-4 w-4" /> : <User className="h-4 w-4" />}
              </span>
              {trail.staff.name ?? 'Unknown'}
              {trail.is_live ? (
                <Badge className="ml-1">live</Badge>
              ) : (
                <Badge variant="secondary" className="ml-1">offline</Badge>
              )}
            </CardTitle>
            <button
              onClick={() => setSelectedId(null)}
              className="tap rounded p-1 text-muted-foreground hover:bg-muted"
              aria-label="Close"
            >
              <X className="h-4 w-4" />
            </button>
          </CardHeader>
          <CardContent>
            <div className="grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-4">
              <Detail icon={<Route className="h-4 w-4" />} label="Distance today" value={`${trail.distance_km.toFixed(2)} km`} />
              <Detail icon={<Clock className="h-4 w-4" />} label="First seen" value={fmtTime(trail.first_seen)} />
              <Detail icon={<Clock className="h-4 w-4" />} label="Last seen" value={`${fmtTime(trail.last_seen)} (${agoText(trail.age_minutes)})`} />
              <Detail icon={<MapPin className="h-4 w-4" />} label="Fixes logged" value={String(trail.points.length)} />
              <Detail
                icon={<MapPin className="h-4 w-4" />}
                label="Coordinates"
                value={
                  trail.last_lat != null && trail.last_lng != null
                    ? `${trail.last_lat.toFixed(5)}, ${trail.last_lng.toFixed(5)}`
                    : '—'
                }
              />
              <Detail
                icon={<User className="h-4 w-4" />}
                label="Role"
                value={<span className="capitalize">{trail.staff.position ?? 'staff'}</span>}
              />
              <Detail
                icon={<Phone className="h-4 w-4" />}
                label="Phone"
                value={
                  trail.staff.phone ? (
                    <a href={`tel:${trail.staff.phone}`} className="text-blue-600 underline">
                      {trail.staff.phone}
                    </a>
                  ) : (
                    '—'
                  )
                }
              />
              <Detail
                icon={<MapPin className="h-4 w-4" />}
                label="Open"
                value={
                  trail.last_lat != null && trail.last_lng != null ? (
                    <a
                      href={`https://www.google.com/maps?q=${trail.last_lat},${trail.last_lng}`}
                      target="_blank"
                      rel="noreferrer"
                      className="text-blue-600 underline"
                    >
                      Google Maps
                    </a>
                  ) : (
                    '—'
                  )
                }
              />
            </div>

            {/* Pin logs — the raw GPS fixes behind the trail */}
            {trail.points.length > 0 && (
              <div className="mt-4 border-t pt-3">
                <p className="mb-2 text-sm font-semibold">
                  Pin logs <span className="text-muted-foreground">({trail.points.length})</span>
                </p>
                <div className="max-h-64 overflow-y-auto rounded-md border">
                  <table className="w-full text-xs">
                    <thead className="sticky top-0 bg-muted/60">
                      <tr className="border-b">
                        <th className="px-2 py-1.5 text-left font-semibold text-muted-foreground">Time</th>
                        <th className="px-2 py-1.5 text-left font-semibold text-muted-foreground">Coordinates</th>
                        <th className="px-2 py-1.5 text-right font-semibold text-muted-foreground">Acc.</th>
                        <th className="px-2 py-1.5 text-right font-semibold text-muted-foreground">Leg</th>
                        <th className="px-2 py-1.5 text-center font-semibold text-muted-foreground">Map</th>
                      </tr>
                    </thead>
                    <tbody>
                      {[...trail.points].reverse().map((p, i) => (
                        <tr key={i} className="border-b last:border-0 hover:bg-muted/40">
                          <td className="px-2 py-1.5 tabular-nums">{fmtTime(p.recorded_at)}</td>
                          <td className="px-2 py-1.5 tabular-nums text-muted-foreground">
                            {p.lat.toFixed(5)}, {p.lng.toFixed(5)}
                          </td>
                          <td className="px-2 py-1.5 text-right tabular-nums text-muted-foreground">
                            {p.accuracy != null ? `${Math.round(p.accuracy)}m` : '—'}
                          </td>
                          <td className="px-2 py-1.5 text-right tabular-nums text-muted-foreground">
                            {p.segment_km > 0 ? `${(p.segment_km * 1000).toFixed(0)}m` : '—'}
                          </td>
                          <td className="px-2 py-1.5 text-center">
                            <a
                              href={`https://www.google.com/maps?q=${p.lat},${p.lng}`}
                              target="_blank"
                              rel="noreferrer"
                              className="text-blue-600 underline"
                            >
                              open
                            </a>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">
            On the road {lastUpdated && (
              <span className="ml-2 text-xs font-normal text-muted-foreground">
                updated {lastUpdated.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })}
              </span>
            )}
          </CardTitle>
        </CardHeader>
        <CardContent>
          {filtered.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              {locations.length === 0
                ? 'No location reports yet today. Riders appear here once their app sends a fix.'
                : 'No one matches these filters.'}
            </p>
          ) : (
            <div className="divide-y">
              {filtered.map((l) => (
                <button
                  key={l.staff_id}
                  onClick={() => selectRider(l)}
                  className={`flex w-full items-center gap-3 py-2.5 text-left transition-colors hover:bg-muted/50 ${
                    l.staff_id === selectedId ? 'bg-primary/5' : ''
                  }`}
                >
                  <span
                    className={`flex h-8 w-8 items-center justify-center rounded-full ${
                      l.is_live ? 'bg-emerald-100 text-emerald-600' : 'bg-muted text-muted-foreground'
                    }`}
                  >
                    {isRiderRole(l.position) ? <Bike className="h-4 w-4" /> : <User className="h-4 w-4" />}
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{l.name ?? '—'}</p>
                    <p className="truncate text-xs capitalize text-muted-foreground">
                      {l.position ?? 'staff'} · seen {agoText(l.age_minutes)}
                    </p>
                  </div>
                  <div className="text-right text-sm">
                    <p className="font-semibold tabular-nums">{l.distance_km.toFixed(2)} km</p>
                  </div>
                  {l.is_live && <Badge className="ml-1">live</Badge>}
                </button>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}

function Detail({ icon, label, value }: { icon: React.ReactNode; label: string; value: React.ReactNode }) {
  return (
    <div>
      <p className="flex items-center gap-1 text-xs text-muted-foreground">
        {icon}
        {label}
      </p>
      <p className="mt-0.5 text-sm font-medium">{value}</p>
    </div>
  );
}
