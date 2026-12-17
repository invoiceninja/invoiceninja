<div wire:ignore.self class="@unless($form_only) container mx-auto grid grid-cols-12 @endunless mb-4 transition ease-out duration-1000  h-500" data-ref="required-fields-container">
    <div class="col-span-12 lg:col-span-6 lg:col-start-4 overflow-hidden @unless($form_only) bg-white shadow rounded-lg @endunless">
        @unless($form_only)
            <div class="px-4 py-5 border-b border-gray-200 sm:px-6">
                <h3 class="text-lg font-medium leading-6 text-gray-900">
                    {{ ctrans('texts.required_payment_information') }}
                </h3>

                <p class="max-w-2xl mt-1 text-sm leading-5 text-gray-500">
                    {{ ctrans('texts.required_payment_information_more') }}
                </p>
            </div>
        @endunless  

        <form id="required-client-info-form" x-on:submit.prevent="$wire.handleSubmit(Object.fromEntries(new FormData(document.getElementById('required-client-info-form'))))">
            @foreach($fields as $field)
                @if(!array_key_exists('filled', $field))
                    @component('portal.ninja2020.components.general.card-element', ['title' => $field['label']])
                        @if($field['name'] == 'client_country_id' || $field['name'] == 'client_shipping_country_id')
                            <select id="client_country" class="input w-full form-select bg-white" name="{{ $field['name'] }}" wire:model="{{ $field['name'] }}">
                                <option value="none"></option>

                                @foreach($countries as $country)
                                    <option value="{{ $country->id }}">
                                        {{ $country->iso_3166_2 }} ({{ $country->getName() }})
                                    </option>
                                @endforeach
                            </select>
                        @else
                            <input class="input w-full" type="{{ $field['type'] ?? 'text' }}" name="{{ $field['name'] }}" wire:model="{{ $field['name'] }}">
                        @endif

                        @if(session()->has('validation_errors') && array_key_exists($field['name'], session('validation_errors')))
                            <p class="mt-2 text-gray-900 border-red-300 px-2 py-1 bg-gray-100">{{ session('validation_errors')[$field['name']][0] }}</p>
                        @endif
                    @endcomponent
                @endif
            @endforeach

            @component('portal.ninja2020.components.general.card-element-single')
                <div class="flex justify-end">
                    @include('portal.ninja2020.components.general.copy-billing-button', ['padding' => 'px-2 py-1'])
                </div>
            @endcomponent

            @if($show_terms)

                @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.terms_of_service') ])
                <div x-data="portalDialog">
                    <input
                        wire:click="toggleTermsAccepted()"
                        id="terms"
                        name="terms_accepted"
                        type="checkbox"
                        class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                    />
                    <a href="#" class="group relative inline-block ml-4 text-blue-500 hover:text-red-500 duration-300 no-underline" @click.prevent="open($event)">{{ ctrans('texts.agree_to_terms', ['terms' => ctrans('texts.terms')]) }}</a>

                    <template x-teleport="body">
                        <dialog x-ref="dialog" class="portal-dialog" aria-modal="true" aria-labelledby="gateway-terms-title" data-error-message="{{ ctrans('texts.an_error_occurred_try_again') }}">
                            <div class="portal-dialog-body">
                                <h2 id="gateway-terms-title" class="text-xl font-medium mb-4">{{ ctrans('texts.terms_of_service') }}</h2>
                                <div class="text-sm">{!! nl2br($invoice_terms) !!}</div>
                            </div>
                            <div class="portal-dialog-actions">
                                <button @click="close()" type="button" class="button button-secondary">{{ ctrans('texts.close') }}</button>
                            </div>
                        </dialog>
                    </template>
                </div>

                @endcomponent


            @endif

            @component('portal.ninja2020.components.general.card-element-single')
                <div class="flex flex-col items-end">
                    <button class="button button-primary bg-primary"  {{ $terms_accepted ? '' : 'disabled' }}>
                        {{ trans('texts.continue') }}
                    </button>
                    <small class="mt-1 text-gray-800">{{ ctrans('texts.required_client_info_save_label') }}</small>
                </div>
            @endcomponent
        </form>
    </div>

    @if(!$show_form)
        <script>
            document.addEventListener("DOMContentLoaded", function () {
                // document.querySelector('div[data-ref="required-fields-container"]').classList.add('hidden');
                document.querySelector('div[data-ref="gateway-container"]').classList.remove('opacity-25');
                document.querySelector('div[data-ref="gateway-container"]').classList.remove('pointer-events-none');
            });
        </script>
    @endif

</div>
