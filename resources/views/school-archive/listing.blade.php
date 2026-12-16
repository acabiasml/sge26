@extends('layouts.app')
@section('title', $title)
@section('page-title', $title)

@if ($school)
    @section('page-subtitle', $school->name)
    @section('page-actions')
        <a class="btn btn-sm btn-outline-primary sge-icon-action" href="{{ route('school-archive.show', $school) }}" data-navigation-return
           aria-label="{{ __('Voltar à Secretaria Escolar') }}" title="{{ __('Voltar à Secretaria Escolar') }}">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </a>
    @endsection
@endif

@section('content')
    <livewire:screen-listing :screen="$screen" :context="$context" />
@endsection
