<form id="required-client-info-form" @class(['-ml-4 lg:-ml-5' => $smooth])
    @if($show_form)
        x-init="$nextTick(() => Array.from($el.querySelectorAll('input:not([type=checkbox]), select')).find(field => !field.value.trim())?.focus())"
    @endif
    x-on:submit.prevent="
        await $wire.handleSubmit(Object.fromEntries(new FormData($el)))
        $nextTick(() => {
            const field = $el.querySelector('[aria-invalid=true]')
            field?.focus()
            field?.scrollIntoView({ block: 'center' })
        })
    ">
    @php
        $visible_fields = collect($fields)->reject(fn ($field) => array_key_exists('filled', $field))->keyBy('name');
        $can_copy = $visible_fields->keys()->contains(fn ($name) => str_starts_with($name, 'client_shipping_')
            && $visible_fields->has(str_replace('client_shipping_', 'client_', $name)));
    @endphp

    @foreach($visible_fields as $name => $field)
        @php($error = $field_errors[$name][0] ?? null)
        @component('portal.ninja2020.components.general.card-element')
            @slot('title')
                <label for="rff-{{ $name }}">{{ $field['label'] }}</label>
            @endslot

            @if(in_array($name, ['client_country_id', 'client_shipping_country_id'], true))
                <select id="rff-{{ $name }}" class="input w-full form-select bg-white" name="{{ $name }}" wire:model="{{ $name }}"
                    @if($error) aria-invalid="true" aria-describedby="rff-{{ $name }}-error" @endif>
                    <option value="" hidden>{{ ctrans('texts.please_select_a_country') }}</option>
                    @foreach($countries as $country)
                        <option value="{{ $country->id }}">
                            {{ $country->iso_3166_2 }} ({{ $smooth ? $country->name : $country->getName() }})
                        </option>
                    @endforeach
                </select>
            @else
                <input id="rff-{{ $name }}" class="input w-full" type="{{ $field['type'] ?? 'text' }}" name="{{ $name }}" wire:model="{{ $name }}"
                    @if($error) aria-invalid="true" aria-describedby="rff-{{ $name }}-error" @endif
                    @if(($use_shipping_defaults ?? false) && in_array($name, ['client_shipping_city', 'client_shipping_postal_code'], true))
                        x-data="{ edited: !!$wire[$el.name] }"
                        x-on:input="edited = true"
                        x-init="$watch('$wire.' + $el.name.replace('shipping_', ''), value => {
                            if (!edited) $wire[$el.name] = value
                        })"
                    @endif
                >
            @endif

            @if($error)
                <p id="rff-{{ $name }}-error" role="alert" class="mt-2 text-gray-900 border-red-300 px-2 py-1 bg-gray-100">{{ $error }}</p>
            @endif
        @endcomponent
    @endforeach

    @if($can_copy)
        @if($smooth)
            <div class="bg-white px-4 py-5 flex items-center w-full justify-end">
                @include('portal.ninja2020.components.general.copy-billing-button', ['padding' => 'py-2'])
            </div>
        @else
            @component('portal.ninja2020.components.general.card-element-single')
                <div class="flex justify-end">
                    @include('portal.ninja2020.components.general.copy-billing-button', ['padding' => 'px-2 py-1'])
                </div>
            @endcomponent
        @endif
    @endif

    {{ $slot }}
</form>
