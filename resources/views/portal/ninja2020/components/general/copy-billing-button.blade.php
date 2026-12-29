<button type="button" id="copy-billing-button" class="button button-secondary leading-normal {{ $padding }}"
    x-on:click="
        ['address_line_1', 'address_line_2', 'city', 'state', 'postal_code', 'country_id'].forEach(field => {
            const billing = $el.form.elements.namedItem('client_' + field);
            const shipping = $el.form.elements.namedItem('client_shipping_' + field);
            if (!billing || !shipping) return;

            shipping.value = billing.value;
            shipping.dispatchEvent(new Event(shipping.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
        })
    ">
    {{ ctrans('texts.copy_billing') }}
</button>
