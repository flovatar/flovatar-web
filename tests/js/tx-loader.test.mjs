// Site v2 transaction loader (resources/js/tx-loader): state machine, legacy-event adapter, Flovatar choice.
import test from 'node:test';
import assert from 'node:assert/strict';
import { createController, isDeclined, friendly, errorText, explorer, shortId } from '../../resources/js/tx-loader/machine.mjs';
import { listen, publicApi } from '../../resources/js/tx-loader/adapter.mjs';
import { choose, idFromSrc, idFromPath, parsePicks, idNear, svgUrl } from '../../resources/js/tx-loader/flovatar.mjs';
import { COPY, LORE, RAIL, SR, copyKey } from '../../resources/js/tx-loader/copy.mjs';

/** Manual clock + timers so 20 s waits take no time. */
function clock() {
    let t = 1000, seq = 0;
    const jobs = new Map();
    const timers = {
        setTimeout: (f, ms) => { jobs.set(++seq, { at: t + ms, f }); return seq; },
        clearTimeout: (id) => { jobs.delete(id); },
        setInterval: (f, ms) => { jobs.set(++seq, { at: t + ms, f, every: ms }); return seq; },
        clearInterval: (id) => { jobs.delete(id); },
    };
    const tick = (ms) => {
        const end = t + ms;
        for (;;) {
            let next = null;
            for (const [id, j] of jobs) { if (j.at <= end && (!next || j.at < next.j.at)) { next = { id, j }; } }
            if (!next) { break; }
            t = next.j.at;
            if (next.j.every) { next.j.at += next.j.every; } else { jobs.delete(next.id); }
            next.j.f();
        }
        t = end;
    };
    return { timers, now: () => t, tick, pending: () => jobs.size };
}
function memory(init = {}) {
    const m = new Map(Object.entries(init));
    return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => { m.set(k, String(v)); }, map: m };
}
function make(o = {}) {
    const c = clock();
    const storage = o.storage || memory();
    const ctl = createController({ net: o.net || 'testnet', timers: c.timers, now: c.now, storage, cfg: o.cfg });
    const seen = [];
    ctl.subscribe((s) => seen.push(s));
    return { ctl, c, storage, seen, s: () => ctl.snapshot() };
}
const TX = 'a'.repeat(64), TX2 = 'b'.repeat(64);

test('happy path: sign → pending → finalized → executed → sealed → closes after ~4 s', () => {
    const { ctl, c, s } = make();
    assert.equal(ctl.state, 'idle');
    ctl.start({ kind: 'wallet', label: 'Buy' });
    assert.equal(ctl.state, 'sign');
    assert.equal(s().expanded, true, 'full screen while the wallet prompt is open');
    assert.equal(s().locked, true);
    assert.equal(s().kind, 'wallet');
    assert.equal(s().reached, 0);
    ctl.status(1, TX);
    assert.equal(ctl.state, 'pending'); assert.equal(s().txId, TX); assert.equal(s().reached, 1);
    assert.equal(s().expanded, false, 'sent: minimized by itself'); assert.equal(s().locked, false);
    ctl.status(2, TX); assert.equal(ctl.state, 'finalized'); assert.equal(s().reached, 2);
    ctl.status(3, TX); assert.equal(ctl.state, 'executed'); assert.equal(s().reached, 3);
    ctl.status(4, TX); assert.equal(ctl.state, 'sealed'); assert.equal(s().reached, 4);
    c.tick(3900); assert.equal(ctl.state, 'sealed');
    c.tick(200); assert.equal(ctl.state, 'idle', 'auto-dismiss');
    assert.equal(c.pending(), 0, 'no timers left when idle');
});

test('statuses never step backwards and duplicates are ignored', () => {
    const { ctl, seen } = make();
    ctl.start();
    ctl.status(3, TX);
    assert.equal(ctl.state, 'executed');
    const serial = ctl.snapshot().serial;
    ctl.status(1, TX); ctl.status(2, TX); ctl.status(3, TX); ctl.status(0, TX);
    assert.equal(ctl.state, 'executed');
    assert.equal(ctl.snapshot().serial, serial, 'no re-entry (animations must not replay)');
    assert.ok(seen.length > 0);
});

