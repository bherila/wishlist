@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-md px-4 py-16 text-center">
    <h1 class="text-2xl font-semibold tracking-tight">Confirm your email address first</h1>
    <p class="mt-3 text-sm text-gray-600 dark:text-[#A1A09A]">
      Your account at the identity provider has not confirmed that
      @if ($email !== '')
        <span class="font-medium text-gray-900 dark:text-white">{{ $email }}</span>
      @else
        your email address
      @endif
      is yours yet. {{ config('app.name') }} matches list invitations by email, so it signs you in only once the address is confirmed.
    </p>
    <ol class="mx-auto mt-6 max-w-sm list-decimal space-y-2 pl-5 text-left text-sm text-gray-700 dark:text-gray-300">
      <li>
        Open the confirmation link the identity provider emailed you.
        @if ($resetUrl !== null)
          No email? <a href="{{ $resetUrl }}" class="font-medium underline">Reset your password</a> there instead: following the reset link confirms the address too.
        @endif
      </li>
      <li>Come back and sign in again.</li>
    </ol>
    <a
      href="{{ route('oauth.redirect') }}"
      class="mt-8 inline-flex items-center justify-center rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-700 dark:bg-gray-100 dark:text-gray-900 dark:hover:bg-gray-300"
    >Sign in again</a>
  </div>
@endsection
