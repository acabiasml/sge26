<details class="sge-alert-entry" id="{{ $modalId }}" @if ($announcement ?? null) data-alert-announcement="{{ $announcement->id }}" @endif>
    <summary>
        <span class="sge-alert-preview-icon"><i class="fas {{ $alertUrl ? 'fa-book-open' : 'fa-bullhorn' }}" aria-hidden="true"></i></span>
        <span class="sge-alert-preview-copy">
            <span class="sge-alert-preview-context">{{ $alertContext }}</span>
            <strong>{{ $alertTitle }}</strong>
            <span class="sge-alert-preview-message">{{ \Illuminate\Support\Str::limit($alertBody, 140) }}</span>
        </span>
        <i class="fas fa-chevron-down sge-alert-preview-arrow" aria-hidden="true"></i>
    </summary>
    <div class="sge-alert-entry-body">
        <p class="text-muted small">
            @if ($alertAuthor)<span class="d-block">{{ __('alerts.sent_by') }} {{ $alertAuthor }}</span>@endif
            @if ($alertDate)<span class="d-block">{{ $alertDate->timezone(auth()->user()->auditTimezone())->format('d/m/Y H:i') }}</span>@endif
        </p>
        <div class="sge-alert-full-message">{{ $alertBody }}</div>
        @if ($alertUrl)<a class="btn btn-primary mt-3" href="{{ $alertUrl }}">{{ __('alerts.open_diary') }}</a>@endif
        @if ($alertSeenUrl ?? null)
            <form method="POST" action="{{ $alertSeenUrl }}" class="d-inline-block ml-2">
                @csrf
                @method('PATCH')
                <button type="submit" class="btn btn-outline-primary mt-3">{{ __('Já visto') }}</button>
            </form>
        @endif
        @if (($announcement ?? null) && ! $announcement->was_read)
            <form method="POST" action="{{ route('announcements.seen', $announcement) }}">
                @csrf
                <input type="hidden" name="voltar" value="1">
                <button type="submit" class="btn btn-outline-primary mt-3">{{ __('dashboard.mark_announcement_read') }}</button>
            </form>
        @endif
    </div>
</details>
