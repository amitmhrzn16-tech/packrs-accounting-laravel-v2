import { beforeEach, describe, expect, it, vi } from 'vitest';

// The phone app keeps a rider signed in with a token. On opening it asks
// /auth/me first, which refuses every rider, and only then /auth/staff/me.
const kept = new Map<string, string>();
vi.stubGlobal('localStorage', {
  getItem: (k: string) => kept.get(k) ?? null,
  setItem: (k: string, v: string) => void kept.set(k, v),
  removeItem: (k: string) => void kept.delete(k),
});
vi.stubGlobal('window', { location: { pathname: '/r', href: '/r' } });

async function refusing() {
  vi.resetModules();
  vi.stubEnv('VITE_AUTH_MODE', 'token');
  const mod = await import('@/lib/api');
  mod.default.defaults.adapter = async (config) => {
    const response = { status: 401, data: {}, headers: {}, config, statusText: '' };
    throw Object.assign(new Error('401'), { isAxiosError: true, config, response });
  };
  return mod;
}

beforeEach(() => kept.clear());

describe('the phone app’s sign-in', () => {
  it('survives the first probe on opening, which refuses every rider', async () => {
    const { default: api, getAuthToken, setAuthToken } = await refusing();
    setAuthToken('rider');
    await expect(api.get('/auth/me', { _skipAuthRedirect: true } as never)).rejects.toThrow();
    expect(getAuthToken()).toBe('rider');
  });

  it('ends when a page is refused', async () => {
    const { default: api, getAuthToken, setAuthToken } = await refusing();
    setAuthToken('rider');
    await expect(api.get('/rider/parcels')).rejects.toThrow();
    expect(getAuthToken()).toBeNull();
  });
});
