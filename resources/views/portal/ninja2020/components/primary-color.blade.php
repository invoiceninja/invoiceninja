@php
    // Signed-in pages pass the client's $settings; the sign-in, register and password pages only
    // have the company ($register_company on register), so use its brand colour there.
    $brand_company = (isset($company) && $company) ? $company : ((isset($register_company) && $register_company) ? $register_company : null);
    $primary_color = (isset($settings) ? $settings?->primary_color : null)
        ?: ($brand_company?->settings->primary_color ?? null)
        ?: '#1c64f2';
@endphp
<style>
    :root {
        --primary-color: {{ $primary_color }};
    }

    .bg-primary {
        background-color: var(--portal-primary, var(--primary-color));
    }

    .bg-primary-darken {
        background-color: var(--portal-primary, var(--primary-color));
        filter: brightness(90%);
    }

    .text-primary {
        color: var(--portal-primary, var(--primary-color));
    }
</style>
