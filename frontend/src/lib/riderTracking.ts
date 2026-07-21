import { registerPlugin, Capacitor } from '@capacitor/core';
import type { BackgroundGeolocationPlugin } from '@capacitor-community/background-geolocation';
import api from '@/lib/api';

/**
 * Rider shift location tracking.
 *
 * On the native (APK) build this uses the community background-geolocation
 * plugin, which keeps delivering fixes with the app backgrounded/screen off
 * (Android shows a persistent notification). On the web build the plugin is a
 * type-only import — at runtime we fall back to the browser Geolocation API,
 * which only tracks while the tab is open/foreground.
 *
 * Fixes are buffered and flushed in batches to POST /rider/attendance/location,
 * which accumulates the haversine distance server-side. Module-level state is
 * deliberate: tracking must survive the rider navigating between portal pages —
 * it stops only on explicit check-out.
 */

const BackgroundGeolocation = registerPlugin<BackgroundGeolocationPlugin>('BackgroundGeolocation');

export interface TrackingSummary {
  checked_in?: boolean;
  checked_out?: boolean;
  distance_km: number;
  last_lat: number | null;
  last_lng: number | null;
}

export interface Fix {
  lat: number;
  lng: number;
  accuracy?: number | null;
  recorded_at: string;
}

interface Callbacks {
  onUpdate?: (summary: TrackingSummary) => void;
  onError?: (message: string) => void;
}

const FLUSH_MS = 30_000;

let nativeWatcherId: string | null = null;
let webWatchId: number | null = null;
let flushTimer: ReturnType<typeof setInterval> | null = null;
let buffer: Fix[] = [];
let cbs: Callbacks = {};

function pushFix(lat: number, lng: number, accuracy: number | null, timeMs?: number | null) {
  buffer.push({
    lat,
    lng,
    accuracy: accuracy ?? null,
    recorded_at: new Date(timeMs ?? Date.now()).toISOString(),
  });
}

async function flush(): Promise<void> {
  if (buffer.length === 0) return;
  const batch = buffer.splice(0, buffer.length);
  try {
    const res = await api.post(
      '/rider/attendance/location',
      { pings: batch },
      { _skipAuthRedirect: true } as never,
    );
    cbs.onUpdate?.(res.data as TrackingSummary);
  } catch (err: unknown) {
    // Re-buffer on a transport error (brief outage) so we don't lose the trail;
    // drop on an HTTP error (e.g. already checked out) to avoid unbounded growth.
    const hasResponse = typeof err === 'object' && err !== null && 'response' in err;
    if (!hasResponse) buffer.unshift(...batch);
  }
}

export function isTracking(): boolean {
  return nativeWatcherId !== null || webWatchId !== null;
}

/** Single foreground fix for check-in / check-out. Resolves null if unavailable. */
export function getCurrentFix(): Promise<{ lat: number; lng: number; accuracy?: number } | null> {
  return new Promise((resolve) => {
    if (typeof navigator === 'undefined' || !navigator.geolocation) return resolve(null);
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 15_000, maximumAge: 5_000 },
    );
  });
}

function startWebWatch() {
  if (typeof navigator === 'undefined' || !navigator.geolocation) {
    cbs.onError?.('Location is not available on this device.');
    return;
  }
  webWatchId = navigator.geolocation.watchPosition(
    (p) => pushFix(p.coords.latitude, p.coords.longitude, p.coords.accuracy, p.timestamp),
    (err) => cbs.onError?.(err.message),
    { enableHighAccuracy: true, maximumAge: 10_000, timeout: 30_000 },
  );
}

export async function startTracking(callbacks: Callbacks = {}): Promise<void> {
  if (isTracking()) {
    cbs = callbacks;
    return;
  }
  cbs = callbacks;
  buffer = [];

  if (Capacitor.isNativePlatform()) {
    try {
      nativeWatcherId = await BackgroundGeolocation.addWatcher(
        {
          backgroundTitle: 'Packrs — on shift',
          backgroundMessage: 'Tracking your delivery route until you check out.',
          requestPermissions: true,
          stale: false,
          distanceFilter: 25,
        },
        (location, error) => {
          if (error) {
            cbs.onError?.(error.message || 'Location error');
            return;
          }
          if (location) {
            pushFix(location.latitude, location.longitude, location.accuracy, location.time ?? undefined);
          }
        },
      );
    } catch (e: unknown) {
      cbs.onError?.(e instanceof Error ? e.message : 'Could not start background tracking.');
      startWebWatch();
    }
  } else {
    startWebWatch();
  }

  flushTimer = setInterval(() => void flush(), FLUSH_MS);
}

export async function stopTracking(): Promise<void> {
  if (nativeWatcherId) {
    try {
      await BackgroundGeolocation.removeWatcher({ id: nativeWatcherId });
    } catch {
      /* ignore */
    }
    nativeWatcherId = null;
  }
  if (webWatchId !== null) {
    navigator.geolocation.clearWatch(webWatchId);
    webWatchId = null;
  }
  if (flushTimer) {
    clearInterval(flushTimer);
    flushTimer = null;
  }
  await flush(); // final drain
}
