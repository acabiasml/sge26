<section class="sge-home-panel sge-home-stacked sge-home-calendar" aria-labelledby="calendar-heading">
    <header class="sge-home-calendar-header">
        <div class="sge-home-card-heading">
            <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-calendar-alt"></i></span>
            <div>
                <h2 id="calendar-heading" tabindex="-1">
                    {{ __($rolling ? 'dashboard.school_calendar' : 'dashboard.month_calendar') }}
                </h2>
                <p>
                    {{ trans_choice('dashboard.month_school_days', $calendarGrid['school_days_count']) }} ·
                    {{ trans_choice('dashboard.month_birthdays', $calendarGrid['birthdays_count']) }} ·
                    {{ trans_choice('dashboard.month_calendars', $calendarYears->count()) }}
                </p>
            </div>
        </div>
        @if ($rolling)
            <strong>{{ $calendarGrid['label'] }}</strong>
        @else
            <nav class="sge-home-month-switch" aria-label="{{ __('dashboard.calendar_navigation') }}">
                @foreach ([$calendarPreviousMonth, $calendarNextMonth] as $direction => $adjacentMonth)
                    @if ($direction === 1)
                        <strong class="sge-home-current-month">{{ ucfirst($calendarMonth->translatedFormat('F/Y')) }}</strong>
                    @endif
                    @if ($adjacentMonth)
                        <a class="btn btn-sm btn-outline-primary sge-icon-action sge-home-month-{{ $direction === 0 ? 'previous' : 'next' }}" href="{{ route('dashboard.calendar', ['calendar_month' => $adjacentMonth->format('Y-m')]) }}#calendar-heading" aria-label="{{ __('dashboard.view_month', ['month' => ucfirst($adjacentMonth->translatedFormat('F Y'))]) }}" title="{{ __($direction === 0 ? 'dashboard.previous_month' : 'dashboard.next_month') }}">
                            <i class="fas fa-chevron-{{ $direction === 0 ? 'left' : 'right' }}" aria-hidden="true"></i>
                        </a>
                    @endif
                @endforeach
            </nav>
        @endif
    </header>

    @include('dashboard._combined-calendar')

    @php
        $calendarCodes = $calendarGrid['weeks']->collapse()->pluck('codes')->collapse();
        $calendarLegend = array_intersect_key(\App\Models\CalendarDay::printLegend($calendarCodes), ['FF' => true, 'RE' => true]);
        $hasSchoolDays = $calendarGrid['school_days_count'] > 0;
        $hasBirthdays = $calendarGrid['birthdays_count'] > 0;
    @endphp

    @if ($calendarLegend || $hasSchoolDays || $hasBirthdays || $rolling)
        <div class="sge-home-calendar-footer">
            @if ($calendarLegend || $hasSchoolDays || $hasBirthdays)
                <div role="group" class="sge-calendar-legend" aria-label="{{ __('dashboard.calendar_legend') }}">
                    @if ($hasSchoolDays)
                        <span><strong>L</strong> {{ __('dashboard.school_day') }}</span>
                    @endif
                    @if ($hasBirthdays)
                        <span><strong class="sge-dot sge-dot-orange"></strong> {{ __('dashboard.birthday') }}</span>
                    @endif
                    @foreach ($calendarLegend as $code => $label)
                        <span><strong class="sge-calendar-code-mark" data-calendar-mark="{{ $code }}">{{ $code }}</strong> {{ __($label) }}</span>
                    @endforeach
                </div>
            @endif
            @if ($rolling)
                <a href="{{ route('dashboard.calendar', ['calendar_month' => $calendarMonth->format('Y-m')]) }}">{{ __('dashboard.view_calendar') }}</a>
            @endif
        </div>
    @endif

    <div class="sge-dashboard-subgrid sge-home-calendar-details">
        <section aria-labelledby="visible-calendars-heading">
            <h3 id="visible-calendars-heading">{{ __('dashboard.visible_calendars') }}</h3>
            <div class="sge-chip-list">
                @forelse ($calendarYears as $academicYear)
                    <span class="sge-info-chip">
                        <strong>{{ $academicYear->school?->name }}</strong>
                        {{ $academicYear->name }}
                    </span>
                @empty
                    <span class="text-muted">{{ __($rolling ? 'dashboard.no_calendar_in_range' : 'dashboard.no_active_calendar') }}</span>
                @endforelse
            </div>
        </section>

        <section aria-labelledby="birthdays-heading">
            <div class="sge-subsection-heading">
                <h3 id="birthdays-heading">{{ __('dashboard.upcoming_birthdays') }}</h3>
                <span>{{ $agendaStartsAt->format('d/m') }} {{ __('a') }} {{ $agendaEndsAt->format('d/m') }}</span>
            </div>
            @if ($upcomingBirthdays->isNotEmpty())
                <div class="sge-birthday-list" role="list" tabindex="0" aria-label="{{ __('dashboard.birthdays_between', ['start' => $agendaStartsAt->format('d/m'), 'end' => $agendaEndsAt->format('d/m')]) }}">
                    @foreach ($upcomingBirthdays as $person)
                        <div class="sge-mini-row" role="listitem">
                            <span>{{ $person->birth_date?->format('d/m') }}</span>
                            <strong>{{ $person->social_name ?: $person->full_name }}</strong>
                        </div>
                    @endforeach
                </div>
            @else
                <p>{{ __('dashboard.no_upcoming_birthdays') }}</p>
            @endif
        </section>
    </div>

    @include('dashboard._upcoming-events')
</section>
