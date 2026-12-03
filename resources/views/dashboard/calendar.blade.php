@extends('layouts.app')

@section('title', __('dashboard.school_calendar'))
@section('page-title', __('dashboard.school_calendar'))

@push('styles')
    <link href="{{ asset('template/css/sge-dashboard-access.css') }}?v={{ filemtime(public_path('template/css/sge-dashboard-access.css')) }}" rel="stylesheet">
@endpush

@section('content')
    @include('dashboard._calendar-panel', ['calendarRoute' => 'dashboard.calendar', 'calendarQuery' => []])
@endsection
