{{-- /dust/claim on the Solana host (SOLANA_BUILDERS): ĐUST balance, the daily drip of each Flovatar, Get ĐUST (resources/js/sol-builders/pages.js) --}}
<x-guest-layout>
    @include('sol-site.partials.assets')
    <section class="v2-sec sol-dust" data-sol-page="dust">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> ĐUST on Solana</p>
            <h1 class="v2-giant">Your ĐUST</h1>
            <p class="v2-lede">Every Flovatar earns ĐUST each day, like on Flow: (3 + its rarity score) × 0.91447 ĐUST per day, claimable once more than a day has passed. Spend it on names, stories and Likees.</p>
            <div class="v2-card sol-dust__card">
                <p class="sm-label">Balance</p>
                <p class="sol-dust__balance" data-sol-dust-balance>—</p>
                <p class="sol-row">
                    <a class="v2-btn" href="{{ $getDust }}" data-sol-get-dust>Get ĐUST</a>
                    <a class="v2-btn v2-btn--ghost" href="/builder/dust">Mint a Likee</a>
                </p>
            </div>
            <p data-sol-dust-cta><button type="button" class="v2-btn" data-sol-connect>Connect wallet</button></p>
            <div class="sol-dust__out" data-sol-dust-out></div>
        </div>
    </section>
</x-guest-layout>
