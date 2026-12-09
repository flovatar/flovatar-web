{{--
    /wallet of the Solana host (App\Http\Controllers\Solana\WalletController@page, docs/SOLANA-SITE.md §Wallet page): the
    signed-in wallet's address + QR, SOL / ĐUST / other token balances, items by kind, Add SOL, Send SOL, Send ĐUST,
    Export key (email account). Alpine `solWalletPage` (resources/js/sol-wallet/page.js); everything is read in the
    browser through the /sol/rpc proxy. `$address` = the server session's Solana address (null = not signed in).
--}}
<x-guest-layout>
    <x-slot name="title">Wallet - Flovatar on Solana</x-slot>
    @push('head-scripts')
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-w1.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\SolanaLogin::asset('css/sol-wallet-page.css') }}">
        <script src="{{ \App\Support\SolanaLogin::asset('js/sol-wallet-page.js') }}" defer></script>
    @endpush
    <section class="v2-sec swp" x-data="solWalletPage" data-sol-page="wallet" @if($address) data-session="{{ $address }}" @endif>
        <div class="v2-wrap">
            <p class="v2-kicker"><span aria-hidden="true">&#9670;</span> Your wallet on Solana</p>
            <h1 class="v2-giant">Wallet</h1>

            {{-- not connected / not verified --}}
            <div class="v2-card swp-gate" x-show="!address || !signedIn" @if($address) x-cloak @endif data-swp="gate">
                <template x-if="!address">
                    <div>
                        <p>Sign in to see your SOL, ĐUST and tokens, add SOL and send them.</p>
                        <button type="button" class="v2-btn" x-on:click="connect()" data-swp="connect">Connect wallet or sign in with email</button>
                    </div>
                </template>
                <template x-if="address && !signedIn">
                    <div>
                        <p>Your wallet is connected but not verified yet. Verify it with a free signature (no transaction).</p>
                        <button type="button" class="v2-btn" x-on:click="verify()" data-swp="verify">Verify wallet (free signature)</button>
                    </div>
                </template>
            </div>

            <div class="swp-body" x-show="address && signedIn" x-cloak data-swp="body">
                {{-- address --}}
                <div class="v2-card swp-addr">
                    <img class="swp-qr" x-show="qr" x-bind:src="qr" alt="QR code of your Solana address" width="132" height="132">
                    <div class="swp-addr__main">
                        <span class="sw-stat__label">Address</span>
                        <code class="swp-key" x-text="address" data-swp="address"></code>
                        <p class="swp-meta">Signed in with <b x-text="walletName || 'Solana wallet'"></b> · <a x-bind:href="explorer" target="_blank" rel="noopener">View on Solana explorer</a></p>
                        <div class="swp-row">
                            <button type="button" class="v2-btn v2-btn--ghost swp-btn" x-on:click="copy()" data-swp="copy" x-text="copied ? 'Copied' : 'Copy address'"></button>
                            <button type="button" class="v2-btn v2-btn--ghost swp-btn" x-show="canExport" x-on:click="exportKey()" data-swp="export">Export private key</button>
                        </div>
                        <p class="sw-error" x-show="exportError" x-text="exportError" role="alert"></p>
                    </div>
                </div>

                {{-- balances --}}
                <div class="swp-stats">
                    <div class="v2-card sw-stat" data-swp="sol">
                        <span class="sw-stat__label">SOL</span>
                        <b class="sw-stat__value" x-text="loadedAt ? solText : '…'"></b>
                        <span class="swp-actions">
                            <button type="button" class="v2-btn swp-btn" x-show="canFund" x-on:click="addSol()" data-swp="add-sol">Add SOL</button>
                            <button type="button" class="v2-btn v2-btn--ghost swp-btn" x-on:click="openSend('sol')" data-swp="send-sol">Send SOL</button>
                        </span>
                    </div>
                    <template x-for="t in dust" x-bind:key="t.mint">
                        <div class="v2-card sw-stat" x-bind:data-mint="t.mint" data-swp="dust">
                            <span class="sw-stat__label" x-text="t.label"></span>
                            <b class="sw-stat__value" x-text="t.text"></b>
                            <span class="swp-mint">Mint <a x-bind:href="tokenExplorer(t.mint)" target="_blank" rel="noopener" x-text="shortKey(t.mint)"></a></span>
                            <span class="swp-actions">
                                <button type="button" class="v2-btn v2-btn--ghost swp-btn" x-on:click="openSend('token', t.mint)" x-bind:disabled="t.amount === '0'" data-swp="send-dust">Send ĐUST</button>
                            </span>
                        </div>
                    </template>
                </div>
                <p class="sol-note" x-show="loading" aria-live="polite">Reading your balances…</p>
                <p class="sw-error" x-show="error" x-text="error" role="alert"></p>

                {{-- send --}}
                <div class="v2-card swp-send" x-show="send.open" x-cloak data-swp="send" x-on:keydown.escape="closeSend()">
                    <div class="swp-send__head">
                        <h2 class="v2-h3" x-text="'Send ' + sendLabel"></h2>
                        <button type="button" class="swp-x" x-on:click="closeSend()" aria-label="Close" x-bind:disabled="!!send.busy">&times;</button>
                    </div>
                    <form x-show="send.step === 'form'" x-on:submit.prevent="review()" class="swp-form">
                        <label x-show="send.kind === 'token' && dust.length > 1"><span>Token</span>
                            <select x-model="send.mint" class="swp-input" data-swp="mint">
                                <template x-for="t in dust" x-bind:key="t.mint"><option x-bind:value="t.mint" x-text="t.label + ' (' + t.text + ')'"></option></template>
                            </select>
                        </label>
                        <label><span>To (Solana address)</span>
                            <input type="text" class="swp-input swp-mono" x-model="send.to" autocomplete="off" spellcheck="false" placeholder="Recipient address" data-sol-send="to" data-swp="to">
                        </label>
                        <label><span>Amount</span>
                            <span class="swp-amount">
                                <input type="text" inputmode="decimal" class="swp-input" x-model="send.amount" placeholder="0.0" data-swp="amount">
                                <button type="button" class="swp-max" x-on:click="setMax()">Max</button>
                            </span>
                            <small class="sol-note" x-text="'You have ' + sendMaxText + ' ' + sendLabel"></small>
                        </label>
                        <p class="sw-error" x-show="send.problem" x-text="send.problem" role="alert" data-swp="problem"></p>
                        <button type="submit" class="v2-btn" x-bind:disabled="!!send.busy" data-swp="review" x-text="send.busy || 'Review'"></button>
                    </form>
                    <template x-if="send.review && send.step !== 'form'">
                        <div class="swp-review" data-swp="confirm">
                            <dl>
                                <dt>Amount</dt><dd><b x-text="send.review.amountText + ' ' + send.review.label"></b></dd>
                                <dt>To</dt><dd><code class="swp-mono" x-text="send.review.to"></code></dd>
                                <dt>Network fee</dt><dd x-text="'0.000005 SOL'"></dd>
                                <dt x-show="send.review.rent">Recipient's ĐUST account</dt><dd x-show="send.review.rent" x-text="formatSolText(send.review.rent) + ' SOL (once: the recipient has no ĐUST account yet)'"></dd>
                                <dt>You pay in SOL</dt><dd x-text="send.review.costText + ' SOL' + (send.kind === 'sol' ? ' + the amount' : '')"></dd>
                            </dl>
                            <p class="sol-note">Checked with a simulation. Transfers on Solana can't be undone: check the address.</p>
                            <div class="swp-row" x-show="send.step === 'review'">
                                <button type="button" class="v2-btn" x-on:click="confirmSend()" data-swp="sign">Confirm and sign</button>
                                <button type="button" class="v2-btn v2-btn--ghost" x-on:click="back()">Back</button>
                            </div>
                            <p class="swp-busy" x-show="send.busy" x-text="send.busy" aria-live="polite" data-swp="status"></p>
                            <p class="swp-ok" x-show="send.step === 'done'" role="status" data-swp="done"><span x-text="send.status"></span> <a x-bind:href="sendExplorer" target="_blank" rel="noopener">View transaction</a></p>
                            <p class="sw-error" x-show="send.error" x-text="send.error" role="alert" data-swp="send-error"></p>
                        </div>
                    </template>
                </div>

                {{-- items + other tokens --}}
                <div class="swp-cols">
                    <div class="v2-card swp-items" data-swp="items">
                        <h2 class="v2-h3">Items</h2>
                        <ul class="swp-list">
                            <template x-for="k in items" x-bind:key="k.kind">
                                <li><a x-bind:href="collection"><span x-text="k.label"></span> <b x-text="k.count"></b></a></li>
                            </template>
                        </ul>
                        <p class="sol-note" x-show="!items.length && !itemsError">No Flovatar items in this wallet yet.</p>
                        <p class="sw-error" x-show="itemsError" x-text="itemsError"></p>
                        <p class="swp-links"><a class="v2-btn v2-btn--ghost swp-btn" x-bind:href="collection">My collection</a> <a class="v2-btn v2-btn--ghost swp-btn" x-show="transactions" x-bind:href="transactions">My transactions</a></p>
                    </div>
                    <div class="v2-card swp-tokens" data-swp="tokens">
                        <h2 class="v2-h3">Other tokens</h2>
                        <div class="sw-table-wrap" x-show="others.length">
                            <table class="sw-table">
                                <thead><tr><th>Token</th><th>Amount</th><th>Program</th></tr></thead>
                                <tbody>
                                    <template x-for="t in others" x-bind:key="t.mint">
                                        <tr><td><a x-bind:href="tokenExplorer(t.mint)" target="_blank" rel="noopener" class="swp-mono" x-text="shortKey(t.mint)"></a><span x-show="t.nft"> (NFT)</span></td><td x-text="t.text"></td><td x-text="t.programName"></td></tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <p class="sol-note" x-show="!others.length">No other tokens.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</x-guest-layout>