test('status 0 / unknown counts as submitted; statuses can be skipped (only "sealed" reported)', () => {
    const { ctl } = make();
    ctl.start({ kind: 'passkey' });
    assert.equal(ctl.snapshot().kind, 'passkey');
    ctl.status(0, TX); assert.equal(ctl.state, 'pending');
    ctl.status(4, TX); assert.equal(ctl.state, 'sealed');
    assert.equal(ctl.snapshot().prev, 'pending');
});

test('FCL status object: a sealed transaction with an error is a failure, never "Sealed"', () => {
    const { ctl, s } = make();
    ctl.start();
    ctl.status({ status: 2, statusCode: 0, errorMessage: '' }, TX);
    assert.equal(ctl.state, 'finalized');
    ctl.status({ status: 4, statusCode: 1, errorMessage: '[Error Code: 1101] cadence runtime error: panic: Not enough ĐUST' }, TX);
    assert.equal(ctl.state, 'error');
    assert.equal(s().declined, false);
    assert.equal(s().reached, 2, 'the rail keeps what was really reached');
    assert.match(s().message, /Not enough ĐUST/);
    ctl.status({ status: 4, statusCode: 0 }, TX);
    assert.equal(ctl.state, 'error', 'late duplicate cannot turn it green');
    const b = make();
    b.ctl.start(); b.ctl.status({ status: 4, statusCode: 0, errorMessage: '' }, TX);
    assert.equal(b.ctl.state, 'sealed');
    const e = make();
    e.ctl.start(); e.ctl.status(1, TX); e.ctl.status(5, TX);
    assert.equal(e.ctl.state, 'error'); assert.match(e.s().message, /expired/);
});

test('error stays until closed; retry only when a callback exists', () => {
    const { ctl, c, s } = make();
    ctl.start(); ctl.status(1, TX);
    ctl.error('boom');
    assert.equal(ctl.state, 'error'); assert.equal(s().hasRetry, false);
    c.tick(600000); assert.equal(ctl.state, 'error', 'no auto-dismiss on failure');
    ctl.close(); assert.equal(ctl.state, 'idle');

    let again = 0;
    ctl.start({ retry: () => { again++; } });
    ctl.error(new Error('nope'));
    assert.equal(s().hasRetry, true); assert.equal(s().message, 'nope');
    ctl.retry();
    assert.equal(again, 1); assert.equal(ctl.state, 'idle');

    ctl.start(); ctl.error('x', { retry: () => { again++; } });
    assert.equal(s().hasRetry, true);
    ctl.close();
    ctl.error('later, unrelated');
    assert.equal(s().hasRetry, false, 'a retry never leaks into the next failure');
});

test('declined: only before submission, soft, explicit declined() works', () => {
    const { ctl, s } = make();
    ctl.start(); ctl.error('Declined: User rejected the request');
    assert.equal(s().declined, true); assert.equal(copyKey(s()), 'declined');
    ctl.error('Something else');                // the page reports the same failure again with other words
    assert.equal(s().declined, true, 'stays a cancellation');
    ctl.close();
    ctl.start(); ctl.status(1, TX); ctl.error('listing was cancelled by the seller');
    assert.equal(s().declined, false, 'after submission it is a real failure');
    ctl.close();
    ctl.start(); ctl.declined();
    assert.equal(ctl.state, 'error'); assert.equal(s().declined, true);
    ctl.close();
    ctl.start(); ctl.error('Declined', { declined: false });
    assert.equal(s().declined, false);
    assert.equal(isDeclined('The passkey prompt was cancelled or timed out. Nothing was signed.'), true);
    assert.equal(isDeclined('Declined: Externally Halted'), true);
    assert.equal(isDeclined('cadence runtime error'), false);
});

