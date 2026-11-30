@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-lg py-12">
    @if ($state === 'confirm')
      <h1 class="text-2xl font-semibold tracking-tight">Stop emails about {{ $itemName ?? 'this item' }}?</h1>
      <p class="mt-2 text-sm text-muted-foreground">You won't get emails or notifications about new messages on it. You can turn them back on from the conversation.</p>
      <form method="post" action="{{ request()->fullUrl() }}" class="mt-6">
        <button type="submit" class="inline-flex items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground">Stop emails</button>
      </form>
    @else
      <h1 class="text-2xl font-semibold tracking-tight">Emails stopped</h1>
      <p class="mt-2 text-sm text-muted-foreground">You won't get more emails about {{ $itemName ?? 'this item' }}.</p>
    @endif
  </div>
@endsection
