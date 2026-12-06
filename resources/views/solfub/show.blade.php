<x-guest-layout>
@include('solfub.partials.head')
{{-- FUB on Solana: the F.U.N. builder of one FUB (/fub/{id or address}). Everything is read from the program in the
     browser (solfubShow); the buyer's wallet signs one plain v0 transaction that pays ĐUST and mints the F.U.N. --}}
<section class="isl fub flovatar-builder fub-shell sf" x-data="solfubShow(@js($ref))" data-solfub="builder">
    @include('solfub.partials.demo')
    <div class="flovatar-builder_bg"></div>
    <div class="flovatar-builder_frame">
        <div class="flovatar-builder_content">
            <div class="fub-shell_gate" x-show="!st">
                <div class="widget-frame"><div class="widget-content">
                    <p class="isl-crumbs"><a :href="'/fub' + (MOCK ? '?mock=1' : '')">FUB</a> › <span x-text="'#' + ref"></span></p>
                    <p x-show="loading">Reading the FUB on Solana…</p>
                    <p class="isl-notice isl-error" x-show="error" x-text="error" x-cloak role="alert" data-solfub="error"></p>
                </div></div>
            </div>
            <template x-if="st">
            <div class="fub-shell_wrap">
                <div class="fub-shell_options">
                    <div class="fub-shell_info">
                        <div class="widget-frame"><div class="widget-content">
                            <div class="fub-info-head">
                                <p class="isl-crumbs"><a :href="'/fub' + (MOCK ? '?mock=1' : '')">FUB</a> › <span x-text="'#' + f.id"></span> · <span x-text="'Solana ' + (BOOT.cluster || '')"></span></p>
                                <h1 x-text="name" data-solfub="name"></h1>
                                <p class="fub-info-state">
                                    <span class="fub-badge" x-text="f.tier + ' FUB'"></span>
                                    <span class="fub-badge" x-text="f.minted + ' / ' + f.maxSupply.toLocaleString('en-US') + ' minted'" data-solfub="minted-count"></span>
                                    <span class="fub-badge" x-text="'royalty ' + (f.royaltyBps / 100) + '%'"></span>
                                    <span class="fub-badge" x-show="f.unique">every F.U.N. unique</span>
                                </p>
                            </div>
                            <div class="fub-info-text">
                                <p class="muted">by <a class="mono" :href="explorerAddr(f.creator.toBase58 ? f.creator.toBase58() : f.creator)" target="_blank" rel="noopener" x-text="short(f.creator.toBase58 ? f.creator.toBase58() : f.creator)"></a> · <a class="isl-link" :href="explorerAddr(address)" x-show="explorerAddr(address)" target="_blank" rel="noopener">on Solana Explorer</a></p>
                                <p class="fub-info-desc" x-show="meta && meta.description" x-text="meta ? meta.description : ''"></p>
                            </div>
                        </div></div>
                        <span class="connector"></span>
                    </div>
                    <div class="fub-shell_panel">
                        <div class="widget-frame">
                            <template x-for="p in problems"><p class="isl-notice isl-error" x-text="p" data-solfub="problem"></p></template>
                            <p class="isl-notice isl-error" x-show="error" x-text="error" x-cloak role="alert" data-solfub="error"></p>
                            <p class="isl-notice isl-n-ok" x-show="minted" x-cloak role="status" data-solfub="minted"><span x-text="notice"></span> <a class="isl-link" x-show="minted && explorerTx(minted.signature)" :href="minted ? explorerTx(minted.signature) : '#'" target="_blank" rel="noopener">View the transaction</a> <a class="isl-link" x-show="minted && explorerAddr(minted.asset)" :href="minted ? explorerAddr(minted.asset) : '#'" target="_blank" rel="noopener">your F.U.N.</a></p>
                            <div class="widget-content scrollable-frame">
                                <div class="scroll-y" tabindex="-1">
                                    <template x-for="l in layers" :key="l.key">
                                        <div class="fub-layerbox">
                                            <div class="fub-layer"><b class="grow" x-text="l.name"></b><span class="fub-badge" x-text="l.required ? 'pick one' : 'optional'"></span></div>
                                            <div class="fub-items">
                                                <template x-for="it in l.items" :key="it.id">
                                                    <button class="fub-item" :class="{on: picks[l.key] === it.id, off: it.soldOut || it.suspended}" @click="pick(l, it)" data-solfub="item">
                                                        <div class="fub-thumb"><img :src="it.img" :alt="it.name" loading="lazy"></div>
                                                        <b x-text="it.name"></b>
                                                        <small x-text="fmtDust(it.price) + (it.cap ? ' · ' + it.minted + '/' + it.cap : '')"></small>
                                                        <small x-show="it.ai">AI-assisted</small>
                                                    </button>
                                                </template>
                                                <p class="muted" x-show="!l.items.length">No items yet.</p>
                                            </div>
                                        </div>
                                    </template>
                                    <div class="fub-pad">
                                        <p x-show="chosen.length" x-text="'Price ' + fmtDust(quote) + ' · creator gets ' + fmtDust(quote - 2n * (quote * 250n / 10000n)) + ' · ' + fmtDust(quote * 250n / 10000n) + ' burned'" data-solfub="quote"></p>
                                        <p class="muted" x-show="wallet" x-text="'Your ĐUST: ' + (dust === null ? '…' : fmtDust(dust))" data-solfub="balance"></p>
                                        <p class="isl-error" x-show="balanceProblem" x-text="balanceProblem"></p>
                                        <p class="muted sf-small" x-show="!wallet"><button class="isl-link" @click="openWallets()" data-solfub="connect">Connect a Solana account</button> to mint.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <span class="connector"></span>
                    </div>
                </div>
                <div class="flovatar-machine fub-shell_machine">
                    <div class="widget-frame machine-frame no-bg">
                        <div class="widget-content machine-box no-bg">
                            <div class="machine fub-shell_stage">
                                <div class="flovatar-img sf-stack" data-solfub="preview">
                                    <template x-for="(it, i) in chosen" :key="'c' + it.id"><img :src="it.img" :alt="i === 0 ? 'Your F.U.N. preview' : ''" :style="'z-index:' + (i + 1)"></template>
                                </div>
                            </div>
                        </div>
                    </div>
                    <ul class="btns-list">
                        <li><button type="button" @click="shuffle()" class="btn btn-lilac btn-tall"><span class="inner">Randomize</span></button></li>
                        <li><button type="button" @click="mint()" :disabled="!!busy || problems.length > 0" class="btn btn-green btn-tall fub-btn-wide" data-solfub="mint"><span class="inner" x-text="(wallet ? 'Mint F.U.N. · ' : 'Connect to mint · ') + fmtDust(quote)">Mint F.U.N.</span></button></li>
                    </ul>
                </div>
            </div>
            </template>
        </div>
    </div>
    @include('solfub.partials.wallet')
    <div class="fub-busy" x-show="busy || walletBusy" x-text="busy || walletBusy" x-cloak role="status"></div>
</section>
</x-guest-layout>
