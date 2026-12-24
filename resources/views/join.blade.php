@extends('layouts.app')

@php
  $main = 'inline-flex min-h-11 items-center justify-center rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-700 dark:bg-gray-100 dark:text-gray-900 dark:hover:bg-gray-300';
  $other = 'inline-flex min-h-11 items-center justify-center rounded-md border px-4 py-2 text-sm font-medium';
@endphp

@section('content')
  <div class="mx-auto max-w-md py-12">
    @if ($link === null)
      <h1 class="text-2xl font-semibold tracking-tight">This link has ended</h1>
      <p class="mt-2">Someone already used it, or it was cancelled or is too old. Ask the person who sent it for a new one.</p>
      <a class="{{ $other }} mt-6" href="{{ auth()->check() ? route('home') : route('login') }}">{{ auth()->check() ? 'Your lists' : 'Sign in' }}</a>
    @else
      <h1 class="text-2xl font-semibold tracking-tight">{{ $link->creator->name }} invited you to “{{ $link->list->title }}”</h1>
      @if ($problem !== null)
        <p class="mt-2 text-destructive" role="alert">{{ $problem }}</p>
      @endif
      @auth
        <p class="mt-2">You will join as {{ auth()->user()->name }}.</p>
        <form method="post" action="{{ route('join.store', ['code' => $code]) }}" class="mt-6">
          @csrf
          <button type="submit" class="{{ $main }}">Join this list</button>
        </form>
      @else
        <p class="mt-2">The link works for one person. New to {{ config('app.name') }}? You will set up how you sign in, then come back to the list.</p>
        <div class="mt-6 flex flex-wrap gap-3">
          <a class="{{ $main }}" href="{{ $link->provider_url }}" rel="noreferrer">I’m new to {{ config('app.name') }}</a>
          <a class="{{ $other }}" href="{{ route('login', ['redirect' => route('join', ['code' => $code], false)]) }}">I have an account</a>
        </div>
      @endauth
    @endif
  </div>
@endsection
