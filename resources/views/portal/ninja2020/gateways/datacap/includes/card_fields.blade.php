{{-- Datacap's tokenizer reads these inputs by data-token; they must not have id or name attributes. --}}
<div id="datacap-card-fields">
    <form id="payment_form">
        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.card_number')])
            <input type="text" data-token="card_number" class="input w-full" inputmode="numeric" autocomplete="cc-number" placeholder="**** **** **** ****">
        @endcomponent

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.expiry_date')])
            <div class="flex gap-2">
                <input type="text" data-token="exp_month" class="input w-full" inputmode="numeric" autocomplete="cc-exp-month" placeholder="MM" maxlength="2">
                <input type="text" data-token="exp_year" class="input w-full" inputmode="numeric" autocomplete="cc-exp-year" placeholder="YY" maxlength="4">
            </div>
        @endcomponent

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.cvv')])
            <input type="text" data-token="cvv" class="input w-full" inputmode="numeric" autocomplete="cc-csc" placeholder="CVV" maxlength="4">
        @endcomponent
    </form>
</div>
