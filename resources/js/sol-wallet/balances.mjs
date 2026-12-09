/**
 * Balances of a Solana wallet for the account menu and the /wallet page (docs/SOLANA-SITE.md §Wallet page): SOL, the
 * site's ĐUST mint(s) and every other SPL / Token-2022 token, read through the site's JSON-RPC proxy (POST /sol/rpc) —
 * never a public RPC from the browser. Pure helpers + an injectable fetch: tests/js/sol-wallet-kit.test.mjs.
 *
 * Amounts stay exact: raw integer strings / BigInt, formatted by string arithmetic (no float rounding, no `**` on
 * BigInt: Babel turns it into Math.pow, which throws).
 */
export const LAMPORTS_PER_SOL = 1000000000n;
export const TOKEN_PROGRAM = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';
export const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';

/** 10^n as BigInt (loop, no `**`). */
export function pow10(n) {
    let v = 1n;
    for (let i = 0; i < n; i++) { v *= 10n; }
    return v;
}

/** raw integer (string | number | BigInt) with `decimals` → "1,234.5678" with at most `maxFrac` fraction digits (cut, not rounded). */
export function formatUnits(raw, decimals, {maxFrac = 4, group = true} = {}) {
    let v;
    try { v = BigInt(String(raw === undefined || raw === null || raw === '' ? '0' : raw)); } catch (e) { return '0'; }
    const neg = v < 0n;
    if (neg) { v = -v; }
    const d = Math.max(0, Number(decimals) || 0);
    const base = pow10(d);
    const whole = v / base;
    let frac = d ? (v % base).toString().padStart(d, '0') : '';
    frac = frac.slice(0, Math.max(0, maxFrac)).replace(/0+$/, '');
    let w = whole.toString();
    if (group) { w = w.replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    // a non-zero amount that the cut would show as 0: show "<0.0001"
    if (v > 0n && whole === 0n && !frac && d > 0) { return (neg ? '-' : '') + '<0.' + '0'.repeat(Math.max(0, maxFrac - 1)) + '1'; }
    return (neg ? '-' : '') + w + (frac ? '.' + frac : '');
}

export const formatSol = (lamports, opts = {}) => formatUnits(lamports, 9, {maxFrac: 4, ...opts});

/** "1.5" → 150000000n for 8 decimals; null when not a positive decimal with at most `decimals` fraction digits. */
export function parseUnits(text, decimals) {
    const s = String(text === undefined || text === null ? '' : text).trim().replace(/,/g, '');
    if (!/^\d*(\.\d*)?$/.test(s) || s === '' || s === '.') { return null; }
    const [w, f = ''] = s.split('.');
    if (f.length > decimals) { return null; }
    const v = BigInt(w || '0') * pow10(decimals) + BigInt((f + '0'.repeat(decimals)).slice(0, decimals) || '0');
    return v > 0n ? v : null;
}

/** JSON-RPC over the site's proxy (POST /sol/rpc). */
export function createProxyRpc(url, {fetchImpl = (...a) => fetch(...a)} = {}) {
    let id = 0;
    return {
        async call(method, params = []) {
            const res = await fetchImpl(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, credentials: 'same-origin',
                body: JSON.stringify({jsonrpc: '2.0', id: ++id, method, params})});
            let data = null;
            try { data = await res.json(); } catch (e) { data = null; }
            if (!data) { const e = new Error('Solana did not answer (' + (res && res.status) + ').'); e.transient = true; throw e; }
            if (data.error) {
                const err = typeof data.error === 'object' ? data.error : {message: String(data.error)};
                const e = new Error(err.message || 'Solana RPC error');
                e.code = err.code;
                e.logs = err.data && Array.isArray(err.data.logs) ? err.data.logs : [];
                e.transient = res.status === 429 || res.status >= 500;
                throw e;
            }
            return data.result;
        },
    };
}

/** getTokenAccountsByOwner (jsonParsed) rows → [{mint, amount (raw string), decimals, program, account}], zero balances kept. */
export function parseTokenAccounts(result, program) {
    const rows = (result && Array.isArray(result.value)) ? result.value : [];
    const out = [];
    for (const r of rows) {
        const info = r && r.account && r.account.data && r.account.data.parsed && r.account.data.parsed.info;
        if (!info || !info.mint || !info.tokenAmount) { continue; }
        out.push({mint: info.mint, amount: String(info.tokenAmount.amount || '0'), decimals: Number(info.tokenAmount.decimals) || 0, program, account: r.pubkey || null});
    }
    return out;
}

/** Sums several accounts of the same mint (a wallet may hold more than one). */
export function mergeByMint(rows) {
    const map = new Map();
    for (const r of rows) {
        const k = r.mint;
        if (!map.has(k)) { map.set(k, {...r, accounts: r.account ? [r.account] : []}); continue; }
        const m = map.get(k);
        m.amount = (BigInt(m.amount) + BigInt(r.amount)).toString();
        if (r.account) { m.accounts.push(r.account); }
    }
    return [...map.values()];
}

/**
 * {sol: lamports string, dust: [{...token, amount, raw}], others: [{mint, amount, decimals, program, symbol, nft}]}
 * `tokens` = the site's ĐUST list (window.SOL_WALLET.kit.tokens): always listed, 0 when not held.
 * `withOthers` false = the account menu (SOL + ĐUST only: 2 calls instead of 3).
 */
export async function readBalances(rpc, address, tokens = [], {withOthers = true} = {}) {
    const cfg = {commitment: 'confirmed'};
    const parsed = {encoding: 'jsonParsed', commitment: 'confirmed'};
    const jobs = [rpc.call('getBalance', [address, cfg]), rpc.call('getTokenAccountsByOwner', [address, {programId: TOKEN_2022}, parsed])];
    if (withOthers) { jobs.push(rpc.call('getTokenAccountsByOwner', [address, {programId: TOKEN_PROGRAM}, parsed])); }
    const [bal, t22, tok] = await Promise.all(jobs);
    const rows = mergeByMint(parseTokenAccounts(t22, TOKEN_2022).concat(withOthers ? parseTokenAccounts(tok, TOKEN_PROGRAM) : []));
    const known = new Set(tokens.map((t) => t.mint));
    const dust = tokens.map((t) => {
        const r = rows.find((x) => x.mint === t.mint);
        return {...t, amount: r ? r.amount : '0', decimals: r ? r.decimals : t.decimals, accounts: r ? r.accounts : []};
    });
    const others = withOthers ? rows.filter((r) => !known.has(r.mint)).map((r) => ({...r, nft: r.decimals === 0 && r.amount === '1'})) : [];
    const lamports = bal && typeof bal === 'object' && 'value' in bal ? bal.value : bal;
    return {sol: String(lamports || 0), dust, others};
}

/** Item counts by kind from GET /sol/api/wallet/{address} ({items: {kind: [...]}}). */
export function itemCounts(data, labels = {}) {
    const items = (data && data.items) || {};
    return Object.keys(items).map((kind) => ({kind, label: labels[kind] || kind, count: Array.isArray(items[kind]) ? items[kind].length : 0}))
        .filter((k) => k.count > 0);
}
