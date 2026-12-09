{{--
    ĐUST page, Solana host with SOLANA_SITE_DATA (App\Support\SolanaData, docs/SOLANA-SITE.md §ĐUST): the visitor's ĐUST
    balance and the drip waiting for each of their Flovatars (FlovatarInbox rule), filled in by js/sol-dust.js from
    /sol/api/dust/{address}. Static-safe: the markup is the same for everyone; the "Claim" button only with SOLANA_BUILDERS.
--}}
@push('head-scripts')
    <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-site.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
    <script>window.SOL_DUST = @json(['claim' => (bool) config('solana_dust.claim'), 'program' => (string) config('solana_dust.builders_program'), 'mint' => (string) config('solana_dust.mint')]);</script>
    <script src="{{ \App\Support\SolanaLogin::asset('js/sol-dust.js') }}" defer></script>
@endpush
<section class="v2-sec sw-dust" x-data="solDust" data-sol-dust>
    <div class="v2-wrap">
        <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Your ĐUST on Solana</p>
        <div class="sw-dust__head">
            <div class="v2-card sw-stat">
                <span class="sw-stat__label">Balance</span>
                <b class="sw-stat__value" x-text="data && data.balance !== null ? data.balance + ' Đ' : '—'">—</b>
            </div>
            <div class="v2-card sw-stat">
                <span class="sw-stat__label">Waiting in the drip</span>
                <b class="sw-stat__value" x-text="data ? data.claimable + ' Đ' : '—'">—</b>
            </div>
            <div class="v2-card sw-stat">
                <span class="sw-stat__label">Flovatars on Solana</span>
                <b class="sw-stat__value" x-text="data ? data.flovatars.length : '—'">—</b>
            </div>
        </div>
        <p class="sol-note" x-show="!address">
            <button type="button" class="v2-btn sol-btn-sm" x-on:click="connect()" data-sol-dust="connect">Connect Solana wallet</button>
            to see your ĐUST and the drip of your Flovatars.
        </p>
        <p class="sol-note" x-show="address && loading" x-cloak>Reading your ĐUST…</p>
        <p class="sw-error" x-show="error" x-text="error" role="alert" x-cloak></p>
        <template x-if="data && data.flovatars.length === 0">
            <div class="v2-card sol-empty">
                <p>No Flovatars in this wallet on Solana yet. Every Flovatar earns ĐUST every day: bring yours over with the <a href="{{ \App\Support\Chain::portalUrl() }}">Portal</a>.</p>
            </div>
        </template>
        <template x-if="data && data.flovatars.length > 0">
            <div class="sw-table-wrap">
                <table class="sw-table" data-sol-dust="drip">
                    <thead><tr><th>Flovatar</th><th>Per day</th><th>Waiting</th><th><span class="sol-visually-hidden">Claim</span></th></tr></thead>
                    <tbody>
                        <template x-for="f in data.flovatars" :key="f.flow_id">
                            <tr>
                                <td><a :href="f.url" class="sw-item"><img :src="f.image" alt="" width="40" height="40" loading="lazy" x-show="f.image"><span x-text="'#' + f.flow_id + (f.name && f.name.indexOf('#') < 0 ? ' · ' + f.name : '')"></span></a></td>
                                <td x-text="f.drip.per_day + ' Đ'"></td>
                                <td>
                                    <span x-show="f.drip.known" x-text="f.drip.amount + ' Đ' + (f.drip.days ? ' (' + f.drip.days + ' days)' : '')"></span>
                                    <span x-show="!f.drip.known" class="sol-note">Starts after the drip upgrade</span>
                                </td>
                                <td>
                                    <template x-if="done[f.flow_id]"><a class="sol-note" :href="explorer(done[f.flow_id])" target="_blank" rel="noopener">Claimed ✓</a></template>
                                    <template x-if="paid[f.flow_id]"><small class="sol-note" x-text="paid[f.flow_id]" data-sol-dust="paid"></small></template>
                                    <template x-if="claimOn && !done[f.flow_id]">
                                        <button type="button" class="v2-btn sol-btn-sm" :disabled="!f.drip.known || f.drip.days < 1 || !!busy" x-on:click="claim(f)" x-text="busy === f.flow_id ? 'Claiming…' : 'Claim'" data-sol-dust="claim"></button>
                                    </template>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </template>
        <p class="sol-note sw-small">Each Flovatar earns (3 + its rarity score) × 0.91447 ĐUST a day, the same rule as on Flow. It is claimable once more than a day has passed since the last claim, and it always goes to the Flovatar's current owner.@if(! config('solana_dust.claim')) Claiming on Solana opens with the Flovatar builders.@endif</p>
    </div>
</section>
