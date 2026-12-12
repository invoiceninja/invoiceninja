<div class="rounded-lg border bg-card text-card-foreground shadow-sm overflow-hidden py-5 bg-white sm:gap-4" id="datacap-credit-card-payment">
    @include('portal.ninja2020.gateways.datacap.includes.credit_card')

    @assets
        <script src="{{ $gateway->cardTokenScriptUrl() }}"></script>
        @vite('resources/js/clients/payments/datacap-credit-card-payment.js')
    @endassets
</div>
