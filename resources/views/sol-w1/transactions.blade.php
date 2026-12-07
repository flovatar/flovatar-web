{{--
    Activity on the Solana host (SolanaPagesController::activity / activityHome, App\Support\SolanaData::activity,
    docs/SOLANA-SITE.md §Activity): /transactions/{solana address} lists what the index (sol_events) saw for that
    wallet's items; /transactions = address search + the latest Portal arrivals. A 0x… Flow address goes to the Flow site.
--}}
@php($short = fn ($a) => \App\Chain\Solana\SolSite::short($a))
<x-guest-layout>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-site.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
    @endpush
    <section class="v2-sec sw-activity" data-sol-page="transactions">
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Activity on Solana</p>
            @if($address)
                <h1 class="v2-giant">Activity</h1>
                <p class="v2-lede"><span class="sol-mono sol-addr" data-address>{{ $address }}</span> · <a href="/collection/{{ $address }}">Collection</a> · <a href="{{ \App\Chain\Solana\SolSite::explorer('address', $address) }}" target="_blank" rel="noopener">Explorer</a></p>
            @else
                <h1 class="v2-giant">Transactions</h1>
                <p class="v2-lede">Mints, Portal arrivals, sales, transfers and equips of Flovatar items on Solana.</p>
            @endif
            <form class="sol-filters" method="get" action="/transactions" role="search">
                <label class="sol-visually-hidden" for="sw-addr">Wallet address</label>
                <input id="sw-addr" class="sol-input" type="search" name="address" placeholder="Solana or Flow (0x…) address" maxlength="64" value="">
                <button class="v2-btn sol-btn-sm" type="submit">Show</button>
            </form>
            @if($bad)
                <p class="sw-error" role="alert">That is not a Solana or Flow address.</p>
            @endif

            @if($address)
                @if(! $activity['rows'])
                    <div class="v2-card sol-empty" data-empty="activity">
                        <p>Nothing recorded for this wallet on Solana yet.</p>
                        <p><a class="v2-btn" href="{{ \App\Support\Chain::portalUrl() }}">Bring items over with the Portal</a></p>
                    </div>
                @else
                    <div class="sw-table-wrap">
                        <table class="sw-table" data-activity>
                            <thead><tr><th>When</th><th>What</th><th>Item</th><th>Transaction</th></tr></thead>
                            <tbody>
                                @foreach($activity['rows'] as $r)
                                    <tr data-type="{{ $r['type'] }}">
                                        <td>{{ $r['at'] ? \Illuminate\Support\Carbon::parse($r['at'])->format('j M Y, H:i') : '—' }}</td>
                                        <td>{{ $r['label'] }}@if($r['incoming'] && in_array($r['type'], ['transfer', 'buy'], true)) <span class="v2-tag">In</span>@endif</td>
                                        <td>@if($r['url'])<a href="{{ $r['url'] }}">{{ $r['name'] }}</a>@else{{ $r['name'] }}@endif</td>
                                        <td><a class="sol-mono" href="{{ \App\Chain\Solana\SolSite::explorer('tx', $r['signature']) }}" target="_blank" rel="noopener">{{ $short($r['signature']) }}</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <nav class="sol-pages" aria-label="Pages">
                        @if(($page ?? 1) > 1)<a class="v2-btn v2-btn--ghost sol-btn-sm" href="?page={{ $page - 1 }}" rel="prev">&larr; Newer</a>@endif
                        @if($activity['more'])<a class="v2-btn v2-btn--ghost sol-btn-sm" href="?page={{ ($page ?? 1) + 1 }}" rel="next">Older &rarr;</a>@endif
                    </nav>
                @endif
            @else
                <h2 class="sol-h2">Latest arrivals</h2>
                @if(! $recent)
                    <div class="v2-card sol-empty" data-empty="arrivals"><p>No arrivals yet. The first ones come through the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>.</p></div>
                @else
                    @include('sol-w1.arrivals', ['items' => $recent])
                @endif
            @endif
            <p class="sol-note sw-small">Older Flow history (before the Portal) stays on the <a href="{{ \App\Support\Chain::flowUrl() }}/transactions">Flow site</a>.</p>
        </div>
    </section>
</x-guest-layout>
