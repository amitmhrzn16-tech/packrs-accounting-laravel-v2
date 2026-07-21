import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Navigation, RefreshCw, Bike, User } from 'lucide-react';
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

const REFRESH_MS = 15_000;
const DEFAULT_CENTER: [number, number] = [27.7172, 85.324]; // Kathmandu

function agoText(min: number | null): string {
  if (min == null) return '—';
  if (min < 1) return 'just now';
  if (min < 60) return `${Math.round(min)} min ago`;
  return `${Math.floor(min / 60)}h ${Math.round(min % 60)}m ago`;
}

function markerIcon(loc: RiderLocation): L.DivIcon {
  const color = loc.is_live ? '#10b981' : '#9ca3af';
  const initial = (loc.name ?? '?').charAt(0).toUpperCase();
  return L.divIcon({
    className: 'rider-marker',
    html: `<div style="
      width:30px;height:30px;border-radius:50% 50% 50% 0;
      transform:rotate(-45deg);background:${color};
      border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4);
      display:flex;align-items:center;justify-content:center;">
        <span style="transform:rotate(45deg);color:#fff;font-weight:700;font-size:12px;">${initial}</span>
      </div>`,
    iconSize: [30, 30],
    iconAnchor: [15, 28],
    popupAnchor: [0, -28],
  });
}

function popupHtml(loc: RiderLocation): string {
  const km = loc.distance_km.toFixed(2);
  return `<div style="min-width:150px">
    <div style="font-weight:700">${loc.name ?? 'Unknown'}</div>
    <div style="color:#6b7280;text-transform:capitalize">${loc.position ?? 'staff'}</div>
    <div style="margin-top:4px">Today: <b>${km} km</b></div>
    <div style="color:#6b7280">Seen: ${agoText(loc.age_minutes)}</div>
    <a href="https://www.google.com/maps?q=${loc.lat},${loc.lng}" target="_blank" rel="noreferrer" style="color:#2563eb">Open in Google Maps</a>
  </div>`;
}

export default function LiveLocationsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [locations, setLocations] = useState<RiderLocation[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [lastUpdated, setLastUpdated] = useState<Date | null>(null);

  const mapRef = useRef<L.Map | null>(null);
  const markersRef = useRef<Record<string, L.Marker>>({});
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

  // Poll.
  useEffect(() => {
    load();
    const t = setInterval(load, REFRESH_MS);
    return () => clearInterval(t);
  }, [load]);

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
      fittedRef.current = false;
    };
  }, []);

  // Sync markers whenever data changes.
  useEffect(() => {
    const map = mapRef.current;
    if (!map) return;
    const seen = new Set<string>();

    for (const loc of locations) {
      seen.add(loc.staff_id);
      const existing = markersRef.current[loc.staff_id];
      if (existing) {
        existing.setLatLng([loc.lat, loc.lng]);
        existing.setIcon(markerIcon(loc));
        existing.setPopupContent(popupHtml(loc));
      } else {
        const m = L.marker([loc.lat, loc.lng], { icon: markerIcon(loc) })
          .addTo(map)
          .bindPopup(popupHtml(loc));
        markersRef.current[loc.staff_id] = m;
      }
    }

    // Drop markers for staff no longer reported.
    for (const id of Object.keys(markersRef.current)) {
      if (!seen.has(id)) {
        markersRef.current[id].remove();
        delete markersRef.current[id];
      }
    }

    // Fit to all markers once, on the first batch that has any.
    if (!fittedRef.current && locations.length > 0) {
      const bounds = L.latLngBounds(locations.map((l) => [l.lat, l.lng] as [number, number]));
      map.fitBounds(bounds, { padding: [50, 50], maxZoom: 15 });
      fittedRef.current = true;
    }
  }, [locations]);

  const liveCount = useMemo(() => locations.filter((l) => l.is_live).length, [locations]);

  return (
    <div className="space-y-6">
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
            className="flex items-center gap-1 rounded-md border px-2 py-1 hover:bg-muted"
          >
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </button>
        </div>
      </div>

      {error && (
        <div className="rounded-md border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">
          {error}
        </div>
      )}

      <Card className="overflow-hidden">
        <div ref={containerRef} className="h-[62vh] w-full" style={{ background: '#e5e7eb' }} />
      </Card>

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
          {locations.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              No location reports yet today. Riders appear here once their app sends a fix.
            </p>
          ) : (
            <div className="divide-y">
              {locations.map((l) => (
                <div key={l.staff_id} className="flex items-center gap-3 py-2.5">
                  <span
                    className={`flex h-8 w-8 items-center justify-center rounded-full ${
                      l.is_live ? 'bg-emerald-100 text-emerald-600' : 'bg-muted text-muted-foreground'
                    }`}
                  >
                    {(l.position ?? '').toLowerCase() === 'rider' ? (
                      <Bike className="h-4 w-4" />
                    ) : (
                      <User className="h-4 w-4" />
                    )}
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{l.name ?? '—'}</p>
                    <p className="truncate text-xs capitalize text-muted-foreground">
                      {l.position ?? 'staff'} · seen {agoText(l.age_minutes)}
                    </p>
                  </div>
                  <div className="text-right text-sm">
                    <p className="font-semibold tabular-nums">{l.distance_km.toFixed(2)} km</p>
                    <a
                      href={`https://www.google.com/maps?q=${l.lat},${l.lng}`}
                      target="_blank"
                      rel="noreferrer"
                      className="text-xs text-blue-600 underline"
                    >
                      map
                    </a>
                  </div>
                  {l.is_live && <Badge className="ml-1">live</Badge>}
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
