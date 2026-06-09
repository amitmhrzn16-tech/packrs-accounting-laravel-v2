import axios from 'axios';

// Two auth modes, chosen at build time:
//  - cookie (default, web): Sanctum SPA cookie mode. Axios reads the
//    XSRF-TOKEN cookie set by GET /sanctum/csrf-cookie and sends it back as
//    X-XSRF-TOKEN. baseURL is relative ('/api'), same-origin.
//  - token (native/APK, VITE_AUTH_MODE=token): Bearer personal-access-token.
//    baseURL is the absolute production API (VITE_API_URL), no cookies, no CSRF.
const API_BASE = import.meta.env.VITE_API_URL ?? '/api';
export const isTokenMode = (import.meta.env.VITE_AUTH_MODE ?? 'cookie') === 'token';

// Backend origin for static files (e.g. /storage/uploads/...). On the web the app
// is same-origin so relative URLs resolve fine, but in the packaged APK the WebView
// origin is https://localhost — a relative '/storage/...' would resolve there and
// 404. In token mode we derive the real backend origin from the API base URL.
const FILE_ORIGIN = isTokenMode ? API_BASE.replace(/\/api\/?$/, '') : '';

/**
 * Resolve a stored file/attachment URL to one the current build can actually load.
 * Leaves absolute (http/https), blob:, and data: URLs untouched; only relative
 * '/storage/...' paths get prefixed with the backend origin (token/APK mode).
 */
export function resolveFileUrl(url?: string | null): string {
  if (!url) return '';
  if (/^(https?:|blob:|data:)/i.test(url)) return url;
  if (!FILE_ORIGIN) return url;
  return FILE_ORIGIN + (url.startsWith('/') ? url : `/${url}`);
}

const TOKEN_KEY = 'auth_token';
export function getAuthToken(): string | null {
  return localStorage.getItem(TOKEN_KEY);
}
export function setAuthToken(token: string | null): void {
  if (token) localStorage.setItem(TOKEN_KEY, token);
  else localStorage.removeItem(TOKEN_KEY);
}

const api = axios.create({
  baseURL: API_BASE,
  withCredentials: !isTokenMode,
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
});

let csrfPrimed = false;

export async function ensureCsrf(force = false): Promise<void> {
  if (isTokenMode) return; // token mode never relies on the CSRF cookie
  if (csrfPrimed && !force) return;
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true });
  csrfPrimed = true;
}

// Token mode: attach the Bearer token, skip CSRF entirely.
// Cookie mode: prime CSRF once before any mutating request.
api.interceptors.request.use(async (config) => {
  if (isTokenMode) {
    const t = getAuthToken();
    if (t) config.headers.Authorization = `Bearer ${t}`;
    return config;
  }
  const method = (config.method ?? 'get').toLowerCase();
  if (method !== 'get' && method !== 'head') {
    await ensureCsrf();
  }
  return config;
});

// Global 401 handler — kick user back to login when their session is gone,
// but skip the redirect for callers that explicitly opt out (boot probes,
// the login fall-through, sidebar widgets) so a single 401 from a
// best-effort fetch doesn't bounce the whole app.
api.interceptors.response.use(
  (response) => response,
  async (error) => {
    // 419 = CSRF token mismatch. Happens when the XSRF-TOKEN cookie or the
    // server-side session has gone stale (server restart, rotated APP_KEY,
    // cleared sessions table, session_lifetime passed). Re-prime the cookie
    // once and retry — without this the page is wedged until the user
    // manually clears cookies.
    if (error.response?.status === 419) {
      const config = error.config as any;
      if (config && !config._csrfRetried) {
        config._csrfRetried = true;
        try {
          await ensureCsrf(true);
          return api.request(config);
        } catch {
          // fall through to reject below
        }
      }
    }
    if (error.response?.status === 401) {
      const skipRedirect = (error.config as any)?._skipAuthRedirect === true;
      csrfPrimed = false;
      if (isTokenMode) setAuthToken(null); // stale/revoked token — drop it
      if (!skipRedirect) {
        localStorage.removeItem('user');
        const path = window.location.pathname;
        if (
          !path.startsWith('/login') &&
          !path.startsWith('/register') &&
          !path.startsWith('/forgot') &&
          !path.startsWith('/reset')
        ) {
          window.location.href = '/login';
        }
      }
    }
    if (error.response?.status === 429) {
      const retryAfter = Number(error.response.headers?.['retry-after'] ?? 0);
      const wait = retryAfter > 0 ? `${retryAfter} second${retryAfter === 1 ? '' : 's'}` : 'a minute';
      const message = error.response.data?.message
        ?? `Too many requests. Please wait ${wait} before trying again.`;
      (error as any).userMessage = message;
    }
    return Promise.reject(error);
  }
);

/**
 * Walk every page of a Laravel paginated endpoint and return the merged
 * `data` array. Backends here paginate at 15 by default and cap at 100, so
 * pages that only fire a single request silently truncate large datasets.
 */
export async function fetchAllPages<T = any>(
  url: string,
  params: Record<string, any> = {},
  perPage: number = 100,
): Promise<T[]> {
  const out: T[] = [];
  let page = 1;
  for (let safety = 0; safety < 200; safety++) {
    const res = await api.get(url, { params: { ...params, per_page: perPage, page } });
    const body = res.data ?? {};
    const rows: T[] = Array.isArray(body) ? body : (body.data ?? []);
    out.push(...rows);
    const lastPage = Number(body?.last_page ?? 1);
    if (!Number.isFinite(lastPage) || page >= lastPage || rows.length === 0) break;
    page += 1;
  }
  return out;
}

export default api;
