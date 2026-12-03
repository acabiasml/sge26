@extends('layouts.app')

@section('title', __('dashboard.received_announcements'))
@section('page-title', __('dashboard.received_announcements'))

@section('content')
    <section class="card sge-panel-card">
        <div class="card-body">
            @forelse ($announcements as $item)
                @include('layouts.partials.alert-entry', [
                    'modalId' => 'received-announcement-'.$item->id,
                    'alertTitle' => $item->title,
                    'alertContext' => $item->school?->name ?? __('navigation.global'),
                    'alertBody' => $item->body,
                    'alertDate' => $item->starts_at,
                    'alertAuthor' => null,
                    'alertUrl' => null,
                    'announcement' => $item,
                ])
            @empty
                <p class="mb-0">{{ __('dashboard.no_active_announcement') }}</p>
            @endforelse
            {{ $announcements->links() }}
        </div>
    </section>
@endsection
