@extends('layouts.app')

{{-- Shell only: the item and its conversation come from /api/v1. --}}
@section('content')
  <div id="item-page" data-list-id="{{ $listId }}" data-item-id="{{ $itemId }}"></div>
@endsection

@push('scripts')
  @vite(['resources/js/pages/item.tsx'])
@endpush
