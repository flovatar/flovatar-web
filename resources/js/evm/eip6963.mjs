/**
 * EVM wallet discovery (EIP-6963), 2026-11.
 *
 * Several extensions (MetaMask, Flow Wallet, Rabby...) all fight over `window.ethereum`; Flow Wallet usually wins and
 * answers with its own EVM account ("Panda EVM" EOA), which is NOT the user's Cadence-Owned Account (COA) where bridged
 * items land. EIP-6963 lets every wallet announce itself so the user can pick one explicitly.
 *
 * discoverProviders(timeoutMs) -> [{info: {uuid, name, icon, rdns}, provider}], falls back to window.ethereum.
 */
export function discoverProviders(timeoutMs = 400, win = (typeof window !== 'undefined' ? window : null)) {
    return new Promise((resolve) => {
        if (!win) { resolve([]); return; }
        const found = new Map();
        const onAnnounce = (e) => {
            const d = e && e.detail;
            if (d && d.provider && d.info && d.info.uuid && !found.has(d.info.uuid)) { found.set(d.info.uuid, {info: d.info, provider: d.provider}); }
        };
        win.addEventListener('eip6963:announceProvider', onAnnounce);
        try { win.dispatchEvent(new Event('eip6963:requestProvider')); } catch (e) { /* old browsers */ }
        setTimeout(() => {
            win.removeEventListener('eip6963:announceProvider', onAnnounce);
            const list = sortProviders([...found.values()]);
            if (list.length === 0 && win.ethereum) {
                const legacyName = win.ethereum.isMetaMask && !win.ethereum.isFlowWallet ? 'MetaMask' : 'Browser wallet';
                list.push({info: {uuid: 'legacy', name: legacyName, icon: '', rdns: 'legacy'}, provider: win.ethereum});
            }
            resolve(list);
        }, timeoutMs);
    });
}

/** MetaMask first (it's what EVM users mean by "my EVM wallet"), Flow Wallet last (its EVM account is not the COA). */
export function sortProviders(list) {
    const rank = (p) => {
        const r = ((p.info && p.info.rdns) || '').toLowerCase();
        const n = ((p.info && p.info.name) || '').toLowerCase();
        if (r === 'io.metamask' || r.startsWith('io.metamask')) { return 0; }
        if (r.includes('flow') || n.includes('flow')) { return 2; }
        return 1;
    };
    return [...list].sort((a, b) => rank(a) - rank(b) || String(a.info.name).localeCompare(String(b.info.name)));
}

export function isFlowWalletProvider(p) {
    const r = ((p && p.info && p.info.rdns) || '').toLowerCase();
    const n = ((p && p.info && p.info.name) || '').toLowerCase();
    return r.includes('flow') || n.includes('flow');
}
