import Alpine from "alpinejs";

/**
 * Alpine.data with an optional per-chain mixin: window.FlovatarChainMixins[name](base, ...args) when the page set one
 * (the Solana builders, resources/js/sol-builders/pages.js, loaded before app.js on the Solana host only). Without it
 * (Flow host) the component is exactly the factory's object.
 */
export function chainData(name, factory) {
    Alpine.data(name, (...args) => {
        const base = factory(...args);
        const mix = window.FlovatarChainMixins && window.FlovatarChainMixins[name];
        return mix ? mix(base, ...args) : base;
    });
}
