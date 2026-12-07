/** Flow storefront link (/marketplace#templatecat=…) → the Solana market (Flobits: ?kind=flobit); null = leave it. */
export function marketHref(href, market) {
    if (!market || typeof href !== 'string' || !/^\/marketplace(?:[/#?]|$)/.test(href)) { return null; }
    return /templatecat=(spark|boost|flobits|accessory|hat|eyeglasses|background|flobotkit)/.test(href) ? market + '?kind=flobit' : market;
}

/**
 * Template art URL of a builder (/api/image/template/…, /api/image/flobot/template/…, /images/3d/…) from the SAME origin
 * as the builder's template data: SolSite::clientConfig builders.templatesOrigin = the origin the server took the
 * template script / Likee series from ('' = this site). Thumbnails and data can't come from two sites.
 */
export function templateArt(url, origin) {
    if (!origin || typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//')) { return url; }
    return origin.replace(/\/+$/, '') + url;
}
