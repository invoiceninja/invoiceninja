<div class="alert alert-failure mb-4" role="alert" hidden id="errors"></div>
<button type="button" id="edit-shipping" hidden class="button button-primary bg-primary mb-4"
    @if($smooth) wire:click="$parent.reviewShipping" wire:loading.attr="disabled" @endif>
    {{ ctrans('texts.update_address') }}
</button>

@unless($smooth)
    @push('footer')
        <script>
            document.addEventListener('livewire:init', () => {
                const edit = document.getElementById('edit-shipping');
                const fields = document.querySelector('[data-ref="required-fields-container"]');
                const gateway = document.querySelector('[data-ref="gateway-container"]');
                const errors = document.getElementById('errors');
                let editing_shipping = false;

                function editShipping(message = '') {
                    editing_shipping = true;
                    gateway.inert = true;
                    fields.style.display = '';
                    fields.classList.remove('opacity-25', 'pointer-events-none');
                    if (message) {
                        fields.before(errors);
                        errors.textContent = message;
                        errors.hidden = false;
                        errors.tabIndex = -1;
                        errors.focus();
                        errors.scrollIntoView({ block: 'center' });
                        return;
                    }

                    fields.querySelector('[name="client_shipping_address_line_1"]').focus();
                }

                edit.addEventListener('click', () => editShipping());

                Livewire.on('passed-required-fields-check', async () => {
                    if (!editing_shipping) {
                        gateway.inert = false;
                        return;
                    }

                    const form = document.getElementById('server_response');
                    const body = new FormData(form);
                    body.set('refresh_shipping_order', '1');
                    try {
                        const response = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } });
                        const data = await response.json().catch(() => null);
                        if (!response.ok || !data?.orderID) throw new Error(data?.message);
                        orderId = data.orderID;
                        editing_shipping = false;
                        errors.hidden = true;
                        edit.before(errors);
                        edit.hidden = true;
                        gateway.inert = false;
                    } catch (error) {
                        editShipping(error.message || @js(ctrans('texts.payment_failed')));
                    }
                });
            });
        </script>
    @endpush
@endunless
