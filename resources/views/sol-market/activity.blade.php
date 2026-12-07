@extends('sol-market.layout')
@section('content')
<div class="sm-activity" x-data="solMarketActivity">
    <header class="sm-head"><h1 class="v2-giant">Activity</h1><p class="v2-lede">Recent listings and sales of Flovatar items on Solana, read from the chain (any marketplace that uses Tensor's program).</p></header>
    <p class="sol-note" x-show="loading">Reading recent transactions…</p>
    <p class="sol-status is-err" x-show="error" x-text="error"></p>
    <div class="sm-table-wrap" x-show="events.length">
        <table class="sm-table" data-test="activity">
            <thead><tr><th>Event</th><th>Item</th><th>Price</th><th>By</th><th>When</th></tr></thead>
            <tbody>
                <template x-for="e in events" :key="e.signature + e.type + e.asset">
                    <tr :class="'is-' + e.type">
                        <td><span class="sm-ev" :class="'is-' + e.type" x-text="typeLabel(e.type)"></span></td>
                        <td><a :href="itemUrl(e.asset)" x-text="e.name || short(e.asset)"></a></td>
                        <td x-text="price(e.amount, e.currency)"></td>
                        <td><a :href="explorerAddr(e.who)" target="_blank" rel="noopener" x-text="short(e.who)"></a></td>
                        <td><a :href="explorerTx(e.signature)" target="_blank" rel="noopener" x-text="when(e.time)"></a></td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
    <p class="sol-note" x-show="!loading && !error && !events.length">No activity yet.</p>
</div>
@endsection
