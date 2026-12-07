{{-- Item page of an item that crossed through the Portal (App\Support\PortalLocks::crossed, SOLANA_POINTERS): its Flow
     copy sits in the locked Portal account, the item lives on Solana now. $xc = ['lock', 'url', 'label']. --}}
<div class="content-box xc-panel" data-crossed="{{ $xc['lock'] }}">
    <p class="xc-panel__kicker">Crossed through the Portal</p>
    <h2 class="xc-panel__title">This {{ $xc['label'] }} crossed to the other side</h2>
    <p class="xc-panel__body">It lives on Solana now. Its Flow copy is locked in the Portal account, whose keys were revoked: nobody can move it on Flow again.</p>
    <div class="xc-panel__ctas">
        @if($xc['url'])
        <a class="btn btn-sm xc-panel__btn" href="{{ $xc['url'] }}" data-crossed-link><span class="inner">View it on Solana &rarr;</span></a>
        @endif
        <a class="xc-panel__link" href="{{ \App\Support\SolanaPointers::portalUrl() }}" data-chain-portal>What is the Portal?</a>
    </div>
</div>
