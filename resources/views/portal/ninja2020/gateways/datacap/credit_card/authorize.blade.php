@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.credit_card'), 'card_title' => ctrans('texts.credit_card')])

@section('gateway_head')
    <meta name="datacap-token-key" content="{{ $gateway->tokenKey() }}">
    <script src="{{ $gateway->cardTokenScriptUrl() }}"></script>
@endsection

@section('gateway_content')
    <div id="datacap-credit-card-payment">
        <form action="{{ route('client.payment_methods.store', ['method' => $payment_method_id]) }}" method="post" id="server_response">
            @csrf
            <input type="hidden" name="company_gateway_id" value="{{ $gateway->company_gateway->id }}">
            <input type="hidden" name="payment_method_id" value="{{ $payment_method_id }}">
            <input type="hidden" name="payment_token">
        </form>

        <div class="alert alert-failure mb-4" id="datacap-errors" hidden></div>

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.method')])
            {{ ctrans('texts.credit_card') }}
        @endcomponent

        @include('portal.ninja2020.gateways.datacap.includes.card_fields')

        @component('portal.ninja2020.gateways.includes.pay_now', ['id' => 'pay-now'])
            {{ ctrans('texts.add_payment_method') }}
        @endcomponent
    </div>
@endsection

@section('gateway_footer')
    @vite('resources/js/clients/payments/datacap-credit-card-payment.js')
@endsection
