<section class="sge-home-calendar-details" aria-labelledby="home-events-title">
    <div class="sge-subsection-heading">
        <h3 id="home-events-title">{{ __('dashboard.upcoming_events') }}</h3>
        <span>{{ $agendaStartsAt->format('d/m') }} {{ __('a') }} {{ $agendaEndsAt->format('d/m') }}</span>
    </div>
    @if ($upcomingEvents->isNotEmpty())
        <ul class="sge-home-rows">
            @foreach ($upcomingEvents as $event)
                <li>
                    <div>
                        <strong>{{ $event['title'] }}</strong>
                        <small>{{ $event['school'] }} · {{ $event['calendar'] }}</small>
                    </div>
                    <span class="text-nowrap">
                        <time datetime="{{ $event['start']->toDateString() }}">{{ $event['start']->format('d/m') }}</time>
                        @unless ($event['start']->isSameDay($event['end']))
                            {{ __('a') }} <time datetime="{{ $event['end']->toDateString() }}">{{ $event['end']->format('d/m') }}</time>
                        @endunless
                    </span>
                </li>
            @endforeach
        </ul>
    @else
        <p>{{ __('dashboard.no_upcoming_events') }}</p>
    @endif
</section>
