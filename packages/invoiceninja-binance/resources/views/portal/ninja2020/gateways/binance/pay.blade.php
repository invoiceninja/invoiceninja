@extends('portal.ninja2020.layout.payments', ['gateway_title' => 'Binance Pay', 'card_title' => 'Binance Pay'])

@section('gateway_content')
    @include('portal.ninja2020.gateways.binance.includes.pay_content')
@endsection
