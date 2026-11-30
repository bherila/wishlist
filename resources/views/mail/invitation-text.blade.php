{!! $data->inviterName !!} invited you to {!! $data->listTitle !!}

{!! $data->listTitle !!}
{!! $meta !!}
@if ($data->note !== null && trim($data->note) !== '')

"{!! $data->note !!}"
— {!! $data->inviterName !!}
@endif

Open the list: {!! $data->listUrl !!}

Claim what you'll get so nobody doubles up, and talk it over with everyone else on the list. {!! $data->inviterName !!} won't see any of it.
You'll sign in with your family account.

You're getting this because {!! $data->inviterName !!} invited {!! $data->inviteeEmail !!} to a list on {!! $appHost !!}. Not expecting it? You can ignore this email, and nothing will happen.