test('an error with nothing running is a plain notice (no red alarm, no rail)', () => {
    const { ctl, s } = make();
    ctl.error('ĐUST marketplace features are not available for Dapper wallets.');
    assert.equal(ctl.state, 'error'); assert.equal(s().notice, true); assert.equal(s().declined, false);
    assert.equal(copyKey(s()), 'notice');
    assert.equal(friendly(s().message), 'ĐUST marketplace features are not available for Dapper wallets.');
});

test('same failure reported twice (shared helper, then the page) is one entry; the later text wins', () => {
    const { ctl, s } = make();
    ctl.start(); ctl.status(1, TX);
    ctl.error('raw'); const serial = s().serial;
    ctl.error('Nicer words');
    assert.equal(s().serial, serial); assert.equal(s().message, 'Nicer words');
    ctl.error('');
    assert.equal(s().message, 'Nicer words', 'an empty second report keeps the text');
});

test('long wait: lore rotates after 20 s from submission, across status changes; sign hint after 25 s', () => {
    const { ctl, c, s } = make();
    ctl.start();
    c.tick(24000); assert.equal(s().long, false);
    c.tick(1500); assert.equal(s().long, true, '"no popup?" hint');
    ctl.status(1, TX);
    assert.equal(s().long, false);
    c.tick(15000); ctl.status(2, TX);
    c.tick(4000); assert.equal(s().long, false);
    c.tick(1500); assert.equal(s().long, true, '20 s counted from submission, not from the last status');
    assert.equal(s().lore, 0);
    c.tick(5200); assert.equal(s().lore, 1);
    ctl.status(3, TX);
    assert.equal(s().long, true, 'stays long across statuses'); assert.equal(s().lore, 1);
    c.tick(5200); assert.equal(s().lore, 2);
    ctl.status(4, TX);
    assert.equal(s().long, false);
    c.tick(5000); assert.equal(ctl.state, 'idle'); assert.equal(c.pending(), 0);
    // passkey / work prompts have no popup to lose
    ctl.start({ kind: 'passkey' }); c.tick(60000); assert.equal(s().long, false);
});

test('full screen only when needed; nothing remembered between transactions (Luca 3 Dec 2026)', () => {
    const { ctl, c, s } = make();
    ctl.expand(); assert.equal(s().expanded, false, 'nothing to expand while idle');
    // wallet prompt: overlay guards the page, minimize is locked until the "no popup?" hint
    ctl.start();
    assert.equal(s().expanded, true); assert.equal(s().locked, true);
    ctl.minimize(); assert.equal(s().expanded, true, 'locked during the prompt');
    c.tick(25000); assert.equal(s().locked, false, 'unlocked with the hint');
    ctl.minimize(); assert.equal(s().expanded, false);
    ctl.status(1, TX); assert.equal(s().expanded, false);
    ctl.status(4, TX); c.tick(5000); assert.equal(ctl.state, 'idle');
    // the visitor opens the overlay on purpose: it stays for this transaction, but the next one starts as usual
    ctl.start(); ctl.status(1, TX2); assert.equal(s().expanded, false, 'auto overlay closes once sent');
    ctl.expand(); assert.equal(s().expanded, true);
    ctl.status(2, TX2); assert.equal(s().expanded, true, 'chosen overlay survives status changes');
    ctl.minimize(); assert.equal(s().expanded, false);
    ctl.expand(); ctl.close();
    ctl.start({ kind: 'work' }); assert.equal(s().expanded, false, 'plain work never takes the screen');
    ctl.close();
    ctl.start(); assert.equal(s().expanded, true); ctl.declined();
    assert.equal(ctl.state, 'error'); assert.equal(s().expanded, false, 'a cancel goes back to the toast');
    ctl.close();
    // passkey prompt: same guard; the page's own "Continue with passkey" tap can always take the screen
    ctl.start({ kind: 'passkey' }); assert.equal(s().locked, true);
    ctl.minimize({ force: true }); assert.equal(s().expanded, false);
    ctl.close(); ctl.destroy();
});

