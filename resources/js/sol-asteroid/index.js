/**
 * /builder/asteroid of the Solana host (resources/views/sol-islands/builder.blade.php, docs/SOLANA-ISLANDS.md §Builder):
 * the Islands builder v2 component (../islands/builder.mjs) with the Solana chain adapter (./chain.mjs). Loaded before
 * app.js (layout stack `head-scripts`): it registers `solAsteroidBuilder` when app.js starts Alpine.
 */
import {islandsBuilder} from '../islands/builder.mjs';
import {solanaChain} from './chain.mjs';

document.addEventListener('alpine:init', () => { window.Alpine.data('solAsteroidBuilder', islandsBuilder(solanaChain)); });
