<section class="sge-home-panel sge-home-stacked" aria-labelledby="home-events-title">
    <div class="sge-home-card-heading">
        <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-clock"></i></span>
        <h2 id="home-events-title">{{ __('dashboard.upcoming_events') }}</h2>
    </div>
    @if ($upcomingEvents->isNotEmpty())
        <ul class="sge-home-rows">
            @foreach ($upcomingEvents as $event)
                <li><div><strong>{{ $event->title ?: __($event->label()) }}</strong><small>{{ $event->academicYear->school->name }}</small></div>
                    <time datetime="{{ $event->date->toDateString() }}">{{ $event->date->format('d/m') }}</time></li>
            @endforeach
        </ul>
    @else
        <p>{{ __('dashboard.no_upcoming_events') }}</p>
    @endif
</section>
