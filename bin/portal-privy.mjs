#!/usr/bin/env node
// Builds the Portal's Face ID account script (docs/PORTAL.md): resources/portal-privy (its own package: Privy + React,
// kept out of the site's dependencies) -> public/js/portal-privy/{index.js, c/*, manifest.json}.
//
// Not part of `npm run production`: only a site that serves the Portal with PORTAL_PRIVY_APP_ID runs it, from its deploy
// script (`npm run portal:privy`). Fast when nothing changed: dependencies are installed only when the lockfile
// changed, and the build is skipped when sources and output are unchanged. `--force` rebuilds anyway.
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const pkg = path.join(root, 'resources/portal-privy');
const out = path.join(root, 'public/js/portal-privy');
const force = process.argv.includes('--force');
const sha = (...parts) => { const h = createHash('sha256'); parts.forEach((p) => h.update(p)); return h.digest('hex'); };
const read = (file) => fs.readFileSync(path.join(pkg, file));
const walk = (dir) => fs.readdirSync(dir, {withFileTypes: true}).flatMap((e) => (e.isDirectory() ? walk(path.join(dir, e.name)) : [path.join(dir, e.name)])).sort();

const lock = sha(read('package-lock.json'));
const source = sha(lock, read('package.json'), read('vite.config.mjs'), ...walk(path.join(pkg, 'src')).map((f) => fs.readFileSync(f)));
const manifestFile = path.join(out, 'manifest.json');
let manifest = null;
try { manifest = JSON.parse(fs.readFileSync(manifestFile, 'utf8')); } catch (e) { manifest = null; }
if (!force && manifest && manifest.source === source && fs.existsSync(path.join(out, manifest.entry || 'index.js'))) {
    console.log('portal-privy: up to date (' + manifest.id + ')');
    process.exit(0);
}

const run = (cmd, args) => execFileSync(cmd, args, {cwd: pkg, stdio: ['ignore', 'inherit', 'inherit'], env: {...process.env, PORTAL_PRIVY_OUT: out}});
const stamp = path.join(pkg, 'node_modules/.portal-privy-lock');
let installed = '';
try { installed = fs.readFileSync(stamp, 'utf8').trim(); } catch (e) { installed = ''; }
if (installed !== lock) {
    console.log('portal-privy: installing dependencies');
    run('npm', ['ci', '--no-audit', '--no-fund']);
    fs.writeFileSync(stamp, lock + '\n');
}
console.log('portal-privy: building');
run('npm', ['run', 'build', '--silent']);

const entry = 'index.js';
const bytes = fs.readFileSync(path.join(out, entry));
manifest = {entry, id: sha(bytes).slice(0, 16), source, files: walk(out).length, bytes: bytes.length};
fs.writeFileSync(manifestFile, JSON.stringify(manifest, null, 2) + '\n');
console.log('portal-privy: built ' + entry + ' (' + Math.round(bytes.length / 1024) + ' KB, id ' + manifest.id + ', ' + manifest.files + ' files)');