test('dismiss while waiting hides the toast; success stays hidden, failure comes back', () => {
    const { ctl, c, s } = make();
    ctl.start(); ctl.status(1, TX); ctl.dismiss();
    assert.equal(s().dismissed, true); assert.equal(ctl.state, 'pending');
    ctl.status(2, TX); assert.equal(s().dismissed, true);
    ctl.status(4, TX); assert.equal(s().dismissed, true);
    c.tick(4100); assert.equal(ctl.state, 'idle');
    ctl.start(); assert.equal(s().dismissed, false);
    ctl.status(1, TX2); ctl.dismiss(); ctl.error('failed');
    assert.equal(s().dismissed, false);
    ctl.dismiss(); assert.equal(ctl.state, 'idle', 'dismissing a result closes it');
});

test('a second transaction takes the screen; the older one cannot touch it', () => {
    const { ctl, s } = make();
    ctl.start(); ctl.status(1, TX);
    ctl.start();                                   // second click while the first is in flight
    assert.equal(ctl.state, 'sign'); assert.equal(s().txId, '');
    ctl.status(2, TX); assert.equal(ctl.state, 'sign', 'older tx ignored');
    ctl.completed(); assert.equal(ctl.state, 'sign', 'loading-completed of the older tx does not close the new prompt');
    ctl.status(4, TX);
    ctl.completed(); assert.equal(ctl.state, 'sign', 'still ignored right after the older one sealed');
    ctl.status(1, TX2); assert.equal(ctl.state, 'pending'); assert.equal(s().txId, TX2);
    ctl.status(4, TX2); assert.equal(ctl.state, 'sealed');
});

test('a status for a transaction nobody announced opens the loader at that step', () => {
    const { ctl, s } = make();
    ctl.status(1, TX);
    assert.equal(ctl.state, 'pending'); assert.equal(s().txId, TX); assert.equal(s().expanded, false);
    ctl.status(4, TX); assert.equal(ctl.state, 'sealed');
    ctl.status(4, TX); ctl.status(3, TX);
    assert.equal(ctl.state, 'sealed');
    ctl.close();
    ctl.status(2, TX); assert.equal(ctl.state, 'idle', 'late duplicate must not reopen a closed loader');
    ctl.status(4, TX2); assert.equal(ctl.state, 'idle', 'sealed before anyone saw it: nothing to show');
    const r = make();
    r.ctl.start(); r.ctl.status(1, TX); r.ctl.status(4, TX);
    r.ctl.status(1, TX2);
    assert.equal(r.ctl.state, 'pending', 'next transaction right after a sealed one'); assert.equal(r.s().txId, TX2);
    assert.notEqual(r.s().run, 1);
});

