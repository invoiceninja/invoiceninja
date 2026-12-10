@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.bank_transfer'), 'card_title' => ctrans('texts.bank_transfer')])

@section('gateway_content')
    @component('portal.ninja2020.components.general.card-element-single')
        {{ ctrans('texts.datacap_ach_saved_on_payment') }}
    @endcomponent
@endsection
