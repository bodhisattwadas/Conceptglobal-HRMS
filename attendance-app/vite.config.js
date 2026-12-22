import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  base: '/attendance-app/',
  plugins: [vue(), tailwindcss()],
  build: {
    outDir: '../public/attendance-app',
    emptyOutDir: true,
    sourcemap: false,
    rollupOptions: {
      output: {
        manualChunks: {
          zxing: ['@zxing/browser', '@zxing/library'],
          qrcode: ['qrcode'],
          vue: ['vue', 'vue-router'],
        },
      },
    },
  },
  server: {
    port: 5174,
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
});
