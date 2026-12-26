import axios, { type AxiosError, type InternalAxiosRequestConfig } from 'axios';
import { trackRead, type Problem } from './loads';

// Two auth modes, chosen at build time:
//  - cookie (default, web): Sanctum SPA cookie mode. Axios reads the
//    XSRF-TOKEN cookie set by GET /sanctum/csrf-cookie and sends it back as
//    X-XSRF-TOKEN. baseURL is relative ('/api'), same-origin.
//  - token (native/APK, VITE_AUTH_MODE=token): Bearer personal-access-token.
//    baseURL is the absolute production API (VITE_API_URL), no cookies, no CSRF.
export const API_BASE = import.meta.env.VITE_API_URL ?? '/api';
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

// Count the reads a page makes, so the layout can tell a zero that arrived from
// one that never did (see loads.ts). Left out: writes, whose pages report their
// own failures, and what the layouts poll for themselves.
type Tracked = InternalAxiosRequestConfig & { _skipAuthRedirect?: boolean; _ended?: (problem?: Problem) => void };

api.interceptors.request.use((config: Tracked) => {
  const read = (config.method ?? 'get').toLowerCase() === 'get';
  const background = config._skipAuthRedirect || /\/(notifications|chat|comments)\b|\/user\/pin$/.test(config.url ?? '');
  config._ended?.();
  config._ended = read && !background ? trackRead() : undefined;
  return config;
});

api.interceptors.response.use(
  (response) => {
    (response.config as Tracked)._ended?.();
    return response;
  },
  (error: AxiosError) => {
    // A refusal (403, 404, 422) is an answer, and the page words it itself.
    const status = error.response?.status;
    const lost = !axios.isCancel(error) && (status === undefined || status === 429 || status >= 500);
    (error.config as Tracked | undefined)?._ended?.(lost ? (status === undefined ? 'offline' : 'server') : null);
    return Promise.reject(error);
  },
);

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
      // A stale or revoked token is dropped, but not on the word of a probe that
      // expects a refusal. On opening, the app asks /auth/me first, which refuses
      // every rider; dropping the token there signed riders out each time the app
      // was closed. AuthContext drops it when both probes refuse.
      if (isTokenMode && !skipRedirect) setAuthToken(null);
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
/**
 * How many page requests are in flight at once.
 *
 * Five rather than all of them: a list running to thousands of rows would
 * otherwise open thirty-odd sockets at once, and several of these run in
 * parallel on a single screen already — Expenses fires six. Five per call
 * keeps a loaded page well inside the 300/min read limit while still turning
 * a queue into a handful of waves.
 */
const PAGE_CONCURRENCY = 5;

/** The old safety stop, kept: never walk more than this many pages. */
const PAGE_CAP = 200;

/**
 * Every row behind a paginated endpoint.
 *
 * Page one is fetched on its own, because its `last_page` is what says how
 * many there are. The rest then go together.
 *
 * They used to go one at a time, each request waiting for the one before it to
 * come back — so a company with three thousand expenses spent thirty
 * round trips in series before anything rendered, and did it again after every
 * approval. The page count was already known after the first response; the
 * waiting was for nothing. This is the whole reason these screens stayed slow
 * after the date windows and the indexes went in: the windows cut how many
 * rows, and nothing had cut the queueing.
 *
 * Order is preserved — rows are placed by page number, not appended as they
 * land — because these lists are sorted by the server and the screens trust it.
 */
export async function fetchAllPages<T = any>(
  url: string,
  params: Record<string, any> = {},
  perPage: number = 100,
): Promise<T[]> {
  const fetchPage = async (page: number) => {
    const res = await api.get(url, { params: { ...params, per_page: perPage, page } });
    const body = res.data ?? {};
    // An endpoint that answers with a bare array is not paginated: that is all
    // of it, and there is no last_page to ask about.
    const rows: T[] = Array.isArray(body) ? body : (body.data ?? []);
    const lastPage = Array.isArray(body) ? 1 : Number(body?.last_page ?? 1);

    return { rows, lastPage: Number.isFinite(lastPage) ? lastPage : 1 };
  };

  const first = await fetchPage(1);
  if (first.lastPage <= 1 || first.rows.length === 0) {
    return first.rows;
  }

  const pages: T[][] = [first.rows];
  // Mutable: a write landing mid-read can push last_page up, and the old
  // sequential loop would have followed it. Workers re-read it from every
  // response and extend the queue, so a row added while we read is not lost.
  const queue: number[] = [];
  let known = Math.min(first.lastPage, PAGE_CAP);
  for (let p = 2; p <= known; p++) {
    queue.push(p);
  }

  let cursor = 0;
  const worker = async () => {
    while (cursor < queue.length) {
      const page = queue[cursor++];
      const { rows, lastPage } = await fetchPage(page);
      pages[page - 1] = rows;
      const grown = Math.min(lastPage, PAGE_CAP);
      for (let p = known + 1; p <= grown; p++) {
        queue.push(p);
      }
      if (grown > known) {
        known = grown;
      }
    }
  };

  await Promise.all(
    Array.from({ length: Math.min(PAGE_CONCURRENCY, queue.length) }, () => worker()),
  );

  // A page that came back empty leaves a hole; flatMap over a sparse array
  // would skip it anyway, but being explicit costs nothing.
  const out: T[] = [];
  for (let i = 0; i < pages.length; i++) {
    if (pages[i]) {
      out.push(...pages[i]);
    }
  }

  return out;
}

export default api;
