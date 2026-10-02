import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

// `--mode mobile` (used by `npm run build:mobile`) produces a self-contained
// SPA bundle in `dist/` that Capacitor copies into the native Android app.
// Every other mode keeps the Laravel-integrated build: hashed assets + a
// manifest emitted into ../public/build and injected by the @vite blade
// directive. The two must not be conflated — the Laravel build has no usable
// standalone index.html, and the mobile build must not touch public/build.
/** Where `npm run dev` proxies API calls. Override with VITE_API_PROXY. */
const apiProxyTarget = process.env.VITE_API_PROXY || 'http://localhost:8000';

export default defineConfig(({ mode }) => {
  const isMobile = mode === 'mobile';

  return {
    plugins: [react()],
    // Capacitor serves the bundle from the WebView root, so relative asset
    // paths keep it self-contained regardless of host/scheme.
    base: isMobile ? './' : '/',
    resolve: {
      alias: {
        '@': path.resolve(__dirname, './src'),
      },
    },
    build: isMobile
      ? {
          outDir: path.resolve(__dirname, 'dist'),
          emptyOutDir: true,
        }
      : {
          outDir: path.resolve(__dirname, '../public/build'),
          emptyOutDir: true,
          manifest: true,
          rollupOptions: {
            input: path.resolve(__dirname, 'index.html'),
          },
        },
    server: {
      port: Number(process.env.VITE_DEV_PORT) || 5173,
      proxy: {
        // Overridable because this machine also runs the vendor shop app, which
        // takes :8000 by default. Hardcoding the target means whichever Laravel
        // started first wins the proxy — and the frontend silently talks to the
        // wrong backend rather than failing.
        '/api': {
          target: apiProxyTarget,
          changeOrigin: true,
        },
        '/storage': {
          target: apiProxyTarget,
          changeOrigin: true,
        },
        '/sanctum': {
          target: apiProxyTarget,
          changeOrigin: true,
        },
        // SSO browser routes hit Laravel (login-with-dms, login, config).
        '/sso': {
          target: apiProxyTarget,
          changeOrigin: true,
        },
      },
    },
  };
});
