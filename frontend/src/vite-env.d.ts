/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** Absolute API base URL for native builds; falls back to relative '/api' on web. */
  readonly VITE_API_URL?: string;
  /** 'token' for native (Bearer) builds; anything else uses cookie/SPA auth. */
  readonly VITE_AUTH_MODE?: string;
  /** DMS origin; when set, the login page shows “Login via DMS” during Vite dev. */
  readonly VITE_SSO_DMS_BASE_URL?: string;
  readonly VITE_SSO_DMS_LOGIN_LABEL?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
