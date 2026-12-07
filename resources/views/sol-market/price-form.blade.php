{{-- price + currency fields shared by "List for sale" and "Change price" (Alpine: form.amount, form.currency, formQuote) --}}
<div class="sm-price-form">
    <label class="si-label" for="sm-amount">Price</label>
    <div class="si-row">
        <input id="sm-amount" class="si-input sm-amount" inputmode="decimal" autocomplete="off" x-model="form.amount" placeholder="0.0" data-test="amount">
        <div class="si-filter" role="group" aria-label="Currency">
            <button type="button" class="si-chip" :class="{'is-on': form.currency === 'dust'}" @click="form.currency = 'dust'" data-test="cur-dust">ĐUST</button>
            <button type="button" class="si-chip" :class="{'is-on': form.currency === 'sol'}" @click="form.currency = 'sol'" data-test="cur-sol">SOL</button>
        </div>
    </div>
    <p class="si-small si-muted" x-show="formQuote">You receive <b x-text="formQuote && price(formQuote.price, form.currency === 'dust' ? 'dust' : null)"></b>; the buyer pays <b x-text="formQuote && price(formQuote.total, form.currency === 'dust' ? 'dust' : null)"></b> (royalty + 2% fee on top).</p>
</div>
