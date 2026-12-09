{{-- /dust row "The ĐUST marketplace" on Solana (App\Support\DustPage::solanaMarket(), DUST_PAGE_SOLANA_MARKET_MODE). $rowClass = row | row alt --}}
                <div class="{{ $rowClass }}" id="dust-market" data-dust-section="solana-market">
                    <div class="img-col">
                        <div class="img">
                            <div class="bg">
                                <img src="/images/feature-bg-swirl-dark.svg" width="504" alt="" class="rotating">
                            </div>
                            <div class="wrap">
                                <div class="tokens">
                                    <div class="token dust2">
                                        <img src="/images/token-dust2.png" width="270" alt="">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="txt-col">
@if(\App\Support\Chain::isSolana())
                        <strong class="block-title">On the market</strong>
                        <h2>The ĐUST marketplace</h2>
                        <p>Buy and sell Flovatars, Flobits and more for ĐUST or SOL, right here on Solana. Our marketplace is built on Tensor's open marketplace program.</p>
@else
                        <strong class="block-title">On Solana</strong>
                        <h2>The ĐUST marketplace</h2>
                        <p>Buy and sell Flovatars, Flobits and more for ĐUST or SOL on our marketplace on Solana, built on Tensor's open marketplace program.</p>
@endif
                        <a href="{{ \App\Support\DustPage::solanaMarketUrl() }}" class="btn-pink">Open the marketplace</a>
                    </div>
                </div>
