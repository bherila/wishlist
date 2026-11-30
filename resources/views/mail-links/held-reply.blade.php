@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-lg py-12">
    @if ($state === 'review')
      <h1 class="text-2xl font-semibold tracking-tight">Post this reply?</h1>
      @if ($itemName !== null)
        <p class="mt-2 text-sm text-muted-foreground">About {{ $itemName }} on {{ $listTitle }}.</p>
      @endif
      <blockquote class="mt-6 whitespace-pre-line rounded-lg border border-border p-4 text-base">{{ $body }}</blockquote>
      <p class="mt-4 text-sm text-muted-foreground">It arrived from an address that isn't yours. Post it only if you wrote it.</p>
      <form method="post" action="{{ request()->fullUrl() }}" class="mt-6">
        @csrf
        <button type="submit" class="inline-flex items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground">Post my reply</button>
      </form>
    @elseif ($state === 'posted')
      <h1 class="text-2xl font-semibold tracking-tight">Your reply is posted</h1>
      @if ($itemName !== null)
        <p class="mt-2 text-sm text-muted-foreground">About {{ $itemName }} on {{ $listTitle }}.</p>
      @endif
      @if ($conversationUrl !== null)
        <a href="{{ $conversationUrl }}" class="mt-6 inline-block text-sm font-medium underline">Open the conversation</a>
      @endif
    @else
      <h1 class="text-2xl font-semibold tracking-tight">This reply can't be posted</h1>
      <p class="mt-2 text-sm text-muted-foreground">It has expired, was already handled, or the conversation is no longer open to you.</p>
    @endif
  </div>
@endsection