test('adapter: the site events drive every state without edits in the bundles', () => {
    const { ctl, c, s } = make();
    const target = new EventTarget();
    let passkey = false;
    listen(ctl, target, { isPasskey: () => passkey });
    const fire = (name, detail) => target.dispatchEvent(Object.assign(new Event(name), { detail }));

    fire('loading-start');
    assert.equal(ctl.state, 'sign'); assert.equal(s().kind, 'wallet');
    fire('waiting-seal');
    assert.equal(ctl.state, 'pending'); assert.equal(s().txId, '');
    fire('executing-transaction', { txId: TX });
    assert.equal(s().txId, TX);
    fire('tx-status', { status: 3, txId: TX });
    assert.equal(ctl.state, 'executed');
    fire('loading-completed');
    assert.equal(ctl.state, 'sealed');
    fire('loading-completed'); fire('waiting-seal');
    assert.equal(ctl.state, 'sealed', 'repeats change nothing');
    c.tick(4100); assert.equal(ctl.state, 'idle');
    fire('waiting-seal'); fire('executing-transaction', { txId: TX });
    assert.equal(ctl.state, 'idle', 'late events of a finished transaction do not reopen it');

    // passkey session: sponsored transaction, no wallet popup
    passkey = true;
    fire('loading-start');
    assert.equal(s().kind, 'passkey'); assert.equal(copyKey(s()), 'sign_passkey');
    // a start that never submits anything (login signature, storage top-up) closes quietly: no "Sealed"
    fire('loading-completed');
    assert.equal(ctl.state, 'idle');
    passkey = false;
    fire('loading-start', { kind: 'work', label: 'Storage top-up' });
    assert.equal(s().kind, 'work'); assert.equal(s().label, 'Storage top-up');
    fire('loading-completed'); assert.equal(ctl.state, 'idle');

    // failure with an Error object (actions.js passes the caught error as is)
    c.tick(60000);
    fire('loading-start'); fire('transaction-error', { message: new Error('User rejected signature') });
    assert.equal(ctl.state, 'error'); assert.equal(s().declined, true);
    ctl.close();
    fire('loading-start'); fire('waiting-seal'); fire('transaction-error', { message: 'cadence runtime error: panic: Sold out' });
    assert.equal(ctl.state, 'error'); assert.equal(s().declined, false); assert.equal(friendly(s().message), 'Sold out');
    ctl.close();
    // pack opening fires waiting-seal only after the seal, then loading-completed at once
    c.tick(60000);
    fire('loading-start'); fire('waiting-seal'); fire('loading-completed');
    assert.equal(ctl.state, 'sealed');
    // the page needs a tap ("Continue with passkey"): the overlay steps aside, even during the prompt
    ctl.close(); c.tick(60000);
    fire('loading-start'); ctl.expand(); fire('passkey-confirm');
    assert.equal(s().expanded, false);
    // a broken event never throws into the page
    fire('transaction-error', null); fire('tx-status', undefined);
});

test('shared helper (flow/fcl-tx.js) and page events together: one run, one result', () => {
    const { ctl, s } = make();
    const target = new EventTarget();
    listen(ctl, target, {});
    const fire = (name, detail) => target.dispatchEvent(Object.assign(new Event(name), { detail }));
    const api = publicApi(ctl);
    fire('loading-start');                              // the page
    assert.equal(api.state, 'sign');
    const run = s().run;
    api.status(1, TX);                                  // helper: submitted
    fire('waiting-seal');                               // the page
    api.status({ status: 2 }, TX); api.status({ status: 3 }, TX);
    api.status({ status: 4, statusCode: 0 }, TX);       // helper sees the seal first
    assert.equal(api.state, 'sealed');
    const serial = s().serial;
    fire('waiting-seal'); fire('loading-completed');    // the page catches up
    assert.equal(s().serial, serial); assert.equal(s().run, run);
    // the other order: the page first, the helper's duplicate later
    ctl.close();
    fire('loading-start'); api.status(1, TX2); fire('loading-completed');
    assert.equal(api.state, 'sealed');
    api.status({ status: 4, statusCode: 0 }, TX2);
    assert.equal(api.state, 'sealed');
    ctl.close();
    api.status({ status: 4 }, TX2);
    assert.equal(api.state, 'idle');
    // public API shape
    for (const k of ['start', 'status', 'success', 'error', 'declined', 'done']) { assert.equal(typeof api[k], 'function', k); }
    api.start({ kind: 'work' }); assert.equal(api.kind, 'work'); api.done(); assert.equal(api.state, 'idle');
    api.start(); api.success('Pack opened'); assert.equal(s().note, 'Pack opened');
});

test('copy: every state has words, ĐUST spelling, no percentages', () => {
    for (const k of ['sign_wallet', 'sign_passkey', 'sign_work', 'pending', 'finalized', 'executed', 'sealed', 'error', 'declined', 'notice']) {
        assert.ok(COPY[k] && COPY[k].t, k);
        assert.ok(SR[k], 'screen reader line: ' + k);
        assert.ok(k in RAIL, 'rail: ' + k);
    }
    const all = JSON.stringify([COPY, LORE, RAIL, SR]);
    assert.doesNotMatch(all, /\d\s?%/);
    assert.doesNotMatch(all, /\bDUST\b|Ð/);
    assert.equal(LORE.length >= 5, true);
});

