@extends('portal.ninja2020.layout.payments', ['gateway_title' => 'Binance Pay', 'card_title' => 'Binance Pay'])

@section('gateway_content')
    @if (! empty($binance_error))
        <div class="alert alert-failure mb-4">{{ $binance_error }}</div>
    @endif

    @include('portal.ninja2020.gateways.includes.payment_details')

    @if (! empty($qrcode_link))
        <div class="my-4 flex flex-col items-center gap-2">
            <img src="{{ $qrcode_link }}" alt="Binance Pay QR" class="w-48 h-48 rounded border" />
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

    @include('portal.ninja2020.gateways.includes.pay_now', ['form' => 'server-response', 'type' => 'submit'])
@endsection
