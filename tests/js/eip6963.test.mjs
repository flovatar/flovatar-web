import test from 'node:test';
import assert from 'node:assert/strict';
import {discoverProviders, sortProviders, isFlowWalletProvider} from '../../resources/js/evm/eip6963.mjs';

function fakeWin(announcers, legacy) {
    const ls = {};
    return {
        ethereum: legacy,
        addEventListener: (n, f) => { (ls[n] = ls[n] || []).push(f); },
        removeEventListener: (n, f) => { ls[n] = (ls[n] || []).filter((x) => x !== f); },
        dispatchEvent: (e) => { if (e.type === 'eip6963:requestProvider') { for (const a of announcers) { (ls['eip6963:announceProvider'] || []).forEach((f) => f({detail: a})); } } return true; },
    };
}
global.Event = global.Event || class { constructor(t) { this.type = t; } };

const flow = {info: {uuid: 'f', name: 'Flow Wallet', icon: '', rdns: 'com.flowfoundation.wallet'}, provider: {id: 'flow'}};
const mm = {info: {uuid: 'm', name: 'MetaMask', icon: '', rdns: 'io.metamask'}, provider: {id: 'mm'}};
const rabby = {info: {uuid: 'r', name: 'Rabby Wallet', icon: '', rdns: 'io.rabby'}, provider: {id: 'rabby'}};

test('MetaMask first, Flow Wallet last', () => {
    assert.deepEqual(sortProviders([flow, rabby, mm]).map((p) => p.info.uuid), ['m', 'r', 'f']);
});
test('discovers announced wallets (deduped) instead of window.ethereum', async () => {
    const list = await discoverProviders(10, fakeWin([flow, mm, mm], {id: 'hijacked'}));
    assert.deepEqual(list.map((p) => p.provider.id), ['mm', 'flow']);
});
test('falls back to window.ethereum when nothing announces', async () => {
    const list = await discoverProviders(10, fakeWin([], {isMetaMask: true}));
    assert.equal(list.length, 1); assert.equal(list[0].info.name, 'MetaMask');
});
test('no wallet at all', async () => { assert.deepEqual(await discoverProviders(10, fakeWin([], undefined)), []); });
test('flow wallet detection', () => { assert.equal(isFlowWalletProvider(flow), true); assert.equal(isFlowWalletProvider(mm), false); });
