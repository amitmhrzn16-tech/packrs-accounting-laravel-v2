import axios from 'axios';

// Sanctum SPA cookie mode. Axios reads the XSRF-TOKEN cookie set by
// GET /sanctum/csrf-cookie and sends it back as X-XSRF-TOKEN automatically.
const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
});

let csrfPrimed = false;

export async function ensureCsrf(): Promise<void> {
  if (csrfPrimed) return;
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true });
  csrfPrimed = true;
}

// Prime CSRF once before any mutating request.
api.interceptors.request.use(async (config) => {
  const method = (config.method ?? 'get').toLowerCase();
  if (method !== 'get' && method !== 'head') {
    await ensureCsrf();
  }
  return config;
});

// Global 401 handler — kick user back to login (unless already there).
api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      localStorage.removeItem('user');
      csrfPrimed = false;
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
