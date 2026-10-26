import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
  },
  build: {
    // Explicit, so nobody flips it on for a debugging session and ships the
    // full TypeScript source (comments included) to every visitor. Vite's
    // default is already false; this pins it.
    sourcemap: false,
  },
});
