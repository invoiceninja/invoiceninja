<div class="rounded-lg border bg-card text-card-foreground shadow-sm overflow-hidden py-5 bg-white sm:gap-4" id="datacap-ach-payment">
    @include('portal.ninja2020.gateways.datacap.includes.ach')

    @assets
        <script src="{{ $gateway->achTokenScriptUrl() }}"></script>
        @vite('resources/js/clients/payments/datacap-ach-payment.js')
    @endassets
</div>
