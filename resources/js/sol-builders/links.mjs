/** Flow storefront link (/marketplace#templatecat=…) → the Solana market (Flobits: ?kind=flobit); null = leave it. */
export function marketHref(href, market) {
    if (!market || typeof href !== 'string' || !/^\/marketplace(?:[/#?]|$)/.test(href)) { return null; }
    return /templatecat=(spark|boost|flobits|accessory|hat|eyeglasses|background|flobotkit)/.test(href) ? market + '?kind=flobit' : market;
}
