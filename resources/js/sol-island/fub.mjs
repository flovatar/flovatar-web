/**
 * The FUB under construction on a Solana island, as its creator sees it on the island page (sol-islands/partials/fub):
 * visitors read "A FUB is under construction"; the wallet that committed it (FubState.creator = the site wallet's
 * address) gets it open with the way to publish it in the studio (/builder/fub/{draft}). Public data only in the page
 * (cacheable); the match happens here, in the browser.
 */
export function fubCreatorView(fub, walletOf) {
    return {
        fub: fub || {},
        address: '',
        get isCreator() { return !!(this.address && this.fub.creator && this.address === this.fub.creator); },
        get studioUrl() { return '/builder/fub' + (this.fub.draftId ? '/' + Number(this.fub.draftId) : ''); },
        init() {
            const W = walletOf();
            if (!W) { return; }
            const sync = (snap) => { this.address = (snap && snap.address) || ''; };
            W.on('change', sync);
            sync(W.snapshot());
            if (W.ready && typeof W.ready.then === 'function') { W.ready.then(() => sync(W.snapshot()), () => null); }
        },
    };
}
