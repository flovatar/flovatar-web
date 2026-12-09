#!/usr/bin/env node
// Sanity check of a production asset build before it is published (docs/ASSETS-PIPELINE.md):
//  - every mix-manifest entry points at an existing file and its ?id= is that file's md5 (what Mix writes);
//  - every output declared in webpack.mix.js is in the manifest (a multi-compiler Mix build can write a manifest
//    with entries missing, and the pages then load unversioned or missing assets) or, for fx/ outputs, in storage/app/fx;
//  - bin/fx-assets.mjs ran (no public/fx left, no /fx/ manifest keys);
//  - with BUILD_PORTAL_PRIVY=1, public/js/portal-privy/manifest.json and its entry exist.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const errors = [];
const manifestFile = path.join(root, 'public/mix-manifest.json');
if (!fs.existsSync(manifestFile)) {
    console.error('check-assets: public/mix-manifest.json missing');
    process.exit(1);
}
const manifest = JSON.parse(fs.readFileSync(manifestFile, 'utf8'));

for (const [key, value] of Object.entries(manifest)) {
    if (key.startsWith('/fx/')) { errors.push(`manifest still lists ${key} (fx-assets did not run)`); continue; }
    const file = path.join(root, 'public', key);
    if (!fs.existsSync(file)) { errors.push(`manifest ${key}: file missing`); continue; }
    const id = (String(value).split('?id=')[1] || '').trim();
    const md5 = crypto.createHash('md5').update(fs.readFileSync(file)).digest('hex');
    if (!id) errors.push(`manifest ${key}: no ?id= (mix.version() not applied)`);
    else if (!md5.startsWith(id)) errors.push(`manifest ${key}: id ${id} != md5 ${md5}`);
}

// outputs declared in webpack.mix.js: mix.js|sass|postCss('<src>', '<dest>') on non-comment lines
const mixSrc = fs.readFileSync(path.join(root, 'webpack.mix.js'), 'utf8')
    .split('\n').filter((l) => !/^\s*\/\//.test(l)).join('\n');
const re = /mix\.(js|sass|postCss|css)\(\s*['"]([^'"]+)['"]\s*,\s*['"]([^'"]+)['"]/g;
let expected = 0;
for (let m; (m = re.exec(mixSrc));) {
    const [, kind, src, dest] = m;
    const ext = kind === 'js' ? '.js' : '.css';
    const out = dest.endsWith('/') ? dest + path.basename(src).replace(/\.[^.]+$/, ext) : dest;
    const key = '/' + out.replace(/^public\//, '').replace(/^\/+/, '');
    expected++;
    if (key.startsWith('/fx/')) {
        if (!fs.existsSync(path.join(root, 'storage/app', key))) errors.push(`fx output ${key}: not in storage/app/fx`);
    } else if (!(key in manifest)) {
        errors.push(`webpack.mix.js output ${key}: missing from mix-manifest.json`);
    }
}
if (expected === 0) errors.push('no mix outputs parsed from webpack.mix.js');
if (fs.existsSync(path.join(root, 'public/fx'))) errors.push('public/fx still exists (fx-assets did not run)');

if (process.env.BUILD_PORTAL_PRIVY === '1') {
    const pm = path.join(root, 'public/js/portal-privy/manifest.json');
    if (!fs.existsSync(pm)) errors.push('portal-privy: manifest.json missing');
    else {
        const p = JSON.parse(fs.readFileSync(pm, 'utf8'));
        if (!fs.existsSync(path.join(root, 'public/js/portal-privy', p.entry || 'index.js'))) errors.push('portal-privy: entry missing');
    }
}

if (errors.length) {
    errors.forEach((e) => console.error('check-assets: ' + e));
    process.exit(1);
}
console.log(`check-assets: ok (${Object.keys(manifest).length} manifest entries, ${expected} webpack.mix.js outputs)`);
