// Construit app/public/js/scenes/*.js : modules ES minifiés, Three.js allégé (tree-shaking), un morceau commun partagé.
// Usage : cd ui && npm ci && npm run build. Versions figées (package.json) et vérifiées par package-lock.json (sha512).
import { build } from 'esbuild';
import { readdirSync, rmSync, mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join } from 'node:path';

const out = '../app/public/js/scenes';
rmSync(out, { recursive: true, force: true }); mkdirSync(out, { recursive: true });
const entries = readdirSync('src/scenes').filter((f) => f.endsWith('.js') && !f.startsWith('_')).map((f) => join('src/scenes', f));
await build({
  entryPoints: entries, outdir: out, bundle: true, splitting: true, format: 'esm', minify: true, target: ['es2020', 'chrome90', 'safari15'],
  legalComments: 'none', chunkNames: 'chunk-[hash]', logLevel: 'info', banner: { js: '/* NVR — scènes 3D (Three.js r188, MIT). Source : ui/src/scenes. */' },
});
// Empreintes des fichiers produits (revue, détection d'une modification involontaire).
const sums = readdirSync(out).sort().map((f) => `${createHash('sha256').update(readFileSync(join(out, f))).digest('hex')}  ${f}`).join('\n') + '\n';
writeFileSync(join(out, 'SHA256SUMS'), sums);
console.log(sums);
