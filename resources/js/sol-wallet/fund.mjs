/**
 * "Add SOL" of the Solana host (docs/SOLANA-SITE.md §Add SOL): which action the dialog offers, how much it suggests,
 * and the texts. The server picks the cluster's mode (App\Chain\Solana\WalletKit::fundingMode → window.SOL_WALLET.kit
 * .funding.mode); the wallet kind decides the rest:
 *
 *   mode     email account (Privy)           external wallet (Phantom, Solflare, Backpack…)
 *   privy    Privy funding screen            address + "buy SOL in your wallet app" (Privy's onramps fund the signed-in
 *            (card / Apple Pay / exchange)   Privy user's wallets; an extension wallet has no Privy session here)
 *   faucet   free test SOL (devnet)          free test SOL (devnet)
 *   manual   address + exchange guidance     address + "buy SOL in your wallet app"
 *   off      nothing                         nothing
 * Pure: tests/js/sol-wallet-kit.test.mjs.
 */
import {formatSol} from './balances.mjs';

export const FALLBACK_LAMPORTS = 50000000; // 0.05 SOL when the page does not know what the action needs
export const MARGIN_LAMPORTS = 10000000;   // + 0.01 SOL on top of a known need (fees, rent of new accounts)
export const MIN_LAMPORTS = 10000000;

/** 'privy' | 'faucet' | 'wallet-app' | 'manual' | 'off' for the connected wallet. */
export function fundingAction(mode, walletKind) {
    const account = walletKind === 'account';
    switch (mode) {
        case 'privy': return account ? 'privy' : 'wallet-app';
        case 'faucet': return 'faucet';
        case 'manual': return account ? 'manual' : 'wallet-app';
        default: return 'off';
    }
}

/**
 * Suggested amount (lamports, Number) for a pending action: what it needs minus what the wallet has, plus a margin;
 * unknown need → 0.05 SOL. `cap` bounds it (the faucet's per-drop cap on devnet).
 */
export function suggestLamports({needed = null, balance = null, cap = null} = {}) {
    let v;
    if (Number.isFinite(Number(needed)) && Number(needed) > 0) {
        const have = Number.isFinite(Number(balance)) ? Number(balance) : 0;
        v = Math.max(MIN_LAMPORTS, Number(needed) - have + MARGIN_LAMPORTS);
    } else {
        v = FALLBACK_LAMPORTS;
    }
    if (Number.isFinite(Number(cap)) && Number(cap) > 0) { v = Math.min(v, Number(cap)); }
    return Math.ceil(v);
}

/** Privy's fundWallet amount: a decimal SOL string, never below 0.01. */
export function privyAmount(lamports) {
    const v = Math.max(MIN_LAMPORTS, Number(lamports) || FALLBACK_LAMPORTS);
    return formatSol(v, {maxFrac: 4, group: false}).replace(/^<.*$/, '0.01');
}

/** Faucet answer / error → one sentence. */
export function faucetText(codeOrError, {retryAfter = null} = {}) {
    const code = String((codeOrError && (codeOrError.code || codeOrError.error || codeOrError.message)) || codeOrError || '');
    const hours = retryAfter ? Math.max(1, Math.ceil(Number(retryAfter) / 3600)) : null;
    if (/already_served/.test(code)) { return 'This wallet already got free test SOL 3 times in the last 24 hours' + (hours ? ' (again in about ' + hours + ' h)' : '') + '. Get more at faucet.solana.com with your address.'; }
    if (/ip_limit/.test(code)) { return 'This network already got free test SOL several times today. Get more at faucet.solana.com with your address.'; }
    if (/daily_limit/.test(code)) { return 'Today\u2019s free test SOL has all been handed out. Get some at faucet.solana.com with your address.'; }
    if (/faucet_empty|faucet_disabled/.test(code)) { return 'The test SOL tap is empty right now. Get some at faucet.solana.com with your address.'; }
    if (/not_signed_in|not_your_address|401|403/.test(code)) { return 'Verify your wallet first (free signature in the account menu), then try again.'; }
    if (/busy|429|rate/i.test(code)) { return 'Too many tries. Wait a minute, then try again.'; }
    return 'The test SOL could not be sent right now. Try again in a moment, or use faucet.solana.com.';
}

/** A page error that means "this wallet lacks SOL" (the account menu then offers Add SOL next to it). */
export function isNoSolText(text) {
    return /not enough sol\b|insufficient (funds|lamports)|enough SOL (in|for)/i.test(String(text || ''));
}

/** Wallet names → their in-app "Buy" entry (wording only; every one of them has a built-in onramp). */
export function walletAppHint(name) {
    const n = String(name || 'your wallet');
    return 'Open ' + n + ' and use its Buy button (card, Apple Pay or bank, depending on your country), or send SOL from an exchange to the address below.';
}
