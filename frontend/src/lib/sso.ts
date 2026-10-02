import axios from 'axios';

/** Injected by spa.blade.php when Laravel serves the SPA. */
declare global {
  interface Window {
    __PACKRS_SSO__?: {
      dmsBaseUrl?: string;
      loginLabel?: string;
    };
  }
}

export type SsoUiConfig = {
  enabled: boolean;
  dmsBaseUrl: string;
  loginLabel: string;
};

let cached: SsoUiConfig | null = null;
let inflight: Promise<SsoUiConfig> | null = null;

function fromViteEnv(): SsoUiConfig {
  const dmsBaseUrl = (import.meta.env.VITE_SSO_DMS_BASE_URL ?? '').trim();
  const loginLabel =
    (import.meta.env.VITE_SSO_DMS_LOGIN_LABEL ?? '').trim() || 'Login via DMS';

  return {
    enabled: dmsBaseUrl !== '',
    dmsBaseUrl,
    loginLabel,
  };
}

function fromWindowInject(): SsoUiConfig {
  const dmsBaseUrl = (window.__PACKRS_SSO__?.dmsBaseUrl ?? '').trim();
  const loginLabel =
    (window.__PACKRS_SSO__?.loginLabel ?? '').trim() || 'Login via DMS';

  return {
    enabled: dmsBaseUrl !== '',
    dmsBaseUrl,
    loginLabel,
  };
}

/**
 * Resolve SSO UI config.
 * 1. Blade inject (Laravel :8000 / production) — no API call.
 * 2. Else GET /sso/config (Vite :5173).
 * 3. Else VITE_* env fallbacks.
 */
export async function loadSsoConfig(): Promise<SsoUiConfig> {
  if (cached) return cached;
  if (inflight) return inflight;

  // Present whenever spa.blade.php ran — even if dmsBaseUrl is "".
  if (typeof window.__PACKRS_SSO__ !== 'undefined') {
    cached = fromWindowInject();
    return cached;
  }

  inflight = axios
    .get('/sso/config', { headers: { Accept: 'application/json' } })
    .then((res) => {
      const dmsBaseUrl = String(res.data?.dms_base_url ?? '').trim();
      const loginLabel =
        String(res.data?.login_label ?? '').trim() || 'Login via DMS';
      cached = {
        enabled: Boolean(res.data?.enabled) && dmsBaseUrl !== '',
        dmsBaseUrl,
        loginLabel,
      };
      return cached;
    })
    .catch(() => {
      cached = fromViteEnv();
      return cached;
    })
    .finally(() => {
      inflight = null;
    });

  return inflight;
}

/** Full-page navigation to Laravel; mint happens server-side. */
export function ssoLoginWithDmsUrl(): string {
  return '/sso/login-with-dms';
}
