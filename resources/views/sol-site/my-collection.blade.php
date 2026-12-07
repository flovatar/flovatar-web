{{-- /my-collection on the Solana host: sends a connected wallet to /collection/{address} (resources/js/sol-site) --}}
<x-guest-layout>
    @include('sol-site.partials.assets')
    <section class="v2-sec sol-collection" data-sol-page="my-collection">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> My collection</p>
            <h1 class="v2-giant">Your items on Solana</h1>
            <p class="v2-lede">Connect your Solana wallet (or your email account) to see what you hold.</p>
            <p><button type="button" class="v2-btn" data-sol-connect data-sol-goto-collection>Connect wallet</button></p>
            <p class="sol-note" data-sol-msg role="status"></p>
        </div>
    </section>
</x-guest-layout>
