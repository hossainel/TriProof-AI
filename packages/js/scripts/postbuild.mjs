import { copyFileSync, existsSync, renameSync, rmSync } from 'node:fs';

if (!existsSync('dist-cjs/index.js')) throw new Error('CJS output missing.');
renameSync('dist-cjs/index.js', 'dist/index.cjs');
if (existsSync('dist-cjs/index.js.map')) renameSync('dist-cjs/index.js.map', 'dist/index.cjs.map');
if (existsSync('dist/index.d.ts')) copyFileSync('dist/index.d.ts', 'dist/index.d.cts');
rmSync('dist-cjs', { recursive: true, force: true });
