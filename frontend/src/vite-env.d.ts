/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** Absolute API base URL for native builds; falls back to relative '/api' on web. */
  readonly VITE_API_URL?: string;
  /** 'token' for native (Bearer) builds; anything else uses cookie/SPA auth. */
  readonly VITE_AUTH_MODE?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
