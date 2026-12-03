<meta name="datacap-token-key" content="{{ $gateway->tokenKey(\App\PaymentDrivers\DatacapPaymentDriver::ACH) }}">
<meta name="ach-mandate-required" content="{{ ctrans('texts.ach_authorization_required') }}">

<form action="{{ route('client.payments.response') }}" method="post" id="server_response">
    @csrf
    <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
    <input type="hidden" name="company_gateway_id" value="{{ $gateway->company_gateway->id }}">
    <input type="hidden" name="payment_method_id" value="{{ $payment_method_id }}">
    <input type="hidden" name="payment_token">
    <input type="hidden" name="token">
    <input type="hidden" name="store_card">
    <input type="hidden" name="account_type">
    <input type="hidden" name="account_holder_type">
    <input type="hidden" name="first_name">
    <input type="hidden" name="last_name">
    <input type="hidden" name="company_name">
    <input type="hidden" name="last4">
</form>

<div class="alert alert-failure mb-4" id="datacap-errors" hidden></div>

@component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.payment_type')])
    {{ ctrans('texts.bank_transfer') }}
@endcomponent

@include('portal.ninja2020.gateways.includes.payment_details')

@component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.pay_with')])
    <ul class="payment-method-list">
        @foreach($tokens as $token)
            <li class="payment-method-item">
                <label class="payment-method-label">
                    <input type="radio" name="payment-type" class="form-radio cursor-pointer toggle-payment-with-token" data-token="{{ $token->hashed_id }}"/>
                    <span class="ml-1">{{ ctrans('texts.bank_account') }} **** {{ $token->meta?->last4 }}</span>
                </label>
            </li>
        @endforeach

        <li class="payment-method-item">
            <label class="payment-method-label">
                <input type="radio" name="payment-type" class="form-radio cursor-pointer" id="toggle-payment-with-new-account" checked/>
                <span class="ml-1">{{ ctrans('texts.new_bank_account') }}</span>
            </label>
        </li>
    </ul>
@endcomponent

<div id="datacap-ach-fields">
    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.account_holder_type')])
        <select id="datacap-account-holder-type" class="input w-full">
            <option value="individual">{{ ctrans('texts.datacap_ach_holder_personal') }}</option>
            <option value="company">{{ ctrans('texts.datacap_ach_holder_business') }}</option>
        </select>
        <p class="mt-2 text-sm text-gray-500" id="datacap-holder-help-personal">{{ ctrans('texts.datacap_ach_holder_help_personal') }}</p>
        <p class="mt-2 text-sm text-gray-500" id="datacap-holder-help-business" hidden>{{ ctrans('texts.datacap_ach_holder_help_business') }}</p>
    @endcomponent

    <div id="datacap-individual-name">
        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.datacap_ach_first_name')])
            <input type="text" id="datacap-first-name" class="input w-full" maxlength="50" autocomplete="given-name" value="{{ $gateway->client->present()->first_name() }}">
        @endcomponent

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.datacap_ach_last_name')])
            <input type="text" id="datacap-last-name" class="input w-full" maxlength="50" autocomplete="family-name" value="{{ $gateway->client->present()->last_name() }}">
        @endcomponent
    </div>

    <div id="datacap-company-name" hidden>
        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.datacap_ach_business_name')])
            <input type="text" id="datacap-company" class="input w-full" maxlength="100" autocomplete="organization" value="{{ $gateway->client->present()->name() }}">
        @endcomponent
    </div>

    {{-- Datacap's ACH tokenizer reads these inputs by data-token. --}}
    <form id="ach_form">
        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.routing_number')])
            <input type="text" data-token="routing_number" class="input w-full" inputmode="numeric" maxlength="9" autocomplete="off">
        @endcomponent

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.account_number')])
            <input type="text" data-token="account_number" class="input w-full" inputmode="numeric" maxlength="17" autocomplete="off">
        @endcomponent

        @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.account_type')])
            <select data-token="Acct_Type" class="input w-full">
                <option value="Checking">{{ ctrans('texts.checking') }}</option>
                <option value="Savings">{{ ctrans('texts.savings') }}</option>
            </select>
        @endcomponent
    </form>
</div>

@component('portal.ninja2020.components.general.card-element-single')
    <label class="flex items-start cursor-pointer">
        <input type="checkbox" id="datacap-ach-mandate" class="form-checkbox mt-1 mr-2 cursor-pointer">
        <span class="text-sm">
            {{ $ach_authorization }}
            <span id="datacap-ach-save-authorization" hidden>{{ $ach_authorization_save }}</span>
        </span>
    </label>
@endcomponent

@include('portal.ninja2020.gateways.includes.save_card')
@include('portal.ninja2020.gateways.includes.pay_now')
