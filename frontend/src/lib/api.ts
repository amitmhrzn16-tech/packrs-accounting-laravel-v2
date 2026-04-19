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

export default api;
