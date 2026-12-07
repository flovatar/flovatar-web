// node --test tests/js/no-bigint-pow.test.mjs — guard: Babel compiles `**` to Math.pow, which throws on BigInt
// ("Cannot convert a BigInt value to a number"). Node runs the source untranspiled, so unit tests cannot catch it:
// scan the BigInt-heavy sources instead (the EVM / Buy ĐUST modules that needed pow10() were removed in Dec 2026).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const files = ['resources/js/app/fub-v1.js'];

test('no ** in BigInt code (Babel → Math.pow throws on BigInt)', () => {
    for (const f of files) {
        const src = fs.readFileSync(path.join(root, f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
        assert.equal(/\S\s*\*\*\s*\S/.test(src), false, f + ' uses ** (use pow10)');
    }
});
