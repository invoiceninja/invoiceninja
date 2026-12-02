{{-- Fragment for Livewire/Flow2: do not extend layout.payments. --}}
<div class="rounded-lg border bg-card text-card-foreground shadow-sm overflow-hidden py-5 bg-white sm:gap-4" id="vipps-payment">
    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.payment_type')])
        Vipps MobilePay
    @endcomponent

    <div class="flex flex-col items-center justify-center py-8">
        @if(!empty($redirect_url ?? null))
            {{-- The approved Vipps MobilePay button is rendered by the Widget SDK, so brand changes are picked up automatically. --}}
            <div id="vipps-pay-button"></div>
            <noscript>
                <a href="{{ $redirect_url }}" class="button button-primary bg-primary inline-block rounded py-3 px-4 text-sm text-white">{{ ctrans('texts.pay_now') }}</a>
            </noscript>
        @endif
    </div>
    @include('portal.ninja2020.gateways.includes.payment_details')
</div>

@if(!empty($redirect_url ?? null))
    @assets
    <script src="https://cdn.vippsmobilepay.com/js/widget-sdk/vipps-widget.js" data-vipps-widget-sdk></script>
    @endassets

    @script
    <script>
        const vippsPaymentUrl = @json($redirect_url);

        vipps.host().start();
        vipps.trigger(async () => vippsPaymentUrl).button().mount('#vipps-pay-button');
    </script>
    @endscript
@endif
