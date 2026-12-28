import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from 'tailwindcss';
import autoprefixer from 'autoprefixer';
import path from 'path';
import base from '../tailwind.config';

const here = __dirname;
export default defineConfig({
  root: here,
  plugins: [react()],
  define: { 'process.env.NODE_ENV': '"production"' },
  resolve: { alias: [
    { find: /^@\/lib\/api$/, replacement: path.resolve(here, 'api.ts') },
    { find: '@', replacement: path.resolve(here, '../src') },
  ] },
  css: { postcss: { plugins: [tailwindcss({ ...base, content: [path.resolve(here, '*.tsx'), path.resolve(here, '../src/**/*.{ts,tsx}')] }), autoprefixer()] } },
  build: {
    outDir: path.resolve(here, 'dist'), emptyOutDir: true, cssCodeSplit: false,
    lib: { entry: path.resolve(here, 'main.tsx'), formats: ['iife'], name: 'PickupTryout', fileName: () => 'app.js' },
    rollupOptions: { output: { assetFileNames: 'app.[ext]' } },
  },
});
