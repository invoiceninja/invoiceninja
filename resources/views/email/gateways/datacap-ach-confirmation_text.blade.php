{!! ctrans('texts.datacap_ach_confirmation_heading') !!}

{!! $details['intro'] !!}

@foreach($details['rows'] as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach

{!! $details['notice'] !!}

{!! ctrans('texts.datacap_ach_authorization_text') !!}: {!! $details['authorization'] !!}

{!! $company->present()->name() !!}
