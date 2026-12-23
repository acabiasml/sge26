<section class="sge-calendar-month sge-calendar-month-combined" aria-label="{{ __('dashboard.combined_calendar', ['range' => $calendarGrid['label']]) }}">
    <div class="sge-calendar-weekdays" aria-hidden="true">
        @foreach (__('calendar.weekdays_short') as $weekday)
            <span>{{ $weekday }}</span>
        @endforeach
    </div>
    @foreach ($calendarGrid['weeks'] as $week)
        <div class="sge-calendar-week">
            @foreach ($week as $entry)
                @php
                    $isToday = $entry['in_range'] && $entry['date']->isSameDay($calendarToday);
                    $classes = trim('sge-calendar-day sge-calendar-day-'.$entry['primary_type']
                        .(! $entry['in_range'] ? ' is-outside-month' : '')
                        .($entry['period_class'] ? ' is-in-period '.$entry['period_class'] : '')
                        .($entry['counts_as_school_day'] ? ' is-school-day' : '')
                        .($entry['has_birthdays'] ? ' has-birthday' : ''));
                @endphp

                <div class="{{ $classes }}" title="{{ $entry['date']->format('d/m/Y') }} - {{ $entry['label'] }}">
                    <time class="sge-calendar-date" datetime="{{ $entry['date']->toDateString() }}" @if ($isToday) aria-current="date" @endif>{{ $entry['date']->format($rolling && $entry['date']->day === 1 ? 'j/m' : 'j') }}</time>
                    <span class="sge-calendar-code">
                        @forelse ($entry['codes'] as $code)
                            <span class="sge-calendar-code-mark" data-calendar-mark="{{ rtrim($code, '*') }}">{{ $code }}</span>
                        @empty
                            -
                        @endforelse
                    </span>

                    @if ($entry['counts_as_school_day'])
                        <span class="sge-calendar-mini-mark sge-calendar-mini-mark-school" role="img" aria-label="{{ __('dashboard.school_day') }}">L</span>
                    @endif
                    @if ($entry['has_birthdays'])
                        <span class="sge-calendar-birthday-dot" role="img" aria-label="{{ __('dashboard.birthday_count', ['count' => $entry['birthdays']->count()]) }}"></span>
                    @endif

                    <span class="sr-only">{{ $entry['label'] }}</span>
                </div>
            @endforeach
        </div>
    @endforeach
</section>
