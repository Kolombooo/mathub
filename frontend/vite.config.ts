import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// The PHP app serves the built files from public/assets/newadmin/ (see src/routes/newadmin.php).
export default defineConfig({
  plugins: [react()],
  base: '/assets/newadmin/',
  build: {
    outDir: '../public/assets/newadmin',
    emptyOutDir: true,
    chunkSizeWarningLimit: 2000,
    rollupOptions: {
      output: {
        entryFileNames: 'app.js',
        chunkFileNames: 'chunk-[hash].js',
        assetFileNames: (info) => (info.names?.[0]?.endsWith('.css') ? 'app.css' : 'asset-[hash][extname]'),
        manualChunks: undefined,
      },
    },
  },
  server: {
    proxy: { '/newadmin/api': 'http://localhost:8000', '/media': 'http://localhost:8000', '/admin': 'http://localhost:8000' },
  },
});
