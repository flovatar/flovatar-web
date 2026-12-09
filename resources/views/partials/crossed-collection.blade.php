{{-- /collection/<Portal lock> (App\Support\PortalLocks, SOLANA_POINTERS): the account that holds the Flow copies of the
     items that crossed to Solana. Counts from the DB owner column. $lock = the lock address. --}}
@php
    $xcCounts = \App\Support\PortalLocks::counts($lock);
    $xcNames = ['flovatar' => ['Flovatar', 'Flovatars'], 'flobit' => ['Flobit or kit', 'Flobits & kits'], 'flobot' => ['Flobot', 'Flobots'], 'collectible' => ['Psyche Likee', 'Psyche Likee'], 'pack' => ['Pack', 'Packs']];
@endphp
<div class="xc-lock" data-portal-lock="{{ $lock }}">
    <p class="xc-lock__kicker">Crossed through the Portal</p>
    <h1 class="xc-lock__title">The Portal's locked account</h1>
    <p class="xc-lock__body">Every item here crossed to the other side. When an item goes through the Portal, its Flow copy is locked in this account and the item lives on Solana from then on. The account's keys were revoked: nobody can withdraw anything from it, not even the Flovatar team.</p>
    @if($xcCounts)
    <ul class="xc-lock__counts">
        @foreach($xcCounts as $kind => $n)
        <li><strong>{{ number_format($n) }}</strong> {{ $xcNames[$kind][$n === 1 ? 0 : 1] ?? $kind }}</li>
        @endforeach
    </ul>
    @endif
    <div class="xc-lock__ctas">
        <a class="btn btn-sm xc-panel__btn" href="{{ \App\Support\SolanaPointers::url('/showroom') }}" data-crossed-link><span class="inner">See them on Solana &rarr;</span></a>
        <a class="xc-panel__link" href="{{ \App\Support\SolanaPointers::portalUrl() }}" data-chain-portal>What is the Portal?</a>
    </div>
    <p class="xc-lock__addr"><code>{{ $lock }}</code></p>
</div>
