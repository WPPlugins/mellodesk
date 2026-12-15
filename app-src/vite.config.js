import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// One classic script + one stylesheet, so WordPress can enqueue them like any plugin asset.
// React comes from WordPress itself (scripts react, react-dom, react-jsx-runtime), not from this bundle.
export default defineConfig({
  plugins: [react()],
  base: './',
  define: { 'process.env.NODE_ENV': JSON.stringify('production') },
  build: {
    outDir: '../assets/app',
    emptyOutDir: true,
    cssCodeSplit: false,
    assetsInlineLimit: 0,
    sourcemap: false,
    lib: { entry: 'src/main.jsx', name: 'MelloApp', formats: ['iife'], fileName: () => 'app.js' },
    rollupOptions: {
      external: ['react', 'react-dom', 'react-dom/client', 'react/jsx-runtime'],
      output: {
        globals: { react: 'React', 'react-dom': 'ReactDOM', 'react-dom/client': 'ReactDOM', 'react/jsx-runtime': 'ReactJSXRuntime' },
        assetFileNames: (a) => (a.name && a.name.endsWith('.css') ? 'app.css' : 'fonts/[name][extname]'),
      },
    },
  },
});
