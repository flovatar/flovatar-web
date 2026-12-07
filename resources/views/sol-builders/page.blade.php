{{--
    A Flow builder page on the Solana host (App\Http\Controllers\Solana\BuilderController): the Flow view renders as it is,
    the Solana assets (window.SOL_SITE.builders + js/sol-site.js) swap its wallet/chain calls (resources/js/sol-builders),
    and a strip says where it runs + the connected wallet's ĐUST + Get ĐUST.
--}}
@include('sol-site.partials.assets')
@push('modals')
    <aside class="sol-builder-bar" data-sol-page="builder" data-sol-builder="{{ $kind }}" aria-label="Builder on Solana">
        <span class="sol-builder-bar__chain"><span aria-hidden="true">&#9670;</span> Builds on Solana</span>
        <span class="sol-builder-bar__dust">ĐUST <b data-sol-dust-balance>—</b></span>
        <a class="sol-builder-bar__link" href="{{ $getDust }}" data-sol-get-dust>Get ĐUST</a>
        <a class="sol-builder-bar__link" href="/dust/claim">Claim drip</a>
        <button type="button" class="v2-btn sol-btn-xs" data-sol-connect data-sol-builder-connect>Connect wallet</button>
        @if($kind === 'likee')
            <small class="sol-builder-bar__note">The price is read from Solana; you never burn more than the price shown when you sign.</small>
        @endif
        <small class="sol-builder-bar__err" data-sol-builder-msg role="status"></small>
    </aside>
@endpush
@include($flowView, $flowData)
