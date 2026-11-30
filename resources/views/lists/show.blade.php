@extends('layouts.app')

{{-- Shell only: the list, and whether the viewer sees the owner or guest view, come from /api/v1. --}}
@section('content')
  <div id="list-page"
    data-list-id="{{ $listId }}"
    data-user-id="{{ auth()->id() }}"
    data-user-name="{{ auth()->user()->name }}"
  ></div>
@endsection

@push('scripts')
  @vite(['resources/js/pages/list.tsx'])
@endpush