test('helpers: explorer link per network, short id, error text, friendly lines', () => {
    assert.equal(explorer(TX, 'testnet'), 'https://testnet.flowscan.io/tx/' + TX);
    assert.equal(explorer(TX, 'mainnet'), 'https://flowscan.io/tx/' + TX);
    assert.equal(shortId(TX), 'aaaaaa…aaaa');
    assert.equal(errorText(new Error('x')), 'x');
    assert.equal(errorText({ errorMessage: 'y' }), 'y');
    assert.equal(errorText({ response: { data: { error: 'z' } } }), 'z');
    assert.equal(errorText(null), ''); assert.equal(errorText({}), '');
    assert.equal(friendly('[Error Code: 1101] error caused by: 1 error occurred:\n\t* transaction execute failed: [Error Code: 1101] cadence runtime error: Execution failed:\nerror: pre-condition failed: The listing is no longer available\n  --> 921ea449dffec68a.Marketplace:10'), 'The listing is no longer available');
    assert.equal(friendly('[Error Code: 1009] error caused by: stuff ' + 'x'.repeat(300)), '');
    assert.equal(friendly('The swap could not be quoted. Please try again.'), 'The swap could not be quoted. Please try again.');
    const { ctl } = make({ net: 'mainnet' });
    assert.equal(ctl.snapshot().net, 'mainnet');
});

test('which Flovatar rides: named → acted on → item page → own → community pick (rotating)', () => {
    assert.equal(idFromSrc('/api/image/123'), 123);
    assert.equal(idFromSrc('https://flovatar.com/api/image/nobg/4927?v=2'), 4927);
    assert.equal(idFromSrc('/api/image/template/458'), null);
    assert.equal(idFromSrc('/api/image/flobot/12'), null);
    assert.equal(idFromSrc('https://images.flovatar.com/flovatar/png/638-nobg.png'), 638);
    assert.equal(idFromPath('/flovatars/77/0x27407eda8e2bb47c'), 77);
    assert.equal(idFromPath('/flovatars/77'), 77);
    assert.equal(idFromPath('/flobots/77'), null);
    assert.deepEqual(parsePicks('3980, 629,x,0,,4927'), [3980, 629, 4927]);
    assert.equal(svgUrl(5), '/api/image/nobg/5');
    const picks = [10, 20, 30];
    assert.deepEqual(choose({ explicit: 9, clicked: 8, pathId: 7, mine: 6, picks }), { id: 9, url: '/api/image/nobg/9', source: 'explicit' });
    assert.equal(choose({ clicked: 8, pathId: 7, mine: 6, picks }).source, 'clicked');
    assert.equal(choose({ pathId: 7, mine: 6, picks }).id, 7);
    assert.equal(choose({ mine: 6, picks }).source, 'mine');
    assert.equal(choose({ picks, turn: 0 }).id, 10);
    assert.equal(choose({ picks, turn: 4 }).id, 20);
    assert.equal(choose({ picks: [], turn: 4 }), null);
    assert.equal(choose({ explicit: '/images/x.svg', picks }).url, '/images/x.svg');
    // the picture next to the pressed control: one Flovatar = that one; a list of several = nobody
    const img = (src) => ({ getAttribute: () => src });
    const node = (imgs, parent) => ({ querySelectorAll: () => imgs, parentElement: parent || null });
    const list = node([img('/api/image/1'), img('/api/image/2')]);
    const card = node([img('/api/image/2'), img('/images/icon.svg')], list);
    const button = node([], card);
    assert.equal(idNear(button), 2);
    assert.equal(idNear(node([], list)), null);
    assert.equal(idNear(node([], node([img('/api/image/template/3')]))), null);
});
