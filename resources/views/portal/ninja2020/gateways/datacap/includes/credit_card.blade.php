<meta name="datacap-token-key" content="{{ $gateway->tokenKey() }}">

<form action="{{ route('client.payments.response') }}" method="post" id="server_response">
    @csrf
    <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
    <input type="hidden" name="company_gateway_id" value="{{ $gateway->company_gateway->id }}">
    <input type="hidden" name="payment_method_id" value="{{ $payment_method_id }}">
    <input type="hidden" name="payment_token">
    <input type="hidden" name="token">
    <input type="hidden" name="store_card">
</form>

<div class="alert alert-failure mb-4" id="datacap-errors" hidden></div>

@component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.payment_type')])
    {{ ctrans('texts.credit_card') }}
@endcomponent

@include('portal.ninja2020.gateways.includes.payment_details')

@component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.pay_with')])
    <ul class="payment-method-list">
        @foreach($tokens as $token)
            <li class="payment-method-item">
                <label class="payment-method-label">
                    <input type="radio" name="payment-type" class="form-radio cursor-pointer toggle-payment-with-token" data-token="{{ $token->hashed_id }}"/>
                    <span class="ml-1">{{ $gateway->cardLabel($token->meta) }}</span>
                </label>
            </li>
        @endforeach

        <li class="payment-method-item">
            <label class="payment-method-label">
                <input type="radio" name="payment-type" class="form-radio cursor-pointer" id="toggle-payment-with-credit-card" checked/>
                <span class="ml-1">{{ ctrans('texts.new_card') }}</span>
            </label>
        </li>
    </ul>
@endcomponent

@include('portal.ninja2020.gateways.datacap.includes.card_fields')
@include('portal.ninja2020.gateways.includes.save_card')
@include('portal.ninja2020.gateways.includes.pay_now')
