@if ($replyHint)
Reply to this email to post in the conversation. {!! $replyHint !!}

@endif
{!! $data->listTitle !!}
{!! $data->itemName !!}
@php($detail = implode(' · ', array_filter([$data->itemDetail, $guestOnlyDetail])))
@if ($detail !== '')
{!! $detail !!}
@endif

{!! $data->authorName !!} · {!! $data->postedAt->format('M j, g:i A') !!}
{!! $data->body !!}
@if ($earlier !== [])

Earlier
@foreach ($earlier as $message)
{!! $message->authorName !!}: {!! \Illuminate\Support\Str::limit($message->body, 400) !!}
@endforeach
@endif

Open the conversation: {!! $data->conversationUrl !!}

You get emails about this item on {!! $data->ownerName !!}'s list.
Stop emails for this item: {!! $recipient->unsubscribeUrl !!}
Email settings: {!! $data->settingsUrl !!}
