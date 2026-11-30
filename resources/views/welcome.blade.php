@extends('layouts.app')

@section('content')
  <div id="home" data-login-url="{{ route('login') }}" data-app-name="{{ config('app.name') }}"></div>
@endsection

@push('scripts')
  @vite(['resources/js/home.tsx'])
@endpush
