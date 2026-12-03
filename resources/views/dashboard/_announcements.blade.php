<section class="sge-home-panel sge-home-stacked" aria-labelledby="announcements-heading">
    <div class="sge-home-section-heading">
        <div class="sge-home-card-heading">
            <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-bell"></i></span>
            <h2 id="announcements-heading">{{ __('dashboard.unread_announcements') }}</h2>
        </div>
        <a href="{{ route('announcements.received') }}">{{ __('dashboard.view_announcements') }}</a>
    </div>
    @foreach ($announcements as $announcement)
        <details class="sge-home-notice" data-home-announcement="{{ $announcement->id }}">
            <summary>{{ $announcement->title }}<small>{{ $announcement->school?->name ?? __('dashboard.global') }}</small></summary>
            <p class="sge-home-notice-body">{{ $announcement->body }}</p>
            <form method="POST" action="{{ route('announcements.seen', $announcement) }}">
                @csrf
                <input type="hidden" name="voltar" value="1">
                <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('dashboard.mark_announcement_read') }}</button>
            </form>
        </details>
    @endforeach
    <p data-home-announcements-empty @if ($announcements->isNotEmpty()) hidden @endif>{{ __('dashboard.no_unread_announcements') }}</p>
</section>
