@extends('layouts.app')

@section('content')
  <div id="admin-settings"></div>
@endsection

@push('scripts')
  @vite(['resources/js/admin-settings.tsx'])
@endpush
