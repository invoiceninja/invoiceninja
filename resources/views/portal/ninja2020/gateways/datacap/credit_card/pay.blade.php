@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.payment_type_credit_card'), 'card_title' => ctrans('texts.payment_type_credit_card')])

@section('gateway_head')
    <script src="{{ $gateway->cardTokenScriptUrl() }}"></script>
@endsection

@section('gateway_content')
    <div id="datacap-credit-card-payment">
        @include('portal.ninja2020.gateways.datacap.includes.credit_card')
    </div>
@endsection

@section('gateway_footer')
    @vite('resources/js/clients/payments/datacap-credit-card-payment.js')
@endsection
