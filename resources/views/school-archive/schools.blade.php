@extends('layouts.app')
@section('title', __('Secretaria Escolar'))
@section('page-title', __('Secretaria Escolar'))

@section('content')
    <div class="list-group">
        @forelse ($schools as $school)
            <a class="list-group-item list-group-item-action" href="{{ route('school-archive.show', $school) }}">{{ $school->name }}</a>
        @empty
            <p class="text-muted">{{ __('Nenhuma escola disponível para esta visão.') }}</p>
        @endforelse
    </div>
@endsection
