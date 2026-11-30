@extends('layouts.app')

{{-- Shell only: the dashboard loads its lists from /api/v1. --}}
@section('content')
  <div id="dashboard" data-user-name="{{ auth()->user()->name }}"></div>
@endsection

@push('scripts')
  @vite(['resources/js/pages/dashboard.tsx'])
@endpush
