import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

/** The real HR pages on made-up figures, as one small site. For showing, never deployed. */
export default defineConfig({
  root: __dirname,
  base: './',
  plugins: [react()],
  resolve: { alias: { '@': path.resolve(__dirname, '../src') } },
  build: {
    outDir: path.resolve(__dirname, '../dist-preview'),
    emptyOutDir: true,
    rollupOptions: { output: { inlineDynamicImports: true, entryFileNames: 'app.js', assetFileNames: 'app[extname]' } },
  },
});
