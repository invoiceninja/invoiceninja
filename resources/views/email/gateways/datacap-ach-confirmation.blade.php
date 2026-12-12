@component('email.template.client', ['logo' => $logo, 'settings' => $settings, 'company' => $company])
    <div class="center">
        <h1>{{ ctrans('texts.datacap_ach_confirmation_heading') }}</h1>
        <p>{{ $details['intro'] }}</p>
    </div>

    <table align="center" border="0" cellpadding="4" cellspacing="0" role="presentation" style="margin: 16px auto;">
        <tbody>
            @foreach($details['rows'] as $label => $value)
                <tr>
                    <td style="text-align: left; font-weight: bold;">{{ $label }}</td>
                    <td style="text-align: left;">{{ $value }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p>{{ $details['notice'] }}</p>

    <p style="font-size: 12px;"><strong>{{ ctrans('texts.datacap_ach_authorization_text') }}:</strong> {{ $details['authorization'] }}</p>

    <p style="font-size: 12px;">
        {{ $company->present()->name() }}<br>
        {!! $company->present()->address($settings) !!}
        @if(filled($settings->website ?? null)){{ $settings->website }}@endif
    </p>
@endcomponent
