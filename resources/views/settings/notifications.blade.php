@extends('layouts.app')

@section('content')
  <div id="notification-settings"></div>
@endsection

@push('scripts')
  @vite(['resources/js/notifications.tsx'])
@endpush
