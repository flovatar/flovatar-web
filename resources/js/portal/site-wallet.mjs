/**
 * The Portal next to the site's navigation wallet (docs/PORTAL.md § Site navigation → Two wallets, one account).
 *
 * On the Solana host the page sits under the site's navigation, whose wallet button is window.FlovatarWallet
 * (resources/js/sol-wallet): the visitor's sign-in to the SITE. The page keeps its own step 1: the DESTINATION of the
 * crossing (its own email form, its own wallet list, the deposit it signs). The two must never disagree in front of
 * the holder, so they follow each other. These are the rules, as pure functions (tests/js/portal-site.test.mjs); index.js
 * only carries them out.
 *
 *  1. The navigation is connected and the page has no destination yet  -> the page takes the same account (step 1
 *     shows it; the holder still presses Continue).
 *  2. The page gets a destination and the navigation shows nobody (or the same address) -> the navigation connects
 *     the same account, without a signature ("connected, not verified").
 *  3. A destination that is chosen is never changed from outside, and nothing changes once a crossing is under way.
 *  4. The holder leaves the account in one place (Disconnect / Sign out) -> the other place lets go of it too, when it
 *     is the same account. (The page's Disconnect really disconnects the wallet from this site, and the email account
 *     is one login: the navigation could not go on using either.)
 *  5. They differ (signed in to the site as A, crossing to B): both stay, and step 1 says so in words.
 *
 * Demo mode (?mock=1) is left alone: the page's demo account and the navigation's are different fakes.
 */

/** Wallet ids of the navigation (FlovatarWallet snapshot.wallet.id) -> the page's own wallet names. */
const SITE_TO_PORTAL = {email: 'privy', phantom: 'phantom', solflare: 'solflare', backpack: 'backpack'};

export const portalWalletFor = (siteId) => SITE_TO_PORTAL[String(siteId || '')] || null;
export const siteWalletFor = (portalWallet) => Object.keys(SITE_TO_PORTAL).find((k) => SITE_TO_PORTAL[k] === portalWallet) || null;

const addressOf = (snap) => (snap && snap.address) || '';
const walletOf = (snap) => (snap && snap.wallet && snap.wallet.id) || '';

/**
 * The navigation's wallet changed (or the page just started): what the page does.
 * @param {{snap: object|null, last: object|null, payer: string, wallet: string, locked: boolean, busy?: boolean, mock?: boolean}} s
 *        snap/last = FlovatarWallet snapshots (now / before); payer + wallet = the page's own account; locked = a crossing
 *        is under way; busy = the holder is in the middle of the page's own sign-in.
 * @returns {{do: 'adopt', wallet: string, address: string} | {do: 'release'} | {do: 'nothing'}}
 */
export function siteWalletAction({snap, last = null, payer = '', wallet = '', locked = false, busy = false, mock = false}) {
    const nothing = {do: 'nothing'};
    if (mock || locked) { return nothing; }
    const address = addressOf(snap);
    if (address && walletOf(snap)) {
        if (payer || busy) { return nothing; }
        const mine = portalWalletFor(walletOf(snap));
        return mine ? {do: 'adopt', wallet: mine, address} : nothing;
    }
    // the navigation let go of the very account this page uses
    if (!address && payer && addressOf(last) === payer && portalWalletFor(walletOf(last)) === wallet) { return {do: 'release'}; }
    return nothing;
}

/** The page has a destination: should the navigation connect the same account (no signature)? Returns its wallet id. */
export function siteWalletToConnect({snap, payer = '', wallet = '', mock = false}) {
    if (mock || !payer) { return null; }
    const id = siteWalletFor(wallet);
    if (!id || walletOf(snap)) { return null; }
    const shown = addressOf(snap);
    return !shown || shown === payer ? id : null;
}

/** The holder left the account on the page: should the navigation let go of it too? Yes when it shows the same one. */
export function siteWalletToRelease({snap, payer = '', mock = false}) {
    return !mock && !!payer && addressOf(snap) === payer;
}

/** Signed in to the site with one account, crossing with another: the address the navigation shows, else ''. */
export function siteWalletMismatch({snap, payer = '', mock = false}) {
    const shown = addressOf(snap);
    return !mock && payer && shown && shown !== payer ? shown : '';
}
