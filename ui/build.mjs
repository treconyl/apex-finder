// Four outputs into ../dist: the app (IIFE + one CSS), the popup helper, the CKEditor 5 plugin (IIFEs) and the Tiptap extension (ESM).
import { build } from 'vite';
import { svelte } from '@sveltejs/vite-plugin-svelte';
import { fileURLToPath } from 'node:url';
import { rmSync } from 'node:fs';

const root = fileURLToPath(new URL('.', import.meta.url));
const outDir = fileURLToPath(new URL('../dist', import.meta.url));
rmSync(outDir, { recursive: true, force: true });

const lib = (entry, fileName, formats, extra = {}) => build({
  root, configFile: false, logLevel: 'warn',
  plugins: [svelte()],
  build: {
    outDir, emptyOutDir: false, target: 'es2020', minify: true, cssCodeSplit: false,
    lib: { entry, name: 'ApexFinderBundle', formats, fileName: () => fileName, cssFileName: 'apexfinder' },
    ...extra,
  },
});

await lib('src/main.js', 'apexfinder.js', ['iife']);
await lib('src/integrations/popup-entry.js', 'apexfinder-popup.js', ['iife']);
await lib('src/integrations/ckeditor5.js', 'ckeditor5.js', ['iife']);
await lib('src/integrations/tiptap.js', 'tiptap.js', ['es'], { rollupOptions: { external: [/^@tiptap\//] } });
