import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig(({ command }) => ({
  base: command === 'build' ? '/assets-app/' : '/',
  plugins: [react()],
  root: 'frontend',
  // CSP img-src allows only 'self' and blob:, so assets are files, never data: URIs.
  build: { outDir: '../public/assets-app', emptyOutDir: true, assetsInlineLimit: 0 },
  server: { proxy: { '/api': 'http://127.0.0.1:8080' } },
}));
