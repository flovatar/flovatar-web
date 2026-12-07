/**
 * /islands/{serial} of the Solana site host (resources/views/sol-islands/page.blade.php, docs/SOLANA-ISLANDS.md §Island
 * page): the island page component of the Flow testnet (../islands/page.mjs) with the Solana chain adapter (./chain.mjs),
 * and `solIslandFub`, the creator's view of a FUB under construction on this island (sol-islands/partials/fub). Loaded
 * before app.js (layout stack `head-scripts`): it registers the components when app.js starts Alpine.
 */
import {islandPage} from '../islands/page.mjs';
import {solanaIslandChain} from './chain.mjs';
import {fubCreatorView} from './fub.mjs';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('solIslandPage', islandPage(solanaIslandChain));
    window.Alpine.data('solIslandFub', (fub) => fubCreatorView(fub, () => window.FlovatarWallet || null));
});
