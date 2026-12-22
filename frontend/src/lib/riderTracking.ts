import { registerPlugin, Capacitor } from '@capacitor/core';
import api, { API_BASE, getAuthToken } from '@/lib/api';

/**
 * Rider shift location tracking.
 *
 * On the native (APK) build a native foreground service (RiderTrackingService,
 * reached through the RiderTracking plugin) does the work. It reads the phone's
 * location and posts it to POST /rider/attendance/location with the rider's own
 * token, so it keeps going with the app closed or swiped away; it shows a
 * "location on" notification the whole time, keeps fixes on the phone through a
 * dead zone and sends them once there is signal, and stops when the rider
 * checks out (or the day ends). The web view cannot do that: the JavaScript that
 * used to send fixes died with the app, and riders went quiet on the map a few
 * minutes into every shift.
 *
 * On the web build we fall back to the browser Geolocation API, which only
 * tracks while the tab is open and in the foreground.
 *
 * Module-level state is deliberate: tracking must survive the rider navigating
 * between portal pages — it stops only on explicit check-out.
 */

export interface NativeTrackingStatus {
  active: boolean;
  queued: number;
  location: boolean;
  background: boolean;
  batteryUnrestricted: boolean;
  notifications: boolean;
}

interface RiderTrackingPlugin {
  start(options: { apiUrl: string; token: string }): Promise<NativeTrackingStatus>;
  stop(options?: { forget?: boolean }): Promise<NativeTrackingStatus>;
  status(): Promise<NativeTrackingStatus>;
  requestBackgroundLocation(): Promise<NativeTrackingStatus>;
  requestUnrestrictedBattery(): Promise<NativeTrackingStatus>;
  openSettings(): Promise<void>;
}

const RiderTracking = registerPlugin<RiderTrackingPlugin>('RiderTracking');

/** True on the installed Android app, where tracking can run with the app closed. */
export function hasNativeTracking(): boolean {
  return Capacitor.isNativePlatform() && Capacitor.isPluginAvailable('RiderTracking');
}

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

const FLUSH_MS = 30_000; // backstop flush
const DEBOUNCE_MS = 1_500; // coalesce a burst of fixes, then send promptly
const HEARTBEAT_MS = 45_000; // force a fix even when stationary so the trail stays fresh

let nativeOn = false;
let webWatchId: number | null = null;
let flushTimer: ReturnType<typeof setInterval> | null = null;
let flushDebounce: ReturnType<typeof setTimeout> | null = null;
let heartbeatTimer: ReturnType<typeof setInterval> | null = null;
let buffer: Fix[] = [];
let cbs: Callbacks = {};

/** Send buffered fixes soon (coalesced) so the rider shows up on the admin map quickly. */
function scheduleFlush() {
  if (flushDebounce) return;
  flushDebounce = setTimeout(() => {
    flushDebounce = null;
    void flush();
  }, DEBOUNCE_MS);
}

function pushFix(lat: number, lng: number, accuracy: number | null, timeMs?: number | null) {
  buffer.push({
    lat,
    lng,
    accuracy: accuracy ?? null,
    recorded_at: new Date(timeMs ?? Date.now()).toISOString(),
  });
  scheduleFlush();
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
  return nativeOn || webWatchId !== null;
}

/**
 * Why a location fix could not be taken. Kept as a code rather than a sentence
 * so the caller can decide how loudly to say it — a refused permission needs
 * instructions, a slow satellite just needs another go.
 */
export type FixFailure = 'unsupported' | 'insecure' | 'denied' | 'unavailable' | 'timeout';

export interface LocateResult {
  fix: { lat: number; lng: number; accuracy?: number } | null;
  failure: FixFailure | null;
}

/** What to tell somebody standing there holding the phone. */
export function fixFailureMessage(failure: FixFailure): string {
  switch (failure) {
    case 'insecure':
      return 'This page is not on a secure (https) address, so the browser will not share your '
        + 'location. Open the site with https:// and try again.';
    case 'denied':
      return 'Location is blocked for this site. In Chrome, tap the icon to the left of the web '
        + 'address, then Permissions → Location → Allow, and reload the page. Check your phone\'s '
        + 'own location setting is on too.';
    case 'unsupported':
      return 'This browser cannot provide a location.';
    case 'timeout':
    case 'unavailable':
    default:
      return 'Your phone could not get a position. Step near a window or outside and try again — '
        + 'indoors it sometimes takes a few tries.';
  }
}

