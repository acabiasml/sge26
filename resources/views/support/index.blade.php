@extends('layouts.app')

@section('title', __($admin ? 'support.center' : 'support.messages'))
@section('page-title', __($admin ? 'support.center' : 'support.messages'))

@section('content')
    @include('support.chat', ['mode' => $admin ? 'admin' : 'page'])
@endsection
