{!! $data->listTitle !!} is a week away

{!! $data->ownerName !!}'s list is for {!! $data->eventDateLabel !!}.
@if ($countLine !== null)
{!! $countLine !!}.
@endif

Open the list: {!! $data->listUrl !!}

You get these because reminders are on for lists shared with you.
Email settings: {!! $data->settingsUrl !!}
