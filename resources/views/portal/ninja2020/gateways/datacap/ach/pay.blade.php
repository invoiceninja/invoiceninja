@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.bank_transfer'), 'card_title' => ctrans('texts.bank_transfer')])

@section('gateway_head')
    <script src="{{ $gateway->achTokenScriptUrl() }}"></script>
@endsection

@section('gateway_content')
    <div id="datacap-ach-payment">
        @include('portal.ninja2020.gateways.datacap.includes.ach')
    </div>
@endsection

@section('gateway_footer')
    @vite('resources/js/clients/payments/datacap-ach-payment.js')
@endsection
