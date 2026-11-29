// Pure helpers of the avatar overlay tool (resources/js/standalone/pfp-tool.js); unit-tested by tests/js/takeover.test.mjs.

/** Give the root <svg> explicit width/height (some browsers draw a viewBox-only SVG at 300×150 in <img>/canvas). */
export function withSize(svgText, size = 3000) {
    const m = /<svg\b[^>]*>/i.exec(String(svgText));
    if (!m) return svgText;
    let tag = m[0];
    if (!/\swidth\s*=/.test(tag)) tag = tag.replace(/<svg\b/i, `<svg width="${size}"`);
    if (!/\sheight\s*=/.test(tag)) tag = tag.replace(/<svg\b/i, `<svg height="${size}"`);
    if (!/\sxmlns\s*=/.test(tag)) tag = tag.replace(/<svg\b/i, '<svg xmlns="http://www.w3.org/2000/svg"');
    return svgText.slice(0, m.index) + tag + svgText.slice(m.index + m[0].length);
}

/**
 * Layout of the exported image. Square: avatar full bleed + small tag pill bottom-right. Portrait (4:5): avatar centred
 * at full width with a top margin and a bottom band carrying the tag.
 */
export function composeLayout(w, h) {
    if (h > w) {
        const as = w;
        const band = h - as;
        const ay = Math.round(band * 0.35);
        return { ax: 0, ay, as, band: true, tagY: Math.round(ay + as + (h - ay - as) / 2), tagSize: Math.round(w * 0.05), margin: 0, scanlines: true };
    }
    const as = Math.min(w, h);
    return { ax: Math.round((w - as) / 2), ay: Math.round((h - as) / 2), as, band: false, tagSize: Math.round(w * 0.028), margin: Math.round(w * 0.025), scanlines: false };
}