function attempt(options: PositionOptions): Promise<LocateResult> {
  return new Promise((resolve) => {
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({
        fix: { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy },
        failure: null,
      }),
      (err) => resolve({
        fix: null,
        failure: err.code === err.PERMISSION_DENIED
          ? 'denied'
          : err.code === err.TIMEOUT
            ? 'timeout'
            : 'unavailable',
      }),
      options,
    );
  });
}

/**
 * A fix, and if there isn't one, why.
 *
 * Two attempts, because one was not enough. An office check-in happens indoors,
 * and asking Chrome on Android for a high-accuracy fix indoors frequently means
 * waiting on a GPS lock that never arrives — the old single 15-second attempt
 * timed out, returned null, and the server refused the check-in for having no
 * location. The second attempt drops the accuracy requirement and accepts a
 * recent cached position, which the phone can usually answer from wifi and cell
 * towers without seeing the sky at all.
 *
 * A refused permission is not retried: the browser will not ask twice, so a
 * second attempt only costs the person another twenty seconds of staring at a
 * spinner before the same refusal.
 *
 * The coarse fix is deliberately allowed to be vague. It carries its own
 * accuracy, and the server widens the geofence by it rather than trusting it
 * flat — see OfficeAttendanceRules::isAtOffice.
 */
export async function locate(): Promise<LocateResult> {
  if (typeof navigator === 'undefined' || !navigator.geolocation) {
    return { fix: null, failure: 'unsupported' };
  }
  // Chrome removed geolocation from insecure origins entirely, and reports it
  // as an ordinary permission failure — which sends somebody off to re-allow a
  // permission that was never the problem.
  if (typeof window !== 'undefined' && window.isSecureContext === false) {
    return { fix: null, failure: 'insecure' };
  }

  const precise = await attempt({ enableHighAccuracy: true, timeout: 12_000, maximumAge: 5_000 });
  if (precise.fix || precise.failure === 'denied') {
    return precise;
  }

  const coarse = await attempt({ enableHighAccuracy: false, timeout: 20_000, maximumAge: 120_000 });

  return coarse.fix ? coarse : { fix: null, failure: coarse.failure ?? precise.failure };
}

/** Single foreground fix for check-in / check-out. Resolves null if unavailable. */
export async function getCurrentFix(): Promise<{ lat: number; lng: number; accuracy?: number } | null> {
  return (await locate()).fix;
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

  if (hasNativeTracking()) {
    const token = getAuthToken();
    if (token) {
      try {
        await RiderTracking.start({ apiUrl: absoluteApiBase(), token });
        nativeOn = true;
        // The service sends by itself; nothing more to run in the web view.
        return;
      } catch (e: unknown) {
        cbs.onError?.(e instanceof Error ? e.message : 'Could not start location sharing.');
        // Fall through to foreground tracking, so the rider is at least seen
        // while the app is open.
      }
    }
  }

  startWebWatch();

  flushTimer = setInterval(() => void flush(), FLUSH_MS);

  // Heartbeat: a web watch can go quiet indoors, so a stationary rider would
  // drop off the map. Force a foreground fix on a timer to keep it fresh.
  heartbeatTimer = setInterval(() => void primeFirstFix(), HEARTBEAT_MS);

  // Prime an immediate fix so the rider appears on the admin map within a couple
  // of seconds, rather than waiting for the first watch callback / flush tick.
  void primeFirstFix();
}

/** The API address the native service posts to; it has no page origin to be relative to. */
function absoluteApiBase(): string {
  return new URL(API_BASE, window.location.origin).toString().replace(/\/+$/, '');
}

/** What the phone allows, for the rider screen. Null off the native app. */
export async function nativeTrackingStatus(): Promise<NativeTrackingStatus | null> {
  if (!hasNativeTracking()) return null;
  try {
    return await RiderTracking.status();
  } catch {
    return null;
  }
}

/** Ask for "Allow all the time", so tracking resumes after the phone restarts. */
export async function allowBackgroundLocation(): Promise<NativeTrackingStatus | null> {
  if (!hasNativeTracking()) return null;
  return RiderTracking.requestBackgroundLocation();
}

