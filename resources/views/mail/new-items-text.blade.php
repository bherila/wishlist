{!! $data->ownerName !!} added to {!! $data->listTitle !!}

@foreach ($data->itemNames as $name)
- {!! $name !!}
@endforeach
@if ($data->moreCount > 0)
- and {!! $data->moreCount !!} more
@endif

Open the list: {!! $data->listUrl !!}

You get these because you turned on emails about new items.
Email settings: {!! $data->settingsUrl !!}
