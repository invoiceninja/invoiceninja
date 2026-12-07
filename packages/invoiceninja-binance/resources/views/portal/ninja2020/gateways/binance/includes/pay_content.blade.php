@if(!empty($binance_error ?? null))
    <div class="alert alert-failure mb-4" id="errors">{{ $binance_error }}</div>
@endif

@include('portal.ninja2020.gateways.includes.payment_details')

@if(!empty($qrcode_link ?? null))
    <div class="flex flex-col items-center justify-center py-4">
        <img src="{{ $qrcode_link }}" alt="Binance Pay QR Code" class="w-48 h-48 object-contain border rounded p-2 bg-white">
    </div>
@endif

<form action="{{ route('client.payments.response') }}" method="post" id="server-response">
    @csrf
    <input type="hidden" name="company_gateway_id" value="{{ $gateway->getCompanyGatewayId() }}">
    <input type="hidden" name="payment_method_id" value="{{ $payment_method_id }}">
    <input type="hidden" name="amount" value="{{ $amount }}">
    <input type="hidden" name="currency" value="{{ $currency }}">
    <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
    <input type="hidden" name="checkout_url" value="{{ $checkout_url ?? '' }}">
</form>

@include('portal.ninja2020.gateways.includes.pay_now', [
    'form' => 'server-response',
    'type' => 'submit',
    'disabled' => !empty($binance_error ?? null),
])
