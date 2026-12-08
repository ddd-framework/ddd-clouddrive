#!/usr/bin/env node
// Gathers the stylesheets the build wrote per entry (the CSS modules of `src`, e.g. `dist/canvas/index.css`) into the
// package's one stylesheet `dist/styles.css` (export `@mgamadeus/ddd-clouddrive/styles.css`), which a host imports
// once. No Tailwind: plain CSS with the package's `--clouddrive-*` roles.
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const distDir = join(dirname(fileURLToPath(import.meta.url)), '..', 'dist');
const stylesheetPaths = readdirSync(distDir, { recursive: true })
  .map(String)
  .filter(path => path.endsWith('.css') && path !== 'styles.css')
  .sort();
const stylesheet = stylesheetPaths
  .map(path => readFileSync(join(distDir, path), 'utf-8').replace(/\/\*# sourceMappingURL=.*?\*\/\s*$/s, '').trimEnd())
  .join('\n\n');
writeFileSync(join(distDir, 'styles.css'), `${stylesheet}\n`);
console.log(`copy-styles: dist/styles.css from ${stylesheetPaths.join(', ') || 'nothing'}`);
