/**
 * Pieces of the office's live rider map: each rider's state for the list and
 * the map, and a rider's day read from their fixes as stops and drives.
 */

export type RiderState = 'moving' | 'stopped' | 'not_sharing';

export interface LiveRow {
  is_live: boolean;
  age_minutes: number | null;
  motion?: 'moving' | 'stopped' | null;
  stopped_since?: string | null;
  tracker?: 'background' | 'app_open' | null;
}

export interface Fix {
  lat: number;
  lng: number;
  recorded_at: string | null;
}

export type DayEntry =
  | { kind: 'start'; at: string; lat: number; lng: number }
  | { kind: 'drive'; from: string; to: string; minutes: number; km: number }
  | { kind: 'stop'; from: string; to: string; minutes: number; lat: number; lng: number }
  | { kind: 'gap'; from: string; to: string; minutes: number; lat: number; lng: number };

/** Fixes closer than this are the same spot. */
export const STILL_RADIUS_M = 150;
/** A stay at least this long is a stop. */
export const STOP_MIN = 5;
/** No fix for this long is a break in sharing. */
export const GAP_MIN = 15;

export const STATE_COLOR: Record<RiderState, string> = {
  moving: '#16a34a',
  stopped: '#3a2fd1',
  not_sharing: '#d9730d',
};

export function riderState(row: LiveRow): RiderState {
  if (!row.is_live) return 'not_sharing';
  return row.motion === 'moving' ? 'moving' : 'stopped';
}

export function minutesSince(iso: string | null | undefined, now: Date = new Date()): number | null {
  if (!iso) return null;
  const t = new Date(iso).getTime();
  if (Number.isNaN(t)) return null;
  return Math.max(0, Math.floor((now.getTime() - t) / 60_000));
}

export function durationText(min: number): string {
  if (min < 60) return `${min} min`;
  const h = Math.floor(min / 60);
  const m = min % 60;
  return m ? `${h} h ${m} min` : `${h} h`;
}

export function stateLabel(row: LiveRow, now: Date = new Date()): string {
  const s = riderState(row);
  if (s === 'moving') return 'Moving';
  if (s === 'stopped') {
    const m = minutesSince(row.stopped_since, now);
    return m != null && m >= 1 ? `Stopped ${durationText(m)}` : 'Stopped';
  }
  return 'Not sharing';
}

export function initials(name: string | null): string {
  const parts = (name ?? '?').trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return '?';
  return (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

export function metresBetween(a: { lat: number; lng: number }, b: { lat: number; lng: number }): number {
  const R = 6_371_008.8;
  const dLat = ((b.lat - a.lat) * Math.PI) / 180;
  const dLng = ((b.lng - a.lng) * Math.PI) / 180;
  const h =
    Math.sin(dLat / 2) ** 2 +
    Math.cos((a.lat * Math.PI) / 180) * Math.cos((b.lat * Math.PI) / 180) * Math.sin(dLng / 2) ** 2;
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
}

/**
 * The day as a list a person can read: where the rider started, each stop of
 * five minutes or more, the drives between them, and any break of fifteen
 * minutes or more when the phone sent nothing.
 */
export function dayEntries(points: Fix[]): DayEntry[] {
  const pts = points
    .filter((p) => p.recorded_at)
    .map((p) => ({ lat: p.lat, lng: p.lng, at: p.recorded_at as string, t: new Date(p.recorded_at as string).getTime() }))
    .filter((p) => !Number.isNaN(p.t))
    .sort((a, b) => a.t - b.t);
  if (pts.length === 0) return [];

  const out: DayEntry[] = [{ kind: 'start', at: pts[0].at, lat: pts[0].lat, lng: pts[0].lng }];
  const mins = (a: number, b: number) => Math.round((b - a) / 60_000);
  let drive: { from: number; to: number; fromAt: string; toAt: string; km: number } | null = null;

  const closeDrive = () => {
    if (drive && drive.to > drive.from) {
      out.push({ kind: 'drive', from: drive.fromAt, to: drive.toAt, minutes: mins(drive.from, drive.to), km: drive.km });
    }
    drive = null;
  };

  let i = 0;
  while (i < pts.length) {
    // How long does the rider stay near this fix?
    let j = i;
    while (
      j + 1 < pts.length &&
      pts[j + 1].t - pts[j].t < GAP_MIN * 60_000 &&
      metresBetween(pts[i], pts[j + 1]) <= STILL_RADIUS_M
    ) {
      j++;
    }

    if (pts[j].t - pts[i].t >= STOP_MIN * 60_000) {
      if (drive) {
        drive.to = pts[i].t;
        drive.toAt = pts[i].at;
      }
      closeDrive();
      out.push({ kind: 'stop', from: pts[i].at, to: pts[j].at, minutes: mins(pts[i].t, pts[j].t), lat: pts[i].lat, lng: pts[i].lng });
    } else {
      j = i;
      if (!drive) drive = { from: pts[i].t, to: pts[i].t, fromAt: pts[i].at, toAt: pts[i].at, km: 0 };
      drive.to = pts[i].t;
      drive.toAt = pts[i].at;
    }

    const next = pts[j + 1];
    if (next && next.t - pts[j].t >= GAP_MIN * 60_000) {
      closeDrive();
      out.push({ kind: 'gap', from: pts[j].at, to: next.at, minutes: mins(pts[j].t, next.t), lat: pts[j].lat, lng: pts[j].lng });
    } else if (next && drive) {
      drive.km += metresBetween(pts[j], next) / 1000;
    } else if (next) {
      // Leaving a stop: the drive starts here.
      drive = { from: pts[j].t, to: pts[j].t, fromAt: pts[j].at, toAt: pts[j].at, km: metresBetween(pts[j], next) / 1000 };
    }
    i = j + 1;
  }
  closeDrive();
  return out;
}
