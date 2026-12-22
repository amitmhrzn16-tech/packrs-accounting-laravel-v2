import { beforeEach, describe, expect, it, vi } from 'vitest';

// The native service is what keeps a rider's location going with the app
// closed. These pin down who may end it: check-out and sign-out may, leaving a
// page (or the web view going away) may not.
const native = {
  start: vi.fn(async () => ({ active: true })),
  stop: vi.fn(async () => ({ active: false })),
  status: vi.fn(async () => ({ active: true })),
  requestBackgroundLocation: vi.fn(),
  requestUnrestrictedBattery: vi.fn(),
  openSettings: vi.fn(),
};

vi.mock('@capacitor/core', () => ({
  registerPlugin: () => native,
  Capacitor: { isNativePlatform: () => true, isPluginAvailable: () => true },
}));

const post = vi.fn(async () => ({ data: { checked_out: true } }));
vi.mock('@/lib/api', () => ({
  default: { post: (...a: unknown[]) => post(...(a as [])) },
  API_BASE: 'https://accounts.example.test/api',
  getAuthToken: () => 'rider-token',
}));

beforeEach(() => {
  vi.resetModules();
  Object.values(native).forEach((f) => f.mockClear());
  post.mockClear();
  vi.stubGlobal('window', { location: { origin: 'https://localhost' }, isSecureContext: true });
  vi.stubGlobal('navigator', {});
});

describe('rider tracking on the Android app', () => {
  it('hands the shift to the native service with the API address and the rider token', async () => {
    const t = await import('@/lib/riderTracking');
    await t.startTracking();

    expect(native.start).toHaveBeenCalledWith({
      apiUrl: 'https://accounts.example.test/api',
      token: 'rider-token',
    });
    expect(t.isTracking()).toBe(true);
  });

  it('keeps the service running when the rider leaves the page or closes the app', async () => {
    const t = await import('@/lib/riderTracking');
    await t.startTracking();
    await t.stopTracking();

    expect(native.stop).not.toHaveBeenCalled();
  });

  it('ends the service on check-out', async () => {
    const t = await import('@/lib/riderTracking');
    await t.startTracking();
    await t.checkOut();

    expect(native.stop).toHaveBeenCalled();
    expect(post).toHaveBeenCalledWith('/rider/attendance/check-out', { lat: null, lng: null });
  });

  it('forgets the rider on sign-out', async () => {
    const t = await import('@/lib/riderTracking');
    await t.startTracking();
    await t.forgetTracking();

    expect(native.stop).toHaveBeenCalledWith({ forget: true });
  });
});