/** Ask to be left out of battery saving, so the phone does not stop tracking to save power. */
export async function allowUnrestrictedBattery(): Promise<NativeTrackingStatus | null> {
  if (!hasNativeTracking()) return null;
  return RiderTracking.requestUnrestrictedBattery();
}

/** Signing out: stop, and keep nothing of this rider's on the phone. */
export async function forgetTracking(): Promise<void> {
  await stopTracking({ endShift: true });
  if (hasNativeTracking()) {
    try {
      await RiderTracking.stop({ forget: true });
    } catch {
      /* ignore */
    }
  }
}

async function primeFirstFix(): Promise<void> {
  const fix = await getCurrentFix();
  if (fix) {
    pushFix(fix.lat, fix.lng, fix.accuracy ?? null, Date.now());
    await flush();
  }
}

/**
 * Stop the tracking this web view runs. The native service is a shift-long
 * thing and is only ended with {@code endShift} (check-out, sign-out); leaving
 * a page or the app closing must not end it, which is the whole point of it.
 */
export async function stopTracking(options: { endShift?: boolean } = {}): Promise<void> {
  if (nativeOn && options.endShift) {
    try {
      await RiderTracking.stop();
    } catch {
      /* ignore */
    }
  }
  nativeOn = false;
  if (webWatchId !== null) {
    navigator.geolocation.clearWatch(webWatchId);
    webWatchId = null;
  }
  if (flushTimer) {
    clearInterval(flushTimer);
    flushTimer = null;
  }
  if (heartbeatTimer) {
    clearInterval(heartbeatTimer);
    heartbeatTimer = null;
  }
  if (flushDebounce) {
    clearTimeout(flushDebounce);
    flushDebounce = null;
  }
  await flush(); // final drain
}

/**
 * Start the shift: stamp check-in (with the current location) server-side, then
 * begin streaming fixes. Returns the fresh tracking summary.
 */
export async function checkIn(callbacks: Callbacks = {}): Promise<TrackingSummary | null> {
  const { fix, failure } = await locate();
  let summary: TrackingSummary | null = null;
  try {
    const res = await api.post('/rider/attendance/check-in', {
      lat: fix?.lat ?? null,
      lng: fix?.lng ?? null,
      accuracy: fix?.accuracy ?? null,
    });
    summary = res.data as TrackingSummary;
  } catch (err: unknown) {
    // An office check-in refused for having no location is really a refusal
    // by the phone, one step earlier. The server cannot know which — it only
    // sees the empty coordinates — so the reason is carried out from here and
    // shown instead of a message telling somebody to switch on a setting that
    // may already be on.
    if (failure && isMissingLocationRefusal(err)) {
      (err as { locationFailure?: FixFailure }).locationFailure = failure;
    }
    const msg = err instanceof Error ? err.message : 'Check-in failed';
    callbacks.onError?.(msg);
    throw err;
  }
  await startTracking(callbacks);
  return summary;
}

/** The server's "you must send a location" refusal, as opposed to any other. */
function isMissingLocationRefusal(err: unknown): boolean {
  return Boolean(
    typeof err === 'object'
      && err !== null
      && (err as { response?: { data?: { requires_location?: boolean } } })
        .response?.data?.requires_location,
  );
}

/**
 * End the shift: stop streaming, then stamp check-out server-side.
 *
 * The fix is taken before the post for the same reason check-in takes one —
 * where somebody was when they closed the day is the only record of it, and
 * once tracking has stopped there are no further fixes to infer it from. A
 * refused or unavailable location does not block checking out: nobody should be
 * stuck on the clock because their phone could not see a satellite.
 */
export async function checkOut(): Promise<TrackingSummary | null> {
  const fix = await getCurrentFix();
  await stopTracking({ endShift: true });
  if (hasNativeTracking()) {
    // Ended even if this web view never started it (it was running from an
    // earlier open of the app).
    try {
      await RiderTracking.stop();
    } catch {
      /* ignore */
    }
  }
  const res = await api.post('/rider/attendance/check-out', {
    lat: fix?.lat ?? null,
    lng: fix?.lng ?? null,
  });
  return res.data as TrackingSummary;
}
