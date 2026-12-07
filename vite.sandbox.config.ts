import { defineConfig } from 'vite';

/**
 * The code-mode sandbox runner (resources/sandbox/runner.ts), bundled for node into one file
 * with QuickJS's WebAssembly inlined. The deploy ships resources/, so the server runs it
 * without node_modules.
 */
export default defineConfig({
  publicDir: false,
  build: {
    ssr: 'resources/sandbox/runner.ts',
    outDir: 'resources/sandbox/dist',
    emptyOutDir: true,
    target: 'node24',
    minify: false,
    sourcemap: false,
    rollupOptions: {
      output: { format: 'es', entryFileNames: 'runner.mjs', inlineDynamicImports: true },
    },
  },
  ssr: { noExternal: true, target: 'node' },
});
