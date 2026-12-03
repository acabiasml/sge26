<section class="sge-home-panel sge-home-stacked sge-home-calendar" aria-labelledby="calendar-heading">
    <header class="sge-home-calendar-header">
        <div class="sge-home-card-heading">
            <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-calendar-alt"></i></span>
            <div>
                <h2 id="calendar-heading" tabindex="-1">
                    {{ __('dashboard.month_calendar') }}
                    <span class="sr-only">{{ __('dashboard.month_school_calendars') }}</span>
                </h2>
                <p>
                    {{ trans_choice('dashboard.month_school_days', $monthSchoolDayCount) }} ·
                    {{ trans_choice('dashboard.month_birthdays', $birthdays->count()) }} ·
                    {{ trans_choice('dashboard.month_calendars', $monthAcademicCalendars->count()) }}
                </p>
            </div>
        </div>
        <nav class="sge-home-month-switch" aria-label="{{ __('dashboard.calendar_navigation') }}">
            @foreach ([$calendarPreviousMonth, $calendarNextMonth] as $direction => $adjacentMonth)
                @if ($direction === 1)
                    <strong class="sge-home-current-month">{{ ucfirst($calendarMonth->translatedFormat('F/Y')) }}</strong>
                @endif
                @if ($adjacentMonth)
                    <a class="btn btn-sm btn-outline-primary sge-icon-action sge-home-month-{{ $direction === 0 ? 'previous' : 'next' }}" href="{{ route($calendarRoute, $calendarQuery + ['calendar_month' => $adjacentMonth->format('Y-m')]) }}#calendar-heading" aria-label="{{ __('dashboard.view_month', ['month' => ucfirst($adjacentMonth->translatedFormat('F Y'))]) }}" title="{{ __($direction === 0 ? 'dashboard.previous_month' : 'dashboard.next_month') }}">
                        <i class="fas fa-chevron-{{ $direction === 0 ? 'left' : 'right' }}" aria-hidden="true"></i>
                    </a>
                @endif
            @endforeach
        </nav>
    </header>

    @include('dashboard._combined-calendar', ['month' => $combinedCalendarMonth])

    <div class="sge-home-calendar-footer">
        <div role="group" class="sge-calendar-legend" aria-label="{{ __('dashboard.calendar_legend') }}">
            <span><strong>L</strong> {{ __('dashboard.school_day') }}</span>
            <span><strong class="sge-dot sge-dot-orange"></strong> {{ __('dashboard.birthday') }}</span>
        </div>
        @if ($calendarRoute === 'dashboard')
            <a href="{{ route('dashboard.calendar', ['calendar_month' => $calendarMonth->format('Y-m')]) }}">{{ __('dashboard.view_calendar') }}</a>
        @endif
    </div>

    <div class="sge-dashboard-subgrid sge-home-calendar-details">
        <section aria-labelledby="visible-calendars-heading">
            <h3 id="visible-calendars-heading">{{ __('dashboard.visible_calendars') }}</h3>
            <div class="sge-chip-list">
                @forelse ($monthAcademicCalendars as $academicYear)
                    <span class="sge-info-chip">
                        <strong>{{ $academicYear->school?->name }}</strong>
                        {{ $academicYear->name }}
                    </span>
                @empty
                    <span class="text-muted">{{ __('dashboard.no_active_calendar') }}</span>
                @endforelse
            </div>
        </section>

        <section aria-labelledby="birthdays-heading">
            <div class="sge-subsection-heading">
                <h3 id="birthdays-heading">{{ __('dashboard.week_birthdays') }}</h3>
                <span>{{ $birthdayWeekStartsAt->format('d/m') }} {{ __('a') }} {{ $birthdayWeekEndsAt->format('d/m') }}</span>
            </div>
            @if ($weekBirthdays->isNotEmpty())
                <div class="sge-birthday-list" role="list" aria-label="{{ __('dashboard.birthdays_between', ['start' => $birthdayWeekStartsAt->format('d/m'), 'end' => $birthdayWeekEndsAt->format('d/m')]) }}">
                    @foreach ($weekBirthdays as $person)
                        <div class="sge-mini-row" role="listitem">
                            <span>{{ $person->birth_date?->format('d/m') }}</span>
                            <strong>{{ $person->social_name ?: $person->full_name }}</strong>
                        </div>
                    @endforeach
                </div>
            @else
                <p>{{ __('dashboard.no_week_birthday') }}</p>
            @endif
        </section>
    </div>
</section>
