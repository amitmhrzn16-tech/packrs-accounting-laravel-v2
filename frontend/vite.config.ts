import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

// `--mode mobile` (used by `npm run build:mobile`) produces a self-contained
// SPA bundle in `dist/` that Capacitor copies into the native Android app.
// Every other mode keeps the Laravel-integrated build: hashed assets + a
// manifest emitted into ../public/build and injected by the @vite blade
// directive. The two must not be conflated — the Laravel build has no usable
// standalone index.html, and the mobile build must not touch public/build.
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
      port: 5173,
      proxy: {
        '/api': {
          target: 'http://localhost:8000',
          changeOrigin: true,
        },
        '/storage': {
          target: 'http://localhost:8000',
          changeOrigin: true,
        },
        '/sanctum': {
          target: 'http://localhost:8000',
          changeOrigin: true,
        },
      },
    },
  };
});
