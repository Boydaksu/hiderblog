import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..', '..');
const entry = path.join(root, 'tools/editor-build/entry.js');
const outfile = path.join(root, 'public/assets/editor-tiptap.js');

await build({
  entryPoints: [entry],
  outfile,
  bundle: true,
  format: 'iife',
  platform: 'browser',
  target: ['es2020'],
  minify: true,
  legalComments: 'none',
  charset: 'utf8',
});

const raw = fs.readFileSync(outfile);
const gzip = zlib.gzipSync(raw, { level: 9 });
console.log(
  `[EDITOR_BUILD] Built ${path.relative(root, outfile)} (${raw.length} bytes, ${gzip.length} bytes gzip)`,
);
